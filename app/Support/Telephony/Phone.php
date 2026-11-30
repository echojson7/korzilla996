<?php

namespace App\Support\Telephony;

/**
 * Номера телефонов. Российский номер в любой записи — «+7 (917) 123-45-67»,
 * «8-917-1234567», «79171234567», «9171234567» — сводится к 10 цифрам
 * без кода страны: так он лежит в crm_phones и в calls.phone, и поиск
 * звонящего — простое равенство по индексу. Остальное (короткие,
 * внутренние, зарубежные) — одними цифрами как есть.
 */
class Phone
{
    public static function normalize(?string $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);
        if ($digits === '') {
            return null;
        }
        if (strlen($digits) === 11 && ($digits[0] === '7' || $digits[0] === '8')) {
            return substr($digits, 1);
        }

        return $digits;
    }

    /** Российский мобильный или городской (10 цифр). */
    public static function isRussian(?string $normalized): bool
    {
        return $normalized !== null && strlen($normalized) === 10 && preg_match('/^[3-9]/', $normalized) === 1;
    }

    /** Для набора: российский — +7XXXXXXXXXX, остальное — цифрами. */
    public static function dial(?string $value): ?string
    {
        $one = self::normalize($value);

        return $one === null ? null : (self::isRussian($one) ? '+7'.$one : $one);
    }

    /** Для людей: +7 (917) 123-45-67. */
    public static function pretty(?string $value): string
    {
        $one = self::normalize($value);
        if ($one === null) {
            return (string) $value;
        }
        if (self::isRussian($one)) {
            return sprintf('+7 (%s) %s-%s-%s', substr($one, 0, 3), substr($one, 3, 3), substr($one, 6, 2), substr($one, 8, 2));
        }

        return $one;
    }
}
