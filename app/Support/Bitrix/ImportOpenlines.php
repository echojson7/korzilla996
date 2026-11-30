<?php

namespace App\Support\Bitrix;

use App\Models\Openline;
use App\Support\Openlines;
use Illuminate\Support\Facades\DB;

/**
 * Открытые линии из Битрикс24: настройки линий из выгрузки
 * imopenlines.config.get (bitrix24-export/openlines-config.json) и
 * виджеты сайта (crm.button.list) — цвет кнопки. Повторный запуск
 * обновляет линии по openlines.bitrix_id и ничего не дублирует;
 * настройки, поменянные уже в портале, переписывает только --update.
 */
class ImportOpenlines
{
    private const DAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    /** @return array{created: int, updated: int, skipped: int, operators: int, missing: int[]} */
    public function config(array $export, bool $update = false): array
    {
        $report = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'operators' => 0, 'missing' => []];
        $colors = [];
        foreach ($export['buttons'] ?? [] as $button) {
            $lineId = (int) ($button['ITEMS']['openline']['ID'] ?? 0);
            if ($lineId && ($button['ACTIVE'] ?? 'N') === 'Y') {
                $colors[$lineId] = [
                    'color' => (string) ($button['BACKGROUND_COLOR'] ?? ''),
                    'position' => str_contains((string) ($button['LOCATION_DISPLAY'] ?? ''), 'слева') ? 'left' : 'right',
                    'hello' => (string) ($button['SETTINGS']['HELLO']['CONDITIONS'][0]['TEXT'] ?? ''),
                ];
            }
        }
        $users = DB::table('users')->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id');
        foreach ($export['configs'] ?? [] as $row) {
            $bitrixId = (int) $row['ID'];
            $line = Openline::query()->where('bitrix_id', $bitrixId)->first();
            if ($line && ! $update) {
                $report['skipped']++;

                continue;
            }
            $data = $this->map($row, $colors[$bitrixId] ?? null);
            DB::transaction(function () use (&$line, $data, $bitrixId, $row, $users, &$report) {
                if ($line) {
                    $line->update($data);
                    $report['updated']++;
                } else {
                    $line = Openline::query()->create($data + ['bitrix_id' => $bitrixId, 'sort' => $bitrixId * 10]);
                    $report['created']++;
                }
                $queue = [];
                foreach (array_values((array) ($row['QUEUE'] ?? [])) as $i => $bitrixUser) {
                    $userId = $users[(int) $bitrixUser] ?? null;
                    if (! $userId) {
                        $report['missing'][] = (int) $bitrixUser;

                        continue;
                    }
                    $queue[] = (int) $userId;
                    DB::table('openline_operators')->updateOrInsert(['openline_id' => $line->id, 'user_id' => $userId], ['sort' => $i, 'created_at' => now(), 'updated_at' => now()]);
                    $report['operators']++;
                }
                DB::table('openline_operators')->where('openline_id', $line->id)->whereNotIn('user_id', $queue ?: [0])->delete();
            });
        }
        $report['missing'] = array_values(array_unique($report['missing']));

        return $report;
    }

    private function map(array $row, ?array $button): array
    {
        $yes = fn (string $key) => ($row[$key] ?? 'N') === 'Y';
        $text = fn (string $key) => Openlines::plain((string) ($row[$key] ?? ''));
        $operatorName = ($row['OPERATOR_DATA'] ?? '') === 'hide' ? (string) ($row['DEFAULT_OPERATOR_DATA']['NAME'] ?? '') : '';
        $texts = [
            'welcome' => $text('WELCOME_MESSAGE_TEXT'),
            'offline' => $text('WORKTIME_DAYOFF_TEXT'),
            'no_answer' => $text('NO_ANSWER_TEXT'),
            /* Тексты при закрытии — только если в Битриксе правило «текст». */
            'close' => ($row['CLOSE_RULE'] ?? '') === 'text' ? $text('CLOSE_TEXT') : '',
            'auto_close' => ($row['AUTO_CLOSE_RULE'] ?? '') === 'text' ? $text('AUTO_CLOSE_TEXT') : '',
            'vote' => $text('VOTE_MESSAGE_1_TEXT'),
            'vote_like' => $text('VOTE_MESSAGE_1_LIKE'),
            'vote_dislike' => $text('VOTE_MESSAGE_1_DISLIKE'),
        ];
        $widget = array_filter([
            'title' => trim((string) $row['LINE_NAME']),
            'operator_name' => $operatorName,
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($button['color'] ?? '')) ? strtolower($button['color']) : null,
            'position' => $button['position'] ?? null,
            'subtitle' => ($button['hello'] ?? '') !== '' ? mb_substr($button['hello'], 0, 200) : null,
        ], fn ($v) => $v !== null && $v !== '');
        $queueType = in_array($row['QUEUE_TYPE'] ?? '', Openline::QUEUE_TYPES, true) ? $row['QUEUE_TYPE'] : 'all';

        return [
            'title' => trim((string) $row['LINE_NAME']) ?: 'Линия '.$row['ID'],
            'active' => $yes('ACTIVE'),
            'queue_type' => $queueType,
            'queue_time' => max(10, (int) ($row['QUEUE_TIME'] ?? 60)),
            'crm_mode' => $yes('CRM') && ($row['CRM_CREATE'] ?? '') === 'lead' ? 'lead' : 'none',
            'texts' => $texts,
            'widget' => $widget,
            'options' => [
                'welcome' => $yes('WELCOME_MESSAGE'),
                'vote' => $yes('VOTE_MESSAGE'),
                'auto_close_time' => (int) ($row['AUTO_CLOSE_TIME'] ?? 0),
                'no_answer_time' => (int) ($row['NO_ANSWER_TIME'] ?? 600),
                'full_close_time' => (int) ($row['FULL_CLOSE_TIME'] ?? 30),
            ],
            'worktime' => [
                'enabled' => $yes('WORKTIME_ENABLE'),
                'from' => Openline::hm($row['WORKTIME_FROM'] ?? '9'),
                'to' => Openline::hm($row['WORKTIME_TO'] ?? '18'),
                'timezone' => (string) ($row['WORKTIME_TIMEZONE'] ?? '') ?: 'Europe/Moscow',
                'dayoff' => array_values(array_intersect(self::DAYS, (array) ($row['WORKTIME_DAYOFF'] ?? []))),
                'holidays' => array_values(array_filter((array) ($row['WORKTIME_HOLIDAYS'] ?? []), fn ($d) => preg_match('/^\d{2}\.\d{2}$/', (string) $d))),
            ],
        ];
    }
}
