<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\User;
use App\Models\WorkBreak;
use App\Models\WorkDay;
use App\Models\WorkDayEdit;
use App\Support\Access;
use App\Support\Timeman;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Учёт рабочего времени (App\Support\Timeman): кнопка в шапке — начать,
 * перерыв, продолжить, закончить; история дней; отчёт по сотрудникам
 * и отделам за период; правка дня руководителем с причиной.
 */
class TimemanController extends Controller
{
    /* ---------- Мой день (кнопка в шапке) ---------- */

    public function status(Request $request): JsonResponse
    {
        $me = $this->me($request);

        return response()->json(['data' => $this->state($me)]);
    }

    public function start(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'timeman', 'use', 'all'), 403, 'Нет права отмечать рабочий день');
        $today = Timeman::today();
        $day = DB::transaction(function () use ($me, $today) {
            $open = WorkDay::query()->where('user_id', $me->id)->where('status', '!=', 'closed')->where('date', '<', $today)->first();
            abort_if($open, 422, 'Прошлый рабочий день не закончен — сначала закончите его');
            $day = WorkDay::query()->where('user_id', $me->id)->where('date', $today)->first();
            if ($day && $day->status !== 'closed') {
                return $day;
            }
            if ($day) {
                /* Закончил и снова начал в тот же день — день продолжается, промежуток идёт перерывом. */
                WorkBreak::query()->create(['day_id' => $day->id, 'started_at' => $day->ended_at, 'ended_at' => now()]);
                Timeman::recount($day);
                $day->update(['status' => 'open', 'ended_at' => null, 'auto_closed' => false]);

                return $day;
            }
            $now = CarbonImmutable::now();

            return WorkDay::query()->create(['user_id' => $me->id, 'date' => $today, 'started_at' => $now, 'status' => 'open', 'late_minutes' => Timeman::lateMinutes($today, $now)]);
        });
        Timeman::broadcast([$day->id]);

        return response()->json(['data' => $this->state($me)]);
    }

    public function pause(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $day = $this->current($me);
        abort_unless($day && $day->status === 'open', 422, 'Рабочий день не идёт');
        DB::transaction(function () use ($day) {
            WorkBreak::query()->create(['day_id' => $day->id, 'started_at' => now()]);
            $day->update(['status' => 'paused']);
        });
        Timeman::broadcast([$day->id]);

        return response()->json(['data' => $this->state($me)]);
    }

    public function resume(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $day = $this->current($me);
        abort_unless($day && $day->status === 'paused', 422, 'Перерыва нет');
        DB::transaction(function () use ($day) {
            WorkBreak::query()->where('day_id', $day->id)->whereNull('ended_at')->update(['ended_at' => now()]);
            Timeman::recount($day);
            $day->status = 'open';
            $day->save();
        });
        Timeman::broadcast([$day->id]);

        return response()->json(['data' => $this->state($me)]);
    }

    public function stop(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $day = $this->current($me);
        abort_unless($day && $day->status !== 'closed', 422, 'Рабочий день не начат');
        DB::transaction(function () use ($day) {
            $now = now();
            /* Забытый с прошлой даты: конец — не позже конца тех суток. */
            $edge = CarbonImmutable::parse($day->date, Timeman::tz())->endOfDay()->utc();
            $end = $now->greaterThan($edge) ? $edge : $now;
            WorkBreak::query()->where('day_id', $day->id)->whereNull('ended_at')->update(['ended_at' => $end]);
            Timeman::recount($day);
            $day->ended_at = $end;
            $day->status = 'closed';
            $day->save();
        });
        Timeman::broadcast([$day->id]);

        return response()->json(['data' => $this->state($me)]);
    }

    /* ---------- История ---------- */

    /** Дни сотрудника за период: ?user=&from=ГГГГ-ММ-ДД&to=. */
    public function days(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate(['user' => ['nullable', 'integer'], 'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d']]);
        $userId = (int) ($data['user'] ?? $me->id);
        abort_unless(Timeman::canView($me, $userId), 403, 'Нет доступа к рабочему времени сотрудника');
        $days = WorkDay::query()->where('user_id', $userId)->whereBetween('date', [$data['from'], $data['to']])
            ->with(['breaks', 'edits'])->orderBy('date')->get();

        return response()->json(['data' => [
            'days' => $days->map(fn ($day) => $this->day($day, true)),
            'canEdit' => Timeman::canEdit($me, $userId),
            'schedule' => $this->schedule(),
        ]]);
    }

    /** Правка дня руководителем (или новый день за прошедшую дату): с причиной. */
    public function save(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate([
            'id' => ['nullable', 'integer'],
            'user_id' => ['required_without:id', 'integer', 'exists:users,id'],
            'date' => ['required_without:id', 'date_format:Y-m-d'],
            'started_at' => ['required', 'date'],
            'ended_at' => ['nullable', 'date'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], ['reason.required' => 'Укажите причину правки', 'reason.min' => 'Причина — хотя бы пару слов']);
        $day = isset($data['id']) ? WorkDay::query()->with('breaks')->findOrFail($data['id']) : null;
        $userId = $day ? (int) $day->user_id : (int) $data['user_id'];
        abort_unless(Timeman::canEdit($me, $userId), 403, 'Нет права править рабочее время этого сотрудника');
        $date = $day ? $day->date : $data['date'];
        if (! $day) {
            abort_if(WorkDay::query()->where('user_id', $userId)->where('date', $date)->exists(), 422, 'Этот день уже есть — правьте его');
        }
        $start = CarbonImmutable::parse($data['started_at'])->utc();
        $end = isset($data['ended_at']) ? CarbonImmutable::parse($data['ended_at'])->utc() : null;
        abort_if($end && $end <= $start, 422, 'Конец раньше начала');
        abort_if($start->setTimezone(Timeman::tz())->format('Y-m-d') !== $date, 422, 'Начало должно быть в тот же день');
        $saved = DB::transaction(function () use ($day, $data, $userId, $date, $start, $end, $me) {
            $before = $day ? $this->snapshot($day) : null;
            $day ??= new WorkDay(['user_id' => $userId, 'date' => $date]);
            $day->started_at = $start;
            $day->ended_at = $end;
            $day->status = $end ? 'closed' : ($day->status === 'paused' ? 'paused' : 'open');
            $day->late_minutes = Timeman::lateMinutes($date, $start);
            $day->auto_closed = false;
            $day->edited_by = $me->id;
            $day->edit_reason = $data['reason'];
            $day->edited_at = now();
            $day->save();
            if (array_key_exists('break_minutes', $data) && $data['break_minutes'] !== null) {
                /* Перерывы руководитель задаёт суммой: один перерыв этой длины. */
                $open = $day->status === 'paused' ? WorkBreak::query()->where('day_id', $day->id)->whereNull('ended_at')->first() : null;
                WorkBreak::query()->where('day_id', $day->id)->whereNotNull('ended_at')->delete();
                if ($data['break_minutes'] > 0) {
                    $at = $start->addHours(4);
                    WorkBreak::query()->create(['day_id' => $day->id, 'started_at' => $at, 'ended_at' => $at->addMinutes((int) $data['break_minutes'])]);
                }
                if ($open && $end) {
                    $open->delete();
                }
            }
            if ($end) {
                WorkBreak::query()->where('day_id', $day->id)->whereNull('ended_at')->update(['ended_at' => $end]);
            }
            Timeman::recount($day);
            $day->save();
            $day->load('breaks');
            WorkDayEdit::query()->create(['day_id' => $day->id, 'user_id' => $me->id, 'reason' => $data['reason'], 'before' => $before, 'after' => $this->snapshot($day)]);

            return $day;
        });
        if ($userId !== $me->id) {
            $who = $me->name;
            $text = "{$who} поправил ваш рабочий день ".CarbonImmutable::parse($date)->locale('ru')->translatedFormat('j F').': '
                .$start->setTimezone(Timeman::tz())->format('H:i').'–'.($end ? $end->setTimezone(Timeman::tz())->format('H:i') : '…')
                ."\nПричина: {$data['reason']}";
            \App\Support\Calendar::notify([$userId], $me->id, $text);
        }
        Timeman::broadcast([$saved->id]);

        return response()->json(['data' => $this->day($saved->load(['breaks', 'edits']), true)]);
    }

    /* ---------- Отчёт ---------- */

    /** По сотрудникам и отделам за период: ?from=&to=&department=. */
    public function report(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'timeman', 'view'), 403, 'Нет доступа к отчёту');
        $data = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d'], 'department' => ['nullable', 'integer']]);
        abort_if($data['to'] < $data['from'] || CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) > 400, 422, 'Период — до года');
        $visible = Timeman::visibleUsers($me);
        $users = User::query()->with('departmentRecord')
            ->when($visible !== null, fn ($q) => $q->whereIn('id', $visible))
            ->when(! empty($data['department']), fn ($q) => $q->where('department_id', (int) $data['department']))
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', WorkDay::query()->select('user_id')->whereBetween('date', [$data['from'], $data['to']])))
            ->orderBy('name')->get();
        $days = WorkDay::query()->whereIn('user_id', $users->pluck('id'))->whereBetween('date', [$data['from'], $data['to']])->with('breaks')->get()->groupBy('user_id');
        $now = CarbonImmutable::now();
        $rows = $users->map(function (User $user) use ($days, $now) {
            $list = $days->get($user->id, collect());
            $starts = $list->map(fn ($d) => CarbonImmutable::parse($d->started_at)->setTimezone(Timeman::tz()))->map(fn ($t) => $t->hour * 60 + $t->minute);

            return [
                'userId' => $user->id,
                'name' => $user->name,
                'departmentId' => $user->department_id ? (int) $user->department_id : null,
                'department' => $user->departmentRecord?->name,
                'days' => $list->count(),
                'worked' => $list->sum(fn ($d) => Timeman::worked($d, $now)),
                'breaks' => $list->sum(fn ($d) => Timeman::breaks($d, $now)),
                'late' => $list->where('late_minutes', '>', 0)->count(),
                'lateMinutes' => (int) $list->sum('late_minutes'),
                'edited' => $list->whereNotNull('edited_at')->count(),
                'autoClosed' => $list->where('auto_closed', true)->count(),
                'avgStart' => $starts->count() ? (int) round($starts->avg()) : null,
            ];
        })->filter(fn ($row) => $row['days'] > 0 || User::query()->whereKey($row['userId'])->where('is_active', true)->exists())->values();
        $departments = $rows->groupBy(fn ($row) => $row['departmentId'] ?? 0)->map(fn ($list, $id) => [
            'id' => $id ?: null,
            'name' => $list->first()['department'] ?? 'Без отдела',
            'people' => $list->count(),
            'days' => $list->sum('days'),
            'worked' => $list->sum('worked'),
            'breaks' => $list->sum('breaks'),
            'late' => $list->sum('late'),
            'lateMinutes' => $list->sum('lateMinutes'),
        ])->sortBy('name')->values();

        return response()->json(['data' => [
            'rows' => $rows,
            'departments' => $departments,
            'departmentList' => Department::query()->orderBy('name')->get(['id', 'name']),
            'schedule' => $this->schedule(),
            'canEdit' => Access::allows($me, 'timeman', 'edit', 'dept'),
        ]]);
    }

    /* ---------- Вспомогательное ---------- */

    /** Текущий день: открытый (в том числе забытый с прошлой даты) или сегодняшний. */
    private function current(User $me): ?WorkDay
    {
        return WorkDay::query()->where('user_id', $me->id)->where('status', '!=', 'closed')->orderByDesc('date')->first()
            ?? WorkDay::query()->where('user_id', $me->id)->where('date', Timeman::today())->first();
    }

    private function state(User $me): array
    {
        $day = $this->current($me);
        $day?->load('breaks');

        return [
            'day' => $day ? $this->day($day) : null,
            'today' => Timeman::today(),
            'schedule' => $this->schedule(),
            'now' => now()->toIso8601ZuluString(),
            'can' => [
                'use' => Access::allows($me, 'timeman', 'use', 'all'),
                'view' => Access::allows($me, 'timeman', 'view', 'dept'),
                'edit' => Access::allows($me, 'timeman', 'edit', 'dept'),
            ],
        ];
    }

    private function schedule(): array
    {
        return ['start' => (string) config('portal.timeman.start', '09:00'), 'hours' => (float) config('portal.timeman.hours', 8), 'tz' => Timeman::tz()];
    }

    private function day(WorkDay $day, bool $full = false): array
    {
        $open = $day->breaks->firstWhere('ended_at', null);
        $out = [
            'id' => $day->id,
            'userId' => (int) $day->user_id,
            'date' => $day->date,
            'status' => $day->status,
            'startedAt' => CarbonImmutable::parse($day->started_at)->toIso8601ZuluString(),
            'endedAt' => $day->ended_at ? CarbonImmutable::parse($day->ended_at)->toIso8601ZuluString() : null,
            'pausedAt' => $open ? CarbonImmutable::parse($open->started_at)->toIso8601ZuluString() : null,
            'breakSeconds' => (int) $day->break_seconds,
            'worked' => Timeman::worked($day),
            'breaks' => Timeman::breaks($day),
            'late' => (int) $day->late_minutes,
            'autoClosed' => $day->auto_closed,
            'stale' => $day->status !== 'closed' && $day->date < Timeman::today(),
        ];
        if ($full) {
            $out['breakList'] = $day->breaks->map(fn ($b) => ['startedAt' => CarbonImmutable::parse($b->started_at)->toIso8601ZuluString(), 'endedAt' => $b->ended_at ? CarbonImmutable::parse($b->ended_at)->toIso8601ZuluString() : null])->values();
            $out['edits'] = $day->edits->map(fn ($e) => ['userId' => $e->user_id, 'reason' => $e->reason, 'at' => $e->created_at?->toIso8601ZuluString(), 'before' => $e->before, 'after' => $e->after])->values();
        }

        return $out;
    }

    private function snapshot(WorkDay $day): array
    {
        $tz = Timeman::tz();

        return [
            'start' => CarbonImmutable::parse($day->started_at)->setTimezone($tz)->format('H:i'),
            'end' => $day->ended_at ? CarbonImmutable::parse($day->ended_at)->setTimezone($tz)->format('H:i') : null,
            'breakMinutes' => intdiv((int) $day->break_seconds, 60),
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
