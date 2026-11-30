<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\FeedComment;
use App\Models\FeedFile;
use App\Models\FeedPost;
use App\Models\FeedTarget;
use App\Models\User;
use App\Models\Workgroup;
use App\Support\Access;
use App\Support\Disk;
use App\Support\Feed;
use App\Support\Groups;
use App\Support\Notify;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Живая лента как в Битрикс24: сообщения, объявления (важные, с отметкой
 * «прочитано»), благодарности, опросы; комментарии с ответами, реакции,
 * упоминания @Имя с уведомлением, файлы. Кто что видит — App\Support\Feed,
 * фильтр всегда на сервере. Обновления — событие feed (Realtime).
 */
class FeedController extends Controller
{
    private const PAGE = 20;

    private const FILE_KB = 51200;

    public const BADGES = ['thanks', 'cup', 'star', 'heart', 'idea', 'rocket', 'gift', 'like', 'crown', 'fire'];

    public const REACTIONS = ['👍', '❤️', '😂', '😮', '😢', '🔥', '👏', '🎉'];

    /* ---------- Список ---------- */

    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'feed', 'view'), 403, 'Нет доступа к ленте');
        $query = Feed::visible(FeedPost::query(), $me);

        /* ids=1,2,3 — только эти записи (догрузка по событиям real-time). */
        if ($request->filled('ids')) {
            $ids = array_slice(array_filter(array_map('intval', explode(',', (string) $request->input('ids')))), 0, 200);

            return response()->json(['data' => ['posts' => $this->posts($query->whereIn('id', $ids)->get(), $me)]]);
        }

        $filter = (string) $request->input('filter', 'all');
        if ($request->filled('group')) {
            $group = Workgroup::query()->findOrFail((int) $request->input('group'));
            abort_unless(Groups::canSee($me, $group) && (Groups::isMember($me, $group) || Groups::canManage($me, $group) || Feed::seesAll($me)), 403, 'Лента группы — только её участникам');
            $query->whereIn('id', FeedTarget::query()->select('post_id')->where('kind', 'group')->where('target_id', $group->id));
        }
        match ($filter) {
            'mine' => $query->where(fn ($q) => $q->where('author_id', $me->id)
                ->orWhereIn('id', DB::table('feed_thanks')->select('post_id')->where('user_id', $me->id))
                ->orWhereIn('id', FeedTarget::query()->select('post_id')->where('kind', 'user')->where('target_id', $me->id))),
            'announcements' => $query->where('type', 'announcement'),
            'thanks' => $query->where('type', 'thanks'),
            'polls' => $query->where('type', 'poll'),
            default => null,
        };
        if ($request->filled('q')) {
            $words = '%'.str_replace(['%', '_'], ['\%', '\_'], trim((string) $request->input('q'))).'%';
            $query->where(fn ($q) => $q->where('title', 'like', $words)->orWhere('body', 'like', $words));
        }
        if ($request->filled('before')) {
            $query->where('id', '<', (int) $request->input('before'));
        }
        $limit = min(50, max(5, (int) $request->input('limit', self::PAGE)));
        $rows = $query->orderByDesc('id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;

        return response()->json(['data' => [
            'posts' => $this->posts($rows->take($limit), $me),
            'more' => $more,
            'me' => $me->id,
            /* Важные, ещё не прочитанные мной: счётчик для шапки ленты. */
            'unreadImportant' => $this->unreadImportant($me),
        ]]);
    }

    public function show(Request $request, FeedPost $post): JsonResponse
    {
        $me = $this->me($request);
        $this->see($post, $me);

        return response()->json(['data' => $this->posts(collect([$post]), $me, true)[0]]);
    }

    /** Адресаты для формы: отделы и мои группы (сотрудники — из справочника мессенджера). */
    public function targets(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $groups = Groups::visible(Workgroup::query(), $me)->where('is_archived', false)->orderBy('name')->get(['id', 'name', 'avatar'])
            ->filter(fn (Workgroup $group) => Groups::isMember($me, $group) || Groups::canManage($me, $group));

        return response()->json(['data' => [
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'groups' => $groups->map(fn ($g) => ['id' => $g->id, 'name' => $g->name, 'avatar' => $g->avatar ? 'groups/'.$g->id.'/avatar?v='.basename($g->avatar) : null])->values(),
            'can' => [
                'post' => Access::allows($me, 'feed', 'post', 'all'),
                'announce' => Access::allows($me, 'feed', 'announce', 'all'),
                'all' => Access::allows($me, 'feed', 'all', 'all'),
            ],
            'badges' => self::BADGES,
            'reactions' => self::REACTIONS,
        ]]);
    }

    /* ---------- Запись ---------- */

    public function store(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'feed', 'post', 'all'), 403, 'Писать в ленту нельзя: нет права');
        $data = $this->validatePost($request, true);
        $type = $data['type'] ?? 'message';
        abort_if($type === 'announcement' && ! Access::allows($me, 'feed', 'announce', 'all'), 403, 'Публиковать объявления нельзя: нет права');
        [$toAll, $targets] = $this->targetsFrom($data['targets'] ?? [['kind' => 'all']], $me);
        $thanks = $type === 'thanks' ? $this->userIds($data['thanks'] ?? []) : [];
        abort_if($type === 'thanks' && ! $thanks, 422, 'Кого благодарим? Выберите сотрудников');
        $options = $type === 'poll' ? $this->pollOptions($data['options'] ?? []) : [];
        abort_if($type === 'poll' && count($options) < 2, 422, 'В опросе нужно хотя бы два варианта ответа');
        $body = trim((string) ($data['body'] ?? ''));
        abort_if($body === '' && trim((string) ($data['title'] ?? '')) === '' && ! $options && empty($data['file_ids']), 422, 'Напишите текст сообщения');

        $post = DB::transaction(function () use ($data, $me, $type, $toAll, $targets, $thanks, $options, $body) {
            $post = FeedPost::query()->create([
                'author_id' => $me->id,
                'type' => $type,
                'title' => trim((string) ($data['title'] ?? '')) ?: null,
                'body' => $body,
                'to_all' => $toAll,
                'important_until' => $type === 'announcement' && ! empty($data['important_until']) ? Carbon::parse($data['important_until'])->setTimezone(config('app.timezone')) : null,
                'badge' => $type === 'thanks' ? ($data['badge'] ?? 'thanks') : null,
                'poll_multiple' => $type === 'poll' && ! empty($data['multiple']),
                'activity_at' => now(),
            ]);
            $this->saveTargets($post, $toAll, array_merge($targets, array_map(fn ($id) => ['kind' => 'user', 'id' => $id], $thanks)));
            foreach ($thanks as $id) {
                DB::table('feed_thanks')->insert(['post_id' => $post->id, 'user_id' => $id]);
            }
            foreach ($options as $i => $text) {
                DB::table('feed_poll_options')->insert(['post_id' => $post->id, 'text' => $text, 'sort' => $i]);
            }
            $this->attach($data['file_ids'] ?? [], $me, $post->id, null);

            return $post;
        });

        $this->touchGroups($post);
        Feed::broadcast([$post->id]);
        $mentioned = Feed::mention($post, $me, $body.' '.($post->title ?? ''), 'в ленте');
        $thanked = array_values(array_diff($thanks, $mentioned, [$me->id]));
        if ($thanked) {
            Notify::send($thanked, $me->id, "{$me->name} благодарит вас в ленте.\n\n[Открыть в ленте](".Feed::link($post->id).')');
        }

        return response()->json(['data' => $this->posts(collect([$post->fresh()]), $me, true)[0]], 201);
    }

    public function update(Request $request, FeedPost $post): JsonResponse
    {
        $me = $this->me($request);
        $this->see($post, $me);
        abort_unless(Feed::canEdit($me, $post->author_id), 403, 'Менять можно только свои записи');
        $data = $this->validatePost($request, false);
        $before = Feed::audience($post);
        DB::transaction(function () use ($post, $data, $me) {
            if (array_key_exists('title', $data)) {
                $post->title = trim((string) $data['title']) ?: null;
            }
            if (array_key_exists('body', $data)) {
                $post->body = trim((string) $data['body']);
            }
            if (array_key_exists('important_until', $data) && $post->type === 'announcement') {
                $post->important_until = $data['important_until'] ? Carbon::parse($data['important_until'])->setTimezone(config('app.timezone')) : null;
            }
            if (array_key_exists('badge', $data) && $post->type === 'thanks') {
                $post->badge = $data['badge'] ?: 'thanks';
            }
            $thanks = null;
            if (array_key_exists('thanks', $data) && $post->type === 'thanks') {
                $thanks = $this->userIds($data['thanks'] ?? []);
                abort_if(! $thanks, 422, 'Кого благодарим? Выберите сотрудников');
                DB::table('feed_thanks')->where('post_id', $post->id)->delete();
                foreach ($thanks as $id) {
                    DB::table('feed_thanks')->insert(['post_id' => $post->id, 'user_id' => $id]);
                }
            }
            if (array_key_exists('targets', $data) || $thanks !== null) {
                $raw = $data['targets'] ?? $this->rawTargets($post);
                [$toAll, $targets] = $this->targetsFrom($raw, $me);
                $thanks ??= DB::table('feed_thanks')->where('post_id', $post->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
                $post->to_all = $toAll;
                FeedTarget::query()->where('post_id', $post->id)->delete();
                $this->saveTargets($post, $toAll, array_merge($targets, array_map(fn ($id) => ['kind' => 'user', 'id' => $id], $thanks)));
            }
            if (array_key_exists('file_ids', $data)) {
                $this->attach($data['file_ids'] ?? [], $me, $post->id, null);
            }
            if (array_key_exists('remove_files', $data)) {
                $this->detach(FeedFile::query()->where('post_id', $post->id)->whereIn('id', $data['remove_files'] ?? [])->get());
            }
            $post->edited_at = now();
            $post->save();
        });
        Feed::broadcast([$post->id], $before);

        return response()->json(['data' => $this->posts(collect([$post->fresh()]), $me, true)[0]]);
    }

    public function destroy(Request $request, FeedPost $post): Response
    {
        $me = $this->me($request);
        $this->see($post, $me);
        abort_unless(Feed::canEdit($me, $post->author_id), 403, 'Удалять можно только свои записи');
        $before = Feed::audience($post);
        $files = FeedFile::query()->where('post_id', $post->id)
            ->orWhereIn('comment_id', FeedComment::query()->select('id')->where('post_id', $post->id))->pluck('path')->filter()->all();
        DB::transaction(function () use ($post) {
            DB::table('feed_reactions')->where('target', 'comment')->whereIn('target_id', FeedComment::query()->select('id')->where('post_id', $post->id))->delete();
            DB::table('feed_reactions')->where('target', 'post')->where('target_id', $post->id)->delete();
            $post->delete();
        });
        Storage::disk('local')->delete($files);
        if ($before) {
            \App\Support\Realtime::changed('feed', array_fill_keys($before, [$post->id]));
        }

        return response()->noContent();
    }

    /* ---------- Объявления, опросы, реакции ---------- */

    public function read(Request $request, FeedPost $post): JsonResponse
    {
        $me = $this->me($request);
        $this->see($post, $me);
        DB::table('feed_reads')->insertOrIgnore(['post_id' => $post->id, 'user_id' => $me->id, 'created_at' => now()]);
        Feed::broadcast([$post->id]);

        return response()->json(['data' => $this->posts(collect([$post]), $me, true)[0]]);
    }

    public function readers(Request $request, FeedPost $post): JsonResponse
    {
        $me = $this->me($request);
        $this->see($post, $me);

        return response()->json(['data' => DB::table('feed_reads')->where('post_id', $post->id)->orderBy('created_at')
            ->get(['user_id', 'created_at'])->map(fn ($r) => ['userId' => (int) $r->user_id, 'at' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null])]);
    }

    public function vote(Request $request, FeedPost $post): JsonResponse
    {
        $me = $this->me($request);
        $this->see($post, $me);
        abort_unless($post->type === 'poll', 422, 'Это не опрос');
        $data = $request->validate(['options' => ['present', 'array', 'max:20'], 'options.*' => ['integer']]);
        $ids = DB::table('feed_poll_options')->where('post_id', $post->id)->whereIn('id', $data['options'])->pluck('id')->map(fn ($id) => (int) $id)->all();
        abort_if(! $post->poll_multiple && count($ids) > 1, 422, 'В этом опросе можно выбрать только один ответ');
        DB::transaction(function () use ($post, $me, $ids) {
            DB::table('feed_poll_votes')->where('post_id', $post->id)->where('user_id', $me->id)->delete();
            foreach ($ids as $id) {
                DB::table('feed_poll_votes')->insert(['post_id' => $post->id, 'option_id' => $id, 'user_id' => $me->id, 'created_at' => now()]);
            }
        });
        Feed::broadcast([$post->id]);

        return response()->json(['data' => $this->posts(collect([$post]), $me, true)[0]]);
    }

    public function react(Request $request, FeedPost $post): JsonResponse
    {
        $me = $this->me($request);
        $this->see($post, $me);
        $this->setReaction($request, 'post', $post->id, $me);
        Feed::broadcast([$post->id]);

        return response()->json(['data' => $this->posts(collect([$post]), $me, true)[0]]);
    }

    /* ---------- Комментарии ---------- */

    public function comments(Request $request, FeedPost $post): JsonResponse
    {
        $me = $this->me($request);
        $this->see($post, $me);
        $rows = FeedComment::query()->where('post_id', $post->id)->orderBy('id')->limit(1000)->get();

        return response()->json(['data' => $this->commentRows($rows, $me, $post)]);
    }

    public function addComment(Request $request, FeedPost $post): JsonResponse
    {
        $me = $this->me($request);
        $this->see($post, $me);
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:50000'],
            'parent_id' => ['nullable', 'integer'],
            'file_ids' => ['sometimes', 'array', 'max:20'],
            'file_ids.*' => ['integer'],
        ]);
        $body = trim((string) ($data['body'] ?? ''));
        abort_if($body === '' && empty($data['file_ids']), 422, 'Напишите комментарий');
        $parent = ! empty($data['parent_id']) ? FeedComment::query()->where('post_id', $post->id)->find($data['parent_id']) : null;
        $comment = DB::transaction(function () use ($post, $me, $body, $parent, $data) {
            $comment = FeedComment::query()->create(['post_id' => $post->id, 'parent_id' => $parent?->id, 'user_id' => $me->id, 'body' => $body]);
            $this->attach($data['file_ids'] ?? [], $me, null, $comment->id);
            DB::table('feed_posts')->where('id', $post->id)->update(['comments_count' => DB::raw('comments_count + 1'), 'activity_at' => now()]);

            return $comment;
        });
        Feed::broadcast([$post->id]);
        $mentioned = Feed::mention($post, $me, $body, 'в комментарии к записи');
        $to = array_values(array_diff(array_unique(array_filter([(int) $post->author_id, (int) $parent?->user_id])), $mentioned, [$me->id]));
        if ($to) {
            $what = $post->title ?: Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $post->body)), 60);
            Notify::send($to, $me->id, "{$me->name} комментирует запись".($what !== '' ? " «{$what}»" : '').': '.Str::limit($body, 200)."\n\n[Открыть в ленте](".Feed::link($post->id).')');
        }

        return response()->json(['data' => $this->commentRows(collect([$comment->fresh()]), $me, $post)[0]], 201);
    }

    public function updateComment(Request $request, FeedComment $comment): JsonResponse
    {
        $me = $this->me($request);
        $post = FeedPost::query()->findOrFail($comment->post_id);
        $this->see($post, $me);
        abort_unless(Feed::canEdit($me, $comment->user_id), 403, 'Менять можно только свои комментарии');
        $data = $request->validate(['body' => ['required', 'string', 'max:50000']]);
        $comment->update(['body' => trim($data['body']), 'edited_at' => now()]);
        Feed::broadcast([$post->id]);

        return response()->json(['data' => $this->commentRows(collect([$comment]), $me, $post)[0]]);
    }

    public function deleteComment(Request $request, FeedComment $comment): Response
    {
        $me = $this->me($request);
        $post = FeedPost::query()->findOrFail($comment->post_id);
        $this->see($post, $me);
        abort_unless(Feed::canEdit($me, $comment->user_id), 403, 'Удалять можно только свои комментарии');
        $paths = FeedFile::query()->where('comment_id', $comment->id)->pluck('path')->filter()->all();
        DB::transaction(function () use ($comment, $post) {
            /* Ответы остаются, но уже без родителя. */
            FeedComment::query()->where('parent_id', $comment->id)->update(['parent_id' => null]);
            DB::table('feed_reactions')->where('target', 'comment')->where('target_id', $comment->id)->delete();
            $comment->delete();
            DB::table('feed_posts')->where('id', $post->id)->update(['comments_count' => FeedComment::query()->where('post_id', $post->id)->count()]);
        });
        Storage::disk('local')->delete($paths);
        Feed::broadcast([$post->id]);

        return response()->noContent();
    }

    public function reactComment(Request $request, FeedComment $comment): JsonResponse
    {
        $me = $this->me($request);
        $post = FeedPost::query()->findOrFail($comment->post_id);
        $this->see($post, $me);
        $this->setReaction($request, 'comment', $comment->id, $me);
        Feed::broadcast([$post->id]);

        return response()->json(['data' => $this->commentRows(collect([$comment]), $me, $post)[0]]);
    }

    /* ---------- Файлы ---------- */

    /** Загрузить файл заранее: потом его id уходит в запись или комментарий. */
    public function upload(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'feed', 'post', 'all') || Access::allows($me, 'feed', 'view'), 403);
        $request->validate(['file' => ['required', 'file', 'max:'.self::FILE_KB]], ['file.max' => 'Файл больше 50 МБ']);
        $upload = $request->file('file');
        abort_unless(Disk::enoughSpace((int) $upload->getSize() * 2), 507, 'На сервере кончается место');
        $name = Str::limit(trim(str_replace(['/', '\\'], '_', $upload->getClientOriginalName())) ?: 'файл', 250, '');
        $ext = Str::lower(preg_replace('/[^A-Za-z0-9]/', '', $upload->getClientOriginalExtension()) ?: 'bin');
        $path = $upload->storeAs('feed/'.now()->format('Y-m'), Str::random(40).'.'.$ext, 'local');
        $file = FeedFile::query()->create([
            'user_id' => $me->id, 'name' => $name, 'path' => $path,
            'mime' => $upload->getMimeType() ?: 'application/octet-stream', 'size' => (int) $upload->getSize(),
        ]);

        return response()->json(['data' => $this->fileRow($file)], 201);
    }

    /** Файл записи или комментария; из Битрикс24 — скачивается при первом открытии. */
    public function file(Request $request, FeedFile $file): StreamedResponse
    {
        $me = $this->me($request);
        if ($file->post_id || $file->comment_id) {
            $postId = $file->post_id ?: (int) FeedComment::query()->whereKey($file->comment_id)->value('post_id');
            $this->see(FeedPost::query()->findOrFail($postId), $me);
        } else {
            abort_unless((int) $file->user_id === $me->id, 404);
        }
        if ($file->path === '') {
            $this->fetchRemote($file);
        }
        $disk = Storage::disk('local');
        abort_unless($disk->exists($file->path), 404, 'Файла нет');
        $inline = $request->boolean('inline') || str_starts_with((string) $file->mime, 'image/');

        return $disk->download($file->path, $file->name, [
            'Content-Type' => $file->mime ?: 'application/octet-stream',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ], $inline ? 'inline' : 'attachment');
    }

    /* ---------- Внутреннее ---------- */

    private function me(Request $request): User
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user && $user->is_active, 401);

        return $user;
    }

    private function see(FeedPost $post, User $me): void
    {
        abort_unless(Feed::canSee($me, $post), 403, 'Нет доступа к записи');
    }

    private function validatePost(Request $request, bool $creating): array
    {
        return $request->validate([
            'type' => [$creating ? 'sometimes' : 'prohibited', Rule::in(FeedPost::TYPES)],
            'title' => ['sometimes', 'nullable', 'string', 'max:250'],
            'body' => ['sometimes', 'nullable', 'string', 'max:200000'],
            'targets' => ['sometimes', 'array', 'max:200'],
            'targets.*.kind' => ['required', Rule::in(['all', 'user', 'dept', 'group'])],
            'targets.*.id' => ['nullable', 'integer'],
            'thanks' => ['sometimes', 'array', 'max:100'],
            'thanks.*' => ['integer'],
            'badge' => ['sometimes', 'nullable', Rule::in(self::BADGES)],
            'options' => ['sometimes', 'array', 'max:20'],
            'options.*' => ['nullable', 'string', 'max:300'],
            'multiple' => ['sometimes', 'boolean'],
            'important_until' => ['sometimes', 'nullable', 'date'],
            'file_ids' => ['sometimes', 'array', 'max:20'],
            'file_ids.*' => ['integer'],
            'remove_files' => ['sometimes', 'array'],
            'remove_files.*' => ['integer'],
        ]);
    }

    /**
     * Адресаты из формы → [всем?, список]. Писать всем — с правом feed.all,
     * в группу — её участнику (или ведущему группы).
     *
     * @return array{0: bool, 1: array<int, array{kind: string, id: int}>}
     */
    private function targetsFrom(array $raw, User $me): array
    {
        $toAll = false;
        $out = [];
        foreach ($raw as $one) {
            $kind = (string) ($one['kind'] ?? '');
            $id = (int) ($one['id'] ?? 0);
            if ($kind === 'all') {
                $toAll = true;
            } elseif ($kind === 'user' && User::query()->whereKey($id)->exists()) {
                $out[] = ['kind' => 'user', 'id' => $id];
            } elseif ($kind === 'dept' && Department::query()->whereKey($id)->exists()) {
                $out[] = ['kind' => 'dept', 'id' => $id];
            } elseif ($kind === 'group') {
                $group = Workgroup::query()->find($id);
                abort_unless($group && (Groups::isMember($me, $group) || Groups::canManage($me, $group)), 403, 'Писать в группу могут только её участники');
                $out[] = ['kind' => 'group', 'id' => $id];
            }
        }
        abort_if($toAll && ! Access::allows($me, 'feed', 'all', 'all'), 403, 'Писать всем сотрудникам нельзя: нет права');
        abort_if(! $toAll && ! $out, 422, 'Кому адресована запись? Выберите получателей');

        return [$toAll, $out];
    }

    private function rawTargets(FeedPost $post): array
    {
        $out = $post->to_all ? [['kind' => 'all']] : [];
        $thanks = DB::table('feed_thanks')->where('post_id', $post->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        foreach (FeedTarget::query()->where('post_id', $post->id)->get() as $t) {
            if ($t->kind === 'all' || ($t->kind === 'user' && in_array((int) $t->target_id, $thanks, true))) {
                continue;
            }
            $out[] = ['kind' => $t->kind, 'id' => (int) $t->target_id];
        }

        return $out;
    }

    private function saveTargets(FeedPost $post, bool $toAll, array $targets): void
    {
        $rows = [];
        if ($toAll) {
            $rows['all:0'] = ['post_id' => $post->id, 'kind' => 'all', 'target_id' => 0];
        }
        foreach ($targets as $t) {
            $rows[$t['kind'].':'.$t['id']] = ['post_id' => $post->id, 'kind' => $t['kind'], 'target_id' => (int) $t['id']];
        }
        if ($rows) {
            FeedTarget::query()->insert(array_values($rows));
        }
    }

    private function touchGroups(FeedPost $post): void
    {
        $groups = FeedTarget::query()->where('post_id', $post->id)->where('kind', 'group')->pluck('target_id');
        if ($groups->isNotEmpty()) {
            Workgroup::query()->whereIn('id', $groups)->update(['activity_at' => now()]);
        }
    }

    private function userIds(array $ids): array
    {
        return User::query()->whereIn('id', array_map('intval', $ids))->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    private function pollOptions(array $options): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($o) => Str::limit(trim((string) $o), 300, ''), $options), fn ($o) => $o !== '')));
    }

    /** Свои загруженные, ещё ни к чему не привязанные файлы — к записи или комментарию. */
    private function attach(array $ids, User $me, ?int $postId, ?int $commentId): void
    {
        if (! $ids) {
            return;
        }
        FeedFile::query()->whereIn('id', array_map('intval', $ids))->where('user_id', $me->id)
            ->whereNull('post_id')->whereNull('comment_id')
            ->update(['post_id' => $postId, 'comment_id' => $commentId]);
    }

    private function detach(Collection $files): void
    {
        $paths = $files->pluck('path')->filter()->all();
        FeedFile::query()->whereIn('id', $files->pluck('id'))->delete();
        Storage::disk('local')->delete($paths);
    }

    private function setReaction(Request $request, string $target, int $id, User $me): void
    {
        $data = $request->validate(['emoji' => ['nullable', 'string', Rule::in(self::REACTIONS)]]);
        DB::transaction(function () use ($target, $id, $me, $data) {
            DB::table('feed_reactions')->where('target', $target)->where('target_id', $id)->where('user_id', $me->id)->delete();
            if (! empty($data['emoji'])) {
                DB::table('feed_reactions')->insert(['target' => $target, 'target_id' => $id, 'user_id' => $me->id, 'emoji' => $data['emoji'], 'created_at' => now()]);
            }
        });
    }

    private function unreadImportant(User $me): int
    {
        return Feed::visible(FeedPost::query(), $me)->where('type', 'announcement')
            ->where(fn ($q) => $q->whereNull('important_until')->orWhere('important_until', '>', now()))
            ->where('author_id', '!=', $me->id)
            ->whereNotIn('id', DB::table('feed_reads')->select('post_id')->where('user_id', $me->id))
            ->count();
    }

    /** Файл из Битрикс24: ссылку на скачивание берём свежую, качаем, кладём к себе. */
    private function fetchRemote(FeedFile $file): void
    {
        abort_unless($file->remote_id, 404, 'Файла нет');
        abort_unless(Disk::enoughSpace(max(1, (int) $file->size) * 2), 507, 'На сервере кончается место — файл из Битрикс24 не скачать');
        $bitrix = \App\Support\Bitrix\Client::fromConfig();
        $info = [];
        foreach ($file->remote_source === 'disk' ? ['disk.file.get', 'disk.attachedObject.get'] : ['disk.attachedObject.get', 'disk.file.get'] as $method) {
            try {
                $info = $bitrix->call($method, ['id' => $file->remote_id])['result'] ?? [];
            } catch (\Throwable) {
                $info = [];
            }
            if (! empty($info['DOWNLOAD_URL'])) {
                break;
            }
        }
        $url = (string) ($info['DOWNLOAD_URL'] ?? '');
        abort_if($url === '', 404, 'Файла больше нет в Битрикс24');
        $ext = Str::lower(preg_replace('/[^A-Za-z0-9]/', '', pathinfo($file->name, PATHINFO_EXTENSION)) ?: 'bin');
        $path = 'feed/b24/'.Str::random(40).'.'.$ext;
        $local = Storage::disk('local');
        $local->makeDirectory('feed/b24');
        $response = Http::timeout(600)->connectTimeout(20)->sink($local->path($path))->get($url);
        if (! $response->successful() || ! $local->exists($path)) {
            $local->delete($path);
            abort(502, 'Битрикс24 не отдал файл');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($local->path($path)) ?: 'application/octet-stream';
        $file->update(['path' => $path, 'mime' => $mime, 'size' => (int) $local->size($path)]);
    }

    /* ---------- Ответы ---------- */

    private function fileRow(FeedFile $file): array
    {
        $mime = (string) $file->mime;
        $image = str_starts_with($mime, 'image/') || preg_match('/\.(jpe?g|png|gif|webp|avif)$/i', $file->name) === 1;

        return [
            'id' => $file->id, 'name' => $file->name, 'size' => (int) $file->size, 'mime' => $file->mime ?: null,
            'image' => $image, 'url' => 'feed/files/'.$file->id, 'remote' => $file->path === '',
        ];
    }

    /**
     * Записи для ленты: всё, что нужно карточке, пачкой запросов на страницу.
     *
     * @return array<int, array>
     */
    private function posts(Collection $posts, User $me, bool $allComments = false): array
    {
        if ($posts->isEmpty()) {
            return [];
        }
        $ids = $posts->pluck('id')->all();
        $targets = FeedTarget::query()->whereIn('post_id', $ids)->get()->groupBy('post_id');
        $thanks = DB::table('feed_thanks')->whereIn('post_id', $ids)->get()->groupBy('post_id');
        $files = FeedFile::query()->whereIn('post_id', $ids)->orderBy('id')->get()->groupBy('post_id');
        $options = DB::table('feed_poll_options')->whereIn('post_id', $ids)->orderBy('sort')->orderBy('id')->get()->groupBy('post_id');
        $votes = DB::table('feed_poll_votes')->whereIn('post_id', $ids)->get(['post_id', 'option_id', 'user_id'])->groupBy('post_id');
        $reactions = DB::table('feed_reactions')->where('target', 'post')->whereIn('target_id', $ids)->orderBy('id')->get(['target_id', 'user_id', 'emoji'])->groupBy('target_id');
        $reads = DB::table('feed_reads')->whereIn('post_id', $ids)->select('post_id', DB::raw('count(*) as n'), DB::raw('max(case when user_id = '.(int) $me->id.' then 1 else 0 end) as mine'))->groupBy('post_id')->get()->keyBy('post_id');

        /* Последние комментарии: три на запись (у открытой записи — все). */
        $keep = $allComments ? 1000 : 3;
        $place = implode(',', array_fill(0, count($ids), '?'));
        $commentIds = collect(DB::select("select id from (select id, row_number() over (partition by post_id order by id desc) as n from feed_comments where post_id in ({$place})) where n <= {$keep}", $ids))->pluck('id');
        $comments = FeedComment::query()->whereIn('id', $commentIds)->orderBy('id')->get()->groupBy('post_id');
        $people = $this->people();
        $commentRows = $this->commentRows($comments->flatten(1), $me, null, $people);
        $commentsBy = collect($commentRows)->groupBy('postId');

        $names = $this->targetNames($targets->flatten(1));
        $groupNames = $names['group'];
        $moderate = Access::allows($me, 'feed', 'moderate', 'all');

        return $posts->map(function (FeedPost $post) use ($targets, $thanks, $files, $options, $votes, $reactions, $reads, $commentsBy, $names, $me, $moderate, $people) {
            $myVotes = collect($votes[$post->id] ?? [])->where('user_id', $me->id)->pluck('option_id')->map(fn ($id) => (int) $id)->values();
            $voteCounts = collect($votes[$post->id] ?? [])->countBy('option_id');
            $thanked = collect($thanks[$post->id] ?? [])->pluck('user_id')->map(fn ($id) => (int) $id)->values();
            $read = $reads[$post->id] ?? null;
            $body = (string) $post->body;

            return [
                'id' => $post->id,
                'type' => $post->type,
                'title' => $post->title,
                'body' => $body,
                'authorId' => $post->author_id,
                'createdAt' => $post->created_at?->toIso8601String(),
                'editedAt' => $post->edited_at?->toIso8601String(),
                'toAll' => (bool) $post->to_all,
                'targets' => collect($targets[$post->id] ?? [])->reject(fn ($t) => $t->kind === 'all' || ($t->kind === 'user' && $thanked->contains((int) $t->target_id)))
                    ->map(fn ($t) => ['kind' => $t->kind, 'id' => (int) $t->target_id, 'name' => $names[$t->kind][(int) $t->target_id] ?? null])->values(),
                'importantUntil' => $post->important_until?->toIso8601String(),
                'read' => (bool) ($read->mine ?? false),
                'readCount' => (int) ($read->n ?? 0),
                'thanks' => $post->type === 'thanks' ? ['badge' => $post->badge ?: 'thanks', 'users' => $thanked] : null,
                'poll' => $post->type === 'poll' ? [
                    'multiple' => (bool) $post->poll_multiple,
                    'options' => collect($options[$post->id] ?? [])->map(fn ($o) => ['id' => (int) $o->id, 'text' => $o->text, 'votes' => (int) ($voteCounts[$o->id] ?? 0)])->values(),
                    'mine' => $myVotes,
                    'voters' => collect($votes[$post->id] ?? [])->pluck('user_id')->unique()->count(),
                ] : null,
                'files' => collect($files[$post->id] ?? [])->map(fn (FeedFile $f) => $this->fileRow($f))->values(),
                'reactions' => $this->reactionSummary(collect($reactions[$post->id] ?? []), $me),
                'comments' => (int) $post->comments_count,
                'commentItems' => array_values(($commentsBy[$post->id] ?? collect())->all()),
                'mentions' => $this->mentions($body.' '.$post->title, $people),
                'can' => ['edit' => $post->author_id === $me->id || $moderate, 'delete' => $post->author_id === $me->id || $moderate],
            ];
        })->values()->all();
    }

    private function commentRows(Collection $comments, User $me, ?FeedPost $post = null, ?Collection $people = null): array
    {
        if ($comments->isEmpty()) {
            return [];
        }
        $people ??= $this->people();
        $ids = $comments->pluck('id')->all();
        $files = FeedFile::query()->whereIn('comment_id', $ids)->orderBy('id')->get()->groupBy('comment_id');
        $reactions = DB::table('feed_reactions')->where('target', 'comment')->whereIn('target_id', $ids)->orderBy('id')->get(['target_id', 'user_id', 'emoji'])->groupBy('target_id');
        $moderate = Access::allows($me, 'feed', 'moderate', 'all');

        return $comments->map(fn (FeedComment $c) => [
            'id' => $c->id,
            'postId' => $c->post_id,
            'parentId' => $c->parent_id,
            'userId' => $c->user_id,
            'body' => (string) $c->body,
            'createdAt' => $c->created_at?->toIso8601String(),
            'editedAt' => $c->edited_at?->toIso8601String(),
            'files' => collect($files[$c->id] ?? [])->map(fn (FeedFile $f) => $this->fileRow($f))->values(),
            'reactions' => $this->reactionSummary(collect($reactions[$c->id] ?? []), $me),
            'mentions' => $this->mentions((string) $c->body, $people),
            'can' => ['edit' => $c->user_id === $me->id || $moderate],
        ])->values()->all();
    }

    private function reactionSummary(Collection $rows, User $me): array
    {
        return [
            'counts' => (object) $rows->countBy('emoji')->all(),
            'mine' => $rows->firstWhere('user_id', $me->id)?->emoji,
            'users' => $rows->take(-30)->map(fn ($r) => ['id' => (int) $r->user_id, 'emoji' => $r->emoji])->values(),
            'total' => $rows->count(),
        ];
    }

    /** Кого упомянули (@Имя) — чтобы подсветить ссылкой на профиль. */
    private function mentions(string $text, Collection $people): array
    {
        if (! str_contains($text, '@')) {
            return [];
        }

        return $people->filter(fn ($u) => preg_match('/@'.preg_quote($u['name'], '/').'(?![\p{L}\p{N}])/iu', $text))->values()->all();
    }

    /** Сотрудники для поиска упоминаний — один запрос на ответ. */
    private function people(): Collection
    {
        return User::query()->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => trim($u->name)])->filter(fn ($u) => $u['name'] !== '')->values();
    }

    private function targetNames(Collection $targets): array
    {
        $by = $targets->groupBy('kind')->map(fn ($rows) => $rows->pluck('target_id')->unique()->values());

        return [
            'user' => User::query()->whereIn('id', $by['user'] ?? [])->pluck('name', 'id')->all(),
            'dept' => Department::query()->whereIn('id', $by['dept'] ?? [])->pluck('name', 'id')->all(),
            'group' => Workgroup::query()->whereIn('id', $by['group'] ?? [])->pluck('name', 'id')->all(),
            'all' => [],
        ];
    }
}
