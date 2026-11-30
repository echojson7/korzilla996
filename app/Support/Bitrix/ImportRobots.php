<?php

namespace App\Support\Bitrix;

use App\Models\CrmField;
use App\Models\CrmPipeline;
use App\Models\CrmRobot;
use App\Models\CrmStage;
use App\Models\User;

/**
 * Бизнес-процесс сделок из Битрикс24 (шаблон БП, обычно #260 «Весь
 * процесс») → роботы стадий (App\Support\Robots).
 *
 * БП устроен как дерево: ветки по воронке (CATEGORY_ID) и полям, внутри
 * «ждать стадию X» (CrmDealStageListenActivity), за ним действия. Обходим
 * дерево и каждое действие кладём роботом на стадию, которой оно ждало;
 * условия веток — в условие робота (дизъюнктивная форма: группы «и»,
 * связанные «или»). Пауза перед действием — задержка робота.
 *
 * Что перенести нельзя (договор через приложение-генератор, счёт, письмо,
 * запуск другого БП, значения из шагов-генераторов {=A…}) — робот
 * «Шаг из Битрикс24» или выключенный робот с пояснением в note.
 *
 * Все роботы приходят выключенными (Битрикс ещё работает: иначе задачи и
 * вебхуки задвоятся), с active=true — включаются те, что перенеслись целиком.
 * Повтор не плодит дубли: external_ref = bp{шаблон}:{имя шага}:{стадия}.
 */
class ImportRobots
{
    /** Известные XML_ID вариантов «Способ оплаты» (по названиям веток БП). */
    private const XML = [
        'uf_crm_1547064684753' => [
            'f7299d510c01ccf5029b871e5e5d7ae5' => '66',   // ИП Лебедев
            '48a586432d68c86bc69c61fc12b297e8' => '1962', // ИП Верховых
            '90f9edda148966d2bb53956c8dfef76c' => '68',   // Нал
            'e7d74d5c773842ee36bf48eae2e982fc' => '64',   // ООО Корзилла
        ],
    ];

    private const SKIP = [
        'SetVariableActivity', 'LogActivity', 'SetStateTitleActivity', 'CrmGetProductRowActivity', 'CrmGetRequisitesInfoActivity',
        'TerminateActivity', 'GetUserActivity', 'SetPermissionsActivity', 'DiskDetailActivity',
    ];

    private array $report = [];

    private array $xml = self::XML;

    private int $sort = 0;

    private int $templateId = 0;

    private array $stages = [];

    private array $pipelines = [];

    private array $users = [];

    private array $fields = [];

    /**
     * Шаблоны приложения-генератора документов (tmpId) → наши шаблоны
     * (doc_templates.external_id из crm.documentgenerator). Шаблонов
     * генератора в Битрикс24 нет — совпадают только эти; остальные DOCX
     * загружают в «Документы → Шаблоны» и выбирают в роботе.
     */
    private const GENERATOR = [
        '7392' => 't90', '235530' => 't90',  // Лист описи
        '104834' => 't66',                   // Доработка сайта Счёт-оферта
    ];

    /** Узлы БП по имени: тип, вид документа генератора. */
    private array $nodes = [];

    /** Подзадачи: имя шага-задачи → имена шагов, чьи задачи — родители. */
    private array $parents = [];

    /** Шаги, которые роботами не стали (вебхук «сделать задачу дочерней»): их прежних роботов убрать. */
    private array $dropped = [];

    public function __construct(private bool $activate = false, private bool $update = false, private ?Client $client = null, private bool $untouched = false) {}

    /** @return array{created: int, updated: int, skipped: int, active: int, todo: int, report: array} */
    public function run(array $template): array
    {
        $this->templateId = (int) $template['ID'];
        $this->stages = CrmStage::query()->whereIn('pipeline_id', CrmPipeline::query()->where('entity', 'deal')->pluck('id'))
            ->whereNotNull('external_id')->get()->groupBy('external_id')->all();
        $this->pipelines = CrmPipeline::query()->where('entity', 'deal')->whereNotNull('external_id')->get()->keyBy('external_id')->all();
        $this->users = User::query()->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->map(fn ($id) => (int) $id)->all();
        $this->fields = CrmField::query()->where('entity', 'deal')->get()->keyBy('code')->all();
        $this->loadXml();
        foreach ($template['TEMPLATE'] ?? [] as $node) {
            $this->learn($node);
        }

        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'active' => 0, 'todo' => 0];
        $robots = [];
        $ctx = ['category' => null, 'dnf' => [[]], 'stages' => null, 'delay' => null, 'notes' => [], 'each' => false, 'prules' => [], 'once' => null];
        foreach ($template['TEMPLATE'] ?? [] as $node) {
            $this->walk($node, $ctx, $robots);
        }
        foreach ($robots as $robot) {
            $existing = CrmRobot::query()->where('external_ref', $robot['external_ref'])->first();
            /* Правленного руками (updated_at позже created_at) с --untouched не трогаем. */
            $edited = $existing && $existing->updated_at && $existing->created_at && $existing->updated_at->greaterThan($existing->created_at->copy()->addMinute());
            if ($existing && (! $this->update || ($this->untouched && $edited))) {
                $stats['skipped']++;

                continue;
            }
            $robot['active'] = $existing && $existing->active ? true : $this->activate && $robot['complete'];
            $complete = $robot['complete'];
            unset($robot['complete'], $robot['bitrix_name']);
            if ($existing) {
                $existing->fill($robot);
                $existing->created_at = now();
                $existing->updated_at = now();
                $existing->save();
                $stats['updated']++;
            } else {
                CrmRobot::query()->create($robot + ['entity' => 'deal']);
                $stats['created']++;
            }
            $stats[$complete ? 'active' : 'todo']++;
            $this->report[$robot['pipeline_id']][$robot['stage_id']][] = ['title' => $robot['title'], 'type' => $robot['type'], 'complete' => $complete, 'note' => $robot['note']];
        }
        $this->linkParents();
        foreach ($this->dropped as $name) {
            CrmRobot::query()->where('external_ref', 'like', "bp{$this->templateId}:{$name}:%")->delete();
        }

        return $stats + ['report' => $this->report];
    }

    /** Роботы шага БП по имени (на всех стадиях). */
    private function robotIds(string $name): array
    {
        return CrmRobot::query()->where('external_ref', 'like', "bp{$this->templateId}:{$name}:%")->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Подзадачи: в настройки задачи — роботы, чьи задачи родительские. */
    private function linkParents(): void
    {
        foreach ($this->parents as $child => $parents) {
            $ids = [];
            foreach (array_unique($parents) as $parent) {
                $ids = array_merge($ids, $this->robotIds($parent));
            }
            if (! $ids) {
                continue;
            }
            foreach (CrmRobot::query()->where('external_ref', 'like', "bp{$this->templateId}:{$child}:%")->get() as $robot) {
                $settings = $robot->settings ?? [];
                if (($settings['parent_robots'] ?? null) == $ids) {
                    continue;
                }
                $settings['parent_robots'] = array_values(array_unique($ids));
                $robot->settings = $settings;
                $robot->timestamps = false;
                $robot->save();
            }
        }
    }

    /** XML_ID вариантов списков — из Битрикс24 по вебхуку, если он есть. */
    private function loadXml(): void
    {
        if (! $this->client) {
            return;
        }
        try {
            $start = 0;
            do {
                $page = $this->client->call('crm.deal.userfield.list', ['start' => $start]);
                foreach ($page['result'] ?? [] as $field) {
                    foreach ($field['LIST'] ?? [] as $item) {
                        if (! empty($item['XML_ID'])) {
                            $this->xml[strtolower($field['FIELD_NAME'])][(string) $item['XML_ID']] = (string) $item['ID'];
                        }
                    }
                }
                $start = $page['next'] ?? null;
            } while ($start);
        } catch (\Throwable) {
            /* Нет вебхука или сети — останутся известные значения. */
        }
    }

    /**
     * Варианты списков, которых нет в XML_ID: ветка «Lite» с условием
     * «Тариф = b536…» — значит, b536… это вариант «Lite».
     */
    private function learn(array $node): void
    {
        $p = $node['Properties'] ?? [];
        if (! empty($node['Name'])) {
            $kind = null;
            if (str_starts_with((string) ($node['Type'] ?? ''), 'rest_')) {
                $external = self::GENERATOR[(string) ($p['tmpId'] ?? '')] ?? null;
                $kind = ($external ? \Illuminate\Support\Facades\DB::table('doc_templates')->where('external_id', $external)->value('kind') : null)
                    ?? $this->kindOf((string) ($p['Title'] ?? ''));
            }
            $this->nodes[(string) $node['Name']] = ['type' => (string) ($node['Type'] ?? ''), 'kind' => $kind];
        }
        $rules = (array) ($p['fieldcondition'] ?? []);
        if (($node['Type'] ?? '') === 'IfElseBranchActivity' && count($rules) === 1) {
            [$field, $op, $value] = array_pad(array_values((array) $rules[0]), 3, '');
            $key = strtolower((string) $field);
            $title = mb_strtolower(trim((string) ($p['Title'] ?? '')));
            $def = $this->fields[$key] ?? null;
            if ($op === '=' && $def && $def->type === 'list' && $title !== '' && ! isset($this->xml[$key][$value]) && ! collect($def->options ?? [])->contains('id', (string) $value)) {
                $options = collect($def->options ?? []);
                $near = $options->filter(fn ($one) => str_contains($title, mb_strtolower($one['label'])) || str_contains(mb_strtolower($one['label']), $title));
                $match = $options->first(fn ($one) => mb_strtolower($one['label']) === $title) ?? ($near->count() === 1 ? $near->first() : null);
                if ($match) {
                    $this->xml[$key][(string) $value] = (string) $match['id'];
                }
            }
        }
        foreach ($node['Children'] ?? [] as $child) {
            $this->learn($child);
        }
    }

    /* ---------- Обход ---------- */

    /** Возвращает контекст после узла (стадия «протекает» дальше по последовательности). */
    private function walk(array $node, array $ctx, array &$robots): array
    {
        $type = (string) ($node['Type'] ?? '');
        $p = $node['Properties'] ?? [];

        switch ($type) {
            case 'SequentialWorkflowActivity':
            case 'SequenceActivity':
            case 'EmptyBlockActivity':
            case 'ParallelActivity':
                foreach ($node['Children'] ?? [] as $child) {
                    $ctx = $this->walk($child, $ctx, $robots);
                }

                return $ctx;
            case 'IfElseActivity':
                return $this->branches($node, $ctx, $robots);
            case 'ForEachActivity':
                $inner = $ctx + [];
                $inner['each'] = true;
                foreach ($node['Children'] ?? [] as $child) {
                    $inner = $this->walk($child, $inner, $robots);
                }

                return $ctx;
            case 'WhileActivity':
                return $ctx;
            case 'CrmDealStageListenActivity':
                $ctx['stages'] = array_values(array_filter((array) ($p['WaitForState'] ?? [])));
                $ctx['delay'] = null;

                return $ctx;
            case 'DelayActivity':
                $ctx['delay'] = $this->delay($p);

                return $ctx;
        }
        if (in_array($type, self::SKIP, true)) {
            return $ctx;
        }
        $this->action($node, $ctx, $robots);

        return $ctx;
    }

    private function branches(array $node, array $ctx, array &$robots): array
    {
        $previous = [];
        $outs = [];
        foreach ($node['Children'] ?? [] as $branch) {
            $p = $branch['Properties'] ?? [];
            $rules = $p['fieldcondition'] ?? $p['propertyvariablecondition'] ?? null;
            $inner = $ctx;
            if (! empty($p['mixedcondition'])) {
                /* Условие на товар из шага «для каждого товара» (название строки товаров). */
                [$prules, $notes] = $this->productRules((array) $p['mixedcondition']);
                $category = null;
                if ($ctx['each']) {
                    $dnf = [[]];
                    $inner['prules'] = array_merge($inner['prules'], $prules);
                } else {
                    $dnf = [$prules];
                }
                $previous[] = [[]];
            } elseif ($rules) {
                [$dnf, $category, $notes, $once] = $this->condition($rules, isset($p['propertyvariablecondition']));
                if ($once) {
                    $inner['once'] = $once;
                }
                $previous[] = $dnf;
            } else {
                /* «Иначе»: отрицание прежних веток, если они простые. */
                [$dnf, $category, $notes] = [$this->negate($previous), null, []];
                if ($dnf === null) {
                    $dnf = [[]];
                    $notes[] = 'Ветка «иначе» в Битрикс24: проверьте условие.';
                }
            }
            if ($category !== null) {
                $inner['category'] = $category;
            }
            $inner['dnf'] = $this->and($inner['dnf'], $dnf);
            $inner['notes'] = array_merge($inner['notes'], $notes);
            foreach ($branch['Children'] ?? [] as $child) {
                $inner = $this->walk($child, $inner, $robots);
            }
            $outs[] = $inner['stages'];
        }
        /* Стадия после развилки — если все ветки пришли к одной. */
        $outs = array_values(array_unique(array_map('json_encode', $outs)));
        if (count($outs) === 1) {
            $ctx['stages'] = json_decode($outs[0], true);
        }

        return $ctx;
    }

    /* ---------- Условия ---------- */

    /** @return array{0: array, 1: ?string, 2: string[]} DNF, воронка, пометки */
    private function condition(array $rules, bool $variables): array
    {
        /* Группы «или», в каждой — варианты «и» (переменная может дать несколько). */
        $groups = [[[]]];
        $category = null;
        $notes = [];
        $once = null;
        foreach ($rules as $i => $rule) {
            [$field, $op, $value, $join] = array_pad(array_values((array) $rule), 4, '0');
            if ($i > 0 && (string) $join === '1') {
                $groups[] = [[]];
            }
            if (! $variables && $field === 'CATEGORY_ID' && $op === '=') {
                $category = (string) $value;

                continue;
            }
            $one = $variables ? $this->variableRule((string) $field, (string) $op, (string) $value) : $this->fieldRule((string) $field, (string) $op, (string) $value);
            if (is_string($one)) {
                $notes[] = $one;

                continue;
            }
            if (isset($one['once'])) {
                $once = $one['once'];

                continue;
            }
            $last = count($groups) - 1;
            $groups[$last] = $this->and($groups[$last], $one['dnf'] ?? [[$one]]);
        }
        $dnf = [];
        foreach ($groups as $group) {
            foreach ($group as $and) {
                $dnf[] = $and;
            }
        }
        if (in_array([], $dnf, true)) {
            $dnf = [[]];
        }

        return [$dnf ?: [[]], $category, $notes, $once];
    }

    /** Правило по полю сделки или пояснение, почему не перенеслось. */
    private function fieldRule(string $field, string $op, string $value): array|string
    {
        $op = ['contain' => 'contain', '!contain' => '!contain', 'empty' => 'empty', '!empty' => '!empty', '=' => '=', '!=' => '!=', '>' => '>', '<' => '<', '>=' => '>=', '<=' => '<='][$op] ?? null;
        if (! $op) {
            return "Условие по полю {$field} с оператором, которого нет у роботов.";
        }
        $key = match ($field) {
            'PRODUCT_IDS_PRINTABLE', 'PRODUCT_IDS' => 'products',
            'OPPORTUNITY' => 'amount',
            'TITLE' => 'title',
            'ASSIGNED_BY_ID' => 'responsible_id',
            'STAGE_ID' => 'stage_id',
            default => str_starts_with($field, 'UF_CRM_') ? strtolower($field) : null,
        };
        if (! $key) {
            return "Условие по полю {$field} не перенесено.";
        }
        if (isset($this->xml[$key][$value])) {
            $value = $this->xml[$key][$value];
        } elseif (isset($this->fields[$key]) && $this->fields[$key]->type === 'list' && $value !== '' && ! collect($this->fields[$key]->options ?? [])->contains('id', $value)) {
            return "Условие «{$this->fields[$key]->title} {$op} {$value}»: вариант из Битрикс24 не найден.";
        }
        if ($key === 'responsible_id' && preg_match('/^user_(\d+)$/', $value, $m)) {
            $value = (string) ($this->users[(int) $m[1]] ?? $value);
        }
        if ($key === 'stage_id') {
            $value = (string) (($this->stages[$value] ?? collect())->first()?->id ?? $value);
        }

        return ['field' => $key, 'op' => $op, 'value' => $value];
    }

    /**
     * Переменные БП → условия по сделке: «количество товаров»; unikDesign
     * («уникальный дизайн» — в товарах есть «страниц» и «графических»);
     * seo — поле компании «Заказчик на SEO»; akt («задача на акт уже
     * была») — робот «только один раз для сделки».
     */
    private function variableRule(string $name, string $op, string $value): array|string
    {
        if (in_array($name, ['countItem', 'Variable1'], true)) {
            return ['field' => 'products_count', 'op' => $op, 'value' => $value];
        }
        if ($name === 'unikDesign') {
            $yes = [[['field' => 'products', 'op' => 'contain', 'value' => 'страниц'], ['field' => 'products', 'op' => 'contain', 'value' => 'графических']]];
            $no = [[['field' => 'products', 'op' => '!contain', 'value' => 'страниц']], [['field' => 'products', 'op' => '!contain', 'value' => 'графических']]];
            $truthy = ($op === '=' && $value === 'Y') || ($op === '!=' && $value !== 'Y');

            return ['dnf' => $truthy ? $yes : $no];
        }
        if ($name === 'seo' && in_array($op, ['empty', '!empty'], true)) {
            return ['field' => 'company.uf_crm_1720165453661', 'op' => $op, 'value' => ''];
        }
        if ($name === 'akt' && $op === '=' && $value === 'N') {
            return ['once' => 'bp'.$this->templateId.':akt'];
        }

        return "Условие на переменную БП «{$name}» не перенесено — задайте условие по полю сделки.";
    }

    /** Условия на название товара (mixedcondition по RowProductName). */
    private function productRules(array $rules): array
    {
        $out = [];
        $notes = [];
        foreach ($rules as $rule) {
            $field = (string) ($rule['field'] ?? '');
            $op = (string) ($rule['operator'] ?? '');
            if ($field !== 'RowProductName' || ! in_array($op, ['contain', '!contain', '=', '!='], true)) {
                $notes[] = "Условие на {$field} из другого шага БП не перенесено.";

                continue;
            }
            $out[] = ['field' => 'product', 'op' => $op, 'value' => (string) ($rule['value'] ?? '')];
        }

        return [$out, $notes];
    }

    /** Вид документа по названию шага генератора. */
    private function kindOf(string $title): string
    {
        $t = mb_strtolower(str_replace('ё', 'е', $title));

        return match (true) {
            str_contains($t, 'оферт') => 'offer',
            str_contains($t, 'лист') && str_contains($t, 'опис') => 'inventory',
            str_contains($t, 'допник') || str_contains($t, 'соглашен') => 'agreement',
            str_contains($t, 'прием') || str_contains($t, 'акт') => 'act',
            str_contains($t, 'договор') => 'contract',
            default => 'other',
        };
    }

    /** Как вид документа зовётся в подстановке: {{Номер договора}}. */
    private const KIND_WORD = ['contract' => 'договора', 'offer' => 'оферты', 'invoice' => 'счёта', 'act' => 'акта', 'inventory' => 'листа описи', 'agreement' => 'допсоглашения', 'quote' => 'кп'];

    private function and(array $a, array $b): array
    {
        $out = [];
        foreach ($a as $x) {
            foreach ($b as $y) {
                $out[] = array_merge($x, $y);
            }
        }

        return $out ?: [[]];
    }

    /** Отрицание прежних веток: только если каждая — одно правило. */
    private function negate(array $previous): ?array
    {
        $flip = ['=' => '!=', '!=' => '=', '>' => '<=', '<' => '>=', '>=' => '<', '<=' => '>', 'contain' => '!contain', '!contain' => 'contain', 'empty' => '!empty', '!empty' => 'empty'];
        $group = [];
        foreach ($previous as $dnf) {
            if (count($dnf) !== 1 || count($dnf[0]) > 1) {
                return null;
            }
            if ($dnf[0] === []) {
                continue;
            }
            $rule = $dnf[0][0];
            $rule['op'] = $flip[$rule['op']] ?? $rule['op'];
            $group[] = $rule;
        }

        return [$group];
    }

    private function rules(array $dnf): array
    {
        $out = [];
        foreach ($dnf as $g => $group) {
            foreach ($group as $i => $rule) {
                $out[] = $rule + ['join' => $g > 0 && $i === 0 ? 'or' : 'and'];
            }
        }

        return $out;
    }

    /* ---------- Действия ---------- */

    private function action(array $node, array $ctx, array &$robots): void
    {
        $type = (string) $node['Type'];
        $p = $node['Properties'] ?? [];
        $title = trim((string) ($p['Title'] ?? $type)) ?: $type;
        $notes = $ctx['notes'];
        if ($ctx['each'] && $type !== 'Task2Activity') {
            $notes[] = 'В Битрикс24 этот шаг выполнялся для каждого товара сделки — здесь один раз.';
        }
        $complete = true;
        $settings = [];
        $robotType = 'bitrix';

        switch ($type) {
            case 'Task2Activity':
                $f = $p['Fields'] ?? [];
                $robotType = 'task';
                [$deadline, $unit, $ok] = $this->deadline((string) ($f['DEADLINE'] ?? ''));
                $complete = $ok;
                if (! $ok) {
                    $notes[] = 'Срок из Битрикс24 не разобран: '.$f['DEADLINE'];
                }
                $settings = [
                    'title' => $this->text((string) ($f['TITLE'] ?? $title), $complete, $notes),
                    'description' => $this->text((string) ($f['DESCRIPTION'] ?? ''), $complete, $notes),
                    'responsible' => $this->who($f['RESPONSIBLE_ID'] ?? 'author', $complete, $notes),
                    'creator' => $this->who($f['CREATED_BY'] ?? 'author', $complete, $notes),
                    'accomplices' => $this->who($f['ACCOMPLICES'] ?? [], $complete, $notes, true),
                    'auditors' => $this->who($f['AUDITORS'] ?? [], $complete, $notes, true),
                    'deadline_value' => $deadline,
                    'deadline_unit' => $unit,
                    'priority' => ['0' => 'low', '1' => 'normal', '2' => 'high'][(string) ($f['PRIORITY'] ?? '1')] ?? 'normal',
                    'needs_review' => ($f['TASK_CONTROL'] ?? 'N') === 'Y',
                    'checklist' => implode("\n", array_filter(array_map(fn ($one) => is_array($one) ? (string) ($one['TITLE'] ?? $one['title'] ?? '') : (string) $one, (array) ($p['CheckListItems'] ?? [])))),
                ];
                if ($ctx['each']) {
                    $settings['each_product'] = true;
                    $settings['product_rules'] = $ctx['prules'] ? array_map(fn ($r) => $r + ['join' => 'and'], $ctx['prules']) : null;
                }
                if (preg_match('/^\{=(A[0-9_]+):TaskId\}$/', trim((string) ($f['PARENT_ID'] ?? '')), $m)) {
                    $this->parents[(string) ($node['Name'] ?? '')][] = $m[1];
                }
                break;
            case 'IMNotifyActivity':
            case 'ImMessageActivity':
                $robotType = 'notify';
                $text = $type === 'IMNotifyActivity' ? (string) ($p['MessageSite'] ?? '') : (string) ($p['MessageFields']['MessageText'] ?? '');
                $settings = [
                    'to' => $this->who($p['MessageUserTo'] ?? [], $complete, $notes, true),
                    'from' => $this->who($p['MessageUserFrom'] ?? 'author', $complete, $notes),
                    'text' => $this->text($text, $complete, $notes),
                    'link' => true,
                ];
                break;
            case 'SetFieldActivity':
                $values = (array) ($p['FieldValue'] ?? []);
                if (isset($values['STAGE_ID']) && count($values) === 1) {
                    $stage = ($this->stages[(string) $values['STAGE_ID']] ?? collect())->first();
                    $robotType = 'stage';
                    $settings = ['stage_id' => $stage?->id];
                    if (! $stage) {
                        $complete = false;
                        $notes[] = 'Стадия '.$values['STAGE_ID'].' не найдена.';
                    }
                    break;
                }
                $robotType = 'field';
                $rows = [];
                foreach ($values as $code => $value) {
                    $key = match ($code) {
                        'TITLE' => 'title', 'OPPORTUNITY' => 'amount', 'CLOSEDATE' => 'close_date', 'COMMENTS' => 'comments',
                        default => str_starts_with($code, 'UF_CRM_') ? strtolower($code) : null,
                    };
                    if (! $key || ($key !== 'title' && $key !== 'amount' && $key !== 'close_date' && $key !== 'comments' && ! isset($this->fields[$key]))) {
                        $complete = false;
                        $notes[] = "Поле {$code} не найдено.";

                        continue;
                    }
                    $value = is_array($value) ? implode(', ', $value) : (string) $value;
                    $rows[] = ['field' => $key, 'value' => $this->xml[$key][$value] ?? $this->text($value, $complete, $notes)];
                }
                $settings = ['values' => $rows];
                break;
            case 'WebHookActivity':
                /* «Сделать задачу дочерней» в журнале — у нас подзадача прямо в роботе задачи. */
                if (preg_match('/method=tasksetparrent&parrenttaskID=\{=(A[0-9_]+):TaskId\}&taskID=\{=(A[0-9_]+):TaskId\}/', (string) ($p['Handler'] ?? ''), $m)) {
                    $this->parents[$m[2]][] = $m[1];
                    $this->dropped[] = (string) ($node['Name'] ?? '');

                    return;
                }
                $robotType = 'webhook';
                $settings = ['url' => $this->text(trim((string) ($p['Handler'] ?? '')), $complete, $notes), 'method' => 'POST', 'body' => ''];
                break;
            case 'CrmChangeStatusActivity':
                $stage = ($this->stages[(string) ($p['TargetStatus'] ?? '')] ?? collect())->first();
                $robotType = 'stage';
                $settings = ['stage_id' => $stage?->id];
                if (! $stage) {
                    $complete = false;
                    $notes[] = 'Стадия '.($p['TargetStatus'] ?? '').' не найдена.';
                }
                break;
            case 'CreateCrmDealDocumentActivity':
                $f = $p['Fields'] ?? [];
                $category = (string) ($f['CATEGORY_ID'] ?? '0');
                $stageCode = (string) ($f['STAGE_ID'] ?? 'NEW');
                $stage = ($this->stages[$category === '0' ? $stageCode : "C{$category}:{$stageCode}"] ?? collect())->first()
                    ?? ($this->pipelines[$category] ?? null)?->stages()->orderBy('sort')->first();
                $robotType = 'deal';
                $rows = [];
                foreach ($f as $code => $value) {
                    if (str_starts_with($code, 'UF_CRM_') && isset($this->fields[strtolower($code)]) && (string) $value !== '') {
                        $key = strtolower($code);
                        $rows[] = ['field' => $key, 'value' => $this->xml[$key][(string) $value] ?? $this->text((string) $value, $complete, $notes)];
                    }
                }
                $settings = [
                    'stage_id' => $stage?->id,
                    'title' => $this->text((string) ($f['TITLE'] ?? '{{Название}}'), $complete, $notes),
                    'responsible' => $this->who($f['ASSIGNED_BY_ID'] ?? 'author', $complete, $notes),
                    'copy' => false,
                    'values' => $rows,
                ];
                if (! $stage) {
                    $complete = false;
                    $notes[] = 'Не найдена воронка новой сделки.';
                }
                $notes[] = 'Компания копируется из исходной сделки, только если включить «Скопировать».';
                break;
            case 'MailActivity':
                $robotType = 'mail';
                $to = [];
                $toUsers = [];
                foreach (array_merge((array) ($p['MailUserToArray'] ?? []), preg_split('/[,;]\s*/', (string) ($p['MailUserTo'] ?? ''))) as $one) {
                    $one = trim((string) $one);
                    if ($one === '') {
                        continue;
                    }
                    if (str_contains($one, 'ASSIGNED_BY_EMAIL') || $one === 'author') {
                        $toUsers[] = 'responsible';
                    } elseif (preg_match('/^user_(\d+)$/', $one)) {
                        $toUsers = array_merge($toUsers, $this->who($one, $complete, $notes, true));
                    } else {
                        $to[] = $this->text(str_replace(['{=Document:COMPANY.EMAIL}', '{=Document:CONTACT.EMAIL}', '{=Document:EMAIL}'], ['{{Почта компании}}', '{{Почта контакта}}', '{{Почта контакта}}'], $one), $complete, $notes);
                    }
                }
                $settings = [
                    'to' => implode(', ', array_unique($to)),
                    'to_users' => array_values(array_unique($toUsers)),
                    'subject' => $this->text((string) ($p['MailSubject'] ?? ''), $complete, $notes),
                    'text' => $this->text((string) ($p['MailText'] ?? ''), $complete, $notes),
                    'attach' => '',
                ];
                if (! $to && ! $toUsers) {
                    $complete = false;
                    $notes[] = 'Не разобран получатель письма.';
                }
                break;
            case 'CrmConvertDocumentActivity':
                $robotType = 'invoice';
                $settings = ['responsible' => $this->who($p['Responsible'] ?? 'author', $complete, $notes), 'title' => '', 'pay_days' => ''];
                break;
            case 'CrmAddProductRow':
                $robotType = 'products';
                $product = \App\Models\CrmProduct::query()->where('external_id', (string) ($p['ProductId'] ?? ''))->first();
                $settings = ['mode' => 'add', 'product_id' => $product?->id, 'quantity' => (string) (($p['RowQuantity'] ?? '') ?: '1'), 'price' => (string) ($p['RowPriceAccount'] ?? ''), 'recalc' => true];
                if (! $product) {
                    $complete = false;
                    $notes[] = 'Товар Битрикс24 №'.($p['ProductId'] ?? '?').' не найден среди перенесённых.';
                }
                break;
            case 'CrmRemoveProductRow':
                $robotType = 'products';
                $settings = ['mode' => 'clear', 'recalc' => true];
                break;
            case 'StartWorkflowActivity':
                if ((string) ($p['TemplateId'] ?? '') === '716') {
                    $robotType = 'register';
                    $settings = ['kind' => 'contract', 'document_robots' => [], 'comment' => ''];
                    break;
                }
                $complete = false;
                $notes[] = 'Запуск другого БП Битрикс24 (шаблон №'.($p['TemplateId'] ?? '?').').';
                break;
            default:
                if (str_starts_with($type, 'rest_') && isset($p['tmpId'])) {
                    $robotType = 'document';
                    $external = self::GENERATOR[(string) $p['tmpId']] ?? null;
                    $template = $external ? \Illuminate\Support\Facades\DB::table('doc_templates')->where('external_id', $external)->first() : null;
                    $settings = ['template_id' => $template?->id, 'my_company' => 'auto', 'stamps' => null];
                    if (! $template) {
                        $complete = false;
                        $notes[] = 'Шаблона «'.$title.'» (приложение-генератор, шаблон '.$p['tmpId'].') в портале нет: загрузите DOCX в «Документы → Шаблоны» и выберите его здесь.';
                    }
                    $notes[] = 'Своя компания (ООО или ИП) — по полю «Способ оплаты».';
                    break;
                }
                $complete = false;
                $notes[] = match (true) {
                    str_starts_with($type, 'rest_') => 'В Битрикс24 здесь приложение-генератор делало документ (договор/акт) по шаблону '.($p['tmpId'] ?? '?').'. Перенесите шаблон в документы портала.',
                    $type === 'MailActivity' => 'Письмо «'.($p['MailSubject'] ?? '').'» — отправка почты пока не подключена.',
                    $type === 'CrmConvertDocumentActivity' => 'В Битрикс24 создавался счёт на основании сделки — счета в портале пока только для просмотра.',
                    $type === 'StartWorkflowActivity' => 'Запуск другого БП Битрикс24 (шаблон №'.($p['TemplateId'] ?? '?').').',
                    $type === 'ImAddMessageToGroupChatActivity' => 'Сообщение в групповой чат Битрикс24 №'.($p['ChatId'] ?? '?').': «'.mb_substr((string) ($p['MessageFields']['MessageText'] ?? ''), 0, 200).'». Выберите чат или замените уведомлением.',
                    in_array($type, ['CrmAddProductRow', 'CrmRemoveProductRow'], true) => 'Добавление или удаление товара в сделке — такого робота пока нет.',
                    default => "Шаг Битрикс24 {$type}.",
                };
        }

        $stageIds = $this->targetStages($ctx);
        if (! $stageIds) {
            return;
        }
        $rules = $this->rules($ctx['dnf']);
        if (count($rules) > 40) {
            $rules = [];
            $complete = false;
            $notes[] = 'Условие из Битрикс24 слишком сложное — задайте вручную.';
        }
        if ($ctx['once']) {
            $settings['once'] = true;
            $settings['once_key'] = $ctx['once'];
        }
        /* Любая пометка (кроме справочной) — перенесён не целиком: робот ждёт проверки. */
        if (array_filter($notes, fn ($n) => ! str_starts_with($n, 'Компания копируется') && ! str_starts_with($n, 'Своя компания'))) {
            $complete = false;
        }
        $name = (string) ($node['Name'] ?? md5(json_encode($p)));
        foreach ($stageIds as $stage) {
            $robots[] = [
                'pipeline_id' => $stage->pipeline_id,
                'stage_id' => $stage->id,
                'type' => $robotType,
                'title' => mb_substr($title, 0, 250),
                'settings' => $settings,
                'conditions' => $rules ?: null,
                'delay' => $ctx['delay'],
                'note' => trim('Перенесено из БП Битрикс24 №'.$this->templateId.'.'.($notes ? "\n".implode("\n", array_unique(array_map(fn ($n) => preg_replace('/\s+/u', ' ', $n), $notes))) : '')),
                'external_ref' => mb_substr("bp{$this->templateId}:{$name}:{$stage->id}", 0, 120),
                'sort' => $this->sort += 10,
                'complete' => $complete && $robotType !== 'bitrix',
            ];
        }
    }

    /** Стадии для робота: ждали стадию — она (в своей воронке), иначе первая стадия воронки. */
    private function targetStages(array $ctx): array
    {
        $out = [];
        if ($ctx['stages']) {
            foreach ($ctx['stages'] as $code) {
                foreach ($this->stages[$code] ?? [] as $stage) {
                    $pipeline = collect($this->pipelines)->first(fn ($one) => $one->id === $stage->pipeline_id);
                    if ($ctx['category'] === null || ($pipeline && (string) $pipeline->external_id === (string) $ctx['category'])) {
                        $out[$stage->id] = $stage;
                    }
                }
            }

            return array_values($out);
        }
        $pipeline = $ctx['category'] !== null ? ($this->pipelines[$ctx['category']] ?? null) : null;
        $first = $pipeline?->stages()->orderBy('sort')->first();

        return $first ? [$first] : [];
    }

    /* ---------- Значения ---------- */

    /** Сотрудники БП → «responsible», «u:12», … */
    private function who(mixed $value, bool &$complete, array &$notes, bool $many = false): array
    {
        $out = [];
        foreach ((array) $value as $one) {
            $one = trim((string) $one);
            if ($one === '') {
                continue;
            }
            if ($one === 'author' || str_contains($one, 'ASSIGNED_BY') || $one === '{=Template:TargetUser}') {
                $out[] = 'responsible';
            } elseif (str_contains($one, 'CREATED_BY')) {
                $out[] = 'creator';
            } elseif (preg_match('/^user_(\d+)$/', $one, $m)) {
                if (isset($this->users[(int) $m[1]])) {
                    $out[] = 'u:'.$this->users[(int) $m[1]];
                } else {
                    $complete = false;
                    $notes[] = "Сотрудник Битрикс24 №{$m[1]} не найден среди перенесённых.";
                }
            } elseif (preg_match('/\{=Document:(UF_CRM_\w+)\}/', $one, $m)) {
                $out[] = 'f:'.strtolower($m[1]);
            } else {
                $complete = false;
                $notes[] = "Сотрудник «{$one}» из БП не разобран — выбран ответственный за сделку.";
                $out[] = 'responsible';
            }
        }

        return $many ? array_values(array_unique($out)) : array_slice($out ?: ['responsible'], 0, 1);
    }

    /** Подстановки БП {=Document:…} → {{…}}; ссылки на шаги {=A…}, переменные — не переносятся. */
    private function text(string $text, bool &$complete, array &$notes): string
    {
        $text = str_replace(['https://korzilla.bitrix24.ru{=Document:URL}', 'korzilla.bitrix24.ru{=Document:URL}'], '{{Ссылка}}', trim($text));
        $text = preg_replace_callback('/\{=Document:([A-Z0-9_.]+)\}/', function ($m) use (&$complete, &$notes) {
            $code = $m[1];
            $known = [
                'ID' => 'ID', 'TITLE' => 'Название', 'OPPORTUNITY' => 'Сумма', 'CURRENCY_ID' => 'Валюта', 'URL' => 'Ссылка',
                'COMPANY.TITLE' => 'Компания', 'COMPANY_TITLE' => 'Компания', 'COMPANY_ID_PRINTABLE' => 'Компания', 'CONTACT_ID_PRINTABLE' => 'Контакт',
                'ASSIGNED_BY_PRINTABLE' => 'Ответственный', 'ASSIGNED_BY_EMAIL' => 'Почта ответственного', 'ASSIGNED_BY_ID_PRINTABLE' => 'Ответственный',
                'PRODUCT_IDS_PRINTABLE' => 'Товары', 'CATEGORY_ID_PRINTABLE' => 'Воронка', 'STAGE_ID_PRINTABLE' => 'Стадия', 'CLOSEDATE' => 'Дата завершения',
                'COMMENTS' => 'Комментарий', 'COMPANY.PHONE' => 'Телефон компании', 'COMPANY.EMAIL' => 'Почта компании',
            ];
            if (isset($known[$code])) {
                return '{{'.$known[$code].'}}';
            }
            if (preg_match('/^(UF_CRM_\w+?)(?:_PRINTABLE)?$/', $code, $f)) {
                return '{{'.strtolower($f[1]).'}}';
            }
            $complete = false;
            $notes[] = "Подстановка {=Document:{$code}} не перенесена.";

            return '{=Document:'.$code.'}';
        }, $text);
        $text = str_replace('{=System:Now}', '{{Сегодня}}', $text);
        /* Значения других шагов: номер/дата/ссылка документа генератора, строка товара. */
        $text = preg_replace_callback('/\{=(A[0-9_]+):(docNumber|docDate|publicLink|RowProductName|RowSumAccount|RowPriceAccount|RowQuantity)\}/', function ($m) {
            $node = $this->nodes[$m[1]] ?? null;
            if (! $node) {
                return $m[0];
            }
            if (str_starts_with($node['type'], 'rest_')) {
                $word = self::KIND_WORD[$node['kind'] ?? ''] ?? 'документа';

                return '{{'.['docNumber' => 'Номер', 'docDate' => 'Дата', 'publicLink' => 'Ссылка'][$m[2]].' '.$word.'}}';
            }
            if ($node['type'] === 'CrmGetProductRowActivity') {
                return '{{'.['RowProductName' => 'Товар', 'RowSumAccount' => 'Сумма товара', 'RowPriceAccount' => 'Цена товара', 'RowQuantity' => 'Количество товара'][$m[2]].'}}';
            }

            return $m[0];
        }, $text);
        if (preg_match_all('/\{=(A[0-9_]+|Variable|Template|Constant):([^}]+)\}/', $text, $all)) {
            $complete = false;
            foreach (array_unique($all[0]) as $one) {
                $notes[] = str_starts_with($one, '{=A')
                    ? "Значение {$one} давал другой шаг БП (генератор документа и т. п.) — его здесь нет."
                    : "Переменная БП {$one} не перенесена.";
            }
        }

        return $text;
    }

    /** Срок задачи: «через N раб. дней», «+Nd» или из поля. */
    private function deadline(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return ['', 'wd', true];
        }
        if (preg_match('/^=addworkdays\(\{=System:Now\},\s*(\d+)\s*\)$/i', $raw, $m)) {
            return [$m[1], 'wd', true];
        }
        if (preg_match('/^=addworkdays\(\{=System:Now\},\s*\{=Document:(UF_CRM_\w+)\}\s*\)$/i', $raw, $m)) {
            return ['{{'.strtolower($m[1]).'}}', 'wd', true];
        }
        /* Выражение: «({=Document:UF_…}*80%)» → «({{uf_…}}*80/100)», считает Template::number. */
        if (preg_match('/^=addworkdays\(\{=System:Now\},\s*(.+)\)$/i', $raw, $m)) {
            $expr = preg_replace_callback('/\{=Document:(UF_CRM_\w+)\}/', fn ($f) => '{{'.strtolower($f[1]).'}}', $m[1]);
            $expr = preg_replace('/(\d+(?:\.\d+)?)%/', '$1/100', $expr);
            if (preg_match('/^(?:\{\{uf_crm_\w+\}\}|[\d.\s+\-*\/()])+$/', $expr)) {
                return [trim($expr), 'wd', true];
            }
        }
        if (preg_match('/^=dateadd\(\{=System:Now\},\s*"\+?(\d+)([dhm])"\s*\)$/i', $raw, $m)) {
            return [$m[1], strtolower($m[2]), true];
        }

        return ['', 'wd', false];
    }

    private function delay(array $p): ?array
    {
        if (! empty($p['TimeoutTime']) && preg_match('/addworkdays\(\{=System:Now\},\s*(\{=Document:(UF_CRM_\w+)\}|\d+)\s*\)/i', (string) $p['TimeoutTime'], $m)) {
            return ['type' => 'after', 'value' => isset($m[2]) && $m[2] !== '' ? '{{'.strtolower($m[2]).'}}' : $m[1], 'unit' => 'wd', 'field' => null];
        }
        if (! empty($p['TimeoutDuration'])) {
            $unit = ['s' => 'm', 'm' => 'm', 'h' => 'h', 'd' => 'd'][(string) ($p['TimeoutDurationType'] ?? 'm')] ?? 'm';

            return ['type' => 'after', 'value' => (string) $p['TimeoutDuration'], 'unit' => $unit, 'field' => null];
        }

        return null;
    }
}
