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
 * «Виртуальная АТС» Ростелекома (домены вида 123456.17.rt.ru), услуга
 * «Интеграционный API». По документации ВАТС (cloudpbx.rt.ru/help,
 * «Интеграционный API: общие принципы»):
 *
 * - запросы в обе стороны — POST JSON с заголовками X-Client-ID (код
 *   идентификации) и X-Client-Sign = sha256hex(код + тело JSON + ключ подписи);
 * - ВАТС шлёт события на «Адрес внешней системы» + имя метода:
 *   …/hook/rostelecom/call_events — состояние звонка (session_id, type
 *   incoming|outbound|internal, state new|calling|connected|disconnected|end,
 *   from_number, request_number, from_pin, request_pin, is_record, timestamp
 *   по Москве), …/hook/rostelecom/get_number_info — кому направить
 *   входящий (отвечаем PIN ответственного и имя клиента);
 * - звонок из портала — call_back {request_number, from_pin},
 *   запись — get_record {session_id} → разовая ссылка url.
 *
 * Ключи — TELEPHONY_RT_CLIENT_ID и TELEPHONY_RT_SIGN_KEY в .env.
 */
class RostelecomDriver implements Driver
{
    public function title(): string
    {
        return 'Ростелеком — Виртуальная АТС';
    }

    public function ready(): bool
    {
        return (string) config('telephony.rostelecom.client_id') !== '' && (string) config('telephony.rostelecom.sign_key') !== '';
    }

    public function sign(string $body): string
    {
        return hash('sha256', config('telephony.rostelecom.client_id').$body.config('telephony.rostelecom.sign_key'));
    }

    public function verify(Request $request): bool
    {
        if (! $this->ready()) {
            return false;
        }
        $id = (string) $request->header('X-Client-ID');
        $sign = strtolower((string) $request->header('X-Client-Sign'));

        return hash_equals((string) config('telephony.rostelecom.client_id'), $id) && $sign !== '' && hash_equals($this->sign($request->getContent()), $sign);
    }

    public function parse(Request $request): array
    {
        $method = (string) $request->route('method', 'call_events');
        if ($method !== 'call_events') {
            return [];
        }
        $row = $request->json()->all();
        $id = trim((string) ($row['session_id'] ?? ''));
        $direction = ['incoming' => 'in', 'outbound' => 'out'][$row['type'] ?? ''] ?? null;
        $kind = ['new' => 'start', 'calling' => 'start', 'connected' => 'answer', 'end' => 'end'][$row['state'] ?? ''] ?? null;
        /* Внутренние звонки сотрудников между собой в журнал клиентов не пишем. */
        if ($id === '' || ! $direction || ! $kind) {
            return [];
        }
        $from = self::number($row['from_number'] ?? null);
        $to = self::number($row['request_number'] ?? null);
        $in = $direction === 'in';
        $ext = trim((string) ($in ? ($row['request_pin'] ?? '') : ($row['from_pin'] ?? '')));

        return [new CallEvent(
            kind: $kind,
            externalId: mb_substr($id, 0, 120),
            direction: $direction,
            phone: $in ? $from : $to,
            line: $in ? $to : null,
            ext: $ext !== '' ? $ext : null,
            at: self::time($row['timestamp'] ?? null),
            recordId: $kind === 'end' && ($row['is_record'] ?? '') === 'true' ? $id : null,
            reason: isset($row['disconnect_reason']) && $row['disconnect_reason'] !== '' ? mb_substr((string) $row['disconnect_reason'], 0, 120) : null,
        )];
    }

    public function call(User $user, string $phone, ?string $line = null): array
    {
        if (! $user->phone_ext) {
            throw new RuntimeException('У вас не задан внутренний номер ВАТС — его ставит администратор в «Настройках», вкладка «Телефония»');
        }
        $out = $this->api('call_back', ['request_number' => Phone::dial($phone), 'from_pin' => (string) $user->phone_ext]);

        return array_filter(['id' => (string) ($out['session_id'] ?? '')]);
    }

    public function record(Call $call): ?string
    {
        if (! $call->record_id) {
            return $call->record_url;
        }
        $out = $this->api('get_record', ['session_id' => $call->record_id, 'ip_adress' => request()?->ip()]);

        return isset($out['url']) ? (string) $out['url'] : null;
    }

    /** Метод API ВАТС. Ошибка — RuntimeException с текстом для людей. */
    public function api(string $method, array $data): array
    {
        if (! $this->ready()) {
            throw new RuntimeException('Телефония не подключена: нет ключей API Виртуальной АТС Ростелекома (TELEPHONY_RT_CLIENT_ID, TELEPHONY_RT_SIGN_KEY в .env)');
        }
        $body = json_encode(array_filter($data, fn ($v) => $v !== null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $response = Http::timeout(15)->withHeaders([
                'X-Client-ID' => (string) config('telephony.rostelecom.client_id'),
                'X-Client-Sign' => $this->sign($body),
            ])->withBody($body, 'application/json')->post(rtrim((string) config('telephony.rostelecom.api_url'), '/').'/'.$method);
        } catch (\Throwable) {
            throw new RuntimeException('Виртуальная АТС не отвечает');
        }
        $json = $response->json() ?? [];
        if (! $response->successful() || (int) ($json['result'] ?? -1) !== 0) {
            throw new RuntimeException('Виртуальная АТС: '.($json['resultMessage'] ?? 'ошибка HTTP '.$response->status()));
        }

        return $json;
    }

    /** «sip:79171234567@1.2.3.4» → «79171234567». */
    public static function number(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $value = preg_replace('/^sips?:/i', '', $value);

        return explode('@', $value)[0];
    }

    public static function time(mixed $value): ?CarbonImmutable
    {
        if (! $value) {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value, 'Europe/Moscow')->utc();
        } catch (\Throwable) {
            return null;
        }
    }
}
