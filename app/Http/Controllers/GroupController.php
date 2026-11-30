<?php

namespace App\Http\Controllers;

use App\Models\DiskObject;
use App\Models\DiskStorage;
use App\Models\Task;
use App\Models\User;
use App\Models\Workgroup;
use App\Models\WorkgroupMember;
use App\Support\Access;
use App\Support\Groups;
use App\Support\Notify;
use App\Support\Realtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Группы и проекты (App\Support\Groups): список, карточка, участники,
 * заявки и приглашения. Лента группы — FeedController (?group=), задачи —
 * TaskController (?group=), диск и чат — свои у каждой группы.
 */
class GroupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'groups', 'view'), 403, 'Нет доступа к группам');
        $groups = Groups::visible(Workgroup::query(), $me)->orderByDesc('activity_at')->orderBy('name')->get();
        $roles = WorkgroupMember::query()->where('user_id', $me->id)->pluck('role', 'group_id');
        $counts = WorkgroupMember::query()->whereIn('role', Groups::ACTIVE)->select('group_id', DB::raw('count(*) as n'))->groupBy('group_id')->pluck('n', 'group_id');

        return response()->json(['data' => [
            'groups' => $groups->map(fn (Workgroup $g) => $this->brief($g, $roles[$g->id] ?? null, (int) ($counts[$g->id] ?? 0)))->values(),
            'can' => ['create' => Access::allows($me, 'groups', 'create', 'all')],
        ]]);
    }

    public function show(Request $request, Workgroup $group): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Groups::canSee($me, $group), 403, 'Нет доступа к группе');

        return response()->json(['data' => $this->full($group, $me)]);
    }

    public function store(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'groups', 'create', 'all'), 403, 'Создавать группы нельзя: нет права');
        $data = $this->validated($request, true);
        $group = Groups::create($this->attributes($data), $me, $data['members'] ?? []);
        $this->notifyInvited($group, $me, $data['members'] ?? []);
        $this->changed($group);

        return response()->json(['data' => $this->full($group, $me)], 201);
    }

    public function update(Request $request, Workgroup $group): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Groups::canManage($me, $group), 403, 'Менять группу могут владелец и модераторы');
        $data = $this->validated($request, false);
        $group->fill($this->attributes($data));
        $renamed = $group->isDirty('name');
        $group->save();
        if ($renamed) {
            Groups::renamed($group);
        }
        $this->changed($group);

        return response()->json(['data' => $this->full($group->fresh(), $me)]);
    }

    public function destroy(Request $request, Workgroup $group): Response
    {
        $me = $this->me($request);
        abort_unless(Groups::role($group, $me) === 'owner' || Access::allows($me, 'groups', 'manage', 'all'), 403, 'Удалить группу может только владелец');
        $members = Groups::memberIds($group->id);
        Groups::drop($group);
        Realtime::emit($members, 'groups', ['id' => $group->id]);

        return response()->noContent();
    }

    public function avatar(Request $request, Workgroup $group): StreamedResponse
    {
        $me = $this->me($request);
        abort_unless($group->avatar && Groups::canSee($me, $group), 404);
        abort_unless(Storage::disk('local')->exists($group->avatar), 404);

        return Storage::disk('local')->download($group->avatar, 'avatar.'.pathinfo($group->avatar, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ], 'inline');
    }

    public function uploadAvatar(Request $request, Workgroup $group): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Groups::canManage($me, $group), 403, 'Менять группу могут владелец и модераторы');
        $request->validate(['avatar' => ['required', 'file', 'image', 'max:10240']]);
        abort_unless(Groups::storeAvatar($group, (string) file_get_contents($request->file('avatar')->getRealPath())), 422, 'Не получилось прочитать картинку');
        $this->changed($group);

        return response()->json(['data' => $this->full($group->fresh(), $me)]);
    }

    /* ---------- Участники ---------- */

    /** Вступить: в открытую — сразу, в закрытую — заявка; приглашённому — принять приглашение. */
    public function join(Request $request, Workgroup $group): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Groups::canSee($me, $group), 403, 'Нет доступа к группе');
        $role = Groups::role($group, $me);
        if (! in_array($role, Groups::ACTIVE, true)) {
            if ($role === 'invite' || $group->is_open) {
                Groups::setMember($group, $me->id, 'member', $me->id);
            } else {
                Groups::setMember($group, $me->id, 'request', $me->id);
                $managers = WorkgroupMember::query()->where('group_id', $group->id)->whereIn('role', ['owner', 'moderator'])->pluck('user_id')->all();
                Notify::send($managers, $me->id, "{$me->name} просится в группу «{$group->name}».\n\n[Открыть группу](".$this->link($group).')');
            }
            $this->changed($group);
        }

        return response()->json(['data' => $this->full($group->fresh(), $me)]);
    }

    /** Выйти из группы, отозвать заявку или отказаться от приглашения. */
    public function leave(Request $request, Workgroup $group): JsonResponse
    {
        $me = $this->me($request);
        $role = Groups::role($group, $me);
        abort_if($role === 'owner', 422, 'Владелец не может выйти: сначала передайте группу другому участнику');
        if ($role) {
            Groups::setMember($group, $me->id, null);
            $this->changed($group, [$me->id]);
        }

        return response()->json(['data' => Groups::canSee($me, $group) ? $this->full($group->fresh(), $me) : null]);
    }

    /** Пригласить сотрудников (ведущие группы — сразу участниками, если add=1). */
    public function invite(Request $request, Workgroup $group): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Groups::canManage($me, $group), 403, 'Приглашать могут владелец и модераторы');
        $data = $request->validate(['users' => ['required', 'array', 'max:200'], 'users.*' => ['integer', Rule::exists('users', 'id')], 'add' => ['sometimes', 'boolean']]);
        $invited = [];
        foreach (array_unique(array_map('intval', $data['users'])) as $id) {
            $role = WorkgroupMember::query()->where('group_id', $group->id)->where('user_id', $id)->value('role');
            if (in_array($role, Groups::ACTIVE, true)) {
                continue;
            }
            /* Сам просился — приглашение и есть одобрение. */
            $direct = ! empty($data['add']) || $role === 'request';
            Groups::setMember($group, $id, $direct ? 'member' : 'invite', $me->id);
            $invited[] = $id;
        }
        $this->notifyInvited($group, $me, $invited, empty($data['add']));
        $this->changed($group, $invited);

        return response()->json(['data' => $this->full($group->fresh(), $me)]);
    }

    /** Роль участника: moderator / member / owner; одобрить заявку — member. */
    public function setRole(Request $request, Workgroup $group, User $user): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Groups::canManage($me, $group), 403, 'Менять роли могут владелец и модераторы');
        $data = $request->validate(['role' => ['required', Rule::in(['owner', 'moderator', 'member'])]]);
        $current = Groups::role($group, $user);
        abort_if($current === null, 404, 'Сотрудник не в группе');
        abort_if($current === 'invite', 422, 'Приглашение ещё не принято');
        abort_if($data['role'] === 'owner' && Groups::role($group, $me) !== 'owner' && ! Access::allows($me, 'groups', 'manage', 'all'), 403, 'Передать группу может только владелец');
        abort_if($current === 'owner' && $data['role'] !== 'owner', 422, 'Чтобы сменить владельца, назначьте владельцем другого участника');
        Groups::setMember($group, $user->id, $data['role'], $me->id);
        if ($current === 'request') {
            Notify::send([$user->id], $me->id, "Заявка в группу «{$group->name}» одобрена.\n\n[Открыть группу](".$this->link($group).')');
        }
        $this->changed($group, [$user->id]);

        return response()->json(['data' => $this->full($group->fresh(), $me)]);
    }

    /** Исключить участника, отклонить заявку или отозвать приглашение. */
    public function removeMember(Request $request, Workgroup $group, User $user): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Groups::canManage($me, $group), 403, 'Исключать могут владелец и модераторы');
        abort_if(Groups::role($group, $user) === 'owner', 422, 'Владельца не исключить: сначала передайте группу');
        Groups::setMember($group, $user->id, null);
        $this->changed($group, [$user->id]);

        return response()->json(['data' => $this->full($group->fresh(), $me)]);
    }

    /* ---------- Внутреннее ---------- */

    private function me(Request $request): User
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user && $user->is_active, 401);

        return $user;
    }

    private function validated(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'is_open' => ['sometimes', 'boolean'],
            'is_visible' => ['sometimes', 'boolean'],
            'is_project' => ['sometimes', 'boolean'],
            'is_archived' => ['sometimes', 'boolean'],
            'date_start' => ['sometimes', 'nullable', 'date'],
            'date_finish' => ['sometimes', 'nullable', 'date', 'after_or_equal:date_start'],
            'members' => ['sometimes', 'array', 'max:500'],
            'members.*' => ['integer', Rule::exists('users', 'id')],
        ], ['name.required' => 'Назовите группу', 'date_finish.after_or_equal' => 'Окончание раньше начала']);
        if (array_key_exists('name', $data)) {
            $data['name'] = trim($data['name']);
            abort_if($data['name'] === '', 422, 'Назовите группу');
        }

        return $data;
    }

    private function attributes(array $data): array
    {
        return collect($data)->only(['name', 'description', 'is_open', 'is_visible', 'is_project', 'is_archived', 'date_start', 'date_finish'])->all();
    }

    private function link(Workgroup $group): string
    {
        return rtrim((string) config('app.url'), '/').'/portal/index.html#/groups?open='.$group->id;
    }

    private function notifyInvited(Workgroup $group, User $me, array $ids, bool $invite = false): void
    {
        $ids = array_values(array_diff(array_map('intval', $ids), [$me->id]));
        if ($ids) {
            $text = $invite ? "{$me->name} приглашает вас в группу «{$group->name}». Принять приглашение можно в карточке группы." : "{$me->name} добавляет вас в группу «{$group->name}».";
            Notify::send($ids, $me->id, $text."\n\n[Открыть группу](".$this->link($group).')');
        }
    }

    /** Группа поменялась: участникам (и тем, кого коснулось) — событие groups. */
    private function changed(Workgroup $group, array $extra = []): void
    {
        $ids = WorkgroupMember::query()->where('group_id', $group->id)->pluck('user_id')->map(fn ($id) => (int) $id)->merge($extra)->unique()->values();
        Realtime::emit($ids, 'groups', ['id' => $group->id], false);
    }

    private function avatarUrl(Workgroup $group): ?string
    {
        return $group->avatar ? 'groups/'.$group->id.'/avatar?v='.basename($group->avatar) : null;
    }

    private function brief(Workgroup $group, ?string $role, int $members): array
    {
        return [
            'id' => $group->id,
            'name' => $group->name,
            'description' => $group->description,
            'avatar' => $this->avatarUrl($group),
            'isOpen' => $group->is_open,
            'isVisible' => $group->is_visible,
            'isProject' => $group->is_project,
            'isArchived' => $group->is_archived,
            'dateStart' => $group->date_start?->toDateString(),
            'dateFinish' => $group->date_finish?->toDateString(),
            'ownerId' => $group->owner_id,
            'members' => $members,
            'role' => $role,
            'activityAt' => $group->activity_at?->toIso8601String(),
        ];
    }

    private function full(Workgroup $group, User $me): array
    {
        $rows = WorkgroupMember::query()->where('group_id', $group->id)->orderByRaw("case role when 'owner' then 0 when 'moderator' then 1 when 'member' then 2 when 'request' then 3 else 4 end")->get();
        $role = $rows->firstWhere('user_id', $me->id)?->role;
        $member = in_array($role, Groups::ACTIVE, true);
        $manage = Groups::canManage($me, $group);
        $disk = DiskStorage::query()->where('group_id', $group->id)->first();
        $see = $member || $manage;

        return $this->brief($group, $role, $rows->whereIn('role', Groups::ACTIVE)->count()) + [
            'people' => $rows->filter(fn ($r) => in_array($r->role, Groups::ACTIVE, true) || $manage || (int) $r->user_id === $me->id)
                ->map(fn ($r) => ['userId' => (int) $r->user_id, 'role' => $r->role, 'since' => $r->created_at?->toIso8601String()])->values(),
            'chatId' => $see ? $group->chat_id : null,
            'disk' => $see && $disk ? [
                'storageId' => $disk->id,
                'rootId' => $disk->root_id,
                'files' => DiskObject::query()->where('storage_id', $disk->id)->where('type', 'file')->whereNull('deleted_at')->count(),
            ] : null,
            'tasks' => $see ? [
                'open' => Task::query()->where('group_id', $group->id)->where('status', '!=', 'done')->count(),
                'total' => Task::query()->where('group_id', $group->id)->count(),
            ] : null,
            'can' => [
                'manage' => $manage,
                'feed' => $see,
                'delete' => $role === 'owner' || Access::allows($me, 'groups', 'manage', 'all'),
                'join' => ! $member && $role !== 'request',
            ],
        ];
    }
}
