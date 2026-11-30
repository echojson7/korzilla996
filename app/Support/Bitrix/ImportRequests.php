<?php

namespace App\Support\Bitrix;

use App\Models\RequestEvent;
use App\Models\RequestFile;
use App\Models\RequestItem;
use App\Models\RequestType;
use App\Support\Requests\Fields;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Старые заявки из Битрикс24: элементы списков-процессов (bitrix_processes)
 * отпуска, командировки, наличных, счетов и исходящих документов — в
 * request_items по типу с тем же bitrix_iblock_id. Поля — по кодам
 * свойств (поле типа с ключом bitrix), автор — по users.bitrix_id.
 *
 * Статус — по полю «Утвержден» списка: «Согласовано» — утверждена,
 * «Отказано» — отклонена, иначе (процесс в Битриксе не дошёл до решения
 * или его прервали) — отозвана: продолжать чужой БП портал не может.
 * Файлы не скачиваются — запись со ссылкой на Битрикс24 (если REST её отдал).
 *
 * Ещё переносит руководителей отделов (department.get → UF_HEAD): по ним
 * маршрут заявки находит начальника. Уведомлений импорт не шлёт, повторный
 * запуск пропускает уже перенесённые (request_items.external_id).
 */
class ImportRequests
{
    public array $report = ['heads' => 0, 'total' => 0, 'new' => 0, 'kept' => 0, 'no_author' => 0, 'files' => 0, 'types' => []];

    private array $users = [];

    public function __construct(private Client $bitrix, private bool $heads = true, private bool $dry = false) {}

    public function run(): array
    {
        $this->users = DB::table('users')->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->map(fn ($id) => (int) $id)->all();
        if ($this->heads) {
            $this->heads();
        }
        foreach (RequestType::query()->whereNotNull('bitrix_iblock_id')->orderBy('sort')->get() as $type) {
            $this->type($type);
        }

        return $this->report;
    }

    private function heads(): void
    {
        $depts = DB::table('departments')->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->all();
        foreach ($this->bitrix->each('department.get') as $row) {
            $dept = $depts[(int) ($row['ID'] ?? 0)] ?? null;
            $head = $this->users[(int) ($row['UF_HEAD'] ?? 0)] ?? null;
            if ($dept && $head) {
                $this->report['heads']++;
                if (! $this->dry) {
                    DB::table('departments')->where('id', $dept)->update(['head_id' => $head]);
                }
            }
        }
    }

    private function type(RequestType $type): void
    {
        $iblock = (int) $type->bitrix_iblock_id;
        $params = ['IBLOCK_TYPE_ID' => 'bitrix_processes', 'IBLOCK_ID' => $iblock];
        /* PROPERTY_58 → код свойства (NAME, SUM…), а у списков — варианты. */
        $props = [];
        $select = ['ID', 'NAME', 'CREATED_BY', 'DATE_CREATE', 'TIMESTAMP_X'];
        foreach ($this->bitrix->call('lists.field.get', $params)['result'] ?? [] as $id => $field) {
            $select[] = (string) $id;
            if (str_starts_with((string) $id, 'PROPERTY_') && ! empty($field['CODE'])) {
                $props[$field['CODE']] = ['id' => $id, 'type' => (string) $field['TYPE'], 'options' => $field['DISPLAY_VALUES_FORM'] ?? []];
            }
        }
        $stats = ['title' => $type->title, 'total' => 0, 'new' => 0];
        $known = RequestItem::query()->where('type_id', $type->id)->whereNotNull('external_id')->pluck('id', 'external_id')->all();
        foreach ($this->bitrix->each('lists.element.get', $params + ['SELECT' => array_values(array_unique($select))]) as $row) {
            $stats['total']++;
            $this->report['total']++;
            $external = (string) $row['ID'];
            if (isset($known[$external])) {
                $this->report['kept']++;

                continue;
            }
            [$values, $files, $status] = $this->values($type, $row, $props);
            $author = $this->users[(int) ($row['CREATED_BY'] ?? 0)] ?? null;
            if (! $author) {
                $this->report['no_author']++;
            }
            $stats['new']++;
            $this->report['new']++;
            if ($this->dry) {
                continue;
            }
            /* Дату создания REST списков не отдаёт: берём первую дату заявки (дата счёта, начала отпуска…), последнюю — как дату решения. */
            $dates = collect($type->fields ?? [])->filter(fn ($f) => in_array($f['type'] ?? '', ['date', 'datetime'], true) && ! empty($values[$f['key']]))
                ->map(fn ($f) => Carbon::parse($values[$f['key']]))->values();
            $created = $this->date($row['DATE_CREATE'] ?? null) ?? $dates->first() ?? now();
            $changed = $this->date($row['TIMESTAMP_X'] ?? null) ?? ($dates->count() > 1 ? $dates->max() : $created);
            $authorName = $author ? (string) DB::table('users')->where('id', $author)->value('name') : 'Сотрудник Битрикс24';
            DB::transaction(function () use ($type, $external, $values, $files, $status, $author, $created, $changed, $authorName, $iblock, $row) {
                $item = RequestItem::query()->create([
                    'type_id' => $type->id, 'title' => Fields::title($type, $values, $authorName), 'author_id' => $author,
                    'department_id' => $author ? DB::table('users')->where('id', $author)->value('department_id') : null,
                    'status' => $status, 'values' => $values, 'external_id' => $external,
                    'submitted_at' => $created, 'finished_at' => $changed, 'created_at' => $created, 'updated_at' => $changed,
                ]);
                foreach ($files as [$field, $fileId, $propId]) {
                    RequestFile::query()->create([
                        'request_id' => $item->id, 'field' => $field, 'user_id' => $author, 'name' => 'Файл Битрикс24 №'.$fileId,
                        'external_url' => $this->fileUrl($iblock, (int) $row['ID'], $propId, $fileId),
                    ]);
                    $this->report['files']++;
                }
                RequestEvent::query()->create([
                    'request_id' => $item->id, 'user_id' => $author, 'action' => 'imported',
                    'comment' => 'Перенесена из Битрикс24 (элемент №'.$external.', «'.trim((string) ($row['NAME'] ?? '')).'»)', 'created_at' => $created,
                ]);
            });
        }
        $this->report['types'][$type->key] = $stats;
    }

    /** Значения полей типа из элемента списка; файлы — отдельно; статус — по «Утвержден». */
    private function values(RequestType $type, array $row, array $props): array
    {
        $values = [];
        $files = [];
        foreach ($type->fields ?? [] as $field) {
            $code = $field['bitrix'] ?? null;
            if (! $code) {
                continue;
            }
            $prop = $props[$code] ?? null;
            $raw = $prop ? array_values((array) ($row[$prop['id']] ?? [])) : (isset($row[$code]) ? [$row[$code]] : []);
            $raw = array_values(array_filter($raw, fn ($v) => $v !== null && $v !== ''));
            if (! $raw) {
                continue;
            }
            switch ($field['type'] ?? 'string') {
                case 'file':
                    foreach ($raw as $fileId) {
                        $files[] = [$field['key'], (int) $fileId, $prop['id'] ?? null];
                    }
                    break;
                case 'date':
                case 'datetime':
                    $date = $this->date((string) $raw[0]);
                    $values[$field['key']] = $date ? ($field['type'] === 'date' ? $date->format('Y-m-d') : $date->format('Y-m-d\TH:i')) : null;
                    break;
                case 'number':
                case 'money':
                    $values[$field['key']] = is_numeric(str_replace([' ', ','], ['', '.'], (string) $raw[0])) ? round((float) str_replace([' ', ','], ['', '.'], (string) $raw[0]), 2) : null;
                    break;
                case 'select':
                    $option = collect($field['options'] ?? [])->first(fn ($o) => (string) ($o['bitrix'] ?? '') === (string) $raw[0]);
                    $values[$field['key']] = $option['value'] ?? null;
                    break;
                default:
                    $values[$field['key']] = mb_substr(trim(strip_tags((string) $raw[0])), 0, 10000);
            }
        }
        $status = 'withdrawn';
        foreach (['IS_APPROVED', 'APPROVED'] as $code) {
            if (isset($props[$code])) {
                $value = (string) (array_values((array) ($row[$props[$code]['id']] ?? []))[0] ?? '');
                $label = mb_strtolower((string) ($props[$code]['options'][$value] ?? ''));
                $status = match (true) {
                    str_contains($label, 'отказ') => 'rejected',
                    $label === 'согласовано' => 'approved',
                    default => 'withdrawn',
                };
            }
        }

        return [array_filter($values, fn ($v) => $v !== null), $files, $status];
    }

    private function fileUrl(int $iblock, int $element, ?string $propId, int $fileId): ?string
    {
        if (! $propId) {
            return null;
        }
        try {
            $urls = $this->bitrix->call('lists.element.get.file.url', [
                'IBLOCK_TYPE_ID' => 'bitrix_processes', 'IBLOCK_ID' => $iblock, 'ELEMENT_ID' => $element, 'FIELD_ID' => (int) substr($propId, 9),
            ])['result'] ?? [];
            $url = is_array($urls) ? (string) (array_values($urls)[0] ?? '') : '';

            if ($url !== '' && str_starts_with($url, '/')) {
                $parts = parse_url((string) config('services.bitrix24.webhook'));
                $url = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').$url;
            }

            return $url !== '' ? mb_substr($url, 0, 500) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function date(?string $value): ?Carbon
    {
        if (! $value) {
            return null;
        }
        foreach (['d.m.Y H:i:s', 'd.m.Y'] as $format) {
            try {
                $date = Carbon::createFromFormat($format, trim($value), 'Europe/Moscow');
                if ($date) {
                    return $format === 'd.m.Y' ? $date->startOfDay() : $date->utc();
                }
            } catch (Throwable) {
            }
        }
        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
