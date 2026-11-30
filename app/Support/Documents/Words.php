<?php

namespace App\Support\Documents;

/** Сумма прописью: «Три тысячи пятьсот шестьдесят рублей 00 копеек». */
class Words
{
    private const ONES = [
        ['', 'один', 'два', 'три', 'четыре', 'пять', 'шесть', 'семь', 'восемь', 'девять'],
        ['', 'одна', 'две', 'три', 'четыре', 'пять', 'шесть', 'семь', 'восемь', 'девять'],
    ];

    private const TEENS = ['десять', 'одиннадцать', 'двенадцать', 'тринадцать', 'четырнадцать', 'пятнадцать', 'шестнадцать', 'семнадцать', 'восемнадцать', 'девятнадцать'];

    private const TENS = ['', '', 'двадцать', 'тридцать', 'сорок', 'пятьдесят', 'шестьдесят', 'семьдесят', 'восемьдесят', 'девяносто'];

    private const HUNDREDS = ['', 'сто', 'двести', 'триста', 'четыреста', 'пятьсот', 'шестьсот', 'семьсот', 'восемьсот', 'девятьсот'];

    /** Разряды: формы (1, 2–4, 5+) и род (1 — женский). */
    private const UNITS = [
        [['', '', ''], 0],
        [['тысяча', 'тысячи', 'тысяч'], 1],
        [['миллион', 'миллиона', 'миллионов'], 0],
        [['миллиард', 'миллиарда', 'миллиардов'], 0],
    ];

    public static function rub(float $amount): string
    {
        $kop = (int) round(abs($amount) * 100);
        $rub = intdiv($kop, 100);
        $kop %= 100;
        $text = $rub === 0 ? 'ноль' : self::number($rub);
        $out = $text.' '.self::form($rub, ['рубль', 'рубля', 'рублей']).' '.str_pad((string) $kop, 2, '0', STR_PAD_LEFT).' '.self::form($kop, ['копейка', 'копейки', 'копеек']);

        return mb_strtoupper(mb_substr($out, 0, 1)).mb_substr($out, 1);
    }

    public static function number(int $n): string
    {
        $parts = [];
        foreach (self::UNITS as $i => [$forms, $female]) {
            $chunk = $n % 1000;
            $n = intdiv($n, 1000);
            if ($chunk === 0) {
                continue;
            }
            $words = [];
            $words[] = self::HUNDREDS[intdiv($chunk, 100)];
            $rest = $chunk % 100;
            if ($rest >= 10 && $rest < 20) {
                $words[] = self::TEENS[$rest - 10];
            } else {
                $words[] = self::TENS[intdiv($rest, 10)];
                $words[] = self::ONES[$female][$rest % 10];
            }
            if ($i > 0) {
                $words[] = self::form($chunk, $forms);
            }
            array_unshift($parts, implode(' ', array_filter($words)));
        }

        return implode(' ', $parts);
    }

    public static function form(int $n, array $forms): string
    {
        $n = abs($n) % 100;
        $last = $n % 10;

        return match (true) {
            $n >= 11 && $n <= 19 => $forms[2],
            $last === 1 => $forms[0],
            $last >= 2 && $last <= 4 => $forms[1],
            default => $forms[2],
        };
    }
}
