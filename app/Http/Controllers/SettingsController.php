<?php

namespace App\Http\Controllers;

use App\Support\Access;
use App\Support\Realtime;
use App\Support\Settings;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Общие настройки портала (вкладки «Общие», «Почта», «GIF» в разделе
 * «Настройки»): только владелец и администраторы. Хранение — App\Support\Settings.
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
            'portal.name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'portal.timezone' => ['sometimes', 'nullable', 'string', Rule::in(DateTimeZone::listIdentifiers())],
            'timeman.start' => ['sometimes', 'nullable', 'date_format:H:i'],
            'timeman.hours' => ['sometimes', 'nullable', 'numeric', 'min:1', 'max:24'],
            'timeman.late_after' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:240'],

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
            'portal.timezone.in' => 'Неизвестный часовой пояс',
            'timeman.start.date_format' => 'Начало дня — ЧЧ:ММ',
        ]);

        /* Ключи с точкой приходят вложенными: portal.name → ['portal' => ['name' => …]]. */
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
        unset($flat['portal.logo']);
        if (($flat['mail.enabled'] ?? false) === true) {
            $host = array_key_exists('mail.host', $flat) ? $flat['mail.host'] : config('mail.mailers.smtp.host');
            abort_if(! $host || $host === '127.0.0.1', 422, 'Укажите SMTP-сервер, чтобы включить отправку');
        }

        Settings::put($flat, $me->id);
        $this->changed();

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

    public function uploadLogo(Request $request): JsonResponse
    {
        $me = $this->guard($request);
        $request->validate(['logo' => ['required', 'file', 'mimetypes:image/png,image/jpeg,image/webp', 'max:2048']], [
            'logo.mimetypes' => 'Логотип — картинка PNG, JPEG или WebP',
            'logo.max' => 'Логотип до 2 МБ',
        ]);
        $file = $request->file('logo');
        $path = 'portal/logo-'.Str::lower(Str::random(10)).'.'.($file->extension() ?: 'png');
        Storage::disk('local')->putFileAs('', $file, $path);
        $old = config('portal.logo');
        Settings::put(['portal.logo' => $path], $me->id);
        if ($old && $old !== $path) {
            Storage::disk('local')->delete($old);
        }
        $this->changed();

        return response()->json(['data' => $this->state()]);
    }

    public function deleteLogo(Request $request): JsonResponse
    {
        $me = $this->guard($request);
        $old = config('portal.logo');
        Settings::put(['portal.logo' => null], $me->id);
        if ($old) {
            Storage::disk('local')->delete($old);
        }
        $this->changed();

        return response()->json(['data' => $this->state()]);
    }

    /** Логотип — без входа: он нужен и на экране входа. */
    public function logo(string $version): Response
    {
        $path = (string) config('portal.logo');
        abort_unless($path !== '' && basename($path, '.'.pathinfo($path, PATHINFO_EXTENSION)) === 'logo-'.$version && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Название и логотип для шапки, входа и заголовка вкладки. */
    public static function brand(): array
    {
        $logo = (string) config('portal.logo');

        return [
            'name' => (string) config('portal.name', 'Korzilla CRM'),
            'logo' => $logo !== '' ? 'portal/logo/'.Str::after(pathinfo($logo, PATHINFO_FILENAME), 'logo-') : null,
        ];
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
        return [
            'values' => Settings::current(),
            'brand' => self::brand(),
            'timezones' => DateTimeZone::listIdentifiers(),
        ];
    }

    /** Всем открытым порталам: перечитать название и логотип. */
    private function changed(): void
    {
        try {
            Realtime::emit(\App\Models\User::query()->where('is_active', true)->pluck('id'), 'portal', [], false);
        } catch (Throwable) {
            /* без real-time обновится при следующем входе */
        }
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
