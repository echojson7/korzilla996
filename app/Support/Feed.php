<?php

namespace App\Support;

use App\Models\FeedPost;
use App\Models\FeedTarget;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkgroupMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Живая лента: кто видит запись и кому слать обновления.
 *
 * Запись видят её автор и адресаты: all — все сотрудники, user — этот
 * сотрудник, dept — сотрудники отдела, group — участники группы. Ещё —
 * те, у кого feed.view = all (модераторы ленты, владелец, администраторы).
 * Фильтр — всегда на сервере, в запросе (visible()).
 *
 * Обновления: Realtime::changed('feed', …) каждому активному, кто видит
 * запись; браузер по id дозапрашивает свежие записи (GET feed?ids=…).
 */
class Feed
{
    public static function seesAll(User $user): bool
    {
        return Access::level($user, 'feed', 'view') === 'all';
    }

    /** Условие «запись видна сотруднику» для запроса по feed_posts. */
    public static function visible(Builder $query, User $user): Builder
    {
        if (! Access::allows($user, 'feed', 'view')) {
            return $query->whereRaw('1 = 0');
        }
        if (self::seesAll($user)) {
            return $query;
        }
        $groups = Groups::myGroupIds($user);

        return $query->where(function ($q) use ($user, $groups) {
            $q->where('feed_posts.author_id', $user->id)
                ->orWhere('feed_posts.to_all', true)
                ->orWhereIn('feed_posts.id', FeedTarget::query()->select('post_id')->where(function ($t) use ($user, $groups) {
                    $t->where(fn ($w) => $w->where('kind', 'user')->where('target_id', $user->id));
                    if ($user->department_id) {
                        $t->orWhere(fn ($w) => $w->where('kind', 'dept')->where('target_id', $user->department_id));
                    }
                    if ($groups) {
                        $t->orWhere(fn ($w) => $w->where('kind', 'group')->whereIn('target_id', $groups));
                    }
                }));
        });
    }

    public static function canSee(User $user, FeedPost $post): bool
    {
        return self::visible(FeedPost::query()->whereKey($post->id), $user)->exists();
    }

    /** Править и удалять чужое: право feed.moderate. Своё — всегда. */
    public static function canEdit(User $user, ?int $authorId): bool
    {
        return ($authorId && $authorId === $user->id) || Access::allows($user, 'feed', 'moderate', 'all');
    }

    /**
     * Активные сотрудники, которые видят запись.
     *
     * @return int[]
     */
    public static function audience(FeedPost $post): array
    {
        $active = fn () => User::query()->where('is_active', true);
        if ($post->to_all) {
            return $active()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }
        $targets = FeedTarget::query()->where('post_id', $post->id)->get(['kind', 'target_id']);
        $ids = collect(self::watchers())->push((int) $post->author_id);
        $users = $targets->where('kind', 'user')->pluck('target_id');
        $depts = $targets->where('kind', 'dept')->pluck('target_id');
        $groups = $targets->where('kind', 'group')->pluck('target_id');
        $query = $active()->where(function ($q) use ($users, $depts, $groups) {
            $q->whereIn('id', $users)->orWhereIn('department_id', $depts)
                ->orWhereIn('id', WorkgroupMember::query()->select('user_id')->whereIn('group_id', $groups)->whereIn('role', Groups::ACTIVE));
        });

        return $ids->merge($query->pluck('id'))->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
    }

    /** Кто видит всю ленту: владелец, администраторы, роли с feed.view = all. */
    public static function watchers(): array
    {
        return Cache::remember('feed:watchers', 60, function () {
            try {
                $roles = Role::query()->get(['key', 'permissions'])
                    ->filter(fn ($role) => ($role->permissions['feed']['view'] ?? null) === 'all')
                    ->pluck('key')->push('owner')->push('admin')->unique()->all();
            } catch (\Illuminate\Database\QueryException) {
                $roles = ['owner', 'admin'];
            }

            return User::query()->whereIn('role', $roles)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        });
    }

    /**
     * Записи поменялись (новая, правка, комментарий, реакция…): событие
     * feed их зрителям. $extra — кому ещё (видели до правки адресатов).
     *
     * @param  int[]  $postIds
     * @param  int[]  $extra
     */
    public static function broadcast(array $postIds, array $extra = []): void
    {
        $byUser = [];
        foreach (FeedPost::query()->whereIn('id', $postIds)->get() as $post) {
            foreach (self::audience($post) as $userId) {
                $byUser[$userId][] = $post->id;
            }
        }
        foreach ($extra as $userId) {
            foreach ($postIds as $id) {
                $byUser[(int) $userId][] = (int) $id;
            }
        }
        if ($byUser) {
            Realtime::changed('feed', $byUser);
        }
    }

    /** Адрес записи в портале — для уведомлений. */
    public static function link(int $postId): string
    {
        return rtrim((string) config('app.url'), '/').'/portal/index.html#/feed?post='.$postId;
    }

    /**
     * Упомянутым (@Имя) — уведомление, если они видят запись.
     *
     * @return int[] кому ушло
     */
    public static function mention(FeedPost $post, User $me, string $body, string $where): array
    {
        $ids = TaskMentions::people($body)->pluck('id')->reject(fn ($id) => (int) $id === $me->id);
        $people = User::query()->whereIn('id', $ids)->get();
        $to = $people->filter(fn (User $user) => self::canSee($user, $post))->pluck('id')->all();
        if ($to) {
            $title = $post->title ?: mb_strimwidth(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $post->body))), 0, 80, '…');
            Notify::send($to, $me->id, "{$me->name} упоминает вас {$where}".($title !== '' ? " «{$title}»" : '').".\n\n[Открыть в ленте](".self::link($post->id).')');
        }

        return $to;
    }

    /** Отметить активность записи (поднимается в «свежем»). */
    public static function touch(int $postId): void
    {
        DB::table('feed_posts')->where('id', $postId)->update(['activity_at' => now()]);
    }
}
