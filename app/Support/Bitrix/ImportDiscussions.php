<?php

namespace App\Support\Bitrix;

use App\Models\MessageFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Обсуждения из Битрикс24 в чаты карточек (task:ID, deal:ID, lead:ID,
 * company:ID, contact:ID — наши id): комментарии задач и чаты новых задач,
 * комментарии таймлайна CRM, дела (звонки — только кто, когда, сколько
 * длился, без записи; письма — с текстом и вложениями; встречи, дела,
 * открытые линии с перепиской).
 *
 * Шаги, каждый можно повторять:
 *  1. Сбор (tasks, task-chats, timeline, activities, openlines) — в черновик
 *     bitrix_discussion_rows, с отметкой, докуда дошли (storage/app/bitrix/discussions.json).
 *  2. flush — раскладка по чатам: по карточке, в порядке времени,
 *     сообщения с external_id (повтор не плодит дублей), файлы — в очередь.
 *  3. files — докачка файлов из очереди bitrix_files.
 * Пишет короткими транзакциями: параллельно может идти другой перенос.
 */
class ImportDiscussions
{
    private const KINDS = ['task' => 'Задача', 'deal' => 'Сделка', 'lead' => 'Лид', 'company' => 'Компания', 'contact' => 'Контакт'];

    /** OWNER_TYPE_ID / ENTITY_TYPE Битрикса → наш вид карточки. */
    private const OWNER = [1 => 'lead', 2 => 'deal', 3 => 'contact', 4 => 'company'];

    /** Файлы больше этого не качаем: отметка в очереди, можно докачать вручную. */
    private const MAX_FILE = 300 * 1024 * 1024;

    public array $report = [];

    /** Качать заранее файлы не больше стольких байт; крупнее — ссылкой, скачаются при открытии. */
    public int $downloadUpTo = PHP_INT_MAX;

    private array $users = [];

    /** вид → [id Битрикса → наш id] */
    private array $ids = [];

    private array $state = [];

    public function __construct(private Client $bitrix, private string $portal, private ?\Closure $progress = null) {}

    public function run(array $steps): array
    {
        $this->state = $this->loadState();
        /* Параллельно пишут другие переносы и портал: ждать блокировку до 2 минут, а не 5 с. */
        DB::statement('PRAGMA busy_timeout = 120000');
        foreach ($steps as $step) {
            match ($step) {
                'tasks' => $this->tasks(),
                'task-chats' => $this->taskChats(),
                'timeline' => $this->timeline(),
                'activities' => $this->activities(),
                'openlines' => $this->openlines(),
                'flush' => $this->flush(),
                'files' => $this->files(),
                'tidy' => $this->tidy(),
                default => throw new \InvalidArgumentException("Неизвестный шаг: {$step}"),
            };
        }

        return $this->report;
    }

    /* ---------- 1. Сбор ---------- */

    /**
     * Комментарии задач (task.commentitem.getlist) у задач, где они есть,
     * плюс файлы самих задач (UF_TASK_WEBDAV_FILES) — сразу в очередь.
     * Номера чатов новых задач запоминаются для шага task-chats.
     */
    private function tasks(): void
    {
        $tasks = $this->map('task');
        if (! empty($this->state['task_list'])) {
            $this->taskComments($tasks, $this->state['task_list']);

            return;
        }
        $withComments = [];
        $chats = [];
        $queued = 0;
        $progress = fn ($done, $total) => $this->tick('Задачи (список)', $done, $total);
        foreach ($this->bitrix->pages('tasks.task.list', ['select' => ['ID', 'COMMENTS_COUNT', 'CHAT_ID', 'UF_TASK_WEBDAV_FILES']], $progress, 'tasks') as $rows) {
            $files = [];
            foreach ($rows as $row) {
                $bid = (string) $this->get($row, 'id');
                $local = $tasks[$bid] ?? null;
                if (! $local) {
                    continue;
                }
                /* Нет COMMENTS_COUNT в ответе — проверяем все задачи. */
                $count = $this->get($row, 'commentsCount');
                if ($count === null || (int) $count > 0) {
                    $withComments[] = $bid;
                }
                if ($chat = (int) $this->get($row, 'chatId')) {
                    $chats[$bid] = $chat;
                }
                foreach ((array) $this->get($row, 'ufTaskWebdavFiles') as $attached) {
                    if ($attached) {
                        $files[] = ['target' => 'task', 'target_id' => $local, 'source' => 'attached', 'source_id' => (string) $attached, 'created_at' => now(), 'updated_at' => now()];
                    }
                }
            }
            if ($files) {
                $queued += $this->write(fn () => DB::table('bitrix_files')->insertOrIgnore($files));
            }
        }
        $this->state['task_chats'] = $chats;
        $this->state['task_list'] = $withComments;
        $this->saveState();
        $this->report['task_files'] = $queued;
        $this->taskComments($tasks, $withComments);
    }

    private function taskComments(array $tasks, array $withComments): void
    {
        $done = 0;
        $from = (int) ($this->state['tasks_done'] ?? 0);
        $todo = array_values(array_filter($withComments, fn ($bid) => (int) $bid > $from));
        sort($todo, SORT_NUMERIC);
        $staged = 0;
        foreach (array_chunk($todo, 50) as $chunk) {
            $cmd = [];
            foreach ($chunk as $bid) {
                $cmd['t'.$bid] = 'task.commentitem.getlist?'.http_build_query(['TASKID' => $bid, 'ORDER' => ['ID' => 'asc']]);
            }
            $body = $this->batch($cmd);
            $rows = [];
            foreach ($chunk as $bid) {
                foreach ((array) ($body['t'.$bid] ?? []) as $comment) {
                    $text = self::text($comment['POST_MESSAGE'] ?? '');
                    $files = [];
                    foreach ((array) ($comment['ATTACHED_OBJECTS'] ?? []) as $id => $one) {
                        $files[] = ['attached', (string) ($one['ATTACHMENT_ID'] ?? $id), (string) ($one['NAME'] ?? ''), (int) ($one['SIZE'] ?? 0)];
                    }
                    if ($text === null && ! $files) {
                        continue;
                    }
                    $rows[] = $this->row('task:'.$tasks[$bid], 'tc:'.$comment['ID'], $comment['POST_DATE'] ?? null, $comment['AUTHOR_ID'] ?? null, 'text', $text, null, $files);
                }
            }
            $staged += $this->stage($rows);
            $done += count($chunk);
            $this->state['tasks_done'] = (int) end($chunk);
            $this->saveState();
            $this->tick('Комментарии задач', $done, count($todo));
        }
        $this->report['task_comments'] = $staged;
    }

    /** Чаты новых задач (im.dialog.messages.get), по 50 сообщений от старых к новым. */
    private function taskChats(): void
    {
        $tasks = $this->map('task');
        $chats = $this->state['task_chats'] ?? [];
        $cursor = $this->state['chat_cursor'] ?? [];
        $queue = array_keys($chats);
        $staged = 0;
        $denied = 0;
        $done = 0;
        $total = count($queue);
        while ($queue) {
            $chunk = array_splice($queue, 0, 50);
            $cmd = [];
            foreach ($chunk as $bid) {
                if (($cursor[$bid] ?? 0) === -1) {
                    continue;
                }
                /* От новых к старым: LAST_ID — самое старое из полученного. */
                $cmd['c'.$bid] = 'im.dialog.messages.get?'.http_build_query(['DIALOG_ID' => 'chat'.$chats[$bid], 'LIMIT' => 50] + (empty($cursor[$bid]) ? [] : ['LAST_ID' => (int) $cursor[$bid]]));
            }
            if (! $cmd) {
                $done += count($chunk);

                continue;
            }
            [$body, $errors] = $this->batch($cmd, true);
            $rows = [];
            foreach ($chunk as $bid) {
                if (isset($errors['c'.$bid])) {
                    $denied++;
                    $cursor[$bid] = -1;
                    $done++;

                    continue;
                }
                $page = $body['c'.$bid] ?? null;
                if ($page === null) {
                    continue;
                }
                $files = collect($page['files'] ?? [])->keyBy(fn ($f) => (string) ($f['id'] ?? ''));
                $messages = collect($page['messages'] ?? [])->sortBy('id')->values();
                foreach ($messages as $message) {
                    $ids = (array) ($message['params']['FILE_ID'] ?? []);
                    $attach = [];
                    foreach ($ids as $fid) {
                        $f = $files->get((string) $fid);
                        $attach[] = ['disk', (string) $fid, (string) ($f['name'] ?? ''), (int) ($f['size'] ?? 0)];
                    }
                    $text = self::text($message['text'] ?? '');
                    $system = (int) ($message['author_id'] ?? 0) === 0;
                    if ($text === null && ! $attach) {
                        continue;
                    }
                    $rows[] = $this->row('task:'.$tasks[$bid], 'im:'.$message['id'], $message['date'] ?? null, $system ? null : $message['author_id'], $system ? 'system' : 'text',
                        $text, $system ? ['event' => 'bitrix'] : null, $attach);
                }
                if ($messages->count() >= 50) {
                    $cursor[$bid] = (int) $messages->first()['id'];
                    $queue[] = $bid;
                } else {
                    $cursor[$bid] = -1;
                    $done++;
                }
            }
            $staged += $this->stage($rows);
            $this->state['chat_cursor'] = $cursor;
            $this->saveState();
            $this->tick('Чаты задач', $done, $total);
        }
        $this->report['task_chat_messages'] = $staged;
        $this->report['task_chats_denied'] = $denied;
    }

    /**
     * Комментарии таймлайна. Сначала пробуем весь список по типу карточки
     * (по ID, цепочкой в batch); если Битрикс требует ENTITY_ID — по карточкам.
     */
    private function timeline(): void
    {
        $staged = 0;
        foreach (self::OWNER as $kind) {
            $map = $this->map($kind);
            $handle = function (array $rows) use ($kind, $map, &$staged) {
                $out = [];
                foreach ($rows as $comment) {
                    $local = $map[(string) ($comment['ENTITY_ID'] ?? '')] ?? null;
                    if (! $local) {
                        continue;
                    }
                    $files = [];
                    foreach ((array) ($comment['FILES'] ?? []) as $id => $one) {
                        $files[] = ['disk', (string) ($one['id'] ?? $id), (string) ($one['name'] ?? ''), (int) ($one['size'] ?? 0)];
                    }
                    $text = self::text($comment['COMMENT'] ?? '');
                    if ($text === null && ! $files) {
                        continue;
                    }
                    $out[] = $this->row($kind.':'.$local, 'tl:'.$comment['ID'], $comment['CREATED'] ?? null, $comment['AUTHOR_ID'] ?? null, 'text', $text, null, $files);
                }
                $staged += $this->stage($out);
            };
            /* Без ENTITY_ID Битрикс отдаёт пустой список, а с select — иногда теряет строки: только фильтр. */
            $this->byEntity($kind, $map, ['filter' => ['ENTITY_TYPE' => $kind]], $handle);
        }
        $this->report['timeline_comments'] = $staged;
    }

    /** Таймлайн по одной карточке: batch по 50 карточек. */
    private function byEntity(string $kind, array $map, array $params, callable $handle): void
    {
        $key = 'timeline_entity_'.$kind;
        $from = (int) ($this->state[$key] ?? 0);
        $bids = array_values(array_filter(array_map('intval', array_keys($map)), fn ($bid) => $bid > $from));
        sort($bids);
        $done = 0;
        foreach (array_chunk($bids, 50) as $chunk) {
            $cmd = [];
            foreach ($chunk as $bid) {
                $one = $params;
                $one['filter']['ENTITY_ID'] = $bid;
                $cmd['e'.$bid] = 'crm.timeline.comment.list?'.http_build_query($one);
            }
            $body = $this->batch($cmd);
            $handle(collect($body)->flatten(1)->filter(fn ($row) => is_array($row) && isset($row['ID']))->values()->all());
            $done += count($chunk);
            $this->state[$key] = end($chunk);
            $this->saveState();
            $this->tick('Таймлайн по карточкам: '.self::KINDS[$kind], $done, count($bids));
        }
    }

    /**
     * Дела CRM. Звонки — без записи: длительность, номер и причина
     * пропуска из статистики телефонии (voximplant.statistic.get), id записи
     * — в meta, чтобы при желании докачать позже.
     */
    private function activities(): void
    {
        $calls = $this->callStats();
        $maps = [];
        foreach (self::OWNER as $type => $kind) {
            $maps[$type] = $this->map($kind);
        }
        $staged = 0;
        $skipped = 0;
        $params = ['select' => ['ID', 'OWNER_TYPE_ID', 'OWNER_ID', 'TYPE_ID', 'PROVIDER_ID', 'PROVIDER_TYPE_ID', 'DIRECTION', 'SUBJECT', 'DESCRIPTION', 'DESCRIPTION_TYPE',
            'START_TIME', 'END_TIME', 'CREATED', 'AUTHOR_ID', 'RESPONSIBLE_ID', 'COMPLETED', 'ASSOCIATED_ENTITY_ID', 'ORIGIN_ID', 'SETTINGS', 'COMMUNICATIONS']];
        $this->chain('crm.activity.list', $params, 'activities', function (array $rows) use ($maps, &$calls, &$staged, &$skipped) {
            $out = [];
            foreach ($rows as $row) {
                $type = (int) ($row['OWNER_TYPE_ID'] ?? 0);
                $local = $maps[$type][(string) ($row['OWNER_ID'] ?? '')] ?? null;
                if (! $local) {
                    $skipped++;

                    continue;
                }
                $origin = preg_replace('/^VI_/', '', (string) ($row['ORIGIN_ID'] ?? ''));
                $call = $calls['c'.$origin] ?? $calls['a'.$row['ID']] ?? null;
                $out[] = $this->activity(self::OWNER[$type].':'.$local, $row, $call === null ? null : explode('|', $call, 4));
            }
            $staged += $this->stage(array_filter($out));
        }, 'Дела CRM');
        $this->report['activities'] = $staged;
        $this->report['activities_no_card'] = $skipped;
    }

    /** Статистика звонков: id дела → [секунды, номер, пропущен, id записи]. */
    private function callStats(): array
    {
        $calls = [];
        try {
            $this->chain('voximplant.statistic.get', ['FILTER' => [], 'SORT' => 'ID', 'ORDER' => 'ASC'], null, function (array $rows) use (&$calls) {
                foreach ($rows as $row) {
                    /* Строкой, а не массивом: звонков сотни тысяч. Связь с делом — по CALL_ID (ORIGIN_ID = VI_…), в старых CRM_ACTIVITY_ID пуст. */
                    $one = (int) ($row['CALL_DURATION'] ?? 0).'|'.str_replace('|', '', (string) ($row['PHONE_NUMBER'] ?? '')).'|'
                        .((string) ($row['CALL_FAILED_CODE'] ?? '200') !== '200' ? 1 : 0).'|'.(string) ($row['RECORD_FILE_ID'] ?? '');
                    if ($call = (string) ($row['CALL_ID'] ?? '')) {
                        $calls['c'.$call] = $one;
                    } elseif ($activity = (string) ($row['CRM_ACTIVITY_ID'] ?? '')) {
                        $calls['a'.$activity] = $one;
                    }
                }
            }, 'Статистика звонков', 'FILTER');
        } catch (Throwable $error) {
            $this->report['call_stats_error'] = Str::limit($error->getMessage(), 200);
        }

        return $calls;
    }

    private function activity(string $entity, array $row, ?array $call): ?array
    {
        $provider = (string) ($row['PROVIDER_ID'] ?? '');
        $typeId = (int) ($row['TYPE_ID'] ?? 0);
        $incoming = (int) ($row['DIRECTION'] ?? 0) === 1;
        $subject = trim((string) ($row['SUBJECT'] ?? ''));
        $text = self::text((string) ($row['DESCRIPTION'] ?? ''));
        $at = $row['START_TIME'] ?? $row['CREATED'] ?? null;
        $who = $row['RESPONSIBLE_ID'] ?? $row['AUTHOR_ID'] ?? null;
        $phone = collect($row['COMMUNICATIONS'] ?? [])->pluck('VALUE')->filter()->first();
        /* Файлы дел (вложения писем, записи звонков) вебхук не отдаёт: crm_show_file.php просит вход. */
        $files = [];
        $meta = ['event' => 'activity', 'type' => $provider ?: (string) $typeId, 'direction' => $incoming ? 'in' : 'out'];
        $key = 'ac:'.$row['ID'];

        if ($provider === 'VOXIMPLANT_CALL' || $typeId === 2) {
            [$seconds, $number, $missed, $record] = $call ? [(int) $call[0], $call[1], $call[2] === '1', ($call[3] ?? '') ?: null] : [null, null, false, null];
            $number = $number ?: $phone;
            $label = $missed ? ($incoming ? 'пропущенный входящий звонок' : 'неотвеченный исходящий звонок') : ($incoming ? 'входящий звонок' : 'исходящий звонок');
            if (! $call && ! empty($row['END_TIME']) && ! empty($row['START_TIME'])) {
                $seconds = max(0, strtotime((string) $row['END_TIME']) - strtotime((string) $row['START_TIME']));
            }
            $parts = array_filter([$label, $number ? (string) $number : null, $seconds ? self::duration($seconds) : null]);
            $meta += ['kind' => 'call', 'seconds' => $seconds, 'phone' => $number, 'missed' => $missed, 'record_file_id' => $record];
            /* Комментарий к звонку (DESCRIPTION) — отдельным текстом, если есть. */
            $note = $text && ! str_starts_with($text, $subject) ? $text : null;

            return $this->row($entity, $key, $at, $who, 'system', implode(', ', $parts).($note ? ". {$note}" : ''), $meta, []);
        }

        if ($provider === 'CRM_EMAIL' || $typeId === 4) {
            $from = $phone ? (string) $phone : null;
            $head = $incoming ? '📨 Входящее письмо'.($from ? " от {$from}" : '') : '✉️ Письмо'.($from ? " для {$from}" : '');
            $body = $head.($subject !== '' ? ": {$subject}" : '').($text ? "\n\n".Str::limit($text, 20000) : '');

            return $this->row($entity, $key, $at, $incoming ? null : $who, 'text', $body, null, $files);
        }

        if ($provider === 'IMOPENLINES_SESSION') {
            $meta += ['kind' => 'openline', 'session' => (int) ($row['ASSOCIATED_ENTITY_ID'] ?? 0)];
            $body = '💬 Диалог в открытой линии'.($subject !== '' ? ": {$subject}" : '');

            return $this->row($entity, $key, $at, $who, 'text', $body, $meta, $files);
        }

        $label = match (true) {
            $typeId === 1 => 'Встреча',
            $typeId === 3 || $provider === 'TASKS' || $provider === 'TASKS_TASK' => 'Задача',
            str_contains($provider, 'ZOOM') => 'Встреча в Zoom',
            $provider === 'CRM_TODO' => 'Дело',
            $provider === 'CRM_WEBFORM' => 'Заполнена CRM-форма',
            $provider === 'CRM_REQUEST' || $provider === 'REQUEST' => 'Запрос',
            default => 'Дело',
        };
        $done = ($row['COMPLETED'] ?? 'N') === 'Y';
        $line = $label.($subject !== '' ? ": {$subject}" : '').($done ? '' : ' (не завершено)');
        if (! $text && ! $files) {
            return $this->row($entity, $key, $at, $who, 'system', $line, $meta + ['kind' => 'other'], []);
        }

        return $this->row($entity, $key, $at, $who, 'text', $line.($text ? "\n\n".Str::limit($text, 20000) : ''), null, $files);
    }

    /** Переписка открытых линий: дописывается в текст собранного дела-диалога. */
    private function openlines(): void
    {
        $filled = 0;
        $last = (int) ($this->state['openlines'] ?? 0);
        $names = DB::table('users')->pluck('name', 'id')->all();
        while (true) {
            $rows = DB::table('bitrix_discussion_rows')->where('id', '>', $last)->where('external_id', 'like', 'ac:%')
                ->where('meta', 'like', '%"openline"%')->orderBy('id')->limit(50)->get(['id', 'body', 'meta']);
            if ($rows->isEmpty()) {
                break;
            }
            $cmd = [];
            foreach ($rows as $row) {
                $session = (int) (json_decode((string) $row->meta, true)['session'] ?? 0);
                if ($session) {
                    $cmd['s'.$row->id] = 'imopenlines.session.history.get?'.http_build_query(['SESSION_ID' => $session]);
                }
            }
            [$body] = $cmd ? $this->batch($cmd, true) : [[]];
            $updates = [];
            foreach ($rows as $row) {
                $history = $body['s'.$row->id] ?? null;
                if (! $history) {
                    continue;
                }
                $people = collect($history['users'] ?? [])->keyBy(fn ($u) => (string) ($u['id'] ?? ''));
                $lines = [];
                foreach (collect($history['message'] ?? [])->sortKeys() as $message) {
                    $text = self::text((string) ($message['text'] ?? ''));
                    $author = (string) ($message['senderid'] ?? $message['author_id'] ?? '');
                    if ($text === null || $author === '0') {
                        continue;
                    }
                    $local = $this->users()[(int) $author] ?? null;
                    $name = $local ? ($names[$local] ?? 'Сотрудник') : (trim((string) ($people->get($author)['name'] ?? '')) ?: 'Клиент');
                    $time = isset($message['date']) ? $this->time($message['date']) : null;
                    $lines[] = ($time ? substr($time, 11, 5).' ' : '').$name.': '.$text;
                }
                if ($lines) {
                    $updates[$row->id] = Str::limit($row->body."\n\n".implode("\n", $lines), 60000);
                }
            }
            if ($updates) {
                $this->write(fn () => DB::transaction(function () use ($updates) {
                    foreach ($updates as $id => $text) {
                        DB::table('bitrix_discussion_rows')->where('id', $id)->update(['body' => $text]);
                    }
                }));
                $filled += count($updates);
            }
            $last = (int) $rows->last()->id;
            $this->state['openlines'] = $last;
            $this->saveState();
            $this->tick('Открытые линии', $filled, 0);
        }
        $this->report['openline_dialogs'] = $filled;
    }

    /* ---------- 2. Раскладка по чатам ---------- */

    private function flush(): void
    {
        $chatsMade = 0;
        $messages = 0;
        $files = 0;
        $after = '';
        $total = DB::table('bitrix_discussion_rows')->count();
        $done = 0;
        while (true) {
            $entities = DB::table('bitrix_discussion_rows')->where('entity', '>', $after)->orderBy('entity')->distinct()->limit(200)->pluck('entity')->all();
            if (! $entities) {
                break;
            }
            $after = end($entities);
            $rows = DB::table('bitrix_discussion_rows')->whereIn('entity', $entities)->orderBy('entity')->orderBy('at')->orderBy('id')->get();
            $chats = DB::table('chats')->whereIn('entity', $entities)->pluck('id', 'entity')->all();
            $before = $chats ? DB::table('messages')->whereIn('chat_id', array_values($chats))->groupBy('chat_id')->selectRaw('chat_id, max(id) as m')->pluck('m', 'chat_id')->all() : [];
            $missing = array_values(array_diff($entities, array_keys($chats)));
            $titles = $this->titles($missing);

            $this->write(fn () => DB::transaction(function () use ($chats, $missing, $titles, $rows, $before, &$chatsMade, &$messages, &$files) {
                if ($missing) {
                    $now = now();
                    DB::table('chats')->insertOrIgnore(array_map(fn ($entity) => [
                        'type' => 'group', 'title' => $titles[$entity], 'entity' => $entity, 'created_at' => $now, 'updated_at' => $now,
                    ], $missing));
                    $chats += DB::table('chats')->whereIn('entity', $missing)->pluck('id', 'entity')->all();
                    $chatsMade += count($missing);
                }
                $insert = [];
                $withFiles = [];
                foreach ($rows as $row) {
                    $chat = $chats[$row->entity] ?? null;
                    if (! $chat) {
                        continue;
                    }
                    $insert[] = [
                        'chat_id' => $chat, 'user_id' => $row->user_id, 'kind' => $row->kind, 'body' => $row->body, 'meta' => $row->meta,
                        'external_id' => $row->external_id, 'created_at' => $row->at, 'updated_at' => $row->at,
                    ];
                    if ($row->files) {
                        $withFiles[$row->external_id] = [$chat, json_decode($row->files, true)];
                    }
                }
                foreach (array_chunk($insert, 100) as $chunk) {
                    $messages += DB::table('messages')->insertOrIgnore($chunk);
                }
                if ($withFiles) {
                    $ids = DB::table('messages')->whereIn('external_id', array_map('strval', array_keys($withFiles)))->pluck('id', 'external_id')->all();
                    $queue = [];
                    foreach ($withFiles as $external => [$chat, $list]) {
                        foreach ($list as [$source, $sourceId, $name, $size]) {
                            if (isset($ids[$external])) {
                                $queue[] = ['target' => 'message', 'target_id' => $ids[$external], 'source' => $source, 'source_id' => $sourceId,
                                    'name' => $name ?: null, 'size' => $size, 'created_at' => now(), 'updated_at' => now()];
                            }
                        }
                    }
                    foreach (array_chunk($queue, 200) as $chunk) {
                        $files += DB::table('bitrix_files')->insertOrIgnore($chunk);
                    }
                }
                /* Время последнего сообщения — для списка чатов. */
                foreach (array_unique(array_column($insert, 'chat_id')) as $chat) {
                    $max = DB::table('messages')->where('chat_id', $chat)->max('created_at');
                    DB::table('chats')->where('id', $chat)->update(['last_message_at' => $max]);
                }
                /* Кто уже дочитал чат до переноса — старое из Битрикса не считать непрочитанным. */
                foreach ($before as $chat => $max) {
                    $now = DB::table('messages')->where('chat_id', $chat)->max('id');
                    DB::table('chat_members')->where('chat_id', $chat)->where('last_read_id', '>=', $max)->update(['last_read_id' => $now]);
                }
                DB::table('bitrix_discussion_rows')->whereIn('id', $rows->pluck('id'))->delete();
            }));
            $done += $rows->count();
            $this->tick('Раскладка по чатам', $done, $total);
        }
        $this->report['chats_created'] = $chatsMade;
        $this->report['messages'] = $messages;
        $this->report['files_queued'] = $files;
    }

    /** Названия новых чатов: «Сделка: Название». */
    private function titles(array $entities): array
    {
        $by = [];
        foreach ($entities as $entity) {
            [$kind, $id] = explode(':', $entity, 2);
            $by[$kind][] = (int) $id;
        }
        $tables = ['task' => ['tasks', 'title'], 'deal' => ['crm_deals', 'title'], 'lead' => ['crm_leads', 'title'], 'company' => ['crm_companies', 'title'], 'contact' => ['crm_contacts', 'name']];
        $out = [];
        foreach ($by as $kind => $ids) {
            [$table, $column] = $tables[$kind];
            $names = DB::table($table)->whereIn('id', $ids)->pluck($column, 'id')->all();
            foreach ($ids as $id) {
                $out["{$kind}:{$id}"] = Str::limit(self::KINDS[$kind].': '.trim((string) ($names[$id] ?? "№{$id}")), 120, '');
            }
        }

        return $out;
    }

    /* ---------- 3. Файлы ---------- */

    /** Сколько файлов качать одновременно: по одному выходило ~70 в минуту. */
    private const PARALLEL = 10;

    private function files(): void
    {
        $ok = 0;
        $failed = 0;
        $linked = 0;
        $total = DB::table('bitrix_files')->whereNull('done_at')->whereNull('error')->count();
        $last = 0;
        while (true) {
            $rows = DB::table('bitrix_files')->whereNull('done_at')->whereNull('error')->where('id', '>', $last)->orderBy('id')->limit(50)->get();
            if ($rows->isEmpty()) {
                break;
            }
            $last = (int) $rows->last()->id;
            $cmd = [];
            foreach ($rows as $row) {
                if ($row->source === 'disk') {
                    $cmd['f'.$row->id] = 'disk.file.get?'.http_build_query(['id' => $row->source_id]);
                } elseif ($row->source === 'attached') {
                    $cmd['f'.$row->id] = 'disk.attachedObject.get?'.http_build_query(['id' => $row->source_id]);
                }
            }
            [$info, $errors] = $cmd ? $this->batch($cmd, true) : [[], []];
            $jobs = [];
            $fail = [];
            foreach ($rows as $row) {
                $one = $info['f'.$row->id] ?? null;
                $url = $row->source === 'url' ? $row->source_id : ($one['DOWNLOAD_URL'] ?? null);
                $name = trim((string) ($one['NAME'] ?? $row->name ?? '')) ?: 'файл';
                $size = (int) ($one['SIZE'] ?? $row->size);
                $error = isset($errors['f'.$row->id]) ? Str::limit((string) json_encode($errors['f'.$row->id], JSON_UNESCAPED_UNICODE), 250) : null;
                if (! $error && ! $url) {
                    $error = 'нет ссылки на скачивание';
                }
                if (! $error && $size > self::MAX_FILE) {
                    $error = 'больше 300 МБ';
                }
                if ($error) {
                    $fail[$row->id] = $error;

                    continue;
                }
                if ($size > $this->downloadUpTo) {
                    try {
                        $this->link($row, $name, $size);
                        $this->write(fn () => DB::table('bitrix_files')->where('id', $row->id)->update(['done_at' => now(), 'name' => $name, 'size' => $size, 'updated_at' => now()]));
                        $linked++;
                    } catch (Throwable $e) {
                        $fail[$row->id] = Str::limit($e->getMessage(), 250);
                    }

                    continue;
                }
                $url = (string) $url;
                $jobs[$row->id] = [$row, str_starts_with($url, '/') ? $this->portal.$url : $url, $name, $size, tempnam(sys_get_temp_dir(), 'bx')];
            }
            foreach (array_chunk($jobs, self::PARALLEL, true) as $part) {
                $responses = Http::pool(function ($pool) use ($part) {
                    foreach ($part as $id => [, $url, , , $tmp]) {
                        $pool->as((string) $id)->timeout(600)->connectTimeout(20)->withOptions(['sink' => $tmp])->get($url);
                    }
                });
                foreach ($part as $id => [$row, , $name, $size, $tmp]) {
                    try {
                        $response = $responses[(string) $id] ?? null;
                        if (! $response instanceof \Illuminate\Http\Client\Response) {
                            throw new \RuntimeException($response instanceof Throwable ? Str::limit($response->getMessage(), 200) : 'нет ответа');
                        }
                        $this->store($row, $response, $tmp, $name);
                        $this->write(fn () => DB::table('bitrix_files')->where('id', $row->id)->update(['done_at' => now(), 'name' => $name, 'size' => $size, 'updated_at' => now()]));
                        $ok++;
                    } catch (Throwable $e) {
                        $fail[$row->id] = Str::limit($e->getMessage(), 250);
                    } finally {
                        @unlink($tmp);
                    }
                }
            }
            foreach ($fail as $id => $error) {
                $this->write(fn () => DB::table('bitrix_files')->where('id', $id)->update(['error' => $error, 'updated_at' => now()]));
                $failed++;
            }
            $this->tick('Файлы', $ok + $failed + $linked, $total);
        }
        $this->report['files_linked'] = $linked;
        $this->report['files_ok'] = $ok;
        $this->report['files_failed'] = $failed;
    }

    /** Файл ссылкой: path пустой, скачается при первом открытии (RemoteFile::ensure). */
    private function link(object $row, string $name, int $size): void
    {
        $name = Str::limit($name, 250, '');
        $common = ['name' => $name, 'path' => '', 'mime' => Str::limit(RemoteFile::guessMime($name), 128, ''), 'size' => $size,
            'remote_source' => $row->source, 'remote_id' => Str::limit((string) $row->source_id, 64, ''), 'created_at' => now(), 'updated_at' => now()];
        if ($row->target === 'message') {
            abort_unless(DB::table('messages')->where('id', $row->target_id)->exists(), 404, 'сообщение удалено');
            $this->write(fn () => DB::table('message_files')->insert(['message_id' => $row->target_id] + $common));
        } else {
            $this->write(fn () => DB::table('task_files')->insert(['task_id' => $row->target_id] + $common));
        }
    }

    /** Скачанный во временный файл ответ — на место и в базу. */
    private function store(object $row, \Illuminate\Http\Client\Response $response, string $tmp, string $name): void
    {
        if (! $response->successful()) {
            throw new \RuntimeException('HTTP '.$response->status());
        }
        $type = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        if ($type === 'text/html' && ! str_ends_with(strtolower($name), '.html') && ! str_ends_with(strtolower($name), '.htm')) {
            throw new \RuntimeException('вместо файла страница входа');
        }
        $ext = Str::lower(preg_replace('/[^A-Za-z0-9]/', '', pathinfo($name, PATHINFO_EXTENSION)) ?: 'bin');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: 'application/octet-stream';
        $bytes = filesize($tmp) ?: 0;
        $name = Str::limit($name, 250, '');
        $dims = in_array($mime, MessageFile::IMAGES, true) ? @getimagesize($tmp) : false;
        if ($row->target === 'message') {
            $chat = DB::table('messages')->where('id', $row->target_id)->value('chat_id');
            if (! $chat) {
                throw new \RuntimeException('сообщение удалено');
            }
            $path = 'messenger/'.$chat.'/'.Str::random(40).'.'.$ext;
        } else {
            $path = 'tasks/'.$row->target_id.'/'.Str::random(40).'.'.$ext;
        }
        /* Переносом, а не копией: файлы бывают по сотне МБ. */
        $full = Storage::disk('local')->path($path);
        is_dir(dirname($full)) || mkdir(dirname($full), 0775, true);
        if (! @rename($tmp, $full)) {
            Storage::disk('local')->put($path, fopen($tmp, 'rb'));
        }
        if ($row->target === 'message') {
            $this->write(fn () => DB::table('message_files')->insert([
                'message_id' => $row->target_id, 'name' => $name, 'path' => $path, 'mime' => Str::limit($mime, 128, ''), 'size' => $bytes,
                'width' => $dims ? $dims[0] : null, 'height' => $dims ? $dims[1] : null, 'created_at' => now(), 'updated_at' => now(),
            ]));
        } else {
            $this->write(fn () => DB::table('task_files')->insert([
                'task_id' => $row->target_id, 'name' => $name, 'path' => $path, 'mime' => Str::limit($mime, 128, ''), 'size' => $bytes,
                'created_at' => now(), 'updated_at' => now(),
            ]));
        }
    }

    /**
     * Чистка уже разложенных сообщений: цитаты Битрикса, хвост «Отправлено
     * из Битрикс24», повтор длительности звонка, внутренние ссылки Б24.
     */
    private function tidy(): void
    {
        $last = (int) ($this->state['tidy'] ?? 0);
        $fixed = 0;
        while (true) {
            $rows = DB::table('messages')->where('id', '>', $last)->whereNotNull('external_id')->orderBy('id')->limit(1000)->get(['id', 'body']);
            if ($rows->isEmpty()) {
                break;
            }
            $changes = [];
            foreach ($rows as $row) {
                $clean = self::tidyText($row->body);
                if ($clean !== $row->body) {
                    $changes[$row->id] = $clean;
                }
            }
            if ($changes) {
                $this->write(fn () => DB::transaction(function () use ($changes) {
                    foreach ($changes as $id => $body) {
                        DB::table('messages')->where('id', $id)->update(['body' => $body]);
                    }
                }));
                $fixed += count($changes);
            }
            $last = (int) $rows->last()->id;
            $this->state['tidy'] = $last;
            $this->saveState();
            $this->tick('Чистка текстов', $fixed, 0);
        }
        $this->report['tidied'] = $fixed;
    }

    public static function tidyText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        /* Цитата: «-----\nИмя [дата] #chat1/2\nтекст\n-----» → «↩ Имя: «текст»». */
        $text = preg_replace_callback('~-{20,}\R(.+?)\s*\[[^\]\n]*\](?:\s*#chat\d+/\d+)?\R(.*?)\R-{20,}\R?~su', function ($m) {
            $quote = trim(preg_replace('/\s+/u', ' ', $m[2]));

            return '↩ '.trim($m[1]).': «'.Str::limit($quote, 300).'»'."\n";
        }, $text);
        $text = preg_replace('~\s*Отправлено из «Битрикс24»~u', '', $text);
        $text = preg_replace('~\.?\s*Длительность звонка:\s*\d+\s*сек\.?~u', '', $text);
        $text = preg_replace('~\s*\(/(?:company|workgroups|crm|bitrix)/[^\s)]*\)~u', '', $text);
        $text = trim($text);

        return $text === '' ? null : $text;
    }

    /* ---------- Помощники ---------- */

    /**
     * Весь список по ID цепочкой: в одном batch 50 запросов, каждый
     * следующий берёт «ID больше последнего» из предыдущего ($result[…]).
     * start=-1 — без подсчёта total, это в разы быстрее на больших списках.
     */
    private function chain(string $method, array $params, ?string $stateKey, callable $handle, string $label, string $filterKey = 'filter'): void
    {
        $last = $stateKey ? (int) ($this->state[$stateKey] ?? 0) : 0;
        $seen = 0;
        $order = $filterKey === 'FILTER' ? [] : ['order' => ['ID' => 'ASC']];
        while (true) {
            $cmd = [];
            for ($i = 0; $i < 50; $i++) {
                $one = $params + $order + ['start' => -1];
                $ref = $i === 0 ? (string) $last : '$result[p'.($i - 1).'][49][ID]';
                $one[$filterKey]['>ID'] = '__REF__';
                $cmd['p'.$i] = $method.'?'.str_replace('__REF__', $ref, http_build_query($one));
            }
            $body = $this->batch($cmd);
            $end = false;
            $was = $last;
            for ($i = 0; $i < 50; $i++) {
                $rows = array_values((array) ($body['p'.$i] ?? []));
                if ($rows) {
                    $handle($rows);
                    $seen += count($rows);
                    $last = (int) end($rows)['ID'];
                }
                if (count($rows) < 50) {
                    $end = true;
                    break;
                }
            }
            if ($stateKey) {
                $this->state[$stateKey] = $last;
                $this->saveState();
            }
            unset($body);
            gc_collect_cycles();
            $this->tick($label, $seen, 0);
            if ($end || $last <= $was) {
                return;
            }
        }
    }

    /**
     * batch с повтором при лимитах; $soft — вернуть ошибки отдельных команд,
     * а не падать (нет доступа к чату, файл удалён).
     */
    private function batch(array $cmd, bool $soft = false): array
    {
        for ($try = 1; ; $try++) {
            $body = $this->bitrix->call('batch', ['halt' => 0, 'cmd' => $cmd]);
            $errors = (array) ($body['result']['result_error'] ?? []);
            $slow = collect($errors)->contains(fn ($one) => in_array($one['error'] ?? '', ['OPERATION_TIME_LIMIT', 'QUERY_LIMIT_EXCEEDED'], true));
            if ($slow && $try < 15) {
                sleep(60);

                continue;
            }
            $result = (array) ($body['result']['result'] ?? []);
            if ($soft) {
                return [$result, $errors];
            }
            if ($errors) {
                throw new \RuntimeException('Битрикс24 batch: '.json_encode(array_slice($errors, 0, 2), JSON_UNESCAPED_UNICODE));
            }

            return $result;
        }
    }

    private function row(string $entity, string $external, mixed $at, mixed $bitrixUser, string $kind, ?string $body, ?array $meta, array $files): array
    {
        return [
            'entity' => $entity,
            'external_id' => $external,
            'at' => $this->time($at) ?? now()->toDateTimeString(),
            'user_id' => $bitrixUser ? ($this->users()[(int) $bitrixUser] ?? null) : null,
            'kind' => $kind,
            'body' => $body,
            'meta' => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
            'files' => $files ? json_encode($files, JSON_UNESCAPED_UNICODE) : null,
        ];
    }

    /** В черновик то, чего ещё нет ни в черновике, ни в чатах. */
    private function stage(array $rows): int
    {
        if (! $rows) {
            return 0;
        }
        $known = DB::table('messages')->whereIn('external_id', array_column($rows, 'external_id'))->pluck('external_id')->flip()->all();
        $rows = array_values(array_filter($rows, fn ($row) => ! isset($known[$row['external_id']])));
        $n = 0;
        foreach (array_chunk($rows, 200) as $chunk) {
            $n += $this->write(fn () => DB::table('bitrix_discussion_rows')->insertOrIgnore($chunk));
        }

        return $n;
    }

    /** Запись с повтором: «database is locked», пока другой перенос держит базу. */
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

    private function users(): array
    {
        return $this->users ?: $this->users = DB::table('users')->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->map(fn ($id) => (int) $id)->all();
    }

    /** id Битрикса → наш id для вида карточки. */
    private function map(string $kind): array
    {
        $table = ['task' => 'tasks', 'deal' => 'crm_deals', 'lead' => 'crm_leads', 'company' => 'crm_companies', 'contact' => 'crm_contacts'][$kind];

        return $this->ids[$kind] ??= DB::table($table)->whereNotNull('external_id')->pluck('id', 'external_id')->map(fn ($id) => (int) $id)->all();
    }

    /** BBCode и HTML Битрикса → простой текст; упоминания — именем, ссылки — адресом. */
    public static function text(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        $text = preg_replace('~\[USER=\d+\](.*?)\[/USER\]~is', '$1', $text);
        /* Ссылки с токеном (download.json?auth=…) не переносим: только текст. */
        $text = preg_replace('~\[URL=([^\]]*(?:auth=|token=)[^\]]*)\](.*?)\[/URL\]~is', '$2', $text);
        $text = preg_replace('~\[URL=([^\]]+)\](.*?)\[/URL\]~is', '$2 ($1)', $text);
        $text = preg_replace('~https?://\S*(?:auth=|token=)\S*~i', '', $text);
        $text = preg_replace('~\[DISK FILE ID=[^\]]*\]~i', '', $text);
        $text = preg_replace('~\[(/?)(table|tr|td|th|img|video|user|disk|icon|tooltip|br|s|quote)(=[^\]]*)?\]~i', '', $text);

        return self::tidyText(\App\Support\Bitrix\ImportCrm::comments($text));
    }

    private static function duration(int $seconds): string
    {
        $m = intdiv($seconds, 60);
        $s = $seconds % 60;

        return $m ? "{$m} мин {$s} с" : "{$s} с";
    }

    private function get(array $row, string $key): mixed
    {
        return $row[$key] ?? $row[strtoupper(preg_replace('/(?<!^)[A-Z]/', '_$0', $key))] ?? null;
    }

    private function time(mixed $value): ?string
    {
        if (! $value) {
            return null;
        }
        try {
            return Carbon::parse((string) $value)->setTimezone(config('app.timezone'))->toDateTimeString();
        } catch (Throwable) {
            return null;
        }
    }

    private function tick(string $label, int $done, int $total): void
    {
        $this->progress && ($this->progress)($label, $done, $total);
    }

    private function loadState(): array
    {
        $file = storage_path('app/bitrix/discussions.json');

        return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    }

    private function saveState(): void
    {
        $dir = storage_path('app/bitrix');
        is_dir($dir) || mkdir($dir, 0775, true);
        file_put_contents($dir.'/discussions.json.tmp', json_encode($this->state));
        rename($dir.'/discussions.json.tmp', $dir.'/discussions.json');
    }
}
