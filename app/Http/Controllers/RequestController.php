<?php

namespace App\Http\Controllers;

use App\Models\RequestApproval;
use App\Models\RequestEvent;
use App\Models\RequestFile;
use App\Models\RequestItem;
use App\Models\RequestStep;
use App\Models\RequestType;
use App\Models\User;
use App\Support\Access;
use App\Support\Requests\Engine;
use App\Support\Requests\Fields;
use App\Support\Requests\Visibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Заявки (отпуск, командировка, наличные, счёт, исходящие документы):
 * списки «мои / на согласовании у меня / все», карточка, черновик,
 * отправка, решения по шагам маршрута (App\Support\Requests\Engine),
 * файлы полей, настройки типов.
 */
class RequestController extends Controller
{
    private const PAGE = 50;

    private const FILE_KB = 51200;

    /* ---------- Типы ---------- */

    public function types(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $settings = Access::allows($me, 'requests', 'settings', 'all');
        $types = RequestType::query()->orderBy('sort')->orderBy('id')->get()
            ->filter(fn (RequestType $type) => $type->is_active || $settings)
            ->map(fn (RequestType $type) => $this->type($type, $me, $settings))->values();

        return response()->json(['data' => ['types' => $types, 'canSettings' => $settings, 'canCreate' => Access::allows($me, 'requests', 'create', 'all')]]);
    }

    public function updateType(Request $request, RequestType $type): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'requests', 'settings', 'all'), 403, 'Настраивать заявки может администратор');
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'active' => ['sometimes', 'boolean'],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['array'],
            'roles.*.*' => ['integer', Rule::exists('users', 'id')],
        ]);
        $patch = [];
        if (isset($data['title'])) {
            $patch['title'] = trim($data['title']);
        }
        if (array_key_exists('description', $data)) {
            $patch['description'] = trim((string) $data['description']) ?: null;
        }
        if (isset($data['active'])) {
            $patch['is_active'] = $data['active'];
        }
        if (isset($data['roles'])) {
            $roles = $type->roles ?? [];
            foreach ($data['roles'] as $key => $ids) {
                abort_unless(isset($roles[$key]), 422, 'Нет такой роли в маршруте');
                $roles[$key]['users'] = array_values(array_unique(array_map('intval', $ids)));
            }
            $patch['roles'] = $roles;
        }
        $type->update($patch);

        return response()->json(['data' => $this->type($type->refresh(), $me, true)]);
    }

    /* ---------- Списки ---------- */

    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate([
            'box' => ['nullable', Rule::in(['mine', 'approve', 'all'])],
            'type' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(array_keys(RequestItem::STATUSES))],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $box = $data['box'] ?? 'mine';
        abort_if($box === 'all' && ! Access::allows($me, 'requests', 'view', 'dept'), 403, 'Нет доступа ко всем заявкам');
        $query = $this->box(RequestItem::query(), $box, $me)
            ->when($data['type'] ?? null, fn ($q, $type) => $q->where('type_id', $type))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when(trim((string) ($data['q'] ?? '')), function ($q, $text) {
                $q->where(fn ($w) => $w->where('title', 'like', '%'.$text.'%')->orWhere('id', (int) $text));
            });
        $total = (clone $query)->count();
        $page = (int) ($data['page'] ?? 1);
        $rows = $query->orderByRaw("case when status = 'pending' then 0 else 1 end")->orderByDesc('id')
            ->forPage($page, self::PAGE)->get();

        return response()->json(['data' => ['rows' => $this->rows($rows, $me), 'total' => $total, 'counts' => $this->counts($me)]]);
    }

    /** Счётчик меню: сколько ждут моего решения. */
    public function counter(Request $request): JsonResponse
    {
        return response()->json(['data' => ['approve' => $this->waitingCount($this->me($request))]]);
    }

    /* ---------- Карточка ---------- */

    public function show(Request $request, RequestItem $item): JsonResponse
    {
        $me = $this->me($request);
        $this->see($item, $me);

        return response()->json(['data' => $this->full($item, $me)]);
    }

    public function store(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'requests', 'create', 'all'), 403, 'Подавать заявки вашей роли нельзя');
        $data = $request->validate([
            'type' => ['required', 'integer', Rule::exists('request_types', 'id')],
            'values' => ['nullable', 'array'],
            'submit' => ['nullable', 'boolean'],
        ]);
        $type = RequestType::query()->findOrFail($data['type']);
        abort_unless($type->is_active, 422, 'Этот тип заявок выключен');
        /* Сразу на согласование — сначала полная проверка, чтобы не оставить черновик-сироту. */
        $values = Fields::clean($type, $data['values'] ?? [], null, $request->boolean('submit'));
        $item = RequestItem::query()->create([
            'type_id' => $type->id, 'author_id' => $me->id, 'department_id' => $me->department_id, 'status' => 'draft',
            'values' => $values, 'title' => Fields::title($type, $values, $me->name),
        ]);
        Engine::as($me)->log($item, 'created');
        if ($request->boolean('submit')) {
            Engine::as($me)->submit($item);
        } else {
            Engine::broadcast($item);
        }

        return response()->json(['data' => $this->full($item->refresh(), $me)], 201);
    }

    public function update(Request $request, RequestItem $item): JsonResponse
    {
        $me = $this->me($request);
        $this->see($item, $me);
        abort_unless($item->status === 'draft' && $item->author_id === $me->id, 403, 'Править можно только свой черновик');
        $data = $request->validate(['values' => ['required', 'array']]);
        $values = Fields::clean($item->type, $data['values'], null, false, $item->values ?? []);
        $item->update(['values' => $values, 'title' => Fields::title($item->type, $values, $me->name)]);
        Engine::broadcast($item);

        return response()->json(['data' => $this->full($item, $me)]);
    }

    public function destroy(Request $request, RequestItem $item): Response
    {
        $me = $this->me($request);
        $this->see($item, $me);
        abort_unless($item->status === 'draft' && ($item->author_id === $me->id || Access::isManager($me)), 403, 'Удалить можно только свой черновик');
        $audience = [$item->author_id];
        Storage::disk('local')->deleteDirectory('requests/'.$item->id);
        $id = $item->id;
        $item->delete();
        \App\Support\Realtime::changed('request', array_fill_keys(array_filter($audience), [$id]));

        return response()->noContent();
    }

    public function submit(Request $request, RequestItem $item): JsonResponse
    {
        $me = $this->me($request);
        $this->see($item, $me);
        abort_unless($item->author_id === $me->id, 403, 'Отправить может автор');
        if ($request->has('values')) {
            $values = Fields::clean($item->type, (array) $request->input('values'), null, false, $item->values ?? []);
            $item->update(['values' => $values, 'title' => Fields::title($item->type, $values, $me->name)]);
        }
        Engine::as($me)->submit($item);

        return response()->json(['data' => $this->full($item->refresh(), $me)]);
    }

    public function decide(Request $request, RequestItem $item): JsonResponse
    {
        $me = $this->me($request);
        $this->see($item, $me);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected', 'done'])],
            'comment' => ['nullable', 'string', 'max:5000'],
            'values' => ['nullable', 'array'],
        ]);
        Engine::as($me)->decide($item, $data['decision'], $data['comment'] ?? null, $data['values'] ?? []);

        return response()->json(['data' => $this->full($item->refresh(), $me)]);
    }

    public function withdraw(Request $request, RequestItem $item): JsonResponse
    {
        $me = $this->me($request);
        $this->see($item, $me);
        abort_unless($item->author_id === $me->id || Access::isManager($me), 403, 'Отозвать может автор');
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:5000']]);
        Engine::as($me)->withdraw($item, $data['comment'] ?? null);

        return response()->json(['data' => $this->full($item->refresh(), $me)]);
    }

    public function comment(Request $request, RequestItem $item): JsonResponse
    {
        $me = $this->me($request);
        $this->see($item, $me);
        $data = $request->validate(['text' => ['required', 'string', 'max:5000']], ['text.required' => 'Напишите комментарий']);
        Engine::as($me)->comment($item, trim($data['text']));

        return response()->json(['data' => $this->full($item->refresh(), $me)], 201);
    }

    /* ---------- Файлы ---------- */

    public function addFiles(Request $request, RequestItem $item): JsonResponse
    {
        $me = $this->me($request);
        $this->see($item, $me);
        $data = $request->validate([
            'field' => ['required', 'string', 'max:40'],
            'files' => ['required', 'array', 'max:20'],
            'files.*' => ['file', 'max:'.self::FILE_KB],
        ], ['files.*.max' => 'Файл больше 50 МБ']);
        $field = Fields::byKey($item->type)[$data['field']] ?? null;
        abort_unless($field && ($field['type'] ?? '') === 'file', 422, 'Нет такого поля с файлами');
        abort_unless($this->canFile($item, $field, $me), 403, 'Сейчас приложить файл к этому полю нельзя');
        $saved = collect($request->file('files'))->map(fn (UploadedFile $upload) => RequestFile::query()->create([
            'request_id' => $item->id, 'field' => $field['key'], 'user_id' => $me->id,
            'name' => Str::limit($upload->getClientOriginalName() ?: 'файл', 250, ''),
            'path' => $upload->store('requests/'.$item->id, 'local'),
            'mime' => $upload->getMimeType(), 'size' => $upload->getSize(),
        ]));
        Engine::as($me)->log($item, 'file_add', null, ['field' => $field['label'] ?? $field['key'], 'names' => $saved->pluck('name')->all()]);
        $item->touch();

        return response()->json(['data' => $saved->map(fn (RequestFile $file) => $this->file($file))], 201);
    }

    public function getFile(Request $request, RequestFile $file): StreamedResponse|\Illuminate\Http\RedirectResponse
    {
        $me = $this->me($request);
        $this->see(RequestItem::query()->findOrFail($file->request_id), $me);
        if (! $file->path && $file->external_url) {
            return redirect()->away($file->external_url);
        }
        abort_unless($file->path && Storage::disk('local')->exists($file->path), 404);
        $inline = (str_starts_with((string) $file->mime, 'image/') || $file->mime === 'application/pdf') && ! $request->boolean('download');

        return Storage::disk('local')->response($file->path, $file->name, [
            'Content-Type' => $inline ? $file->mime : 'application/octet-stream',
            'Cache-Control' => 'private, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ], $inline ? 'inline' : 'attachment');
    }

    public function deleteFile(Request $request, RequestFile $file): Response
    {
        $me = $this->me($request);
        $item = RequestItem::query()->findOrFail($file->request_id);
        $this->see($item, $me);
        $field = Fields::byKey($item->type)[$file->field] ?? ['key' => $file->field, 'type' => 'file'];
        abort_unless($file->user_id === $me->id && $this->canFile($item, $field, $me), 403, 'Удалить файл сейчас нельзя');
        if ($file->path) {
            Storage::disk('local')->delete($file->path);
        }
        $file->delete();
        $item->touch();

        return response()->noContent();
    }

    /* ---------- Внутреннее ---------- */

    private function me(Request $request): User
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user && $user->is_active, 401);

        return $user;
    }

    private function see(RequestItem $item, User $me): void
    {
        abort_unless(Visibility::can($me, $item), 403, 'Нет доступа к заявке');
    }

    /** Приложить файл: автор — к полям формы в черновике; участник активного шага «заполнить» — к его полям. */
    private function canFile(RequestItem $item, array $field, User $me): bool
    {
        if (empty($field['step'])) {
            return $item->status === 'draft' && $item->author_id === $me->id;
        }
        if ($item->status !== 'pending') {
            return false;
        }
        $step = RequestStep::query()->where('request_id', $item->id)->where('status', 'active')->first();

        return $step && $step->kind === 'info' && in_array($field['key'], $step->fields ?? [], true)
            && RequestApproval::query()->where('step_id', $step->id)->where('user_id', $me->id)->whereNull('decision')->exists();
    }

    private function box(Builder $query, string $box, User $me): Builder
    {
        return match ($box) {
            'approve' => $query->where('status', 'pending')->whereIn('id', $this->waitingQuery($me)),
            'all' => Visibility::scope($query, $me),
            default => $query->where('author_id', $me->id),
        };
    }

    /** id заявок, где активный шаг ждёт моего решения. */
    private function waitingQuery(User $me)
    {
        return RequestApproval::query()->select('request_approvals.request_id')
            ->join('request_steps', 'request_steps.id', '=', 'request_approvals.step_id')
            ->where('request_approvals.user_id', $me->id)->whereNull('request_approvals.decision')->where('request_steps.status', 'active');
    }

    private function waitingCount(User $me): int
    {
        return RequestItem::query()->where('status', 'pending')->whereIn('id', $this->waitingQuery($me))->count();
    }

    private function counts(User $me): array
    {
        return [
            'mine' => RequestItem::query()->where('author_id', $me->id)->count(),
            'approve' => $this->waitingCount($me),
            'all' => Access::allows($me, 'requests', 'view', 'dept') ? Visibility::scope(RequestItem::query(), $me)->count() : null,
        ];
    }

    private function type(RequestType $type, User $me, bool $settings): array
    {
        $roles = [];
        foreach ($type->roles ?? [] as $key => $role) {
            $roles[] = ['key' => $key, 'title' => $role['title'] ?? $key, 'hint' => $role['hint'] ?? null, 'users' => array_map('intval', $role['users'] ?? [])];
        }
        $who = fn (array $one) => match ($one['type'] ?? 'role') {
            'chain' => 'Руководители по структуре, до роли «'.($type->roles[$one['role'] ?? 'manager']['title'] ?? 'директор').'»',
            'author' => 'Автор заявки',
            'users' => 'Выбранные сотрудники',
            default => $type->roles[$one['role'] ?? '']['title'] ?? 'Роль',
        };

        return [
            'id' => $type->id, 'key' => $type->key, 'title' => $type->title, 'description' => $type->description,
            'icon' => $type->icon, 'active' => $type->is_active,
            'fields' => array_map(fn ($f) => array_diff_key($f, ['bitrix' => 1]), $type->fields ?? []),
            'route' => array_map(fn ($one) => [
                'title' => $one['title'] ?? '', 'kind' => $one['kind'] ?? 'approve', 'mode' => $one['mode'] ?? 'any',
                'onReject' => $one['on_reject'] ?? 'reject', 'who' => $who($one['who'] ?? []), 'note' => $one['note'] ?? null,
                'fields' => $one['fields'] ?? [],
            ], $type->route ?? []),
            'roles' => $roles,
        ];
    }

    /** Строки списка: кто сейчас решает — одним запросом на страницу. */
    private function rows($rows, User $me): array
    {
        $ids = $rows->pluck('id')->all();
        $waiting = $ids ? RequestApproval::query()->join('request_steps', 'request_steps.id', '=', 'request_approvals.step_id')
            ->whereIn('request_approvals.request_id', $ids)->where('request_steps.status', 'active')->whereNull('request_approvals.decision')
            ->get(['request_approvals.request_id', 'request_approvals.user_id'])->groupBy('request_id') : collect();

        return $rows->map(function (RequestItem $item) use ($waiting, $me) {
            $who = ($waiting[$item->id] ?? collect())->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all();

            return [
                'id' => $item->id, 'typeId' => $item->type_id, 'title' => $item->title, 'status' => $item->status, 'stage' => $item->stage,
                'authorId' => $item->author_id, 'waiting' => $who, 'myTurn' => in_array($me->id, $who, true),
                'createdAt' => $item->created_at?->toIso8601String(), 'submittedAt' => $item->submitted_at?->toIso8601String(),
                'finishedAt' => $item->finished_at?->toIso8601String(), 'updatedAt' => $item->updated_at?->toIso8601String(),
            ];
        })->all();
    }

    private function full(RequestItem $item, User $me): array
    {
        $item->loadMissing('type');
        $steps = RequestStep::query()->where('request_id', $item->id)->orderBy('position')->get();
        $approvals = RequestApproval::query()->where('request_id', $item->id)->orderBy('id')->get()->groupBy('step_id');
        $files = RequestFile::query()->where('request_id', $item->id)->orderBy('id')->get();
        $events = RequestEvent::query()->where('request_id', $item->id)->orderBy('id')->get();
        $active = $steps->firstWhere('status', 'active');
        $mine = $active ? ($approvals[$active->id] ?? collect())->first(fn ($a) => $a->user_id === $me->id && $a->decision === null) : null;
        $values = $item->values ?? [];
        foreach ($files->groupBy('field') as $field => $list) {
            $values[$field] = $list->map(fn (RequestFile $file) => $this->file($file))->values()->all();
        }

        return [
            'id' => $item->id, 'typeId' => $item->type_id, 'title' => $item->title, 'status' => $item->status, 'stage' => $item->stage,
            'authorId' => $item->author_id, 'departmentId' => $item->department_id, 'values' => (object) $values,
            'external' => $item->external_id !== null,
            'createdAt' => $item->created_at?->toIso8601String(), 'submittedAt' => $item->submitted_at?->toIso8601String(),
            'finishedAt' => $item->finished_at?->toIso8601String(),
            'type' => $this->type($item->type, $me, false),
            'steps' => $steps->map(fn (RequestStep $step) => [
                'id' => $step->id, 'title' => $step->title, 'kind' => $step->kind, 'mode' => $step->mode, 'onReject' => $step->on_reject,
                'status' => $step->status, 'fields' => $step->fields ?? [],
                'startedAt' => $step->started_at?->toIso8601String(), 'finishedAt' => $step->finished_at?->toIso8601String(),
                'people' => ($approvals[$step->id] ?? collect())->map(fn (RequestApproval $a) => [
                    'userId' => $a->user_id, 'decision' => $a->decision, 'comment' => $a->comment, 'at' => $a->decided_at?->toIso8601String(),
                ])->values()->all(),
            ])->all(),
            'events' => $events->map(fn (RequestEvent $event) => [
                'id' => $event->id, 'userId' => $event->user_id, 'action' => $event->action, 'comment' => $event->comment,
                'data' => $event->data, 'at' => $event->created_at?->toIso8601String(),
            ])->all(),
            'can' => [
                'edit' => $item->status === 'draft' && $item->author_id === $me->id,
                'submit' => $item->status === 'draft' && $item->author_id === $me->id,
                'delete' => $item->status === 'draft' && ($item->author_id === $me->id || Access::isManager($me)),
                'withdraw' => $item->status === 'pending' && ($item->author_id === $me->id || Access::isManager($me)),
                'decide' => $mine ? ($active->kind === 'approve' ? ['approved', 'rejected'] : ['done']) : [],
                'stepFields' => $mine && $active->kind === 'info' ? ($active->fields ?? []) : [],
            ],
        ];
    }

    private function file(RequestFile $file): array
    {
        return [
            'id' => $file->id, 'name' => $file->name, 'size' => (int) $file->size, 'mime' => $file->mime, 'userId' => $file->user_id,
            'url' => 'request-files/'.$file->id, 'external' => ! $file->path && $file->external_url,
            'at' => $file->created_at?->toIso8601String(),
        ];
    }
}
