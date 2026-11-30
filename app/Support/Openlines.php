<?php

namespace App\Support;

use App\Models\Chat;
use App\Models\CrmLead;
use App\Models\CrmPipeline;
use App\Models\Message;
use App\Models\MessageFile;
use App\Models\Openline;
use App\Models\OpenlineSession;
use App\Models\OpenlineVisitor;
use App\Models\Role;
use App\Models\User;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Открытые линии: диалоги посетителей сайта (виджет) и Telegram с
 * операторами портала.
 *
 * Переписка — в чате мессенджера (chats.entity = «openline:{id}»), но
 * без участников: в списке чатов сотрудников её нет, доступ — по правам
 * раздела openlines. Сообщения посетителя — user_id = null и
 * meta.from = visitor, автоответы линии — meta.from = bot.
 *
 * Распределение (как в Битрикс24, QUEUE_TYPE):
 *  - all — диалог видят все операторы линии, принимает первый;
 *  - evenly — тому, у кого меньше открытых диалогов;
 *  - strictly — по порядку очереди.
 * Не принял за queue_time секунд — следующему (sweep() из планировщика
 * и при каждом открытии списка диалогов), обошли всех — «всем сразу».
 *
 * Real-time: операторам — Realtime::changed('openline', …) (журнал +
 * Mercure), посетителю — метка в общем кэше: виджет опрашивает
 * poll?v=… и, пока метка та же, сервер отвечает, не трогая базу.
 *
 * Никакого состояния между запросами (Octane): всё статическое — чистые функции.
 */
class Openlines
{
    public const FILES = 5;

    public const FILE_KB = 20480;

    /* ---------- Права ---------- */

    public static function canView(User $me, OpenlineSession $session): bool
    {
        $level = Access::level($me, 'openlines', 'view');
        if ($level === 'all') {
            return true;
        }
        if ($level !== 'own') {
            return false;
        }

        return in_array($session->operator_id, [$me->id], true)
            || (int) $session->offered_to === $me->id
            || in_array($session->openline_id, self::myLines($me), true);
    }

    /** Линии, в очереди которых сотрудник. */
    public static function myLines(User $me): array
    {
        return DB::table('openline_operators')->where('user_id', $me->id)->pluck('openline_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Сотрудники, которые видят все диалоги: владелец, администраторы и роли с view = all. */
    public static function viewAll(): array
    {
        return Cache::remember('openlines:view-all', 60, function () {
            try {
                $roles = Role::query()->get(['key', 'permissions'])
                    ->filter(fn ($role) => ($role->permissions['openlines']['view'] ?? null) === 'all')
                    ->pluck('key')->push('owner')->push('admin')->unique()->all();
            } catch (\Illuminate\Database\QueryException) {
                $roles = ['owner', 'admin'];
            }

            return User::query()->whereIn('role', $roles)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        });
    }

    /** Кому сообщать об изменениях диалога. */
    public static function watchers(OpenlineSession $session): array
    {
        $ids = DB::table('openline_operators')->where('openline_id', $session->openline_id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_filter(array_merge($ids, self::viewAll(), [(int) $session->operator_id, (int) $session->offered_to]))));
    }

    /** Диалог поменялся: операторам — журнал и Mercure, посетителю — метка. */
    public static function touched(OpenlineSession $session, bool $visitor = true): void
    {
        $byUser = [];
        foreach (self::watchers($session) as $id) {
            $byUser[$id] = [$session->id];
        }
        try {
            Realtime::changed('openline', $byUser);
        } catch (\Throwable $error) {
            Log::warning('openlines realtime: '.$error->getMessage());
        }
        if ($visitor) {
            self::bumpVisitor($session->visitor_id);
        }
    }

    public static function visitorStamp(int $visitorId): int
    {
        return (int) self::cache()->get('openlines:visitor:'.$visitorId, 0);
    }

    public static function bumpVisitor(int $visitorId): void
    {
        self::cache()->put('openlines:visitor:'.$visitorId, (int) floor(microtime(true) * 1000), now()->addDays(2));
    }

    private static function cache(): Repository
    {
        return Cache::store(config('cache.shared'));
    }

    /* ---------- Диалог ---------- */

    /** Открытый диалог посетителя на линии или новый. */
    public static function openSession(Openline $line, OpenlineVisitor $visitor, string $source = 'widget'): OpenlineSession
    {
        $open = OpenlineSession::query()->where('visitor_id', $visitor->id)->where('openline_id', $line->id)
            ->where('status', '!=', 'closed')->latest('id')->first();
        if ($open) {
            return $open;
        }

        return DB::transaction(function () use ($line, $visitor, $source) {
            $session = OpenlineSession::query()->create(['openline_id' => $line->id, 'visitor_id' => $visitor->id, 'source' => $source, 'status' => 'new']);
            $chat = Chat::query()->create(['type' => 'group', 'title' => 'Открытая линия: '.$visitor->label(), 'entity' => $session->entity()]);
            $session->update(['chat_id' => $chat->id]);

            return $session;
        });
    }

    public static function chat(OpenlineSession $session): Chat
    {
        if ($session->chat_id && $session->chat) {
            return $session->chat;
        }
        $chat = Chat::query()->firstOrCreate(['entity' => $session->entity()], ['type' => 'group', 'title' => 'Открытая линия: '.$session->visitor->label()]);
        $session->update(['chat_id' => $chat->id]);

        return $session->setRelation('chat', $chat)->chat;
    }

    /**
     * Сообщение посетителя: первое — запускает распределение, приветствие,
     * автоответ вне рабочего времени и лид.
     *
     * @param  UploadedFile[]  $files
     */
    public static function visitorMessage(OpenlineSession $session, string $body, array $files = []): Message
    {
        $line = $session->line;
        $first = ! $session->first_message_at;
        $chat = self::chat($session);
        $message = DB::transaction(function () use ($chat, $session, $body, $files) {
            $message = self::store($chat, null, $body, $files, ['from' => 'visitor']);
            $session->forceFill([
                'last_message_at' => $message->created_at,
                'last_visitor_message_id' => $message->id,
                'visitor_read_id' => $message->id,
                'first_message_at' => $session->first_message_at ?? $message->created_at,
            ]);
            if ($session->status === 'new') {
                $session->status = 'queued';
            }
            $session->save();

            return $message;
        });
        if ($first) {
            if ($line->option('welcome') && $line->text('welcome') !== '') {
                self::bot($session, $line->text('welcome'));
            }
            if (! $line->isOnline() && $line->text('offline') !== '') {
                self::bot($session, $line->text('offline'));
            }
            if ($line->crm_mode === 'lead') {
                self::autoLead($session);
            }
        }
        if ($session->status === 'queued' && ! $session->offered_at) {
            self::distribute($session);
        }
        self::touched($session);

        return $message;
    }

    /** @param  UploadedFile[]  $files */
    public static function operatorMessage(OpenlineSession $session, User $me, string $body, array $files = []): Message
    {
        $chat = self::chat($session);
        $message = DB::transaction(function () use ($chat, $session, $me, $body, $files) {
            $message = self::store($chat, $me->id, $body, $files, ['from' => 'operator']);
            $now = $message->created_at;
            $patch = ['last_message_at' => $now, 'operator_read_id' => $message->id];
            if (! $session->first_answer_at) {
                $patch['first_answer_at'] = $now;
                $patch['answer_seconds'] = $session->first_message_at ? max(0, $session->first_message_at->diffInSeconds($now, true)) : null;
            }
            /* Ответил — значит, взял диалог. */
            if ($session->status !== 'active' || ! $session->operator_id) {
                $patch += ['status' => 'active', 'operator_id' => $session->operator_id ?: $me->id, 'offered_to' => null, 'offered_at' => null];
            }
            $session->forceFill($patch)->save();

            return $message;
        });
        self::touched($session);

        return $message;
    }

    /** Автоответ линии (приветствие, нерабочее время, оценка). */
    public static function bot(OpenlineSession $session, string $text, array $meta = []): Message
    {
        $chat = self::chat($session);
        $message = $chat->messages()->create(['user_id' => null, 'kind' => 'text', 'body' => self::plain($text), 'meta' => ['from' => 'bot'] + $meta]);
        $chat->update(['last_message_at' => $message->created_at]);

        return $message;
    }

    /** Событие в ленте: «принял диалог», «перевёл», «закрыл». */
    public static function system(OpenlineSession $session, ?User $by, string $text, array $meta = []): Message
    {
        $chat = self::chat($session);
        $message = $chat->messages()->create(['user_id' => $by?->id, 'kind' => 'system', 'body' => $text, 'meta' => ['from' => 'system'] + $meta]);
        $chat->update(['last_message_at' => $message->created_at]);

        return $message;
    }

    /** @param  UploadedFile[]  $files */
    private static function store(Chat $chat, ?int $userId, string $body, array $files, array $meta): Message
    {
        $body = trim($body);
        $message = $chat->messages()->create(['user_id' => $userId, 'kind' => 'text', 'body' => $body === '' ? null : Str::limit($body, 10000, ''), 'meta' => $meta]);
        foreach ($files as $file) {
            $mime = $file->getMimeType() ?: 'application/octet-stream';
            $size = in_array($mime, MessageFile::IMAGES, true) ? @getimagesize($file->getRealPath()) : false;
            $ext = Str::lower(preg_replace('/[^A-Za-z0-9]/', '', $file->getClientOriginalExtension()) ?: 'bin');
            $message->files()->create([
                'name' => Str::limit($file->getClientOriginalName() ?: 'файл', 250, ''),
                'path' => $file->storeAs('messenger/'.$chat->id, Str::random(40).'.'.$ext, 'local'),
                'mime' => Str::limit($mime, 128, ''),
                'size' => $file->getSize() ?: 0,
                'width' => $size ? $size[0] : null,
                'height' => $size ? $size[1] : null,
            ]);
        }
        $chat->update(['last_message_at' => $message->created_at]);

        return $message;
    }

    /** Разметка Битрикса ([b], [br], [url=…]) → обычный текст. */
    public static function plain(string $text): string
    {
        $text = str_ireplace(['[br]', "\r\n"], ["\n", "\n"], $text);
        $text = preg_replace('/\[url=([^\]]+)\](.*?)\[\/url\]/i', '$2 ($1)', $text);

        return trim(preg_replace('/\[\/?(b|i|u|s|url|color[^\]]*|size[^\]]*)\]/i', '', $text));
    }

    /* ---------- Распределение ---------- */

    /** Операторы линии, которым можно предлагать диалоги (учётка включена). */
    public static function queue(Openline $line): array
    {
        return DB::table('openline_operators')->join('users', 'users.id', '=', 'openline_operators.user_id')
            ->where('openline_operators.openline_id', $line->id)->where('users.is_active', true)
            ->orderBy('openline_operators.sort')->orderBy('openline_operators.id')
            ->pluck('users.id')->map(fn ($id) => (int) $id)->all();
    }

    /** Предложить диалог следующему по правилам линии. */
    public static function distribute(OpenlineSession $session, bool $notify = true): void
    {
        $line = $session->line;
        $queue = self::queue($line);
        $tried = array_map('intval', (array) $session->offered_log);
        $next = null;
        if ($line->queue_type !== 'all' && $queue) {
            $left = array_values(array_diff($queue, $tried));
            if ($left) {
                if ($line->queue_type === 'evenly') {
                    $load = OpenlineSession::query()->whereIn('operator_id', $left)->where('status', 'active')
                        ->select('operator_id', DB::raw('count(*) as n'))->groupBy('operator_id')->pluck('n', 'operator_id');
                    usort($left, fn ($a, $b) => ((int) ($load[$a] ?? 0) <=> (int) ($load[$b] ?? 0)) ?: (array_search($a, $queue) <=> array_search($b, $queue)));
                }
                $next = $left[0];
            }
        }
        $session->forceFill([
            'offered_to' => $next,
            'offered_at' => now(),
            'offered_log' => $next ? array_values(array_unique([...$tried, $next])) : $tried,
        ])->save();
        if ($notify) {
            $to = $next ? [$next] : $queue;
            $name = $session->visitor?->label() ?? 'Посетитель';
            Notify::send($to, null, "Открытая линия «{$line->title}»: новый диалог — {$name}. Примите его в разделе «Открытые линии».");
        }
    }

    /**
     * Просроченные предложения — следующему; долго молчащие диалоги —
     * закрыть (auto_close_time). Пачками, коротко.
     */
    public static function sweep(): int
    {
        $n = 0;
        $due = OpenlineSession::query()->with('line', 'visitor')->where('status', 'queued')->whereNotNull('offered_to')
            ->whereNotNull('offered_at')->orderBy('offered_at')->limit(50)->get();
        foreach ($due as $session) {
            if (! $session->line || $session->offered_at->gt(now()->subSeconds(max(10, (int) $session->line->queue_time)))) {
                continue;
            }
            self::distribute($session);
            self::touched($session, false);
            $n++;
        }
        /* Никому не предложен (линия без очереди или пропущено) — распределить. */
        foreach (OpenlineSession::query()->with('line', 'visitor')->where('status', 'queued')->whereNull('offered_at')->limit(50)->get() as $session) {
            self::distribute($session);
            self::touched($session, false);
            $n++;
        }
        $stale = OpenlineSession::query()->with('line')->whereIn('status', ['active', 'queued'])
            ->where('last_message_at', '<', now()->subDay())->orderBy('last_message_at')->limit(50)->get();
        foreach ($stale as $session) {
            $limit = (int) ($session->line?->option('auto_close_time') ?: 0);
            if ($limit > 0 && $session->last_message_at->lt(now()->subSeconds($limit))) {
                self::close($session, null, true);
                $n++;
            }
        }
        /* Брошенные «открыл и не написал» — убрать через сутки. */
        OpenlineSession::query()->where('status', 'new')->whereNull('first_message_at')->where('created_at', '<', now()->subDay())
            ->limit(200)->get()->each(function (OpenlineSession $session) {
                $session->chat?->drop();
                $session->delete();
            });

        return $n;
    }

    public static function accept(OpenlineSession $session, User $me): void
    {
        abort_if($session->status === 'closed', 422, 'Диалог уже закрыт');
        abort_if($session->status === 'active' && $session->operator_id && $session->operator_id !== $me->id, 422, 'Диалог уже принял другой оператор');
        $session->forceFill(['status' => 'active', 'operator_id' => $me->id, 'offered_to' => null, 'offered_at' => null])->save();
        self::system($session, $me, "{$me->name} принимает диалог", ['accepted' => true]);
        if ($session->lead_id) {
            CrmLead::query()->whereKey($session->lead_id)->whereNull('responsible_id')->update(['responsible_id' => $me->id]);
        }
        self::touched($session);
    }

    public static function skip(OpenlineSession $session, User $me): void
    {
        abort_unless($session->status === 'queued', 422, 'Диалог не в очереди');
        $tried = array_values(array_unique([...array_map('intval', (array) $session->offered_log), $me->id]));
        $session->forceFill(['offered_log' => $tried])->save();
        self::distribute($session);
        self::touched($session, false);
    }

    /** Перевести оператору (ему предлагается принять) или в другую линию (заново в очередь). */
    public static function transfer(OpenlineSession $session, User $me, ?User $to, ?Openline $line): void
    {
        abort_if($session->status === 'closed', 422, 'Диалог уже закрыт');
        $old = self::watchers($session);
        if ($line && $line->id !== $session->openline_id) {
            $session->forceFill(['openline_id' => $line->id, 'status' => 'queued', 'operator_id' => null, 'offered_to' => null, 'offered_at' => null, 'offered_log' => []])->save();
            $session->setRelation('line', $line);
            self::system($session, $me, "{$me->name} переводит диалог в линию «{$line->title}»");
            self::distribute($session);
        } elseif ($to) {
            $session->forceFill(['status' => 'queued', 'operator_id' => null, 'offered_to' => $to->id, 'offered_at' => now(), 'offered_log' => [$to->id]])->save();
            self::system($session, $me, "{$me->name} переводит диалог на {$to->name}");
            Notify::send([$to->id], $me->id, "{$me->name} переводит на вас диалог открытой линии «{$session->line->title}» — {$session->visitor->label()}.");
        }
        self::touched($session);
        /* Тем, кто больше не видит диалог (сменилась линия), — убрать из списка. */
        $gone = array_diff($old, self::watchers($session));
        if ($gone) {
            Realtime::changed('openline', array_fill_keys($gone, [$session->id]));
        }
    }

    public static function close(OpenlineSession $session, ?User $me, bool $auto = false): void
    {
        if ($session->status === 'closed') {
            return;
        }
        $line = $session->line;
        $session->forceFill(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $me?->id, 'offered_to' => null])->save();
        self::system($session, $me, $auto ? 'Диалог закрыт автоматически' : (($me?->name ?? 'Оператор').' закрывает диалог'));
        $text = $auto ? $line->text('auto_close') : $line->text('close');
        if ($text !== '') {
            self::bot($session, $text);
        }
        if ($line->option('vote') && ! $session->rating && $session->first_message_at) {
            self::bot($session, $line->text('vote'), ['vote' => true]);
        }
        self::touched($session);
    }

    public static function rate(OpenlineSession $session, string $rating, ?string $comment): void
    {
        $session->forceFill(['rating' => $rating, 'rating_comment' => $comment ? Str::limit($comment, 1000, '') : $session->rating_comment])->save();
        $line = $session->line;
        self::system($session, null, 'Посетитель оценивает диалог: '.($rating === 'like' ? 'хорошо' : 'плохо'), ['rating' => $rating]);
        $text = $line->text($rating === 'like' ? 'vote_like' : 'vote_dislike');
        if ($text !== '') {
            self::bot($session, $text);
        }
        self::touched($session);
    }

    /* ---------- CRM ---------- */

    /** Лид по первому сообщению, если у посетителя ещё нет открытого лида. */
    public static function autoLead(OpenlineSession $session): ?CrmLead
    {
        if ($session->lead_id) {
            return null;
        }
        /* Тот же посетитель уже писал — привязать прежний лид, а не плодить новые. */
        $previous = OpenlineSession::query()->where('visitor_id', $session->visitor_id)->whereNotNull('lead_id')->latest('id')->value('lead_id');
        if ($previous && CrmLead::query()->whereKey($previous)->where('closed', false)->exists()) {
            $session->forceFill(['lead_id' => $previous])->save();

            return null;
        }
        $pipeline = CrmPipeline::query()->where('entity', 'lead')->first();
        $stage = $pipeline ? DB::table('crm_stages')->where('pipeline_id', $pipeline->id)->orderBy('sort')->orderBy('id')->value('id') : null;
        if (! $stage) {
            return null;
        }
        $visitor = $session->visitor;
        $line = $session->line;
        $comments = array_filter([
            'Открытая линия «'.$line->title.'»',
            $visitor->page ? 'Страница: '.$visitor->page : null,
            $visitor->referrer ? 'Пришёл с: '.$visitor->referrer : null,
            $visitor->utm ? 'UTM: '.collect($visitor->utm)->map(fn ($v, $k) => "{$k}={$v}")->implode(', ') : null,
        ]);
        $lead = DB::transaction(fn () => CrmLead::query()->create([
            'pipeline_id' => $pipeline->id,
            'stage_id' => $stage,
            'title' => Str::limit('Открытая линия «'.$line->title.'»: '.$visitor->label(), 250, ''),
            'name' => $visitor->name,
            'phones' => $visitor->phone ? [['value' => $visitor->phone, 'type' => 'WORK']] : null,
            'emails' => $visitor->email ? [['value' => $visitor->email, 'type' => 'WORK']] : null,
            'responsible_id' => $session->operator_id ?: (self::queue($line)[0] ?? null),
            'comments' => implode("\n", $comments),
            'stage_changed_at' => now(),
            'fields' => ['openline_session' => $session->id],
        ]));
        $session->forceFill(['lead_id' => $lead->id])->save();
        self::system($session, null, "Создан лид №{$lead->id}", ['lead' => $lead->id]);

        return $lead;
    }

    /** Контакты из формы виджета — посетителю и в лид, созданный линией. */
    public static function contacts(OpenlineSession $session, array $data): void
    {
        $visitor = $session->visitor;
        $visitor->fill(array_filter(['name' => $data['name'] ?? null, 'phone' => $data['phone'] ?? null, 'email' => $data['email'] ?? null], fn ($v) => $v !== null && $v !== ''))->save();
        $lead = $session->lead_id ? CrmLead::query()->find($session->lead_id) : null;
        if ($lead && (int) ($lead->fields['openline_session'] ?? 0) > 0) {
            $patch = [];
            if ($visitor->name && ! $lead->name) {
                $patch['name'] = $visitor->name;
                $patch['title'] = Str::limit('Открытая линия «'.$session->line->title.'»: '.$visitor->label(), 250, '');
            }
            if ($visitor->phone && ! collect($lead->phones)->pluck('value')->contains($visitor->phone)) {
                $patch['phones'] = [...($lead->phones ?? []), ['value' => $visitor->phone, 'type' => 'WORK']];
            }
            if ($visitor->email && ! collect($lead->emails)->pluck('value')->contains($visitor->email)) {
                $patch['emails'] = [...($lead->emails ?? []), ['value' => $visitor->email, 'type' => 'WORK']];
            }
            if ($patch) {
                $lead->update($patch);
            }
        }
        $chat = self::chat($session);
        $chat->update(['title' => 'Открытая линия: '.$visitor->label()]);
        self::system($session, null, 'Посетитель оставляет контакты: '.collect([$visitor->name, $visitor->phone, $visitor->email])->filter()->implode(', '));
        self::touched($session);
    }

    /* ---------- Ответы ---------- */

    /** Сообщение для виджета: без служебного, автор — «оператор» с именем по настройке линии. */
    public static function forVisitor(Message $message, Openline $line, array $names = []): ?array
    {
        if ($message->trashed() || ($message->kind === 'system' && empty($message->meta['accepted']))) {
            return null;
        }
        $from = $message->kind === 'system' ? 'system' : ($message->meta['from'] ?? ($message->user_id ? 'operator' : 'visitor'));
        $operatorName = (string) $line->widgetValue('operator_name');

        return [
            'id' => $message->id,
            'from' => $from,
            'body' => $message->kind === 'system' ? trim('Оператор '.($operatorName !== '' ? $operatorName : ($names[$message->user_id] ?? ''))).' подключается к диалогу' : $message->body,
            'name' => $from === 'operator' ? ($operatorName !== '' ? $operatorName : ($names[$message->user_id] ?? 'Оператор')) : null,
            'vote' => (bool) ($message->meta['vote'] ?? false),
            'files' => $message->files->map(fn (MessageFile $file) => [
                'id' => $file->id, 'name' => $file->name, 'size' => $file->size, 'image' => $file->isImage(),
            ])->values(),
            'at' => $message->created_at?->toIso8601String(),
        ];
    }

    /** Сообщение для оператора. */
    public static function forOperator(Message $message): array
    {
        return [
            'id' => $message->id,
            'from' => $message->kind === 'system' ? 'system' : ($message->meta['from'] ?? ($message->user_id ? 'operator' : 'visitor')),
            'userId' => $message->user_id,
            /* Оператор из Битрикса без учётки в портале — имя оттуда. */
            'name' => $message->meta['name'] ?? null,
            'body' => $message->trashed() ? null : $message->body,
            'vote' => (bool) ($message->meta['vote'] ?? false),
            'files' => $message->trashed() ? [] : $message->files->map(fn (MessageFile $file) => [
                'id' => $file->id, 'name' => $file->name, 'size' => $file->size, 'mime' => $file->mime,
                'image' => $file->isImage(), 'width' => $file->width, 'height' => $file->height,
                'url' => 'openlines/files/'.$file->id,
            ])->values(),
            'at' => $message->created_at?->toIso8601String(),
        ];
    }

    /** Код вставки виджета на сайт. */
    public static function snippet(Openline $line, string $base): string
    {
        $src = rtrim($base, '/').'/openlines/widget.js';

        return '<script src="'.e($src).'" data-line="'.$line->id.'" async></script>';
    }
}
