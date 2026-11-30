<?php

namespace App\Support\Telephony;

use Illuminate\Support\Facades\DB;

/**
 * Номера лидов, контактов и компаний в таблице crm_phones (одними
 * цифрами, App\Support\Telephony\Phone). Модели обновляют свои номера при
 * каждой записи (sync), перенос из Битрикса пишет в базу напрямую — его
 * догоняет rebuild() из планировщика раз в сутки (telephony:phones).
 */
class PhoneIndex
{
    public const TABLES = ['lead' => 'crm_leads', 'contact' => 'crm_contacts', 'company' => 'crm_companies'];

    /** Номера одной карточки. $phones — как в колонке phones (JSON или массив). */
    public static function sync(string $entity, int $id, mixed $phones): void
    {
        $numbers = self::numbers($phones);
        DB::table('crm_phones')->where('entity', $entity)->where('entity_id', $id)->delete();
        if ($numbers) {
            DB::table('crm_phones')->insertOrIgnore(array_map(fn ($phone) => ['phone' => $phone, 'entity' => $entity, 'entity_id' => $id], $numbers));
        }
    }

    public static function forget(string $entity, int $id): void
    {
        DB::table('crm_phones')->where('entity', $entity)->where('entity_id', $id)->delete();
    }

    /** @return string[] */
    public static function numbers(mixed $phones): array
    {
        $list = is_string($phones) ? (json_decode($phones, true) ?: []) : (array) $phones;
        $out = [];
        foreach ($list as $one) {
            $phone = Phone::normalize(is_array($one) ? (string) ($one['value'] ?? '') : (string) $one);
            /* Совсем короткие (внутренние, мусор) не ищем. */
            if ($phone !== null && strlen($phone) >= 5) {
                $out[$phone] = $phone;
            }
        }

        return array_values($out);
    }

    /**
     * Пересобрать всё. Пачками по 2000 карточек, каждая пачка — своя
     * транзакция: запись в SQLite не держится дольше доли секунды.
     * Возвращает число номеров.
     */
    public static function rebuild(): int
    {
        $total = 0;
        foreach (self::TABLES as $entity => $table) {
            DB::table('crm_phones')->where('entity', $entity)->delete();
            DB::table($table)->whereNotNull('phones')->where('phones', '!=', '[]')->select(['id', 'phones'])
                ->chunkById(2000, function ($rows) use ($entity, &$total) {
                    $insert = [];
                    foreach ($rows as $row) {
                        foreach (self::numbers($row->phones) as $phone) {
                            $insert[] = ['phone' => $phone, 'entity' => $entity, 'entity_id' => (int) $row->id];
                        }
                    }
                    DB::transaction(function () use ($insert) {
                        foreach (array_chunk($insert, 300) as $part) {
                            DB::table('crm_phones')->insertOrIgnore($part);
                        }
                    });
                    $total += count($insert);
                });
        }

        return $total;
    }

    /**
     * Чьи это номера: entity => [id…]. Новые карточки — первыми.
     *
     * @return array<string, int[]>
     */
    public static function find(string $phone): array
    {
        $phone = Phone::normalize($phone);
        if ($phone === null) {
            return [];
        }
        $out = [];
        foreach (DB::table('crm_phones')->where('phone', $phone)->orderByDesc('entity_id')->limit(200)->get() as $row) {
            $out[$row->entity][] = (int) $row->entity_id;
        }

        return $out;
    }
}
