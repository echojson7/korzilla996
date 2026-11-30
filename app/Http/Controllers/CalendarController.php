<?php

namespace App\Http\Controllers;

use App\Models\CalendarAttendee;
use App\Models\CalendarEvent;
use App\Models\CalendarSection;
use App\Models\CrmCompany;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmLead;
use App\Models\Department;
use App\Models\Task;
use App\Models\User;
use App\Policies\TaskPolicy;
use App\Support\Access;
use App\Support\Calendar;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Календарь как в Битрикс24: личные календари, календари компании и
 * отделов, события с повтором, приглашения (принять / отклонить),
 * сроки задач и события сделок, лидов, контактов и компаний CRM.
 * Права и повторы — App\Support\Calendar. Любое изменение — событие
 * calendar в общий канал (real-time), приглашения — в чат «Календарь».
 */
class CalendarController extends Controller
{
    /* ---------- Календари ---------- */

    public function sections(Request $request): JsonResponse
    {
        $me = $this->me($request);
        Calendar::personal($me);
        $query = CalendarSection::query()->orderByRaw("CASE type WHEN 'user' THEN 0 WHEN 'dept' THEN 1 ELSE 2 END")->orderBy('title');
        $sections = Calendar::visibleSections($query, $me)
            /* Личные календари коллег — только свой и тех, чей календарь открыт (по users=…), остальные — по запросу. */
            ->where(fn ($q) => $q->where('type', '!=', 'user')->orWhere('owner_id', $me->id))
            ->get();
        $departments = Department::query()->whereIn('id', $sections->where('type', 'dept')->pluck('owner_id'))->pluck('name', 'id');

        return response()->json(['data' => [
            'sections' => $sections->map(fn ($s) => $this->section($s, $me, $departments)),
            'me' => $me->id,
            'tz' => Calendar::tz(),
            /* Кого можно открыть рядом: коллеги по уровню view. */
            'people' => match (Access::level($me, 'calendar', 'view')) {
                'all' => User::query()->where('is_active', true)->pluck('id'),
                'dept' => array_values(array_diff(Access::colleagues($me), [$me->id])),
                default => [],
            },
            'canManage' => Access::allows($me, 'calendar', 'manage', 'all'),
            'canCreate' => Access::allows($me, 'calendar', 'create', 'all'),
            'myDepartment' => $me->department_id ? ['id' => (int) $me->department_id, 'name' => $me->department] : null,
        ]]);
    }

    public function storeSection(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate([
            'type' => ['required', Rule::in(['user', 'company', 'dept'])],
            'title' => ['required', 'string', 'max:160'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ]);
        $owner = match ($data['type']) {
            'user' => $me->id,
            'dept' => (int) ($data['department_id'] ?? $me->department_id),
            default => null,
        };
        abort_if($data['type'] === 'dept' && ! $owner, 422, 'Выберите отдел');
        $section = new CalendarSection(['type' => $data['type'], 'owner_id' => $owner, 'title' => $data['title'], 'color' => $data['color'] ?? '#3b82f6', 'created_by' => $me->id]);
        abort_unless(Calendar::canManageSection($me, $section), 403, 'Нет права вести этот календарь');
        $section->save();
        Calendar::broadcast([0]);

        return response()->json(['data' => $this->section($section, $me)], 201);
    }

    public function updateSection(Request $request, CalendarSection $section): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Calendar::canManageSection($me, $section), 403, 'Нет права вести этот календарь');
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:160'],
            'color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);
        $section->update($data);
        Calendar::broadcast([0]);

        return response()->json(['data' => $this->section($section, $me)]);
    }

    public function destroySection(Request $request, CalendarSection $section): Response
    {
        $me = $this->me($request);
        abort_unless(Calendar::canManageSection($me, $section), 403, 'Нет права вести этот календарь');
        abort_if($section->type === 'user' && CalendarSection::query()->where('type', 'user')->where('owner_id', $section->owner_id)->count() < 2, 422, 'Последний личный календарь не удалить');
        DB::transaction(fn () => $section->delete());
        Calendar::broadcast([0]);

        return response()->noContent();
    }

    /* ---------- Сетка: события, повторы, сроки задач ---------- */

    public function feed(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date'],
            'sections' => ['nullable', 'string', 'max:2000'],
            'users' => ['nullable', 'string', 'max:2000'],
            'tasks' => ['nullable', 'boolean'],
        ]);
        $from = CarbonImmutable::parse($data['from'])->utc();
        $to = CarbonImmutable::parse($data['to'])->utc();
        abort_if($to <= $from || $from->diffInDays($to) > 120, 422, 'Период — до 120 дней');

        $sectionIds = $this->ids($data['sections'] ?? '');
        $sections = $sectionIds ? Calendar::visibleSections(CalendarSection::query()->whereIn('id', $sectionIds), $me)->pluck('id')->all() : [];
        $users = collect($this->ids($data['users'] ?? (string) $me->id))->filter(fn ($id) => $this->canViewPerson($me, $id))->values()->all();
        if ($users) {
            $sections = array_merge($sections, CalendarSection::query()->where('type', 'user')->whereIn('owner_id', $users)->pluck('id')->all());
        }

        $events = collect();
        if ($sections || $users) {
            $events = $this->inRange(CalendarEvent::query(), $from, $to)
                ->where(fn ($q) => $q->whereIn('section_id', $sections ?: [0])
                    ->orWhereIn('id', CalendarAttendee::query()->select('event_id')->whereIn('user_id', $users ?: [0])))
                ->with(['section', 'attendees', 'deal:id,title', 'lead:id,title', 'contact:id,name', 'company:id,title'])
                ->limit(5000)->get()
                ->filter(fn (CalendarEvent $event) => Calendar::canSee($me, $event));
        }
        $items = [];
        foreach ($events as $event) {
            foreach (Calendar::occurrences($event, $from, $to) as [$s, $e]) {
                $items[] = ['id' => $event->id, 'start' => $this->stamp($s, $event->all_day), 'end' => $this->stamp($e, $event->all_day)];
            }
        }

        $tasks = [];
        if (($data['tasks'] ?? true) && $users && Access::allows($me, 'tasks', 'view')) {
            $query = Task::query()->whereNotNull('deadline')->whereBetween('deadline', [$from, $to])
                ->where(fn ($q) => $q->whereIn('responsible_id', $users)
                    ->orWhereIn('id', DB::table('task_members')->select('task_id')->whereIn('user_id', $users)->where('role', 'accomplice')));
            TaskPolicy::visible($query, $me);
            $tasks = $query->orderBy('deadline')->limit(1000)->get(['id', 'title', 'deadline', 'status', 'responsible_id'])
                ->map(fn (Task $t) => ['id' => $t->id, 'title' => $t->title, 'deadline' => $t->deadline?->toIso8601ZuluString(), 'status' => $t->status, 'responsibleId' => $t->responsible_id]);
        }

        return response()->json(['data' => [
            'events' => $events->mapWithKeys(fn ($event) => [$event->id => $this->event($event, $me)]),
            'items' => $items,
            'tasks' => $tasks,
            'users' => $users,
        ]]);
    }

    /* ---------- События ---------- */

    /** События карточки CRM: ?deal=, ?lead=, ?contact=, ?company=. */
    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'crm', 'view'), 403);
        $data = $request->validate(['deal' => ['nullable', 'integer'], 'lead' => ['nullable', 'integer'], 'contact' => ['nullable', 'integer'], 'company' => ['nullable', 'integer']]);
        $query = CalendarEvent::query()->with(['section', 'attendees']);
        $any = false;
        foreach (['deal', 'lead', 'contact', 'company'] as $key) {
            if (! empty($data[$key])) {
                $query->where($key.'_id', (int) $data[$key]);
                $any = true;
            }
        }
        abort_unless($any, 422, 'Нужна карточка CRM');
        $events = $query->orderByDesc('starts_at')->limit(100)->get();

        return response()->json(['data' => $events->map(fn ($event) => $this->event($event, $me))]);
    }

    public function show(Request $request, CalendarEvent $event): JsonResponse
    {
        $me = $this->me($request);
        $event->load(['section', 'attendees', 'deal:id,title', 'lead:id,title', 'contact:id,name', 'company:id,title']);
        abort_unless(Calendar::canSee($me, $event) || $this->crmVisible($me, $event), 403, 'Нет доступа к событию');

        return response()->json(['data' => $this->event($event, $me)]);
    }

    public function store(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $this->validated($request, true);
        $section = isset($data['section_id']) ? CalendarSection::query()->findOrFail($data['section_id']) : Calendar::personal($me);
        abort_unless(Calendar::canAddTo($me, $section), 403, 'Нет права добавлять события в этот календарь');
        $event = new CalendarEvent(['section_id' => $section->id, 'organizer_id' => $me->id]);
        $invited = DB::transaction(function () use ($event, $data, $me) {
            $this->fill($event, $data);
            $event->save();
            CalendarAttendee::query()->create(['event_id' => $event->id, 'user_id' => $me->id, 'status' => 'host']);

            return $this->syncAttendees($event, $data['attendees'] ?? [], $me);
        });
        $event->load(['section', 'attendees', 'deal:id,title', 'lead:id,title', 'contact:id,name', 'company:id,title']);
        $this->invite($event, $invited, $me);
        Calendar::broadcast([$event->id]);

        return response()->json(['data' => $this->event($event, $me)], 201);
    }

    public function update(Request $request, CalendarEvent $event): JsonResponse
    {
        $me = $this->me($request);
        $event->load(['section', 'attendees']);
        abort_unless(Calendar::canEdit($me, $event), 403, 'Нет права менять событие');
        $data = $this->validated($request, false);
        if (isset($data['section_id']) && (int) $data['section_id'] !== $event->section_id) {
            $section = CalendarSection::query()->findOrFail($data['section_id']);
            abort_unless(Calendar::canAddTo($me, $section), 403, 'Нет права добавлять события в этот календарь');
            $event->section_id = $section->id;
        }
        $before = Calendar::when($event).'|'.$event->location;
        $invited = DB::transaction(function () use ($event, $data, $me) {
            $this->fill($event, $data);
            $event->save();

            return array_key_exists('attendees', $data) ? $this->syncAttendees($event, $data['attendees'] ?? [], $me) : [];
        });
        $event->load(['section', 'attendees', 'deal:id,title', 'lead:id,title', 'contact:id,name', 'company:id,title']);
        $this->invite($event, $invited, $me);
        if ($before !== Calendar::when($event).'|'.$event->location) {
            $others = $event->attendees->whereNotIn('user_id', $invited)->where('status', '!=', 'declined')->pluck('user_id');
            Calendar::notify($others, $me->id, "Событие изменено: **{$event->title}**\n".Calendar::when($event).($event->location ? ", {$event->location}" : '')."\n\n[Открыть в календаре](".Calendar::link($event).')');
        }
        Calendar::broadcast([$event->id]);

        return response()->json(['data' => $this->event($event, $me)]);
    }

    /** Удалить событие; ?date=ГГГГ-ММ-ДД у повторяющегося — только этот повтор. */
    public function destroy(Request $request, CalendarEvent $event): Response
    {
        $me = $this->me($request);
        $event->load(['section', 'attendees']);
        abort_unless(Calendar::canEdit($me, $event), 403, 'Нет права удалять событие');
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;
        if ($date && $event->rrule) {
            $event->exdates = array_values(array_unique([...($event->exdates ?? []), $date]));
            $event->save();
        } else {
            $people = $event->attendees->where('status', '!=', 'declined')->pluck('user_id');
            $text = "Событие отменено: **{$event->title}**\n".Calendar::when($event);
            DB::transaction(fn () => $event->delete());
            Calendar::notify($people, $me->id, $text);
        }
        Calendar::broadcast([$event->id]);

        return response()->noContent();
    }

    /** Ответ на приглашение: принять или отклонить. */
    public function answer(Request $request, CalendarEvent $event): JsonResponse
    {
        $me = $this->me($request);
        $status = $request->validate(['status' => ['required', Rule::in(['accepted', 'declined'])]])['status'];
        $row = CalendarAttendee::query()->where('event_id', $event->id)->where('user_id', $me->id)->first();
        abort_unless($row, 403, 'Вас не приглашали');
        abort_if($row->status === 'host', 422, 'Организатор не отвечает на своё приглашение');
        if ($row->status !== $status) {
            $row->update(['status' => $status, 'answered_at' => now()]);
            $event->load('attendees');
            Calendar::notify([$event->organizer_id], $me->id, ($status === 'accepted' ? '✅ Приду' : '❌ Не приду').": **{$event->title}**\n".Calendar::when($event)."\n\n[Открыть в календаре](".Calendar::link($event).')');
        }
        Calendar::broadcast([$event->id]);
        $event->load(['section', 'attendees', 'deal:id,title', 'lead:id,title', 'contact:id,name', 'company:id,title']);

        return response()->json(['data' => $this->event($event, $me)]);
    }

    /* ---------- Вспомогательное ---------- */

    private function validated(Request $request, bool $create): array
    {
        $need = $create ? 'required' : 'sometimes';

        return $request->validate([
            'section_id' => ['nullable', 'integer'],
            'title' => [$need, 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:20000'],
            'location' => ['nullable', 'string', 'max:255'],
            'all_day' => ['sometimes', 'boolean'],
            'start' => [$need, 'date'],
            'end' => [$need, 'date'],
            'rrule' => ['nullable', 'array'],
            'private' => ['sometimes', 'boolean'],
            'importance' => ['sometimes', Rule::in(['low', 'normal', 'high'])],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'attendees' => ['sometimes', 'array', 'max:200'],
            'attendees.*' => ['integer'],
            'deal_id' => ['nullable', 'integer', 'exists:crm_deals,id'],
            'lead_id' => ['nullable', 'integer', 'exists:crm_leads,id'],
            'contact_id' => ['nullable', 'integer', 'exists:crm_contacts,id'],
            'company_id' => ['nullable', 'integer', 'exists:crm_companies,id'],
        ]);
    }

    private function fill(CalendarEvent $event, array $data): void
    {
        foreach (['title', 'description', 'location', 'private', 'importance', 'color', 'deal_id', 'lead_id', 'contact_id', 'company_id'] as $key) {
            if (array_key_exists($key, $data)) {
                $event->{$key} = is_string($data[$key]) ? trim($data[$key]) : $data[$key];
            }
        }
        if (array_key_exists('all_day', $data)) {
            $event->all_day = (bool) $data['all_day'];
        }
        if (isset($data['start']) || isset($data['end']) || array_key_exists('all_day', $data)) {
            $start = CarbonImmutable::parse($data['start'] ?? $event->starts_at);
            $end = CarbonImmutable::parse($data['end'] ?? $event->ends_at);
            if ($event->all_day) {
                /* Даты как есть: «5 декабря» — полночь UTC 5 декабря. */
                $start = CarbonImmutable::parse($start->format('Y-m-d'), 'UTC');
                $end = CarbonImmutable::parse($end->format('Y-m-d'), 'UTC');
            } else {
                $start = $start->utc();
                $end = $end->utc();
            }
            abort_if($end < $start, 422, 'Конец раньше начала');
            $event->starts_at = $start;
            $event->ends_at = $end;
        }
        if (array_key_exists('rrule', $data)) {
            $event->rrule = Calendar::rule($data['rrule']);
            if (! $event->rrule) {
                $event->exdates = null;
            }
        }
        $event->repeat_until = Calendar::repeatUntil($event);
    }

    /** Состав участников: новые — «ждёт ответа», убранные — вон. Возвращает новых. */
    private function syncAttendees(CalendarEvent $event, array $ids, User $me): array
    {
        $ids = User::query()->whereIn('id', array_map('intval', $ids))->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $current = CalendarAttendee::query()->where('event_id', $event->id)->pluck('status', 'user_id')->all();
        $host = (int) ($event->organizer_id ?: $me->id);
        CalendarAttendee::query()->where('event_id', $event->id)->where('status', '!=', 'host')->whereNotIn('user_id', $ids)->delete();
        $new = [];
        foreach ($ids as $id) {
            if ($id === $host || isset($current[$id])) {
                continue;
            }
            CalendarAttendee::query()->create(['event_id' => $event->id, 'user_id' => $id, 'status' => 'pending']);
            $new[] = $id;
        }

        return $new;
    }

    private function invite(CalendarEvent $event, array $users, User $me): void
    {
        if (! $users) {
            return;
        }
        $text = "Приглашение: **{$event->title}**\n".Calendar::when($event).($event->location ? "\nМесто: {$event->location}" : '')
            ."\n\nОрганизатор — {$me->name}. Ответить «Приду» или «Не приду» можно в событии.\n\n[Открыть в календаре](".Calendar::link($event).')';
        Calendar::notify($users, $me->id, $text);
    }

    private function inRange($query, CarbonImmutable $from, CarbonImmutable $to)
    {
        /* С запасом в сутки: у «весь день» даты без пояса, точный отбор — Calendar::occurrences. */
        $a = $from->subDay();
        $b = $to->addDay();

        return $query->where('starts_at', '<=', $b)->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('rrule')->where('ends_at', '>=', $a))
            ->orWhere(fn ($q) => $q->whereNotNull('rrule')->where(fn ($q) => $q->whereNull('repeat_until')->orWhere('repeat_until', '>=', $a))));
    }

    private function canViewPerson(User $me, int $id): bool
    {
        if ($id === $me->id) {
            return true;
        }

        return match (Access::level($me, 'calendar', 'view')) {
            'all' => true,
            'dept' => in_array($id, Access::colleagues($me), true),
            default => false,
        };
    }

    private function crmVisible(User $me, CalendarEvent $event): bool
    {
        return Access::allows($me, 'crm', 'view') && ($event->deal_id || $event->lead_id || $event->contact_id || $event->company_id);
    }

    private function ids(string $raw): array
    {
        return array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)))));
    }

    private function stamp(CarbonImmutable $at, bool $allDay): string
    {
        return $allDay ? $at->format('Y-m-d') : $at->toIso8601ZuluString();
    }

    private function section(CalendarSection $s, User $me, ?Collection $departments = null): array
    {
        return [
            'id' => $s->id,
            'type' => $s->type,
            'ownerId' => $s->owner_id ? (int) $s->owner_id : null,
            'title' => $s->title,
            'color' => $s->color,
            'department' => $s->type === 'dept' ? ($departments?->get($s->owner_id) ?? Department::query()->whereKey($s->owner_id)->value('name')) : null,
            'mine' => $s->type === 'user' && (int) $s->owner_id === $me->id,
            'canAdd' => Calendar::canAddTo($me, $s),
            'canManage' => Calendar::canManageSection($me, $s),
        ];
    }

    private function event(CalendarEvent $event, User $me): array
    {
        $open = Calendar::canSeeDetails($me, $event);
        $mine = $event->attendees->firstWhere('user_id', $me->id);
        $crm = Access::allows($me, 'crm', 'view');

        return [
            'id' => $event->id,
            'sectionId' => $event->section_id,
            'title' => $open ? $event->title : 'Занят',
            'description' => $open ? $event->description : null,
            'location' => $open ? $event->location : null,
            'start' => $this->stamp(CarbonImmutable::parse($event->starts_at), $event->all_day),
            'end' => $this->stamp(CarbonImmutable::parse($event->ends_at), $event->all_day),
            'allDay' => $event->all_day,
            'rrule' => $event->rrule,
            'exdates' => $event->exdates ?? [],
            'private' => $event->private,
            'masked' => ! $open,
            'importance' => $event->importance,
            'color' => $event->color ?: $event->section?->color,
            'organizerId' => $event->organizer_id,
            'attendees' => $open ? $event->attendees->map(fn ($a) => ['userId' => (int) $a->user_id, 'status' => $a->status])->values() : [],
            'myStatus' => $mine?->status,
            'deal' => $open && $crm && $event->deal_id ? ['id' => $event->deal_id, 'title' => $event->relationLoaded('deal') ? $event->deal?->title : CrmDeal::query()->whereKey($event->deal_id)->value('title')] : null,
            'lead' => $open && $crm && $event->lead_id ? ['id' => $event->lead_id, 'title' => $event->relationLoaded('lead') ? $event->lead?->title : CrmLead::query()->whereKey($event->lead_id)->value('title')] : null,
            'contact' => $open && $crm && $event->contact_id ? ['id' => $event->contact_id, 'title' => $event->relationLoaded('contact') ? $event->contact?->name : CrmContact::query()->whereKey($event->contact_id)->value('name')] : null,
            'company' => $open && $crm && $event->company_id ? ['id' => $event->company_id, 'title' => $event->relationLoaded('company') ? $event->company?->title : CrmCompany::query()->whereKey($event->company_id)->value('title')] : null,
            'can' => ['edit' => Calendar::canEdit($me, $event)],
        ];
    }

    private function me(Request $request): User
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user && $user->is_active, 401);

        return $user;
    }
}
