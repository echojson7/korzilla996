<?php

namespace App\Support\Bitrix;

use App\Models\CalendarSection;
use App\Models\User;
use App\Support\Calendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * События календаря из Битрикс24 по вебхуку.
 *
 * Календари (calendar.section.get): компании и личные каждого сотрудника
 * с users.bitrix_id. События (calendar.event.get) — по каждому сотруднику
 * и календарю компании за всё время. Битрикс разворачивает повторы в
 * отдельные строки с тем же ID — собираем их обратно в одно событие с
 * правилом повтора (RRULE) и пропусками (EXDATE). У встречи у каждого
 * участника своя копия (свой ID, общий PARENT_ID): событие одно — по
 * PARENT_ID, календарь и организатор — из записи организатора.
 *
 * Участники (ATTENDEE_LIST: H — организатор, Y — придёт, N — нет,
 * Q — ждёт ответа), привязки к CRM (UF_CRM_CAL_EVENT: D_ сделка, L_ лид,
 * C_ контакт, CO_ компания — по external_id). Идемпотентно: календари и
 * события с тем же external_id второй раз не заводятся (S…, E…).
 * Сначала bitrix:users, bitrix:crm.
 */
class ImportCalendar
{
    private const STATUS = ['H' => 'host', 'Y' => 'accepted', 'N' => 'declined', 'Q' => 'pending'];

    private const DAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    public array $report = ['sections' => 0, 'sections_kept' => 0, 'users' => 0, 'rows' => 0, 'events' => 0, 'kept' => 0, 'skipped' => 0, 'recurring' => 0, 'attendees' => 0, 'crm' => 0, 'errors' => []];

    /** bitrix_id сотрудника → id. */
    private array $users = [];

    /** external_id календаря (S123) → id. */
    private array $sections = [];

    /** Личный календарь сотрудника портала → id (если его календарей в Битриксе нет). */
    private array $personal = [];

    /** PARENT_ID → [id события, из записи организатора?] — что уже есть. */
    private array $events = [];

    private array $crm = [];

    public function __construct(private Client $bitrix, private string $from = '2010-01-01', private string $to = '2031-12-31', private ?\Closure $progress = null) {}

    public function run(): array
    {
        $this->users = DB::table('users')->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->map(fn ($id) => (int) $id)->all();
        $this->sections = DB::table('calendar_sections')->whereNotNull('external_id')->pluck('id', 'external_id')->map(fn ($id) => (int) $id)->all();
        $this->events = DB::table('calendar_events')->whereNotNull('external_id')->pluck('id', 'external_id')
            ->mapWithKeys(fn ($id, $ext) => [substr($ext, 1) => [(int) $id, true]])->all();
        foreach (['D' => 'crm_deals', 'L' => 'crm_leads', 'C' => 'crm_contacts', 'CO' => 'crm_companies'] as $prefix => $table) {
            $this->crm[$prefix] = DB::table($table)->whereNotNull('external_id')->pluck('id', 'external_id')->map(fn ($id) => (int) $id)->all();
        }

        /* Календари компании. */
        foreach ($this->call('calendar.section.get', ['type' => 'company_calendar', 'ownerId' => '']) as $row) {
            $this->section($row);
        }
        /* Личные календари: batch по 50 сотрудников. */
        foreach (array_chunk(array_keys($this->users), 50) as $chunk) {
            $cmd = [];
            foreach ($chunk as $bid) {
                $cmd['u'.$bid] = 'calendar.section.get?'.http_build_query(['type' => 'user', 'ownerId' => $bid]);
            }
            $body = $this->bitrix->call('batch', ['halt' => 0, 'cmd' => $cmd]);
            foreach ($body['result']['result'] ?? [] as $rows) {
                foreach ((array) $rows as $row) {
                    $this->section($row);
                }
            }
        }

        /* События: календарь компании, потом каждый сотрудник. */
        $owners = [['company_calendar', '']];
        foreach (array_keys($this->users) as $bid) {
            $owners[] = ['user', $bid];
        }
        $done = 0;
        foreach ($owners as [$type, $owner]) {
            $user = $type === 'user' ? ($this->users[(int) $owner] ?? null) : null;
            try {
                $this->ranges($type, $owner, $user, [[$this->from, $this->to]]);
            } catch (Throwable $error) {
                $this->report['errors'][] = "{$type} {$owner}: ".$error->getMessage();
            }
            $done++;
            $this->report['users'] = $done - 1;
            $this->progress && ($this->progress)($done, count($owners));
        }

        return $this->report;
    }

    /**
     * События владельца по периодам. Большой календарь Битрикс за все годы
     * не отдаёт (INTERNAL_SERVER_ERROR) — делим период пополам, до года.
     * Периоды — от ранних к поздним: серия повторов берёт начало из первого.
     */
    private function ranges(string $type, string|int $owner, ?int $user, array $ranges): void
    {
        foreach ($ranges as [$from, $to]) {
            try {
                $rows = (array) ($this->bitrix->call('calendar.event.get', ['type' => $type, 'ownerId' => $owner, 'from' => $from, 'to' => $to])['result'] ?? []);
            } catch (Throwable $error) {
                $a = CarbonImmutable::parse($from);
                $b = CarbonImmutable::parse($to);
                if ($a->diffInDays($b) < 300) {
                    throw $error;
                }
                $mid = $a->addDays(intdiv((int) $a->diffInDays($b), 2));
                $this->ranges($type, $owner, $user, [[$from, $mid->format('Y-m-d')], [$mid->addDay()->format('Y-m-d'), $to]]);

                continue;
            }
            $this->report['rows'] += count($rows);
            $this->owner($rows, $user);
            unset($rows);
        }
    }

    private function call(string $method, array $params): array
    {
        try {
            return (array) ($this->bitrix->call($method, $params)['result'] ?? []);
        } catch (Throwable $error) {
            $this->report['errors'][] = $method.' '.json_encode($params, JSON_UNESCAPED_UNICODE).': '.$error->getMessage();

            return [];
        }
    }

    private function section(array $row): void
    {
        $ext = 'S'.$row['ID'];
        if (isset($this->sections[$ext])) {
            $this->report['sections_kept']++;

            return;
        }
        $type = match ($row['CAL_TYPE'] ?? '') {
            'company_calendar' => 'company',
            'user' => 'user',
            default => null,
        };
        $owner = $type === 'user' ? ($this->users[(int) $row['OWNER_ID']] ?? null) : null;
        if (! $type || ($type === 'user' && ! $owner)) {
            return;
        }
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($row['COLOR'] ?? '')) ? strtolower($row['COLOR']) : '#3b82f6';
        $id = DB::table('calendar_sections')->insertGetId([
            'type' => $type, 'owner_id' => $owner, 'title' => mb_substr(trim((string) $row['NAME']) ?: 'Календарь', 0, 160), 'color' => $color,
            'created_by' => $this->users[(int) ($row['CREATED_BY'] ?? 0)] ?? null, 'external_id' => $ext, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->sections[$ext] = (int) $id;
        $this->report['sections']++;
    }

    /** События одного владельца: повторы склеиваем по ID, копии встреч — по PARENT_ID. */
    private function owner(array $rows, ?int $ownerUser): void
    {
        $byId = [];
        foreach ($rows as $row) {
            if (($row['DELETED'] ?? 'N') === 'Y' || ($row['ACTIVE'] ?? 'Y') === 'N') {
                continue;
            }
            $id = (string) $row['ID'];
            $start = $this->start($row);
            /* Повтор: оставляем самый ранний — это начало серии. */
            if (! isset($byId[$id]) || ($start && $start < $byId[$id][1])) {
                $byId[$id] = [$row, $start];
            }
        }
        $batch = [];
        foreach ($byId as [$row]) {
            $parent = (string) ($row['PARENT_ID'] ?: $row['ID']);
            $host = (string) $row['ID'] === $parent;
            if (isset($this->events[$parent])) {
                [$eventId, $fromHost] = $this->events[$parent];
                if ($host && ! $fromHost && ($section = $this->sectionFor($row, $ownerUser))) {
                    /* Раньше пришла копия участника — теперь запись организатора: её календарь. */
                    DB::table('calendar_events')->where('id', $eventId)->update(['section_id' => $section]);
                    $this->events[$parent] = [$eventId, true];
                }
                $this->report['kept']++;

                continue;
            }
            $batch[] = [$row, $parent, $host, $ownerUser];
            if (count($batch) >= 200) {
                $this->insert($batch);
                $batch = [];
            }
        }
        if ($batch) {
            $this->insert($batch);
        }
    }

    private function insert(array $batch): void
    {
        DB::transaction(function () use ($batch) {
            foreach ($batch as [$row, $parent, $host, $ownerUser]) {
                if (isset($this->events[$parent])) {
                    continue;
                }
                $section = $this->sectionFor($row, $ownerUser);
                $data = $section ? $this->event($row) : null;
                if (! $data) {
                    $this->report['skipped']++;

                    continue;
                }
                $data['section_id'] = $section;
                $data['external_id'] = 'E'.$parent;
                $data['created_at'] = $this->stamp($row['DATE_CREATE'] ?? null) ?? now();
                $data['updated_at'] = $this->stamp($row['TIMESTAMP_X'] ?? null) ?? now();
                $id = (int) DB::table('calendar_events')->insertGetId($data);
                $this->events[$parent] = [$id, $host];
                $this->report['events']++;
                if ($data['rrule']) {
                    $this->report['recurring']++;
                }
                if ($data['deal_id'] || $data['lead_id'] || $data['contact_id'] || $data['company_id']) {
                    $this->report['crm']++;
                }
                $people = [];
                foreach ((array) ($row['ATTENDEE_LIST'] ?? []) as $one) {
                    $user = $this->users[(int) ($one['id'] ?? 0)] ?? null;
                    if ($user) {
                        $people[$user] = ['event_id' => $id, 'user_id' => $user, 'status' => self::STATUS[$one['status'] ?? 'Q'] ?? 'pending', 'answered_at' => null];
                    }
                }
                if ($data['organizer_id'] && ! isset($people[$data['organizer_id']])) {
                    $people[$data['organizer_id']] = ['event_id' => $id, 'user_id' => $data['organizer_id'], 'status' => 'host', 'answered_at' => null];
                } elseif ($data['organizer_id']) {
                    $people[$data['organizer_id']]['status'] = 'host';
                }
                if ($people) {
                    DB::table('calendar_attendees')->insertOrIgnore(array_values($people));
                    $this->report['attendees'] += count($people);
                }
            }
        });
    }

    private function sectionFor(array $row, ?int $ownerUser): ?int
    {
        $section = $this->sections['S'.($row['SECTION_ID'] ?? $row['SECT_ID'] ?? 0)] ?? null;
        if ($section) {
            return $section;
        }
        $owner = ($row['CAL_TYPE'] ?? '') === 'user' ? ($this->users[(int) ($row['OWNER_ID'] ?? 0)] ?? $ownerUser) : $ownerUser;
        if (! $owner) {
            return null;
        }

        return $this->personal[$owner] ??= (int) Calendar::personal(User::query()->findOrFail($owner))->id;
    }

    /** Строка calendar_events из записи Битрикса; null — без дат. */
    private function event(array $row): ?array
    {
        $allDay = ($row['DT_SKIP_TIME'] ?? 'N') === 'Y';
        $start = $this->start($row);
        $end = $this->end($row, $allDay);
        if (! $start || ! $end) {
            return null;
        }
        if ($end < $start) {
            $end = $start;
        }
        $rrule = $this->rule($row['RRULE'] ?? null);
        $exdates = $rrule ? $this->exdates((string) ($row['EXDATE'] ?? '')) : [];
        $host = (int) ($row['IS_MEETING'] ?? false) ? (int) ($row['MEETING_HOST'] ?? 0) : 0;
        $organizer = $this->users[$host ?: (int) ($row['CREATED_BY'] ?? 0)] ?? null;
        $links = ['deal_id' => null, 'lead_id' => null, 'contact_id' => null, 'company_id' => null];
        foreach ((array) ($row['UF_CRM_CAL_EVENT'] ?? []) as $code) {
            if (preg_match('/^(D|L|C|CO)_(\d+)$/', (string) $code, $m)) {
                $key = ['D' => 'deal_id', 'L' => 'lead_id', 'C' => 'contact_id', 'CO' => 'company_id'][$m[1]];
                $links[$key] ??= $this->crm[$m[1]][$m[2]] ?? null;
            }
        }
        $location = trim((string) ($row['LOCATION'] ?? ''));
        if (preg_match('/^(ECMR|calendar)_\d+/i', $location)) {
            $location = 'Переговорная';
        }
        $importance = in_array($row['IMPORTANCE'] ?? '', ['low', 'normal', 'high'], true) ? $row['IMPORTANCE'] : 'normal';
        $data = [
            'title' => mb_substr(trim(html_entity_decode((string) ($row['NAME'] ?? ''), ENT_QUOTES)) ?: 'Без названия', 0, 255),
            'description' => ImportCrm::comments($row['DESCRIPTION'] ?? null),
            'location' => $location !== '' ? mb_substr($location, 0, 255) : null,
            'starts_at' => $start->format('Y-m-d H:i:s'),
            'ends_at' => $end->format('Y-m-d H:i:s'),
            'all_day' => $allDay,
            'rrule' => $rrule ? json_encode($rrule) : null,
            'exdates' => $exdates ? json_encode($exdates) : null,
            'repeat_until' => null,
            'private' => in_array($row['PRIVATE_EVENT'] ?? '', ['Y', '1', 1, true], true),
            'importance' => $importance,
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($row['COLOR'] ?? '')) ? strtolower($row['COLOR']) : null,
            'organizer_id' => $organizer,
        ] + $links;
        if ($rrule) {
            $model = new \App\Models\CalendarEvent(['starts_at' => $start, 'ends_at' => $end, 'all_day' => $allDay]);
            $model->rrule = $rrule;
            $data['repeat_until'] = Calendar::repeatUntil($model)?->format('Y-m-d H:i:s');
        }

        return $data;
    }

    /** Начало в UTC; у «весь день» — дата полночью UTC. */
    private function start(array $row): ?CarbonImmutable
    {
        return $this->moment((string) ($row['DATE_FROM'] ?? ''), (string) ($row['TZ_FROM'] ?? ''), ($row['DT_SKIP_TIME'] ?? 'N') === 'Y');
    }

    private function end(array $row, bool $allDay): ?CarbonImmutable
    {
        return $this->moment((string) ($row['DATE_TO'] ?? ''), (string) ($row['TZ_TO'] ?: $row['TZ_FROM'] ?? ''), $allDay);
    }

    private function moment(string $value, string $tz, bool $allDay): ?CarbonImmutable
    {
        if (! preg_match('/^(\d{2})\.(\d{2})\.(\d{4})(?:\s+(\d{2}):(\d{2})(?::(\d{2}))?)?/', trim($value), $m)) {
            return null;
        }
        if ($allDay) {
            return CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1], 0, 0, 0, 'UTC');
        }
        try {
            $zone = new \DateTimeZone($tz !== '' ? $tz : Calendar::tz());
        } catch (Throwable) {
            $zone = new \DateTimeZone(Calendar::tz());
        }

        return CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0), $zone)->utc();
    }

    /** RRULE Битрикса (массив или строка «FREQ=WEEKLY;BYDAY=MO,WE;UNTIL=…») → наше правило. */
    private function rule(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return null;
            }
            $parts = [];
            foreach (explode(';', $raw) as $pair) {
                [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
                $parts[strtoupper(trim($k))] = trim($v);
            }
            $raw = $parts;
        }
        if (! is_array($raw) || empty($raw['FREQ'])) {
            return null;
        }
        $freq = ['DAILY' => 'daily', 'WEEKLY' => 'weekly', 'MONTHLY' => 'monthly', 'YEARLY' => 'yearly'][strtoupper((string) $raw['FREQ'])] ?? null;
        if (! $freq) {
            return null;
        }
        $rule = ['freq' => $freq, 'interval' => max(1, (int) ($raw['INTERVAL'] ?? 1))];
        if ($freq === 'weekly' && ! empty($raw['BYDAY'])) {
            $days = is_array($raw['BYDAY']) ? array_values($raw['BYDAY']) : explode(',', (string) $raw['BYDAY']);
            $days = array_values(array_intersect(self::DAYS, array_map(fn ($d) => strtoupper(trim((string) $d)), $days)));
            if ($days) {
                $rule['byday'] = $days;
            }
        }
        if (! empty($raw['COUNT']) && (int) $raw['COUNT'] > 0) {
            $rule['count'] = min(1000, (int) $raw['COUNT']);
        } elseif (! empty($raw['UNTIL']) && preg_match('/^(\d{2})\.(\d{2})\.(\d{4})/', (string) $raw['UNTIL'], $m) && (int) $m[3] < 2038) {
            $rule['until'] = "{$m[3]}-{$m[2]}-{$m[1]}";
        }

        return $rule;
    }

    private function exdates(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[;,]/', $raw) as $one) {
            if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})/', trim($one), $m)) {
                $out[] = "{$m[3]}-{$m[2]}-{$m[1]}";
            }
        }

        return array_values(array_unique($out));
    }

    private function stamp(?string $value): ?string
    {
        if (! $value || ! preg_match('/^(\d{2})\.(\d{2})\.(\d{4})\s+(\d{2}):(\d{2})(?::(\d{2}))?/', $value, $m)) {
            return null;
        }

        return CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1], (int) $m[4], (int) $m[5], (int) ($m[6] ?? 0), Calendar::tz())->utc()->format('Y-m-d H:i:s');
    }
}
