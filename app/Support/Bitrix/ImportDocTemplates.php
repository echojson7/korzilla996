<?php

namespace App\Support\Bitrix;

use App\Support\Documents\Numerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Шаблоны документов и нумераторы из Битрикс24
 * (crm.documentgenerator.template.list / numerator.list). Файл шаблона —
 * DOCX, подстановки в нём те же, что понимает наш генератор. Следующий
 * номер нумератора берём по уже созданным в Битриксе документам: самый
 * большой номер текущего периода плюс шаг.
 */
class ImportDocTemplates
{
    public array $report = ['templates' => 0, 'files' => 0, 'numerators' => 0];

    public function __construct(private Client $bitrix) {}

    public function run(): array
    {
        $numerators = $this->numerators();
        $mine = DB::table('crm_companies')->where('is_mine', true)->pluck('title', 'id')->all();
        $disk = Storage::disk('local');
        foreach ($this->bitrix->each('crm.documentgenerator.template.list', [], 'templates') as $row) {
            if (($row['isDeleted'] ?? 'N') === 'Y') {
                continue;
            }
            $external = 't'.$row['id'];
            $name = trim((string) $row['name']);
            $values = [
                'name' => mb_substr($name, 0, 250),
                'kind' => Numerator::kindOf($name),
                'numerator_id' => $numerators[(string) ($row['numeratorId'] ?? '')] ?? null,
                'active' => ($row['active'] ?? 'Y') === 'Y',
                'with_stamps' => ($row['withStamps'] ?? 'N') === 'Y',
                'sort' => (int) ($row['sort'] ?? 500),
                'updated_at' => now(),
            ];
            $existing = DB::table('doc_templates')->where('external_id', $external)->first();
            if ($existing) {
                /* Уже перенесён: настройки, поменянные у нас, не трогаем. */
                $this->report['templates']++;

                continue;
            }
            $values['my_company_id'] = $this->owner($name, $mine);
            $id = DB::table('doc_templates')->insertGetId($values + ['external_id' => $external, 'created_at' => now()]);
            $this->report['templates']++;
            $bytes = ($row['downloadMachine'] ?? '') !== '' ? $this->bitrix->download($row['downloadMachine']) : null;
            if ($bytes && str_starts_with($bytes, 'PK')) {
                $path = "doc-templates/{$id}.docx";
                $disk->put($path, $bytes);
                $file = trim(preg_replace('~[\\\\/:*?"<>|]+~', ' ', $name)).'.docx';
                DB::table('doc_templates')->where('id', $id)->update(['path' => $path, 'file_name' => mb_substr($file, 0, 250), 'size' => strlen($bytes)]);
                $this->report['files']++;
            }
        }

        return $this->report;
    }

    /** Шаблон «(Лебедев)» или «ООО Корзилла» — от этой своей компании. */
    private function owner(string $name, array $mine): ?int
    {
        foreach ($mine as $id => $title) {
            $words = array_filter(preg_split('~\s+~u', (string) $title), fn ($word) => mb_strlen($word) > 3 && ! in_array(mb_strtolower($word), ['ооо'], true));
            foreach ($words as $word) {
                if (mb_stripos($name, $word) !== false) {
                    return (int) $id;
                }
            }
        }

        return null;
    }

    /** @return array<string, int> id нумератора в Битриксе → наш id */
    private function numerators(): array
    {
        $map = [];
        $templates = [];
        foreach ($this->bitrix->each('crm.documentgenerator.template.list', [], 'templates') as $row) {
            $templates[(string) ($row['numeratorId'] ?? '')][] = trim((string) $row['name']);
        }
        foreach ($this->bitrix->call('crm.documentgenerator.numerator.list')['result']['numerators'] ?? [] as $row) {
            $external = 'n'.$row['id'];
            $known = DB::table('doc_numerators')->where('external_id', $external)->value('id');
            if ($known) {
                $map[(string) $row['id']] = (int) $known;

                continue;
            }
            $seq = $row['settings']['Bitrix_Main_Numerator_Generator_SequentNumberGenerator'] ?? [];
            $prefix = $row['settings']['Bitrix_Main_Numerator_Generator_PrefixNumberGenerator']['prefix'] ?? null;
            $values = [
                'name' => mb_substr((string) $row['name'], 0, 200),
                'template' => mb_substr(str_replace('{SELF_ID}', '{NUMBER}', (string) $row['template']), 0, 200),
                'prefix' => $prefix,
                'start' => max(0, (int) ($seq['start'] ?? 1)),
                'step' => max(1, (int) ($seq['step'] ?? 1)),
                'length' => (int) ($seq['length'] ?? 0),
                'periodic' => in_array($seq['periodicBy'] ?? '', ['day', 'month', 'year'], true) ? $seq['periodicBy'] : null,
                'external_id' => $external,
                'created_at' => now(), 'updated_at' => now(),
            ];
            $values['period'] = Numerator::periodKey($values['periodic']);
            $values['next'] = $this->next($values, $templates[(string) $row['id']] ?? []);
            $map[(string) $row['id']] = DB::table('doc_numerators')->insertGetId($values);
            $this->report['numerators']++;
        }

        return $map;
    }

    /** Следующий номер: по номерам документов этих шаблонов, созданных в текущем периоде. */
    private function next(array $numerator, array $templateNames): int
    {
        if (! $templateNames || ! str_contains($numerator['template'], '{NUMBER}')) {
            return $numerator['start'];
        }
        $regex = Numerator::regex($numerator['template'], $numerator['prefix']);
        $query = DB::table('crm_documents')->whereIn('template', $templateNames)->whereNotNull('number');
        if ($numerator['periodic']) {
            $query->where('created_at', '>=', Numerator::periodStart($numerator['periodic'])->toDateTimeString());
        }
        $max = null;
        foreach ($query->pluck('number') as $number) {
            if (preg_match($regex, trim((string) $number), $m)) {
                $max = max($max ?? 0, (int) $m['n']);
            }
        }

        return $max === null ? $numerator['start'] : $max + $numerator['step'];
    }
}
