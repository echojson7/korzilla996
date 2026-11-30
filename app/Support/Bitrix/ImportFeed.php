<?php

namespace App\Support\Bitrix;

use App\Models\FeedPost;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Живая лента Битрикс24 → лента портала (App\Support\Feed).
 *
 * Что отдаёт REST (scope log) и как переносится:
 * - log.blogpost.get — записи, видимые владельцу вебхука: текст (BB-коды →
 *   Markdown), заголовок (у не-микроблога), дата, автор, файлы
 *   (UF_BLOG_POST_FILE — id прикреплённых объектов Диска), важное
 *   (UF_BLOG_POST_IMPRTNT, срок UF_IMPRTANT_DATE_END), благодарность
 *   (UF_GRATITUDE);
 * - адресаты: HAS_SOCNET_ALL — всем; группы, отделы и люди — запросами
 *   log.blogpost.get с LOG_RIGHTS = SG{id} / DR{id} / U{id} пачками по 50
 *   (своих адресатов запись не отдаёт). Получатели благодарности — те, кому
 *   она адресована лично (кроме автора): значок через REST недоступен;
 * - прочитавшие важное — log.blogpost.getusers.important;
 * - комментарии с ответами — log.blogcomment.get пачками по 50 записей,
 *   с их файлами;
 * - файлы не качаются: feed_files с пустым path и remote_id, содержимое —
 *   при первом открытии (FeedController::file).
 *
 * Чего REST не отдаёт: лайки, варианты и голоса опросов, значок
 * благодарности. Опрос переносится обычным сообщением.
 *
 * Повтор дописывает новое (feed_posts.bitrix_id, feed_comments.bitrix_id),
 * у перенесённых обновляет текст и адресатов.
 */
class ImportFeed
{
    public array $report = ['total' => 0, 'new' => 0, 'updated' => 0, 'comments' => 0, 'comments_new' => 0, 'files' => 0, 'reads' => 0, 'polls' => 0, 'thanks' => 0, 'announcements' => 0, 'no_author' => 0];

    private array $users = [];

    private array $depts = [];

    private array $groups = [];

    /** @param  callable|null  $progress  fn(string $line) */
    public function __construct(private Client $bitrix, private $progress = null) {}

    public function run(): array
    {
        $this->users = DB::table('users')->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->map(fn ($id) => (int) $id)->all();
        $this->depts = DB::table('departments')->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->map(fn ($id) => (int) $id)->all();
        $this->groups = DB::table('workgroups')->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->map(fn ($id) => (int) $id)->all();

        $posts = [];
        foreach ($this->bitrix->each('log.blogpost.get') as $row) {
            $posts[(int) $row['ID']] = $row;
        }
        /* По возрастанию: номера записей в портале идут в порядке публикации. */
        ksort($posts);
        $this->report['total'] = count($posts);
        $this->say("Записей в Битрикс24 (видны вебхуку): {$this->report['total']}");

        $rights = $this->rights(array_keys($posts));
        $files = $this->fileInfo($posts);
        $map = [];
        foreach ($posts as $id => $row) {
            $map[$id] = $this->post($row, $rights[$id] ?? [], $files);
        }
        $this->reads($posts, $map);
        $this->comments($posts, $map);

        return $this->report;
    }

    /**
     * Адресаты записей: код права → записи. Пачки по 50 запросов LOG_RIGHTS.
     *
     * @return array<int, string[]> id записи → коды (SG5, DR3, U12)
     */
    private function rights(array $postIds): array
    {
        $codes = array_merge(
            array_map(fn ($id) => 'SG'.$id, array_keys($this->groups)),
            array_map(fn ($id) => 'DR'.$id, array_keys($this->depts)),
            array_map(fn ($id) => 'U'.$id, array_keys($this->users)),
        );
        $out = [];
        $known = array_flip($postIds);
        foreach (array_chunk($codes, 50) as $n => $chunk) {
            $queue = array_map(fn ($code) => [$code, 0], $chunk);
            while ($queue) {
                $cmd = [];
                foreach ($queue as $i => [$code, $start]) {
                    $cmd['r'.$i] = 'log.blogpost.get?'.http_build_query(['LOG_RIGHTS' => [$code], 'start' => $start]);
                }
                $body = $this->bitrix->call('batch', ['halt' => 0, 'cmd' => $cmd]);
                $next = [];
                foreach ($queue as $i => [$code]) {
                    foreach ($body['result']['result']['r'.$i] ?? [] as $row) {
                        $id = (int) ($row['ID'] ?? 0);
                        if (isset($known[$id])) {
                            $out[$id][$code] = $code;
                        }
                    }
                    if ($more = $body['result']['result_next']['r'.$i] ?? null) {
                        $next[] = [$code, (int) $more];
                    }
                }
                $queue = $next;
            }
            $this->say('Адресаты: '.min(count($codes), ($n + 1) * 50).' из '.count($codes));
        }

        return array_map('array_values', $out);
    }

    /** Имена и размеры файлов записей: disk.attachedObject.get пачками по 50. */
    private function fileInfo(array $posts): array
    {
        $ids = [];
        foreach ($posts as $row) {
            foreach ($this->postFiles($row) as $id) {
                $ids[$id] = $id;
            }
        }
        $out = [];
        foreach (array_chunk(array_values($ids), 50) as $chunk) {
            $cmd = [];
            foreach ($chunk as $id) {
                $cmd['f'.$id] = 'disk.attachedObject.get?'.http_build_query(['id' => $id]);
            }
            $body = $this->bitrix->call('batch', ['halt' => 0, 'cmd' => $cmd]);
            foreach ($chunk as $id) {
                $one = $body['result']['result']['f'.$id] ?? null;
                if ($one) {
                    $out[$id] = ['name' => (string) ($one['NAME'] ?? ''), 'size' => (int) ($one['SIZE'] ?? 0)];
                }
            }
        }

        return $out;
    }

    private function postFiles(array $row): array
    {
        $value = $row['UF_BLOG_POST_FILE']['VALUE'] ?? ($row['FILES'] ?? []);

        return array_values(array_filter(array_map('intval', is_array($value) ? $value : [])));
    }

    private function field(array $row, string $key): mixed
    {
        $value = $row[$key] ?? null;

        return is_array($value) && array_key_exists('VALUE', $value) ? $value['VALUE'] : $value;
    }

    private function post(array $row, array $codes, array $files): int
    {
        $bitrixId = (int) $row['ID'];
        $author = $this->users[(int) ($row['AUTHOR_ID'] ?? 0)] ?? null;
        $author || $this->report['no_author']++;
        $authorCode = 'U'.(int) ($row['AUTHOR_ID'] ?? 0);
        $thanks = (bool) $this->field($row, 'UF_GRATITUDE');
        $important = (string) $this->field($row, 'UF_BLOG_POST_IMPRTNT') === '1';
        $vote = (bool) $this->field($row, 'UF_BLOG_POST_VOTE');
        $type = $thanks ? 'thanks' : ($important ? 'announcement' : 'message');
        $this->report['polls'] += $vote ? 1 : 0;
        $this->report['thanks'] += $thanks ? 1 : 0;
        $this->report['announcements'] += ! $thanks && $important ? 1 : 0;
        $toAll = ($row['HAS_SOCNET_ALL'] ?? 'N') === 'Y';

        $targets = [];
        $personal = [];
        foreach ($codes as $code) {
            if (preg_match('/^SG(\d+)$/', $code, $m) && isset($this->groups[(int) $m[1]])) {
                $targets['group:'.$this->groups[(int) $m[1]]] = ['kind' => 'group', 'target_id' => $this->groups[(int) $m[1]]];
            } elseif (preg_match('/^DR(\d+)$/', $code, $m) && isset($this->depts[(int) $m[1]])) {
                $targets['dept:'.$this->depts[(int) $m[1]]] = ['kind' => 'dept', 'target_id' => $this->depts[(int) $m[1]]];
            } elseif (preg_match('/^U(\d+)$/', $code, $m) && $code !== $authorCode && isset($this->users[(int) $m[1]])) {
                $personal[] = $this->users[(int) $m[1]];
            }
        }
        /* Запись всем приходит и каждому лично (U{id}) — личных адресатов у неё
           не держим, кроме получателей благодарности. */
        if (! $toAll || $thanks) {
            foreach ($personal as $user) {
                $targets['user:'.$user] = ['kind' => 'user', 'target_id' => $user];
            }
        }
        if (! $toAll && ! $targets && $author) {
            /* Адресатов не узнали — пусть видит хотя бы автор (и модераторы ленты). */
            $targets['user:'.$author] = ['kind' => 'user', 'target_id' => $author];
        }

        $title = ($row['MICRO'] ?? 'Y') === 'N' ? Str::limit(trim(html_entity_decode((string) ($row['TITLE'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 250, '') : null;
        $created = $this->time($row['DATE_PUBLISH'] ?? null) ?? now();
        $until = $this->importantUntil((string) $this->field($row, 'UF_IMPRTANT_DATE_END'));
        $fields = [
            'author_id' => $author,
            'type' => $type,
            'title' => $title ?: null,
            'body' => self::markdown((string) ($row['DETAIL_TEXT'] ?? '')),
            'to_all' => $toAll,
            'important_until' => $important ? $until : null,
            'badge' => $thanks ? 'thanks' : null,
        ];

        return $this->retry(fn () => DB::transaction(function () use ($bitrixId, $fields, $created, $targets, $thanks, $personal, $row, $files) {
            $post = FeedPost::query()->where('bitrix_id', $bitrixId)->first();
            if ($post) {
                $post->fill($fields);
                if ($post->isDirty()) {
                    $post->save();
                    $this->report['updated']++;
                }
            } else {
                $post = FeedPost::query()->create($fields + ['bitrix_id' => $bitrixId, 'created_at' => $created, 'updated_at' => $created, 'activity_at' => $created]);
                $this->report['new']++;
            }
            DB::table('feed_targets')->where('post_id', $post->id)->delete();
            $rows = array_map(fn ($t) => $t + ['post_id' => $post->id], array_values($targets));
            if ($fields['to_all']) {
                $rows[] = ['post_id' => $post->id, 'kind' => 'all', 'target_id' => 0];
            }
            $rows && DB::table('feed_targets')->insert($rows);
            DB::table('feed_thanks')->where('post_id', $post->id)->delete();
            if ($thanks) {
                foreach (array_unique($personal) as $user) {
                    DB::table('feed_thanks')->insert(['post_id' => $post->id, 'user_id' => $user]);
                }
            }
            $have = DB::table('feed_files')->where('post_id', $post->id)->pluck('remote_id')->all();
            foreach ($this->postFiles($row) as $fileId) {
                if (in_array((string) $fileId, $have, true)) {
                    continue;
                }
                $info = $files[$fileId] ?? ['name' => 'файл', 'size' => 0];
                DB::table('feed_files')->insert([
                    'post_id' => $post->id, 'user_id' => $fields['author_id'], 'name' => Str::limit($info['name'] ?: 'файл', 250, ''), 'path' => '',
                    'mime' => self::mimeByName($info['name']), 'size' => $info['size'], 'remote_source' => 'attached', 'remote_id' => (string) $fileId,
                    'created_at' => $created, 'updated_at' => $created,
                ]);
                $this->report['files']++;
            }

            return $post->id;
        }));
    }

    /** Кто прочитал важные: log.blogpost.getusers.important. */
    private function reads(array $posts, array $map): void
    {
        $important = array_keys(array_filter($posts, fn ($row) => (string) $this->field($row, 'UF_BLOG_POST_IMPRTNT') === '1'));
        foreach (array_chunk($important, 50) as $chunk) {
            $cmd = [];
            foreach ($chunk as $id) {
                $cmd['i'.$id] = 'log.blogpost.getusers.important?'.http_build_query(['POST_ID' => $id]);
            }
            $body = $this->bitrix->call('batch', ['halt' => 0, 'cmd' => $cmd]);
            $rows = [];
            foreach ($chunk as $id) {
                foreach ((array) ($body['result']['result']['i'.$id] ?? []) as $user) {
                    $user = $this->users[(int) (is_array($user) ? ($user['ID'] ?? 0) : $user)] ?? null;
                    if ($user) {
                        $rows[] = ['post_id' => $map[$id], 'user_id' => $user, 'created_at' => now()];
                    }
                }
            }
            if ($rows) {
                $this->report['reads'] += $this->retry(fn () => DB::table('feed_reads')->insertOrIgnore($rows));
            }
        }
    }

    /** Комментарии: log.blogcomment.get пачками по 50 записей; ответы — по parent_id. */
    private function comments(array $posts, array $map): void
    {
        $withComments = array_keys(array_filter($posts, fn ($row) => (int) ($row['NUM_COMMENTS'] ?? 0) > 0));
        foreach (array_chunk($withComments, 50) as $chunk) {
            $cmd = [];
            foreach ($chunk as $id) {
                $cmd['c'.$id] = 'log.blogcomment.get?'.http_build_query(['POST_ID' => $id]);
            }
            $body = $this->bitrix->call('batch', ['halt' => 0, 'cmd' => $cmd]);
            foreach ($chunk as $id) {
                $result = $body['result']['result']['c'.$id] ?? [];
                $comments = $result['COMMENTS'] ?? [];
                $fileInfo = $result['FILES'] ?? [];
                usort($comments, fn ($a, $b) => (int) $a['id'] <=> (int) $b['id']);
                $this->retry(fn () => DB::transaction(fn () => $this->savePostComments($map[$id], $comments, $fileInfo)));
            }
            $this->say('Комментарии: записей '.count($chunk));
        }
    }

    private function savePostComments(int $postId, array $comments, array $fileInfo): void
    {
        $known = DB::table('feed_comments')->where('post_id', $postId)->whereNotNull('bitrix_id')->pluck('id', 'bitrix_id')->map(fn ($id) => (int) $id)->all();
        foreach ($comments as $one) {
            $bitrixId = (int) $one['id'];
            $this->report['comments']++;
            $at = $this->time($one['date'] ?? null) ?? now();
            $fields = [
                'user_id' => $this->users[(int) ($one['author_id'] ?? 0)] ?? null,
                'body' => self::markdown((string) ($one['text'] ?? '')),
                'parent_id' => ($parent = (int) ($one['parent_id'] ?? 0)) ? ($known[$parent] ?? null) : null,
            ];
            if (isset($known[$bitrixId])) {
                DB::table('feed_comments')->where('id', $known[$bitrixId])->update($fields);
                $commentId = $known[$bitrixId];
            } else {
                $commentId = (int) DB::table('feed_comments')->insertGetId($fields + ['post_id' => $postId, 'bitrix_id' => $bitrixId, 'created_at' => $at, 'updated_at' => $at]);
                $known[$bitrixId] = $commentId;
                $this->report['comments_new']++;
            }
            $have = DB::table('feed_files')->where('comment_id', $commentId)->pluck('remote_id')->all();
            foreach ((array) ($one['attach'] ?? []) as $fileId) {
                $fileId = (string) (int) $fileId;
                if ($fileId === '0' || in_array($fileId, $have, true)) {
                    continue;
                }
                $info = $fileInfo[$fileId] ?? [];
                $name = (string) ($info['name'] ?? 'файл');
                DB::table('feed_files')->insert([
                    'comment_id' => $commentId, 'user_id' => $fields['user_id'], 'name' => Str::limit($name ?: 'файл', 250, ''), 'path' => '',
                    'mime' => self::mimeByName($name), 'size' => (int) ($info['size'] ?? 0), 'remote_source' => 'disk', 'remote_id' => $fileId,
                    'created_at' => $at, 'updated_at' => $at,
                ]);
                $this->report['files']++;
            }
        }
        DB::table('feed_posts')->where('id', $postId)->update([
            'comments_count' => DB::table('feed_comments')->where('post_id', $postId)->count(),
            'activity_at' => DB::table('feed_comments')->where('post_id', $postId)->max('created_at') ?? DB::raw('activity_at'),
        ]);
    }

    /** Тип файла по расширению: до скачивания содержимого его не узнать. */
    public static function mimeByName(string $name): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
            'pdf' => 'application/pdf', 'mp4' => 'video/mp4', 'mov' => 'video/quicktime',
            'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'zip' => 'application/zip', default => 'application/octet-stream',
        };
    }

    /**
     * BB-коды Битрикс24 → Markdown (как пишет редактор портала).
     * [USER=5]Имя[/USER] → @Имя (упоминание), [DISK FILE …] — файлы идут вложениями.
     */
    public static function markdown(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = preg_replace('~\[DISK\s+FILE\s+ID=[^\]]*\]~i', '', $text);
        $text = preg_replace('~\[USER=\d+\](.*?)\[/USER\]~is', '@$1', $text);
        $text = preg_replace_callback('~\[CODE\](.*?)\[/CODE\]~is', fn ($m) => "\n```\n".trim($m[1])."\n```\n", $text);
        $text = preg_replace_callback('~\[QUOTE\](.*?)\[/QUOTE\]~is', fn ($m) => "\n".implode("\n", array_map(fn ($l) => '> '.$l, explode("\n", trim($m[1]))))."\n", $text);
        $text = preg_replace_callback('~\[LIST(=1)?\](.*?)\[/LIST\]~is', function ($m) {
            $items = array_filter(array_map('trim', preg_split('~\[\*\]~', $m[2])), fn ($i) => $i !== '');
            $n = 0;

            return "\n".implode("\n", array_map(fn ($i) => ($m[1] ? (++$n).'. ' : '- ').$i, $items))."\n";
        }, $text);
        $text = preg_replace('~\[URL=([^\]]+)\](.*?)\[/URL\]~is', '[$2]($1)', $text);
        $text = preg_replace('~\[URL\](.*?)\[/URL\]~is', '$1', $text);
        $text = preg_replace('~\[IMG[^\]]*\](.*?)\[/IMG\]~is', '![]($1)', $text);
        $text = preg_replace('~\[VIDEO[^\]]*\](.*?)\[/VIDEO\]~is', '$1', $text);
        /* Оформление — по строкам и без пробелов у краёв, иначе Markdown его не узнаёт. */
        $wrap = fn (string $mark) => fn ($m) => implode("\n", array_map(fn ($line) => trim($line) === '' ? $line : $mark.trim($line).$mark, explode("\n", $m[1])));
        $text = preg_replace_callback('~\[B\](.*?)\[/B\]~is', $wrap('**'), $text);
        $text = preg_replace_callback('~\[I\](.*?)\[/I\]~is', $wrap('*'), $text);
        $text = preg_replace_callback('~\[S\](.*?)\[/S\]~is', $wrap('~~'), $text);
        $text = preg_replace('~\[/?P\]~i', "\n\n", $text);
        $text = preg_replace('~\[/?(U|COLOR|SIZE|FONT|LEFT|RIGHT|CENTER|JUSTIFY|SPOILER|TABLE|TR|TH|TD|\*|BR)(=[^\]]*)?\]~i', '', $text);
        /* Пустое оформление (**   **) после чисток — убрать. */
        $text = preg_replace('~\*\*[ \t]*\*\*~', '', $text);
        $text = preg_replace("~[ \t]+\n~", "\n", $text);
        $text = preg_replace("~\n{3,}~", "\n\n", $text);

        return trim($text);
    }

    private function importantUntil(string $value): ?Carbon
    {
        if (trim($value) === '') {
            return null;
        }
        try {
            return Carbon::createFromFormat('d.m.Y H:i:s', trim($value), 'Europe/Moscow')->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function time(?string $value): ?Carbon
    {
        try {
            return $value ? Carbon::parse($value)->utc() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function retry(callable $work)
    {
        for ($try = 1; ; $try++) {
            try {
                return $work();
            } catch (\PDOException|\Illuminate\Database\QueryException $error) {
                if ($try >= 20 || ! str_contains($error->getMessage(), 'database is locked')) {
                    throw $error;
                }
                $this->say('База занята, жду…');
                sleep(min(30, 2 * $try));
            }
        }
    }

    private function say(string $line): void
    {
        $this->progress && ($this->progress)($line);
    }
}
