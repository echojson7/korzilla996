<?php

namespace App\Support;

use App\Http\Controllers\MessengerController;
use App\Models\Chat;
use App\Models\ChatMember;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Уведомление сотруднику — сообщение в его чат «Уведомления CRM» (тот же,
 * куда пишет робот «Уведомить сотрудника»), с доставкой в реальном времени.
 */
class Notify
{
    /** @param  int[]  $to */
    public static function send(array $to, ?int $from, string $text): void
    {
        foreach (array_unique(array_filter(array_map('intval', $to))) as $id) {
            $chat = DB::transaction(function () use ($id) {
                $chat = Chat::query()->firstOrCreate(['entity' => 'notify:'.$id], ['type' => 'group', 'title' => 'Уведомления CRM']);
                ChatMember::query()->firstOrCreate(['chat_id' => $chat->id, 'user_id' => $id]);

                return $chat;
            });
            if ($chat->wasRecentlyCreated) {
                Realtime::emit([$id], 'chat', ['chatId' => $chat->id]);
            }
            $message = $chat->messages()->create(['user_id' => $from, 'kind' => 'text', 'body' => Str::limit($text, 20000, '')]);
            $chat->update(['last_message_at' => $message->created_at]);
            $payload = app(MessengerController::class)->message(Message::query()->with(['files', 'reactions', 'replyTo'])->find($message->id));
            Realtime::emit(ChatMember::query()->where('chat_id', $chat->id)->pluck('user_id'), 'message', ['chatId' => $chat->id, 'message' => $payload, 'new' => true]);
        }
    }
}
