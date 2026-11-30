<?php

namespace App\Support;

use App\Models\Message;
use App\Models\Openline;
use App\Models\OpenlineSession;
use App\Models\OpenlineVisitor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Telegram-бот открытой линии. Токен — в настройках линии
 * (openlines.telegram, зашифровано ключом приложения).
 *
 * Входящие: по HTTPS — вебхук ol/telegram/{line}/{secret}; портал по
 * HTTP (как стенд) Telegram-вебхук принять не может, тогда планировщик
 * раз в минуту забирает обновления getUpdates (openlines:telegram).
 * Исходящие: ответы операторов — sendMessage / sendDocument.
 */
class Telegram
{
    private const API = 'https://api.telegram.org/bot';

    /** Подключить (token) или отключить (null) бота. */
    public static function connect(Openline $line, ?string $token, string $base): void
    {
        $old = $line->telegram ?? [];
        if (! empty($old['token'])) {
            self::call($old['token'], 'deleteWebhook');
        }
        if (! $token) {
            $line->update(['telegram' => null]);

            return;
        }
        $me = self::call($token, 'getMe');
        $state = ['token' => $token, 'secret' => Str::random(32), 'offset' => 0, 'bot' => $me['result']['username'] ?? null, 'error' => null, 'mode' => 'poll'];
        if (! ($me['ok'] ?? false)) {
            $state['error'] = 'Telegram не принял токен: '.($me['description'] ?? 'нет ответа');
        } elseif (str_starts_with($base, 'https://')) {
            $hook = self::call($token, 'setWebhook', ['url' => rtrim($base, '/').'/index.php/ol/telegram/'.$line->id.'/'.$state['secret'], 'allowed_updates' => json_encode(['message'])]);
            $state['mode'] = ($hook['ok'] ?? false) ? 'webhook' : 'poll';
        }
        $line->update(['telegram' => $state]);
    }

    /** Обновление от Telegram (вебхук или getUpdates). */
    public static function update(Openline $line, array $update): void
    {
        $msg = $update['message'] ?? null;
        if (! $msg || ($msg['chat']['type'] ?? '') !== 'private') {
            return;
        }
        $chatId = (string) $msg['chat']['id'];
        $from = $msg['from'] ?? [];
        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? '')) ?: ($from['username'] ?? null);
        $visitor = OpenlineVisitor::query()->firstOrCreate(['external_id' => 'telegram:'.$chatId], [
            'token' => Str::random(48),
            'name' => $name ? Str::limit($name, 200, '') : null,
            'page' => ! empty($from['username']) ? 'https://t.me/'.$from['username'] : null,
            'last_seen_at' => now(),
        ]);
        $text = (string) ($msg['text'] ?? $msg['caption'] ?? '');
        if ($text === '/start') {
            $text = 'Начинает диалог в Telegram';
        }
        $files = [];
        $fileId = isset($msg['photo']) ? end($msg['photo'])['file_id'] : ($msg['document']['file_id'] ?? null);
        if ($fileId && ($file = self::download($line, $fileId, $msg['document']['file_name'] ?? null))) {
            $files[] = $file;
        }
        if ($text === '' && ! $files) {
            return;
        }
        $session = Openlines::openSession($line, $visitor, 'telegram');
        $before = (int) Message::query()->where('chat_id', $session->chat_id)->max('id');
        Openlines::visitorMessage($session, $text, $files);
        /* Автоответы линии (приветствие, нерабочее время) — в Telegram тоже. */
        foreach (Message::query()->where('chat_id', $session->chat_id)->where('id', '>', $before)->whereNull('user_id')->where('kind', 'text')->get() as $bot) {
            if (($bot->meta['from'] ?? null) === 'bot') {
                self::send($line, $chatId, (string) $bot->body);
            }
        }
    }

    /** Ответ оператора — посетителю в Telegram. */
    public static function deliver(OpenlineSession $session, Message $message): void
    {
        $chatId = self::chatId($session);
        if (! $chatId) {
            return;
        }
        $line = $session->line;
        if ($message->body) {
            self::send($line, $chatId, $message->body);
        }
        foreach ($message->files as $file) {
            $token = $line->telegram['token'] ?? null;
            if (! $token || ! Storage::disk('local')->exists($file->path)) {
                continue;
            }
            try {
                Http::timeout(30)->attach('document', Storage::disk('local')->get($file->path), $file->name)
                    ->post(self::API.$token.'/sendDocument', ['chat_id' => $chatId]);
            } catch (\Throwable $error) {
                Log::warning('telegram sendDocument: '.$error->getMessage());
            }
        }
    }

    /** Диалог закрыт: тексты закрытия и просьба об оценке — в Telegram. */
    public static function closed(OpenlineSession $session): void
    {
        $chatId = self::chatId($session);
        if (! $chatId) {
            return;
        }
        $after = Message::query()->where('chat_id', $session->chat_id)->where('kind', 'system')->max('id');
        foreach (Message::query()->where('chat_id', $session->chat_id)->where('id', '>', (int) $after)->whereNull('user_id')->where('kind', 'text')->get() as $bot) {
            if (($bot->meta['from'] ?? null) !== 'bot') {
                continue;
            }
            $text = (string) $bot->body;
            if (! empty($bot->meta['vote'])) {
                $text .= "\n\nОтправьте: 1 — хорошо, 0 — плохо";
            }
            self::send($session->line, $chatId, $text);
        }
    }

    /** Забрать обновления у ботов без вебхука (планировщик). */
    public static function poll(int $seconds = 50): int
    {
        $n = 0;
        $until = time() + $seconds;
        do {
            $lines = Openline::query()->where('active', true)->whereNotNull('telegram')->get()
                ->filter(fn (Openline $line) => ! empty($line->telegram['token']) && ($line->telegram['mode'] ?? 'poll') === 'poll');
            if ($lines->isEmpty()) {
                return $n;
            }
            foreach ($lines as $line) {
                $state = $line->telegram;
                $out = self::call($state['token'], 'getUpdates', ['offset' => (int) ($state['offset'] ?? 0), 'timeout' => $lines->count() > 1 ? 1 : 20, 'allowed_updates' => json_encode(['message'])], 30);
                foreach ($out['result'] ?? [] as $update) {
                    $state['offset'] = (int) $update['update_id'] + 1;
                    try {
                        self::vote($line, $update) || self::update($line, $update);
                    } catch (\Throwable $error) {
                        Log::warning('telegram update: '.$error->getMessage());
                    }
                    $n++;
                }
                if (($state['offset'] ?? 0) !== ($line->telegram['offset'] ?? 0)) {
                    $line->update(['telegram' => $state]);
                }
            }
        } while (time() < $until);

        return $n;
    }

    /** «1» / «0» после просьбы об оценке — оценка закрытого диалога. */
    public static function vote(Openline $line, array $update): bool
    {
        $text = trim((string) ($update['message']['text'] ?? ''));
        $chatId = (string) ($update['message']['chat']['id'] ?? '');
        if (! in_array($text, ['0', '1'], true) || $chatId === '') {
            return false;
        }
        $visitor = OpenlineVisitor::query()->where('external_id', 'telegram:'.$chatId)->first();
        $session = $visitor ? OpenlineSession::query()->where('visitor_id', $visitor->id)->where('openline_id', $line->id)->latest('id')->first() : null;
        if (! $session || $session->status !== 'closed' || $session->rating || ! $line->option('vote')) {
            return false;
        }
        Openlines::rate($session, $text === '1' ? 'like' : 'dislike', null);
        self::send($line, $chatId, $line->text($text === '1' ? 'vote_like' : 'vote_dislike'));

        return true;
    }

    private static function chatId(OpenlineSession $session): ?string
    {
        if ($session->source !== 'telegram') {
            return null;
        }
        $external = (string) $session->visitor?->external_id;

        return str_starts_with($external, 'telegram:') ? substr($external, 9) : null;
    }

    private static function send(Openline $line, string $chatId, string $text): void
    {
        $token = $line->telegram['token'] ?? null;
        if ($token && trim($text) !== '') {
            self::call($token, 'sendMessage', ['chat_id' => $chatId, 'text' => Str::limit($text, 4000, '…')]);
        }
    }

    private static function download(Openline $line, string $fileId, ?string $name): ?UploadedFile
    {
        $token = $line->telegram['token'] ?? null;
        $info = $token ? self::call($token, 'getFile', ['file_id' => $fileId]) : null;
        $path = $info['result']['file_path'] ?? null;
        if (! $path || (int) ($info['result']['file_size'] ?? 0) > Openlines::FILE_KB * 1024) {
            return null;
        }
        try {
            $body = Http::timeout(60)->get('https://api.telegram.org/file/bot'.$token.'/'.$path)->body();
        } catch (\Throwable) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'tg');
        file_put_contents($tmp, $body);

        return new UploadedFile($tmp, $name ?: basename($path), null, null, true);
    }

    private static function call(string $token, string $method, array $params = [], int $timeout = 10): array
    {
        try {
            return Http::timeout($timeout)->asForm()->post(self::API.$token.'/'.$method, $params)->json() ?? [];
        } catch (\Throwable $error) {
            /* Адрес с токеном в журнал не пишем. */
            Log::warning('telegram '.$method.': '.str_replace($token, '***', $error->getMessage()));

            return ['ok' => false, 'description' => 'нет связи с Telegram'];
        }
    }
}
