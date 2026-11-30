<?php

namespace App\Support\Documents;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Нумераторы документов, как в Битрикс24: шаблон номера
 * («В{NUMBER}-ПКМ от {DAY}.{MONTH}.{YEAR}»), префикс, начало, шаг, длина с
 * нулями слева и сброс по периоду (день, месяц, год). Номер берётся в
 * короткой транзакции (IMMEDIATE в SQLite), поэтому двух одинаковых не будет.
 */
class Numerator
{
    public const KINDS = [
        'contract' => 'Договор', 'offer' => 'Счёт-оферта', 'invoice' => 'Счёт', 'act' => 'Акт', 'inventory' => 'Лист описи',
        'agreement' => 'Допсоглашение', 'quote' => 'Коммерческое предложение', 'other' => 'Другое',
    ];

    /** Вид документа по названию шаблона. */
    public static function kindOf(string $name): string
    {
        $name = mb_strtolower(str_replace('ё', 'е', $name));

        return match (true) {
            str_contains($name, 'оферт') => 'offer',
            str_contains($name, 'лист описи') => 'inventory',
            str_contains($name, 'соглашени') || str_contains($name, 'допник') => 'agreement',
            str_contains($name, 'договор') => 'contract',
            str_contains($name, 'акт') => 'act',
            str_starts_with($name, 'счет') => 'invoice',
            str_starts_with($name, 'кп') || str_contains($name, 'коммерческое') => 'quote',
            default => 'other',
        };
    }

    public static function periodKey(?string $periodic, ?Carbon $at = null): ?string
    {
        $at ??= now();

        return match ($periodic) {
            'year' => $at->format('Y'), 'month' => $at->format('Y-m'), 'day' => $at->format('Y-m-d'), default => null,
        };
    }

    public static function periodStart(string $periodic): Carbon
    {
        return match ($periodic) {
            'year' => now()->startOfYear(), 'month' => now()->startOfMonth(), default => now()->startOfDay(),
        };
    }

    /** Регулярка, которая вынимает {NUMBER} из готового номера (группа n). */
    public static function regex(string $template, ?string $prefix): string
    {
        $parts = preg_split('~(\{[A-Z_]+\})~', $template, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = '';
        foreach ($parts as $part) {
            $out .= match ($part) {
                '{NUMBER}' => '(?<n>\d+)',
                '{PREFIX}' => preg_quote((string) $prefix, '~'),
                '{DAY}', '{MONTH}', '{YEAR}' => '\d+',
                default => preg_quote($part, '~'),
            };
        }

        return '~^'.trim($out).'~u';
    }

    /** Номер по шаблону без выдачи (для предпросмотра). */
    public static function format(object $numerator, int $number, ?Carbon $at = null): string
    {
        $at ??= now();
        $digits = $numerator->length > 0 ? str_pad((string) $number, (int) $numerator->length, '0', STR_PAD_LEFT) : (string) $number;

        return trim(strtr((string) $numerator->template, [
            '{NUMBER}' => $digits, '{PREFIX}' => (string) $numerator->prefix, '{DAY}' => $at->format('d'), '{MONTH}' => $at->format('m'), '{YEAR}' => $at->format('Y'),
        ]));
    }

    /**
     * Выдать следующий номер: сдвинуть счётчик и вернуть готовую строку.
     *
     * @return array{0: string, 1: int}|null номер и его число
     */
    public static function take(int $id): ?array
    {
        return DB::transaction(function () use ($id) {
            $one = DB::table('doc_numerators')->where('id', $id)->first();
            if (! $one) {
                return null;
            }
            $period = self::periodKey($one->periodic);
            $number = (int) $one->next;
            if ($one->periodic && $one->period !== $period) {
                $number = (int) $one->start;
            }
            DB::table('doc_numerators')->where('id', $id)->update(['next' => $number + max(1, (int) $one->step), 'period' => $period, 'updated_at' => now()]);

            return [self::format($one, $number), $number];
        });
    }

    /** Документ не собрался — вернуть номер, если после него никто не брал. */
    public static function giveBack(int $id, int $number): void
    {
        $one = DB::table('doc_numerators')->where('id', $id)->first();
        if ($one && (int) $one->next === $number + max(1, (int) $one->step)) {
            DB::table('doc_numerators')->where('id', $id)->where('next', $one->next)->update(['next' => $number]);
        }
    }

    /** Какой номер выдадут следующим (для подсказки в форме). */
    public static function peek(int $id): ?string
    {
        $one = DB::table('doc_numerators')->where('id', $id)->first();
        if (! $one) {
            return null;
        }
        $number = $one->periodic && $one->period !== self::periodKey($one->periodic) ? (int) $one->start : (int) $one->next;

        return self::format($one, $number);
    }
}
