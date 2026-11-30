<?php

namespace App\Support\Bitrix;

use App\Models\Chat;
use App\Models\Openline;
use App\Models\OpenlineSession;
use App\Models\OpenlineVisitor;
use App\Support\Openlines;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Открытые линии из Битрикс24: настройки линий из выгрузки
 * imopenlines.config.get (bitrix24-export/openlines-config.json) и
 * виджеты сайта (crm.button.list) — цвет кнопки. Повторный запуск
 * обновляет линии по openlines.bitrix_id и ничего не дублирует;
 * настройки, поменянные уже в портале, переписывает только --update.
 *
 * История (history): сеансы линий по imopenlines.session.history.get —
 * перебором номеров сеансов пачками по 50 (batch), до последнего сеанса
 * из дел CRM (IMOPENLINES_SESSION). Сеанс → openline_sessions.bitrix_id,
 * сообщения → messages.external_id «ol:{id}», посетитель →
 * openline_visitors.external_id «bitrix:{id}». Повторный запуск дописывает
 * только новое. Каждая запись — своя короткая транзакция.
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

    /* ---------- История переписки ---------- */

    private array $users = [];

    private array $crm = [];

    /**
     * @param  callable(int $done, int $last, array $report): void  $tick
     * @return array<string, int>
     */
    public function history(Client $bitrix, int $from, ?int $to, callable $tick): array
    {
        $report = ['sessions' => 0, 'updated' => 0, 'messages' => 0, 'empty' => 0, 'no_line' => 0, 'truncated' => 0];
        $to ??= $this->lastSession($bitrix) + 50;
        $this->users = DB::table('users')->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->map(fn ($id) => (int) $id)->all();
        foreach (['lead' => 'crm_leads', 'contact' => 'crm_contacts', 'deal' => 'crm_deals'] as $kind => $table) {
            $this->crm[$kind] = DB::table($table)->whereNotNull('external_id')->pluck('id', 'external_id')->map(fn ($id) => (int) $id)->all();
        }
        $lines = Openline::query()->whereNotNull('bitrix_id')->get()->keyBy('bitrix_id');
        for ($start = max(1, $from); $start <= $to; $start += 50) {
            $cmd = [];
            foreach (range($start, min($to, $start + 49)) as $id) {
                $cmd['s'.$id] = 'imopenlines.session.history.get?'.http_build_query(['SESSION_ID' => $id]);
            }
            $body = $bitrix->call('batch', ['halt' => 0, 'cmd' => $cmd]);
            foreach ((array) ($body['result']['result'] ?? []) as $key => $history) {
                if (! is_array($history) || empty($history['message'])) {
                    $report['empty']++;

                    continue;
                }
                $this->write(function () use ($key, $history, $lines, &$report) {
                    $this->session((int) substr($key, 1), $history, $lines, $report);
                });
            }
            $tick(min($to, $start + 49), $to, $report);
        }
        $report['linked'] = $this->linkCards();

        return $report;
    }

    /** Номер последнего сеанса — по делам CRM «Диалог в открытой линии». */
    private function lastSession(Client $bitrix): int
    {
        $body = $bitrix->call('crm.activity.list', ['filter' => ['PROVIDER_ID' => 'IMOPENLINES_SESSION'], 'order' => ['ID' => 'DESC'], 'select' => ['ID', 'ASSOCIATED_ENTITY_ID']]);

        return (int) collect($body['result'] ?? [])->max(fn ($row) => (int) ($row['ASSOCIATED_ENTITY_ID'] ?? 0));
    }

    private function session(int $bitrixId, array $history, $lines, array &$report): void
    {
        $chat = $history['chat'][(string) ($history['chatId'] ?? '')] ?? (is_array($history['chat'] ?? null) ? reset($history['chat']) : null);
        $parts = explode('|', (string) ($chat['entityId'] ?? ''));
        $line = $lines[(int) ($parts[1] ?? 0)] ?? null;
        if (! $line) {
            $report['no_line']++;

            return;
        }
        if (! empty($history['hasNextPage'])) {
            $report['truncated']++;
        }
        $visitorBitrix = (string) ($parts[3] ?? '');
        $people = collect($history['users'] ?? [])->keyBy(fn ($u) => (string) ($u['id'] ?? ''));
        $visitorName = trim((string) ($people->get($visitorBitrix)['name'] ?? '')) ?: null;
        $visitor = OpenlineVisitor::query()->firstOrCreate(['external_id' => 'bitrix:'.($visitorBitrix ?: 'chat'.($history['chatId'] ?? $bitrixId))], [
            'token' => Str::random(48),
            'name' => $visitorName ? Str::limit($visitorName, 200, '') : null,
        ]);
        $connector = (string) ($parts[0] ?? '');
        $session = OpenlineSession::query()->where('bitrix_id', $bitrixId)->first();
        $fresh = ! $session;
        if (! $session) {
            $session = OpenlineSession::query()->create([
                'bitrix_id' => $bitrixId, 'openline_id' => $line->id, 'visitor_id' => $visitor->id, 'status' => 'closed',
                'source' => match ($connector) { 'livechat' => 'widget', 'telegrambot' => 'telegram', default => Str::limit($connector ?: 'bitrix', 16, '') },
            ]);
        }
        $chatRow = Chat::query()->firstOrCreate(['entity' => $session->entity()], ['type' => 'group', 'title' => 'Открытая линия: '.$visitor->label()]);
        $files = collect($history['files'] ?? [])->keyBy(fn ($f) => (string) ($f['id'] ?? ''));
        $rows = [];
        $firstVisitor = $firstAnswer = $last = $created = null;
        $operator = null;
        $lastVisitorKey = null;
        foreach (collect($history['message'])->sortKeys() as $message) {
            $sender = (string) ($message['senderid'] ?? $message['author_id'] ?? '0');
            $at = $this->moment($message['date'] ?? null);
            $raw = preg_replace('~\[USER=(\d+)[^\]]*\](.*?)\[/USER\]~is', '$2', (string) ($message['text'] ?? ''));
            $text = ImportDiscussions::text($raw);
            $names = [];
            foreach ((array) ($message['params']['FILE_ID'] ?? []) as $fileId) {
                $names[] = '📎 '.($files->get((string) $fileId)['name'] ?? 'файл');
            }
            $body = trim(implode("\n", array_filter([$text, implode("\n", $names)])));
            if ($body === '') {
                continue;
            }
            $created ??= $at;
            $last = $at;
            $meta = [];
            $userId = null;
            $kind = 'text';
            if ($sender === '0') {
                $kind = 'system';
                $meta = ['from' => 'system'];
            } elseif ($sender === $visitorBitrix || ($people->get($sender)['connector'] ?? false)) {
                $meta = ['from' => 'visitor'];
                $firstVisitor ??= $at;
                $lastVisitorKey = 'ol:'.$message['id'];
            } elseif ($people->get($sender)['bot'] ?? false) {
                $meta = ['from' => 'bot'];
            } else {
                $userId = $this->users[(int) $sender] ?? null;
                $meta = ['from' => 'operator'] + ($userId ? [] : ['name' => trim((string) ($people->get($sender)['name'] ?? ''))]);
                $operator = $userId ?: $operator;
                if ($firstVisitor && ! $firstAnswer) {
                    $firstAnswer = $at;
                }
            }
            $rows[] = [
                'chat_id' => $chatRow->id, 'user_id' => $userId, 'kind' => $kind, 'body' => Str::limit($body, 10000, ''),
                'meta' => json_encode($meta + ['bitrix' => true], JSON_UNESCAPED_UNICODE), 'external_id' => 'ol:'.$message['id'],
                'created_at' => $at, 'updated_at' => $at,
            ];
        }
        $added = 0;
        DB::transaction(function () use ($rows, &$added) {
            foreach (array_chunk($rows, 200) as $chunk) {
                $added += DB::table('messages')->insertOrIgnore($chunk);
            }
        });
        $crm = $this->bindings((string) ($chat['entityData2'] ?? ''));
        $lastVisitorId = $lastVisitorKey ? (int) DB::table('messages')->where('external_id', $lastVisitorKey)->value('id') : 0;
        $session->forceFill(array_filter([
            'chat_id' => $chatRow->id,
            'operator_id' => $operator ?? $session->operator_id,
            'first_message_at' => $firstVisitor ?? $session->first_message_at,
            'first_answer_at' => $firstAnswer ?? $session->first_answer_at,
            'answer_seconds' => $firstVisitor && $firstAnswer ? max(0, strtotime($firstAnswer) - strtotime($firstVisitor)) : $session->answer_seconds,
            'last_message_at' => $last,
            'closed_at' => $session->status === 'closed' ? $last : null,
            'last_visitor_message_id' => $lastVisitorId ?: null,
            'operator_read_id' => $lastVisitorId ?: null,
            'lead_id' => $session->lead_id ?? $crm['lead'],
            'contact_id' => $session->contact_id ?? $crm['contact'],
            'deal_id' => $session->deal_id ?? $crm['deal'],
            'created_at' => $fresh ? $created : null,
        ], fn ($v) => $v !== null))->save();
        $chatRow->update(['last_message_at' => $last]);
        $report[$fresh ? 'sessions' : 'updated']++;
        $report['messages'] += $added;
    }

    /** «LEAD|12|COMPANY|0|CONTACT|5|DEAL|0» → наши id. */
    private function bindings(string $data): array
    {
        $parts = explode('|', $data);
        $out = ['lead' => null, 'contact' => null, 'deal' => null];
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            $kind = strtolower($parts[$i]);
            if (array_key_exists($kind, $out) && (int) $parts[$i + 1] > 0) {
                $out[$kind] = $this->crm[$kind][$parts[$i + 1]] ?? null;
            }
        }

        return $out;
    }

    /**
     * Дела «Диалог в открытой линии» в чатах карточек (их переносит
     * bitrix:discussions, meta.kind = openline, meta.session = сеанс Битрикса):
     * ссылка на нашу переписку (meta.openline_session) и привязка сеанса
     * к карточке, если её ещё нет.
     */
    public function linkCards(): int
    {
        $sessions = DB::table('openline_sessions')->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->all();
        $linked = 0;
        $last = 0;
        while (true) {
            $rows = DB::table('messages')->join('chats', 'chats.id', '=', 'messages.chat_id')
                ->where('messages.id', '>', $last)->where('messages.meta', 'like', '%"kind":"openline"%')
                ->orderBy('messages.id')->limit(200)->get(['messages.id', 'messages.meta', 'chats.entity']);
            if ($rows->isEmpty()) {
                break;
            }
            $this->write(function () use ($rows, $sessions, &$linked) {
                DB::transaction(function () use ($rows, $sessions, &$linked) {
                    foreach ($rows as $row) {
                        $meta = json_decode((string) $row->meta, true) ?: [];
                        $ours = $sessions[(int) ($meta['session'] ?? 0)] ?? null;
                        if (! $ours) {
                            continue;
                        }
                        if (($meta['openline_session'] ?? null) !== $ours) {
                            $meta['openline_session'] = $ours;
                            DB::table('messages')->where('id', $row->id)->update(['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);
                            $linked++;
                        }
                        [$kind, $id] = array_pad(explode(':', (string) $row->entity, 2), 2, null);
                        $column = ['lead' => 'lead_id', 'contact' => 'contact_id', 'deal' => 'deal_id'][$kind] ?? null;
                        if ($column && (int) $id > 0) {
                            DB::table('openline_sessions')->where('id', $ours)->whereNull($column)->update([$column => (int) $id]);
                        }
                    }
                });
            });
            $last = (int) $rows->last()->id;
        }

        return $linked;
    }

    private function moment(mixed $value): string
    {
        try {
            return Carbon::parse((string) $value)->setTimezone(config('app.timezone'))->toDateTimeString();
        } catch (\Throwable) {
            return now()->toDateTimeString();
        }
    }

    /** SQLite занята (идёт другая запись) — подождать и повторить. */
    private function write(callable $fn): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return $fn();
            } catch (\Illuminate\Database\QueryException $error) {
                if ($try >= 20 || ! str_contains($error->getMessage(), 'locked') && ! str_contains($error->getMessage(), 'busy')) {
                    throw $error;
                }
                sleep(min(30, 3 * $try));
            }
        }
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
