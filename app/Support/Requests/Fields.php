<?php

namespace App\Support\Requests;

use App\Models\RequestType;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Поля заявки по описанию типа. Поле: key, label, type, required,
 * options (для select — [{value, label}]), help, step (true — поле не в
 * форме создания, его заполняют на шаге маршрута: номер документа, дата
 * оплаты…), wide (во всю ширину формы).
 *
 * Типы: string, text, number, money, date, datetime, select, user, file, bool.
 * Значения в JSON: даты — «ГГГГ-ММ-ДД» / «ГГГГ-ММ-ДДTчч:мм», user — id,
 * file — массив id из request_files, money — число.
 */
class Fields
{
    public const TYPES = ['string', 'text', 'number', 'money', 'date', 'datetime', 'select', 'user', 'file', 'bool'];

    /** Поля формы создания (без тех, что заполняются на шагах). */
    public static function form(RequestType $type): array
    {
        return array_values(array_filter($type->fields ?? [], fn ($f) => empty($f['step'])));
    }

    public static function byKey(RequestType $type): array
    {
        $out = [];
        foreach ($type->fields ?? [] as $field) {
            $out[$field['key']] = $field;
        }

        return $out;
    }

    /**
     * Проверить и привести значения. $only — какие поля принимать
     * (null — все поля формы), $strict — проверять обязательность.
     * Файловые поля здесь не принимаются (их грузят отдельно), но их
     * обязательность проверяется по $files (ключ поля => число файлов).
     */
    public static function clean(RequestType $type, array $input, ?array $only, bool $strict, array $current = [], array $files = []): array
    {
        $defs = $only === null ? self::form($type) : array_values(array_filter($type->fields ?? [], fn ($f) => in_array($f['key'], $only, true)));
        $out = $current;
        $errors = [];
        foreach ($defs as $field) {
            $key = $field['key'];
            $label = $field['label'] ?? $key;
            if (($field['type'] ?? 'string') === 'file') {
                if ($strict && ! empty($field['required']) && empty($files[$key])) {
                    $errors["values.{$key}"] = "Приложите файл: «{$label}»";
                }

                continue;
            }
            $has = array_key_exists($key, $input);
            $raw = $has ? $input[$key] : ($current[$key] ?? ($field['default'] ?? null));
            try {
                $value = self::one($field, $raw);
            } catch (\InvalidArgumentException $error) {
                $errors["values.{$key}"] = "«{$label}»: ".$error->getMessage();

                continue;
            }
            if ($strict && ! empty($field['required']) && ($value === null || $value === '' || $value === [])) {
                $errors["values.{$key}"] = "Заполните поле «{$label}»";

                continue;
            }
            $out[$key] = $value;
        }
        /* Конец периода не раньше начала: поле с after. */
        foreach ($defs as $field) {
            if (! empty($field['after']) && ! empty($out[$field['key']]) && ! empty($out[$field['after']]) && $out[$field['key']] < $out[$field['after']]) {
                $errors["values.{$field['key']}"] = '«'.($field['label'] ?? $field['key']).'» раньше начала';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    private static function one(array $field, mixed $raw): mixed
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        switch ($field['type'] ?? 'string') {
            case 'string':
                return mb_substr(trim((string) $raw), 0, 500);
            case 'text':
                return mb_substr(trim((string) $raw), 0, 10000);
            case 'number':
            case 'money':
                $text = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], (string) $raw);
                if (! is_numeric($text)) {
                    throw new \InvalidArgumentException('нужно число');
                }

                return round((float) $text, 2);
            case 'date':
                if (! preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $raw)) {
                    throw new \InvalidArgumentException('нужна дата');
                }

                return substr((string) $raw, 0, 10);
            case 'datetime':
                if (! preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?/', (string) $raw, $m)) {
                    throw new \InvalidArgumentException('нужны дата и время');
                }

                return $m[0];
            case 'select':
                $values = array_map(fn ($o) => (string) $o['value'], $field['options'] ?? []);
                if (! in_array((string) $raw, $values, true)) {
                    throw new \InvalidArgumentException('нет такого варианта');
                }

                return (string) $raw;
            case 'user':
                $id = (int) $raw;
                if (! User::query()->whereKey($id)->exists()) {
                    throw new \InvalidArgumentException('нет такого сотрудника');
                }

                return $id;
            case 'bool':
                return filter_var($raw, FILTER_VALIDATE_BOOL);
        }

        return null;
    }

    /** Значение для людей: для заголовков и уведомлений. */
    public static function text(array $field, mixed $value, array $names = []): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }

        return match ($field['type'] ?? 'string') {
            'date' => Carbon::parse($value)->format('d.m.Y'),
            'datetime' => Carbon::parse($value)->format(strlen((string) $value) > 10 ? 'd.m.Y H:i' : 'd.m.Y'),
            'money' => number_format((float) $value, (float) $value == floor((float) $value) ? 0 : 2, ',', ' ').' ₽',
            'number' => rtrim(rtrim(number_format((float) $value, 2, ',', ' '), '0'), ','),
            'select' => collect($field['options'] ?? [])->firstWhere('value', $value)['label'] ?? (string) $value,
            'user' => $names[(int) $value] ?? User::query()->whereKey((int) $value)->value('name') ?? '',
            'bool' => $value ? 'да' : 'нет',
            'file' => is_array($value) ? count($value).' файл.' : '',
            default => (string) $value,
        };
    }

    /** Заголовок по шаблону типа: {author}, {поле}. */
    public static function title(RequestType $type, array $values, string $author): string
    {
        $defs = self::byKey($type);
        $template = $type->title_template ?: '{type}';
        $fill = fn (string $part) => preg_replace_callback('/\{([a-z0-9_]+)\}/', function ($m) use ($defs, $values, $author, $type) {
            return match ($m[1]) {
                'author' => $author,
                'type' => $type->title,
                default => isset($defs[$m[1]]) ? self::text($defs[$m[1]], $values[$m[1]] ?? null) : '',
            };
        }, $part);
        /* [кусок {поле}] — только если поле заполнено: «№{number} » до регистрации не пишем. */
        $template = preg_replace_callback('/\[([^\]]*)\]/u', function ($m) use ($fill, $defs, $values) {
            preg_match_all('/\{([a-z0-9_]+)\}/', $m[1], $keys);
            foreach ($keys[1] as $key) {
                if (isset($defs[$key]) && in_array($values[$key] ?? null, [null, '', []], true)) {
                    return '';
                }
            }

            return $m[1];
        }, $template);
        $title = $fill($template);
        $title = trim((string) preg_replace('/\s+/u', ' ', $title), " ,—-");

        return mb_substr($title !== '' ? $title : $type->title, 0, 300);
    }
}
