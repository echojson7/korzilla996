<?php

namespace App\Support\Bitrix;

use Illuminate\Support\Facades\DB;

/**
 * Реквизиты из Битрикс24: свои компании (IS_MY_COMPANY), реквизиты компаний
 * и контактов (crm.requisite.list), их адреса (crm.address.list, тип
 * сущности 8: 6 — юридический, 1 — фактический) и банковские реквизиты
 * (crm.requisite.bankdetail.list). Свои поля реквизитов (UF_CRM_*) — в
 * crm_fields с entity = requisite. Пишем страницами по 50 строк: каждая
 * страница — короткая транзакция, базу параллельно пишут другие.
 * Повторный запуск дописывает новое и обновляет уже перенесённое.
 */
class ImportRequisites
{
    public const PRESETS = [1 => 'company', 3 => 'ip', 5 => 'person'];

    /** Колонка crm_requisites ← поле Битрикса. */
    public const COLUMNS = [
        'company_name' => 'RQ_COMPANY_NAME', 'company_full_name' => 'RQ_COMPANY_FULL_NAME', 'inn' => 'RQ_INN', 'kpp' => 'RQ_KPP',
        'ogrn' => 'RQ_OGRN', 'ogrnip' => 'RQ_OGRNIP', 'okpo' => 'RQ_OKPO', 'director' => 'RQ_DIRECTOR', 'accountant' => 'RQ_ACCOUNTANT',
        'last_name' => 'RQ_LAST_NAME', 'first_name' => 'RQ_FIRST_NAME', 'second_name' => 'RQ_SECOND_NAME',
    ];

    public const BANK = [
        'name' => 'NAME', 'bank_name' => 'RQ_BANK_NAME', 'bank_address' => 'RQ_BANK_ADDR', 'bik' => 'RQ_BIK', 'account' => 'RQ_ACC_NUM',
        'cor_account' => 'RQ_COR_ACC_NUM', 'swift' => 'RQ_SWIFT', 'comments' => 'COMMENTS',
    ];

    public array $report = ['mine' => 0, 'requisites' => 0, 'skipped' => 0, 'addresses' => 0, 'banks' => 0, 'fields' => 0];

    public function __construct(private Client $bitrix, private ?\Closure $progress = null) {}

    public function run(): array
    {
        $this->fields();
        $this->mine();
        $this->requisites();
        $this->addresses();
        $this->banks();
        $this->defaults();

        return $this->report;
    }

    /** Свои поля реквизитов: подписи для формы. */
    private function fields(): void
    {
        $now = now();
        foreach ($this->bitrix->call('crm.requisite.fields')['result'] ?? [] as $code => $def) {
            if (! str_starts_with($code, 'UF_')) {
                continue;
            }
            $type = match ($def['type'] ?? 'string') {
                'boolean' => 'boolean', 'double', 'integer' => 'number', 'date', 'datetime' => 'date', default => 'string',
            };
            $title = $def['formLabel'] ?? $def['listLabel'] ?? $def['title'] ?? $code;
            DB::table('crm_fields')->updateOrInsert(['entity' => 'requisite', 'code' => strtolower($code)], [
                'title' => mb_substr((string) $title, 0, 250), 'type' => $type, 'multiple' => false, 'required' => false, 'section' => 'Реквизиты',
                'sort' => 500, 'show_in_list' => false, 'show_on_kanban' => false, 'active' => true, 'external_code' => $code, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->report['fields']++;
        }
    }

    private function mine(): void
    {
        $ids = [];
        foreach ($this->bitrix->each('crm.company.list', ['filter' => ['IS_MY_COMPANY' => 'Y'], 'select' => ['ID']]) as $row) {
            $ids[] = (string) $row['ID'];
        }
        if ($ids) {
            $this->report['mine'] = DB::table('crm_companies')->whereIn('external_id', $ids)->update(['is_mine' => true]);
        }
    }

    private function requisites(): void
    {
        $companies = DB::table('crm_companies')->whereNotNull('external_id')->pluck('id', 'external_id')->all();
        $contacts = DB::table('crm_contacts')->whereNotNull('external_id')->pluck('id', 'external_id')->all();
        $progress = $this->progress ? fn ($done, $total) => ($this->progress)('Реквизиты', $done, $total) : null;
        foreach ($this->bitrix->pages('crm.requisite.list', ['select' => ['*', 'UF_*']], $progress) as $rows) {
            $insert = [];
            $now = now()->toDateTimeString();
            foreach ($rows as $row) {
                $type = (int) $row['ENTITY_TYPE_ID'];
                $owner = $type === 4 ? ($companies[(string) $row['ENTITY_ID']] ?? null) : ($type === 3 ? ($contacts[(string) $row['ENTITY_ID']] ?? null) : null);
                if (! $owner) {
                    $this->report['skipped']++;

                    continue;
                }
                $one = [
                    'entity_type' => $type === 4 ? 'company' : 'contact', 'entity_id' => $owner,
                    'preset' => self::PRESETS[(int) $row['PRESET_ID']] ?? 'company', 'name' => $this->cut($row['NAME'] ?? null, 250),
                    'sort' => (int) ($row['SORT'] ?? 500), 'external_id' => 'r'.$row['ID'],
                    'created_at' => $this->time($row['DATE_CREATE'] ?? null) ?? $now, 'updated_at' => $this->time($row['DATE_MODIFY'] ?? null) ?? $now,
                ];
                foreach (self::COLUMNS as $column => $key) {
                    $one[$column] = $this->cut($row[$key] ?? null, $column === 'company_full_name' ? 500 : 250);
                }
                $extra = [];
                foreach ($row as $key => $value) {
                    if ((str_starts_with($key, 'RQ_') || str_starts_with($key, 'UF_')) && ! in_array($key, self::COLUMNS, true) && $value !== null && $value !== '' && $value !== []) {
                        $extra[strtolower($key)] = is_bool($value) ? ($value ? '1' : '0') : $value;
                    }
                }
                $one['fields'] = $extra ? json_encode($extra, JSON_UNESCAPED_UNICODE) : null;
                $insert[] = $one;
            }
            if ($insert) {
                DB::transaction(fn () => DB::table('crm_requisites')->upsert($insert, ['external_id'], array_diff(array_keys($insert[0]), ['external_id', 'created_at'])));
                $this->report['requisites'] += count($insert);
            }
        }
    }

    private function addresses(): void
    {
        $progress = $this->progress ? fn ($done, $total) => ($this->progress)('Адреса', $done, $total) : null;
        foreach ($this->bitrix->pages('crm.address.list', ['filter' => ['ENTITY_TYPE_ID' => 8], 'order' => ['ENTITY_ID' => 'ASC']], $progress) as $rows) {
            $ids = DB::table('crm_requisites')->whereIn('external_id', array_map(fn ($row) => 'r'.$row['ENTITY_ID'], $rows))->pluck('id', 'external_id')->all();
            DB::transaction(function () use ($rows, $ids) {
                foreach ($rows as $row) {
                    $id = $ids['r'.$row['ENTITY_ID']] ?? null;
                    $column = match ((int) $row['TYPE_ID']) { 6 => 'address_legal', 1 => 'address_actual', default => null };
                    $text = self::addressText($row);
                    if ($id && $column && $text !== '') {
                        DB::table('crm_requisites')->where('id', $id)->update([$column => mb_substr($text, 0, 500)]);
                        $this->report['addresses']++;
                    }
                }
            });
        }
    }

    /** Адрес Битрикса одной строкой: индекс, страна, регион, город, улица. */
    public static function addressText(array $row): string
    {
        $parts = [];
        foreach (['POSTAL_CODE', 'COUNTRY', 'PROVINCE', 'REGION', 'CITY', 'ADDRESS_1', 'ADDRESS_2'] as $key) {
            $value = trim((string) ($row[$key] ?? ''));
            if ($value !== '' && ! in_array($value, $parts, true)) {
                $parts[] = $value;
            }
        }

        return implode(', ', $parts);
    }

    private function banks(): void
    {
        $progress = $this->progress ? fn ($done, $total) => ($this->progress)('Банковские реквизиты', $done, $total) : null;
        foreach ($this->bitrix->pages('crm.requisite.bankdetail.list', [], $progress) as $rows) {
            $ids = DB::table('crm_requisites')->whereIn('external_id', array_map(fn ($row) => 'r'.$row['ENTITY_ID'], $rows))->pluck('id', 'external_id')->all();
            $insert = [];
            $now = now()->toDateTimeString();
            foreach ($rows as $row) {
                $id = $ids['r'.$row['ENTITY_ID']] ?? null;
                if (! $id) {
                    continue;
                }
                $one = ['requisite_id' => $id, 'sort' => (int) ($row['SORT'] ?? 500), 'external_id' => 'b'.$row['ID'],
                    'created_at' => $this->time($row['DATE_CREATE'] ?? null) ?? $now, 'updated_at' => $this->time($row['DATE_MODIFY'] ?? null) ?? $now];
                foreach (self::BANK as $column => $key) {
                    $one[$column] = $this->cut($row[$key] ?? null, in_array($column, ['bank_address', 'comments'], true) ? 500 : 250);
                }
                $insert[] = $one;
            }
            if ($insert) {
                DB::transaction(fn () => DB::table('crm_bank_details')->upsert($insert, ['external_id'], array_diff(array_keys($insert[0]), ['external_id', 'created_at'])));
                $this->report['banks'] += count($insert);
            }
        }
    }

    /** Основной реквизит — первый по сортировке у каждой компании и контакта. */
    private function defaults(): void
    {
        DB::statement('UPDATE crm_requisites SET is_default = 0 WHERE external_id IS NOT NULL');
        DB::statement('UPDATE crm_requisites SET is_default = 1 WHERE id IN (
            SELECT (SELECT r2.id FROM crm_requisites r2 WHERE r2.entity_type = r.entity_type AND r2.entity_id = r.entity_id ORDER BY r2.sort, r2.id LIMIT 1)
            FROM crm_requisites r GROUP BY r.entity_type, r.entity_id)');
    }

    private function cut(mixed $value, int $max): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function time(mixed $value): ?string
    {
        try {
            return $value ? \Illuminate\Support\Carbon::parse((string) $value)->setTimezone(config('app.timezone'))->toDateTimeString() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
