<?php

namespace App\Support;

use App\Models\User;
use App\Models\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Учёт рабочего времени как в Битрикс24: «Начать рабочий день»,
 * перерывы, «Закончить». График — config portal.timeman (начало дня,
 * норма часов, допуск опоздания), пояс — portal.timezone.
 *
 * Права (App\Support\Access, раздел timeman):
 * - use: отмечать свой рабочий день;
 * - view: видеть дни и отчёт — свои / отдела / всех;
 * - edit: править дни (руководитель) — отдела / всех, всегда с причиной.
 *
 * Забытый открытым день закрывает планировщик (timeman:close) ночью:
 * конец — начало + норма + перерывы, но не позже конца суток; день
 * помечается «закрыт автоматически».
 */
class Timeman
{
    public static function tz(): string
    {
        return (string) config('portal.timezone', 'Europe/Moscow');
    }

    public static function today(): string
    {
        return CarbonImmutable::now(self::tz())->format('Y-m-d');
    }

    /** Опоздание в минутах: начало позже графика + допуск. */
    public static function lateMinutes(string $date, CarbonImmutable $started): int
    {
        [$h, $m] = array_map('intval', explode(':', (string) config('portal.timeman.start', '09:00')) + [0, 0]);
        $plan = CarbonImmutable::parse($date, self::tz())->setTime($h, $m);
        $late = (int) floor(($started->getTimestamp() - $plan->getTimestamp()) / 60);

        return $late > (int) config('portal.timeman.late_after', 0) ? $late : 0;
    }

    /** Отработано секунд: от начала до конца (или сейчас) без перерывов. */
    public static function worked(WorkDay $day, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $end = $day->ended_at ? CarbonImmutable::parse($day->ended_at) : $now;

        return max(0, $end->getTimestamp() - CarbonImmutable::parse($day->started_at)->getTimestamp() - self::breaks($day, $now));
    }

    /** Перерывы, секунды: закрытые + идущий. */
    public static function breaks(WorkDay $day, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $open = $day->relationLoaded('breaks') ? $day->breaks->firstWhere('ended_at', null) : $day->breaks()->whereNull('ended_at')->first();

        return (int) $day->break_seconds + ($open ? max(0, $now->getTimestamp() - CarbonImmutable::parse($open->started_at)->getTimestamp()) : 0);
    }

    /** Сумма закрытых перерывов заново (после правки). */
    public static function recount(WorkDay $day): void
    {
        $day->break_seconds = (int) $day->breaks()->whereNotNull('ended_at')->get()
            ->sum(fn ($b) => max(0, CarbonImmutable::parse($b->ended_at)->getTimestamp() - CarbonImmutable::parse($b->started_at)->getTimestamp()));
    }

    /** Чьи дни сотрудник видит: id или null — всех. */
    public static function visibleUsers(User $me): ?array
    {
        return match (Access::level($me, 'timeman', 'view')) {
            'all' => null,
            'dept' => Access::colleagues($me),
            'own' => [$me->id],
            default => [],
        };
    }

    public static function canView(User $me, int $userId): bool
    {
        $ids = self::visibleUsers($me);

        return $userId === $me->id || $ids === null || in_array($userId, $ids, true);
    }

    public static function canEdit(User $me, int $userId): bool
    {
        return match (Access::level($me, 'timeman', 'edit')) {
            'all' => true,
            'dept' => in_array($userId, Access::colleagues($me), true) && $userId !== $me->id || Access::isManager($me),
            default => false,
        };
    }

    /** Закрыть забытые дни прошлых дат. Возвращает, сколько закрыто. */
    public static function closeForgotten(): int
    {
        $n = 0;
        $hours = (float) config('portal.timeman.hours', 8);
        WorkDay::query()->where('status', '!=', 'closed')->where('date', '<', self::today())->with('breaks')->chunkById(100, function ($days) use (&$n, $hours) {
            DB::transaction(function () use ($days, &$n, $hours) {
                foreach ($days as $day) {
                    $dayEnd = CarbonImmutable::parse($day->date, self::tz())->endOfDay()->utc();
                    foreach ($day->breaks->whereNull('ended_at') as $open) {
                        $open->update(['ended_at' => min($dayEnd, CarbonImmutable::parse($open->started_at)->addHour())]);
                    }
                    self::recount($day);
                    $end = CarbonImmutable::parse($day->started_at)->addSeconds((int) ($hours * 3600) + $day->break_seconds);
                    $day->update(['ended_at' => min($end, $dayEnd), 'status' => 'closed', 'auto_closed' => true, 'break_seconds' => $day->break_seconds]);
                    $n++;
                }
            });
            self::broadcast($days->pluck('id')->all());
        });

        return $n;
    }

    /** real-time: всем действующим (их мало), в журнале — только id дня. */
    public static function broadcast(array $dayIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $dayIds)));
        if (! $ids) {
            return;
        }
        $users = User::query()->where('is_active', true)->pluck('id');
        Realtime::changed('timeman', $users->mapWithKeys(fn ($id) => [(int) $id => $ids])->all());
    }
}
