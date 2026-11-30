<?php

namespace App\Support\Telephony\Drivers;

use App\Models\Call;
use App\Models\User;
use App\Support\Telephony\CallEvent;
use App\Support\Telephony\Driver;
use App\Support\Telephony\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Универсальный драйвер: своя АТС (Asterisk, FreeSWITCH, 3CX и т. п.)
 * шлёт события в простом JSON, формат — docs/telephony.md:
 *   {"event": "start|answer|end|record", "call_id": "…", "direction": "in|out",
 *    "phone": "+79171234567", "line": "78007003135", "ext": "44",
 *    "at": "2026-11-30T12:00:00+03:00", "duration": 35,
 *    "status": "answered|missed", "record_url": "https://…"}
 * Секрет — заголовок X-Telephony-Secret (или ?secret=).
 * Звонок из портала — POST на TELEPHONY_GENERIC_CALL_URL
 * {"ext": "44", "phone": "+79171234567", "line": "…"} с тем же заголовком.
 */
class GenericDriver implements Driver
{
    public function title(): string
    {
        return 'Своя АТС (общий формат)';
    }

    public function ready(): bool
    {
        return (string) config('telephony.generic.call_url') !== '' && (string) config('telephony.webhook_secret') !== '';
    }

    public function verify(Request $request): bool
    {
        $secret = (string) config('telephony.webhook_secret');
        $given = (string) ($request->header('X-Telephony-Secret') ?: $request->query('secret', ''));

        return $secret !== '' && $given !== '' && hash_equals($secret, $given);
    }

    public function parse(Request $request): array
    {
        $rows = $request->isJson() && array_is_list($request->json()->all()) ? $request->json()->all() : [$request->all()];
        $out = [];
        foreach ($rows as $row) {
            $kind = (string) ($row['event'] ?? '');
            $id = trim((string) ($row['call_id'] ?? ''));
            if (! in_array($kind, ['start', 'answer', 'end', 'record'], true) || $id === '') {
                continue;
            }
            $direction = in_array($row['direction'] ?? null, ['in', 'out'], true) ? $row['direction'] : null;
            $status = in_array($row['status'] ?? null, ['answered', 'missed'], true) ? $row['status'] : null;
            $out[] = new CallEvent(
                kind: $kind,
                externalId: mb_substr($id, 0, 120),
                direction: $direction,
                phone: isset($row['phone']) ? (string) $row['phone'] : null,
                line: isset($row['line']) ? (string) $row['line'] : null,
                ext: isset($row['ext']) && $row['ext'] !== '' ? (string) $row['ext'] : null,
                at: self::time($row['at'] ?? null),
                duration: isset($row['duration']) ? max(0, (int) $row['duration']) : null,
                status: $status,
                recordUrl: isset($row['record_url']) && preg_match('~^https?://~i', (string) $row['record_url']) ? (string) $row['record_url'] : null,
                reason: isset($row['reason']) ? mb_substr((string) $row['reason'], 0, 120) : null,
            );
        }

        return $out;
    }

    public function call(User $user, string $phone, ?string $line = null): array
    {
        if (! $this->ready()) {
            throw new RuntimeException('Телефония не подключена: нет адреса АТС (TELEPHONY_GENERIC_CALL_URL) или секрета в .env');
        }
        if (! $user->phone_ext) {
            throw new RuntimeException('У вас не задан внутренний номер — его ставит администратор в «Настройках», вкладка «Телефония»');
        }
        $response = Http::timeout(10)->withHeaders(['X-Telephony-Secret' => (string) config('telephony.webhook_secret')])
            ->post((string) config('telephony.generic.call_url'), ['ext' => $user->phone_ext, 'phone' => Phone::dial($phone), 'line' => $line]);
        if (! $response->successful()) {
            throw new RuntimeException('АТС не приняла звонок (HTTP '.$response->status().')');
        }

        return array_filter(['id' => (string) ($response->json('call_id') ?? '')]);
    }

    public function record(Call $call): ?string
    {
        return $call->record_url;
    }

    public static function time(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return is_numeric($value)
                ? CarbonImmutable::createFromTimestamp((int) ((float) $value > 1e11 ? $value / 1000 : $value))
                : CarbonImmutable::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }
}
