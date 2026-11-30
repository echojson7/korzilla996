<?php

namespace App\Support;

use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Настройки портала из интерфейса (раздел «Настройки», владелец и
 * администраторы) — как в Битрикс24, без правки .env.
 *
 * Каждая настройка — ключ в таблице settings и путь в config. Чего нет в
 * таблице, берётся из .env (config как есть), поэтому старые значения
 * продолжают работать. apply() кладёт сохранённое поверх config: в вебе —
 * на каждый запрос (ApplySettings, Octane клонирует config на запрос),
 * в консоли — один раз при загрузке (AppServiceProvider).
 *
 * Секреты (пароль SMTP, ключи GIF) хранятся зашифрованными APP_KEY и
 * наружу не отдаются: API говорит только «задан / нет».
 */
class Settings
{
    private const CACHE = 'portal:settings:v1';

    /**
     * Ключ => [путь в config, тип, секрет?]. Типы: string, int, float, bool.
     *
     * @return array<string, array{0: string, 1: string, 2?: bool}>
     */
    public static function fields(): array
    {
        return [
            'portal.name' => ['portal.name', 'string'],
            'portal.logo' => ['portal.logo', 'string'],
            'portal.timezone' => ['portal.timezone', 'string'],
            'timeman.start' => ['portal.timeman.start', 'string'],
            'timeman.hours' => ['portal.timeman.hours', 'float'],
            'timeman.late_after' => ['portal.timeman.late_after', 'int'],

            'mail.enabled' => ['portal.mail.enabled', 'bool'],
            'mail.host' => ['mail.mailers.smtp.host', 'string'],
            'mail.port' => ['mail.mailers.smtp.port', 'int'],
            'mail.encryption' => ['portal.mail.encryption', 'string'],
            'mail.username' => ['mail.mailers.smtp.username', 'string'],
            'mail.password' => ['mail.mailers.smtp.password', 'string', true],
            'mail.from_address' => ['mail.from.address', 'string'],
            'mail.from_name' => ['mail.from.name', 'string'],

            'gifs.provider' => ['services.gifs.provider', 'string'],
            'gifs.klipy_key' => ['services.gifs.klipy_key', 'string', true],
            'gifs.giphy_key' => ['services.gifs.giphy_key', 'string', true],
            'gifs.locale' => ['services.gifs.locale', 'string'],
            'gifs.rating' => ['services.gifs.rating', 'string'],
        ];
    }

    /** Сохранённое в таблице (секреты уже расшифрованы). */
    public static function stored(): array
    {
        $read = function (): array {
            try {
                return DB::table('settings')->pluck('value', 'key')->all();
            } catch (Throwable) {
                return []; // таблицы ещё нет (до migrate)
            }
        };
        $rows = app()->runningInConsole() ? $read() : Cache::rememberForever(self::CACHE, $read);
        $fields = self::fields();
        $out = [];
        foreach ($rows as $key => $value) {
            if (! isset($fields[$key]) || $value === null) {
                continue;
            }
            if ($fields[$key][2] ?? false) {
                try {
                    $value = Crypt::decryptString($value);
                } catch (Throwable) {
                    continue; // APP_KEY сменили — секрет потерян, вводить заново
                }
            }
            $out[$key] = self::cast($value, $fields[$key][1]);
        }

        return $out;
    }

    /** Положить сохранённое поверх config (и вывести то, что из него следует). */
    public static function apply(): void
    {
        $fields = self::fields();
        $stored = self::stored();
        $set = [];
        foreach ($stored as $key => $value) {
            $set[$fields[$key][0]] = $value;
        }
        config($set);

        if (array_key_exists('mail.enabled', $stored)) {
            config(['mail.default' => $stored['mail.enabled'] ? 'smtp' : 'log']);
        }
        if (array_key_exists('mail.encryption', $stored) || array_key_exists('mail.port', $stored)) {
            config(['mail.mailers.smtp' => self::smtp(config('mail.mailers.smtp'))]);
        }
    }

    /** Значение для формы: секреты — только «задан ли». */
    public static function current(): array
    {
        $stored = self::stored();
        $out = [];
        foreach (self::fields() as $key => [$path, $type]) {
            $secret = self::fields()[$key][2] ?? false;
            $value = config($path);
            $out[$key] = $secret ? ['set' => trim((string) $value) !== '', 'source' => array_key_exists($key, $stored) ? 'portal' : (trim((string) $value) !== '' ? 'env' : null)] : $value;
        }
        $out['mail.enabled'] = self::mailReady();
        $out['mail.encryption'] = self::encryption();

        return $out;
    }

    /**
     * Записать. $values — ключ => значение; null — убрать (вернуть .env).
     * Пустая строка у секрета — «не менять».
     */
    public static function put(array $values, ?int $by): void
    {
        $fields = self::fields();
        DB::transaction(function () use ($values, $fields, $by) {
            foreach ($values as $key => $value) {
                if (! isset($fields[$key])) {
                    continue;
                }
                $secret = $fields[$key][2] ?? false;
                if ($secret && $value === '') {
                    continue;
                }
                if ($value === null) {
                    DB::table('settings')->where('key', $key)->delete();

                    continue;
                }
                $text = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
                DB::table('settings')->updateOrInsert(['key' => $key], [
                    'value' => $secret ? Crypt::encryptString($text) : $text,
                    'updated_by' => $by,
                    'updated_at' => now(),
                ]);
            }
        });
        Cache::forget(self::CACHE);
        self::apply();
    }

    /* ---------- Почта ---------- */

    /** Почта уходит по-настоящему (не в журнал). */
    public static function mailReady(): bool
    {
        return config('mail.default') === 'smtp' && trim((string) config('mail.mailers.smtp.host')) !== '';
    }

    /** ssl | tls | none — как в формах почтовых программ. */
    public static function encryption(): string
    {
        $want = (string) config('portal.mail.encryption', '');
        if (in_array($want, ['ssl', 'tls', 'none'], true)) {
            return $want;
        }
        $scheme = (string) config('mail.mailers.smtp.scheme');

        return $scheme === 'smtps' || (int) config('mail.mailers.smtp.port') === 465 ? 'ssl' : 'tls';
    }

    /** Настройки транспорта Symfony по выбранному шифрованию. */
    private static function smtp(array $config): array
    {
        $mode = self::encryption();
        $config['scheme'] = $mode === 'ssl' ? 'smtps' : 'smtp';
        unset($config['require_tls'], $config['auto_tls']);
        if ($mode === 'tls') {
            $config['require_tls'] = true; // STARTTLS обязателен
        } elseif ($mode === 'none') {
            $config['auto_tls'] = false;
        }
        $config['timeout'] ??= 20;

        return $config;
    }

    /**
     * Почтовый ящик портала. Собирается заново на каждый вызов: менеджер
     * почты в воркере Octane живёт между запросами и держит старый транспорт.
     *
     * @param  array  $override  поля формы для «Проверить» до сохранения
     */
    public static function mailer(array $override = []): Mailer
    {
        $config = self::smtp(array_merge(config('mail.mailers.smtp'), array_filter([
            'host' => $override['host'] ?? null,
            'port' => $override['port'] ?? null,
            'username' => $override['username'] ?? null,
            'password' => $override['password'] ?? null,
        ], fn ($v) => $v !== null)));
        if (isset($override['encryption'])) {
            $was = config('portal.mail.encryption');
            config(['portal.mail.encryption' => $override['encryption']]);
            $config = self::smtp($config);
            config(['portal.mail.encryption' => $was]);
        }
        $config['transport'] = 'smtp';
        $mailer = Mail::build($config);
        $address = $override['from_address'] ?? config('mail.from.address');
        $name = $override['from_name'] ?? config('mail.from.name');
        $mailer->alwaysFrom($address, $name ?: null);

        return $mailer;
    }

    private static function cast(string $value, string $type): mixed
    {
        return match ($type) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => $value === '1',
            default => $value,
        };
    }
}
