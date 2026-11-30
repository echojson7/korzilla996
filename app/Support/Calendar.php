<?php

namespace App\Support;

use App\Models\CalendarEvent;
use App\Models\CalendarSection;
use App\Models\Chat;
use App\Models\ChatMember;
use App\Models\Message;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Календарь: кто что видит и меняет, повторы событий и уведомления.
 *
 * Права (App\Support\Access, раздел calendar):
 * - view: свои — только свой личный календарь; отдела — личные календари
 *   коллег по отделу; все — любые. Календари компании и своего отдела видны
 *   всем, у кого право не «нет». Событие, куда сотрудника пригласили,
 *   видно ему всегда. Личное (private) событие чужим — «Занят».
 * - create: заводить события в своём календаре и в календаре своего отдела.
 * - edit: менять и удалять события — свои (где организатор), отдела
 *   (организатор из отдела), все.
 * - manage: вести календари компании и отделов (создавать, события в них).
 *
 * Повторы разворачиваются при чтении, в часовом поясе компании
 * (config portal.timezone): «каждый понедельник в 10:00» не съезжает
 * на воскресенье из-за UTC.
 */
class Calendar
{
    public const FREQS = ['daily', 'weekly', 'monthly', 'yearly'];

    public const DAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    public static function tz(): string
    {
        return (string) config('portal.timezone', 'Europe/Moscow');
    }

    /** Личный календарь сотрудника; нет — заводится. */
    public static function personal(User $user): CalendarSection
    {
        $section = CalendarSection::query()->where('type', 'user')->where('owner_id', $user->id)->orderBy('id')->first();

        return $section ?? CalendarSection::query()->create([
            'type' => 'user', 'owner_id' => $user->id, 'title' => 'Мой календарь', 'color' => '#3b82f6', 'created_by' => $user->id,
        ]);
    }

    /* ---------- Права ---------- */

    public static function canViewSection(User $me, CalendarSection $section): bool
    {
        $level = Access::level($me, 'calendar', 'view');
        if ($section->type === 'user' && (int) $section->owner_id === $me->id) {
            return true;
        }
        if ($level === 'none') {
            return false;
        }

        return match ($section->type) {
            'company' => true,
            'dept' => $level === 'all' || Access::allows($me, 'calendar', 'manage', 'all') || (int) $section->owner_id === (int) $me->department_id,
            'user' => $level === 'all' || ($level === 'dept' && in_array((int) $section->owner_id, Access::colleagues($me), true)),
            default => false,
        };
    }

    /** Условие на календари, видимые сотруднику. */
    public static function visibleSections(Builder $query, User $me): Builder
    {
        $level = Access::level($me, 'calendar', 'view');
        if ($level === 'none') {
            return $query->where('type', 'user')->where('owner_id', $me->id);
        }
        if ($level === 'all') {
            return $query;
        }
        $people = $level === 'dept' ? Access::colleagues($me) : [$me->id];
        $manager = Access::allows($me, 'calendar', 'manage', 'all');

        return $query->where(fn ($q) => $q->where('type', 'company')
            ->orWhere(fn ($q) => $q->where('type', 'user')->whereIn('owner_id', $people))
            ->orWhere(fn ($q) => $q->where('type', 'dept')->when(! $manager, fn ($q) => $q->where('owner_id', (int) $me->department_id))));
    }

    /** Заводить события в этом календаре. */
    public static function canAddTo(User $me, CalendarSection $section): bool
    {
        if (! Access::allows($me, 'calendar', 'create', 'all')) {
            return false;
        }

        return match ($section->type) {
            'user' => (int) $section->owner_id === $me->id || self::scoped($me, (int) $section->owner_id),
            'dept' => Access::allows($me, 'calendar', 'manage', 'all') || (int) $section->owner_id === (int) $me->department_id,
            'company' => Access::allows($me, 'calendar', 'manage', 'all'),
            default => false,
        };
    }

    /** Вести сам календарь (название, цвет, удаление). */
    public static function canManageSection(User $me, CalendarSection $section): bool
    {
        return $section->type === 'user'
            ? (int) $section->owner_id === $me->id || Access::isManager($me)
            : Access::allows($me, 'calendar', 'manage', 'all');
    }

    public static function canSee(User $me, CalendarEvent $event): bool
    {
        return in_array($me->id, $event->peopleIds(), true) || ($event->section && self::canViewSection($me, $event->section));
    }

    /** Подробности события (название, описание): личное чужим не показываем. */
    public static function canSeeDetails(User $me, CalendarEvent $event): bool
    {
        return ! $event->private || in_array($me->id, $event->peopleIds(), true) || Access::isManager($me);
    }

    public static function canEdit(User $me, CalendarEvent $event): bool
    {
        if (Access::isManager($me)) {
            return true;
        }
        $section = $event->section;
        if ($section && $section->type !== 'user' && Access::allows($me, 'calendar', 'manage', 'all')) {
            return true;
        }
        $owner = (int) ($event->organizer_id ?: ($section?->type === 'user' ? $section->owner_id : 0));
        if ($owner === $me->id) {
            return Access::allows($me, 'calendar', 'edit', 'own') || Access::allows($me, 'calendar', 'create', 'all');
        }

        return self::scoped($me, $owner);
    }

    /** Чужое событие по уровню edit: отдела — организатор из отдела, все — любое. */
    private static function scoped(User $me, int $owner): bool
    {
        return match (Access::level($me, 'calendar', 'edit')) {
            'all' => true,
            'dept' => $owner && in_array($owner, Access::colleagues($me), true),
            default => false,
        };
    }

    /* ---------- Повторы ---------- */

    /** Правило повтора из формы: только известное, иначе null. */
    public static function rule(?array $input): ?array
    {
        $freq = $input['freq'] ?? null;
        if (! in_array($freq, self::FREQS, true)) {
            return null;
        }
        $rule = ['freq' => $freq, 'interval' => max(1, min(365, (int) ($input['interval'] ?? 1)))];
        if ($freq === 'weekly') {
            $days = array_values(array_intersect(self::DAYS, array_map('strtoupper', (array) ($input['byday'] ?? []))));
            if ($days) {
                $rule['byday'] = $days;
            }
        }
        if (! empty($input['until']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $input['until'])) {
            $rule['until'] = (string) $input['until'];
        } elseif (! empty($input['count'])) {
            $rule['count'] = max(1, min(1000, (int) $input['count']));
        }

        return $rule;
    }

    /** Конец последнего повтора (для отбора по периоду); null — без конца. */
    public static function repeatUntil(CalendarEvent $event): ?CarbonImmutable
    {
        $rule = $event->rrule;
        if (! $rule) {
            return null;
        }
        if (! empty($rule['until'])) {
            $tz = $event->all_day ? 'UTC' : self::tz();

            return CarbonImmutable::parse($rule['until'], $tz)->endOfDay()->utc()->addDay();
        }
        if (! empty($rule['count'])) {
            $last = null;
            foreach (self::occurrences($event, CarbonImmutable::parse($event->starts_at)->subDay(), CarbonImmutable::create(9999, 1, 1)) as $one) {
                $last = $one[1];
            }

            return $last ? $last->addDay() : null;
        }

        return null;
    }

    /**
     * Повторы события, задевающие период [from, to]: пары [начало, конец] в UTC.
     * Без повтора — само событие, если задевает.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public static function occurrences(CalendarEvent $event, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $start = CarbonImmutable::parse($event->starts_at)->utc();
        $end = CarbonImmutable::parse($event->ends_at)->utc();
        /* У «весь день» конец — последний день: задевает до конца суток. */
        $span = fn (CarbonImmutable $s, CarbonImmutable $e) => $event->all_day ? $e->addDay() : $e;
        $rule = $event->rrule;
        if (! $rule) {
            return $start <= $to && $span($start, $end) > $from ? [[$start, $end]] : [];
        }
        $tz = $event->all_day ? 'UTC' : self::tz();
        $local = $start->setTimezone($tz);
        $length = $end->getTimestamp() - $start->getTimestamp();
        $interval = max(1, (int) ($rule['interval'] ?? 1));
        $count = isset($rule['count']) ? (int) $rule['count'] : null;
        $until = ! empty($rule['until']) ? CarbonImmutable::parse($rule['until'], $tz)->endOfDay() : null;
        $skip = array_flip((array) ($event->exdates ?? []));
        $out = [];
        $n = 0;
        $emit = function (CarbonImmutable $at) use (&$out, &$n, $length, $from, $to, $span, $skip, $tz) {
            $n++;
            $s = $at->utc();
            $e = $s->addSeconds($length);
            if ($s <= $to && $span($s, $e) > $from && ! isset($skip[$at->setTimezone($tz)->format('Y-m-d')])) {
                $out[] = [$s, $e];
            }
        };
        $done = function (CarbonImmutable $at) use (&$n, $count, $until, $to) {
            return ($count !== null && $n >= $count) || ($until && $at > $until) || $at->utc() > $to;
        };
        $guard = 0;
        switch ($rule['freq']) {
            case 'daily':
                /* Без счётчика — сразу к началу периода, не перебирая годы. */
                $at = $local;
                if ($count === null && $from > $start) {
                    $skipDays = intdiv(max(0, (int) floor($local->diffInDays($from->setTimezone($tz)->startOfDay(), false)) - 1), $interval) * $interval;
                    $at = $local->addDays($skipDays);
                }
                while (! $done($at) && $guard++ < 5000) {
                    $emit($at);
                    $at = $at->addDays($interval);
                }
                break;
            case 'weekly':
                $days = $rule['byday'] ?? [self::DAYS[$local->dayOfWeekIso - 1]];
                $offsets = array_map(fn ($d) => array_search($d, self::DAYS, true), $days);
                sort($offsets);
                $week = $local->startOfWeek(); /* понедельник */
                if ($count === null && $from > $start) {
                    $weeks = intdiv(max(0, (int) floor($week->diffInWeeks($from->setTimezone($tz)->startOfWeek(), false)) - 1), $interval) * $interval;
                    $week = $week->addWeeks($weeks);
                }
                while ($guard++ < 5000) {
                    foreach ($offsets as $offset) {
                        $at = $week->addDays($offset)->setTime($local->hour, $local->minute, $local->second);
                        if ($at < $local) {
                            continue;
                        }
                        if ($done($at)) {
                            break 3;
                        }
                        $emit($at);
                    }
                    $week = $week->addWeeks($interval);
                }
                break;
            case 'monthly':
            case 'yearly':
                $step = $rule['freq'] === 'monthly' ? $interval : 12 * $interval;
                for ($i = 0; $guard++ < 5000; $i += $step) {
                    $at = $local->addMonthsNoOverflow($i);
                    if ($at->day !== $local->day) {
                        continue; /* 31-е в коротком месяце — пропуск, как в Битрикс24 */
                    }
                    if ($done($at)) {
                        break;
                    }
                    $emit($at);
                }
                break;
        }

        return $out;
    }

    /* ---------- Уведомления ---------- */

    /** Сообщение в чат «Календарь» каждого из $to (кроме автора). */
    public static function notify(iterable $to, ?int $from, string $text): void
    {
        foreach (collect($to)->map(fn ($id) => (int) $id)->unique()->reject(fn ($id) => $id === $from) as $id) {
            if (! User::query()->whereKey($id)->where('is_active', true)->exists()) {
                continue;
            }
            $chat = DB::transaction(function () use ($id) {
                $chat = Chat::query()->firstOrCreate(['entity' => 'calendar:'.$id], ['type' => 'group', 'title' => 'Календарь']);
                ChatMember::query()->firstOrCreate(['chat_id' => $chat->id, 'user_id' => $id]);

                return $chat;
            });
            if ($chat->wasRecentlyCreated) {
                Realtime::emit([$id], 'chat', ['chatId' => $chat->id]);
            }
            $message = $chat->messages()->create(['user_id' => $from, 'kind' => 'text', 'body' => Str::limit($text, 5000, '')]);
            $chat->update(['last_message_at' => $message->created_at]);
            $payload = app(\App\Http\Controllers\MessengerController::class)->message(Message::query()->with(['files', 'reactions', 'replyTo'])->find($message->id));
            Realtime::emit([$id], 'message', ['chatId' => $chat->id, 'message' => $payload, 'new' => true]);
        }
    }

    /** «5 декабря, 10:00–11:00» в поясе компании. */
    public static function when(CalendarEvent $event): string
    {
        $tz = $event->all_day ? 'UTC' : self::tz();
        $s = CarbonImmutable::parse($event->starts_at)->setTimezone($tz)->locale('ru');
        $e = CarbonImmutable::parse($event->ends_at)->setTimezone($tz)->locale('ru');
        if ($event->all_day) {
            return $s->isSameDay($e) ? $s->translatedFormat('j F Y').', весь день' : $s->translatedFormat('j F').' — '.$e->translatedFormat('j F Y');
        }

        return $s->isSameDay($e)
            ? $s->translatedFormat('j F Y, H:i').'–'.$e->format('H:i')
            : $s->translatedFormat('j F, H:i').' — '.$e->translatedFormat('j F Y, H:i');
    }

    /** Ссылка на событие в портале. */
    public static function link(CalendarEvent $event): string
    {
        return rtrim((string) config('app.url'), '/').'/portal/index.html#/calendar?open='.$event->id;
    }

    /** Кому слать real-time: все действующие (их мало), журнал — только id события. */
    public static function broadcast(array $eventIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $eventIds)));
        if (! $ids) {
            return;
        }
        $users = User::query()->where('is_active', true)->pluck('id');
        Realtime::changed('calendar', $users->mapWithKeys(fn ($id) => [(int) $id => $ids])->all());
    }
}
