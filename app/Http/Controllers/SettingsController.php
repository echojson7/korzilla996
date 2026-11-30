<?php

namespace App\Http\Controllers;

use App\Support\Access;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Настройки портала (вкладки «Почта» и «GIF» в разделе «Настройки»):
 * только владелец и администраторы. Хранение — App\Support\Settings.
 */
class SettingsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->guard($request);

        return response()->json(['data' => $this->state()]);
    }

    public function update(Request $request): JsonResponse
    {
        $me = $this->guard($request);
        $data = $request->validate([
            'mail.enabled' => ['sometimes', 'boolean'],
            'mail.host' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'mail.port' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
            'mail.encryption' => ['sometimes', 'nullable', 'in:ssl,tls,none'],
            'mail.username' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mail.password' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mail.from_address' => ['sometimes', 'nullable', 'email:rfc', 'max:255'],
            'mail.from_name' => ['sometimes', 'nullable', 'string', 'max:120'],

            'gifs.provider' => ['sometimes', 'nullable', 'in:klipy,giphy'],
            'gifs.klipy_key' => ['sometimes', 'nullable', 'string', 'max:255'],
            'gifs.giphy_key' => ['sometimes', 'nullable', 'string', 'max:255'],
            'gifs.locale' => ['sometimes', 'nullable', 'string', 'max:10', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
            'gifs.rating' => ['sometimes', 'nullable', 'in:g,pg,pg-13,r'],

            'clear' => ['sometimes', 'array'], 'clear.*' => ['string', Rule::in(['mail.password', 'gifs.klipy_key', 'gifs.giphy_key'])],
        ], [
            'mail.host.regex' => 'Сервер — имя или адрес, например smtp.yandex.ru',
            'mail.from_address.email' => 'Адрес отправителя — почта, например crm@company.ru',
        ]);

        /* Ключи с точкой приходят вложенными: mail.host → ['mail' => ['host' => …]]. */
        $flat = [];
        foreach (array_keys(Settings::fields()) as $key) {
            if (\Illuminate\Support\Arr::has($data, $key)) {
                $value = \Illuminate\Support\Arr::get($data, $key);
                $flat[$key] = is_string($value) ? trim($value) : $value;
                if ($flat[$key] === '' && ! (Settings::fields()[$key][2] ?? false)) {
                    $flat[$key] = null;
                }
            }
        }
        foreach ($data['clear'] ?? [] as $key) {
            $flat[$key] = null;
        }
        if (($flat['mail.enabled'] ?? false) === true) {
            $host = array_key_exists('mail.host', $flat) ? $flat['mail.host'] : config('mail.mailers.smtp.host');
            abort_if(! $host || $host === '127.0.0.1', 422, 'Укажите SMTP-сервер, чтобы включить отправку');
        }

        Settings::put($flat, $me->id);

        return response()->json(['data' => $this->state()]);
    }

    /** Тестовое письмо: по сохранённым настройкам или по тем, что сейчас в форме. */
    public function testMail(Request $request): JsonResponse
    {
        $me = $this->guard($request);
        $data = $request->validate([
            'to' => ['required', 'email:rfc'],
            'host' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'encryption' => ['nullable', 'in:ssl,tls,none'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'from_address' => ['nullable', 'email:rfc'],
            'from_name' => ['nullable', 'string', 'max:120'],
        ]);
        $override = array_filter($data, fn ($v) => $v !== null && $v !== '');
        unset($override['to']);
        $host = $override['host'] ?? config('mail.mailers.smtp.host');
        abort_if(! $host, 422, 'Укажите SMTP-сервер');
        abort_if(! ($override['from_address'] ?? config('mail.from.address')), 422, 'Укажите адрес отправителя');

        try {
            $name = (string) config('portal.name');
            Settings::mailer($override)->raw(
                "Это проверочное письмо из портала «{$name}».\n\nЕсли вы его видите — почта настроена, документы клиентам будут уходить.\n\nОтправил: {$me->name}",
                fn ($mail) => $mail->to($data['to'])->subject("Проверка почты — {$name}"),
            );
        } catch (Throwable $e) {
            return response()->json(['message' => 'Письмо не ушло: '.self::reason($e)], 422);
        }

        return response()->json(['data' => ['sent' => true]]);
    }

    /** Название портала (PORTAL_NAME в .env) для шапки, входа и заголовка вкладки. */
    public static function brand(): array
    {
        return ['name' => (string) config('portal.name', 'Korzilla CRM')];
    }

    /* ---------- Внутреннее ---------- */

    private function guard(Request $request): \App\Models\User
    {
        $me = $request->user();
        abort_unless($me && Access::isManager($me), 403, 'Настройки портала — только для владельца и администраторов');

        return $me;
    }

    private function state(): array
    {
        return ['values' => Settings::current()];
    }

    /** Понятная причина ошибки SMTP. */
    private static function reason(Throwable $e): string
    {
        $text = $e->getMessage();
        $code = method_exists($e, 'getCode') ? (int) $e->getCode() : 0;

        return match (true) {
            str_contains($text, 'Connection could not be established') || str_contains($text, 'Unable to connect') => 'не удалось подключиться к серверу. Проверьте адрес, порт и шифрование.',
            str_contains($text, 'timed out') || str_contains($text, 'Timed out') => 'сервер не ответил вовремя. Проверьте адрес и порт.',
            $code === 535 || str_contains($text, 'authenticat') || str_contains($text, 'Authentication') => 'сервер не принял логин или пароль. Для Яндекса и Mail.ru нужен пароль приложения.',
            str_contains($text, 'STARTTLS') || str_contains($text, 'TLS') || str_contains($text, 'SSL') || str_contains($text, 'certificate') => 'не получилось установить шифрование. Попробуйте SSL на порту 465 или STARTTLS на 587.',
            default => Str::limit($text, 300),
        };
    }
}
