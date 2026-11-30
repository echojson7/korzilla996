<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Models\MessageFile;
use App\Models\Openline;
use App\Models\OpenlineSession;
use App\Models\OpenlineVisitor;
use App\Models\User;
use App\Support\Openlines;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Публичный API виджета открытой линии (public/openlines/widget.js).
 * Без входа и без сессии: посетителя узнаём по токену (живёт в
 * localStorage сайта), CORS и список сайтов — OpenlineCors, частота —
 * throttle. Запросы «простые» (GET и POST multipart без своих
 * заголовков), чтобы браузер не слал предварительный OPTIONS.
 */
class OpenlineWidgetController extends Controller
{
    /** Вид и тексты виджета. */
    public function config(Openline $line): JsonResponse
    {
        return response()->json(['data' => $this->lineConfig($line)]);
    }

    /** Открыть чат: посетитель (новый или по токену), его открытый диалог и сообщения. */
    public function start(Request $request, Openline $line): JsonResponse
    {
        $data = $request->validate([
            'token' => ['nullable', 'string', 'max:64'],
            'page' => ['nullable', 'string', 'max:1000'],
            'referrer' => ['nullable', 'string', 'max:1000'],
            'utm' => ['nullable', 'array'],
        ]);
        $visitor = ! empty($data['token']) ? OpenlineVisitor::query()->where('token', $data['token'])->first() : null;
        $utm = collect($data['utm'] ?? [])->only(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'])
            ->map(fn ($v) => Str::limit((string) $v, 200, ''))->filter()->all();
        $seen = [
            'page' => $data['page'] ?? null,
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'last_seen_at' => now(),
        ];
        if (! $visitor) {
            $visitor = OpenlineVisitor::query()->create($seen + [
                'token' => Str::random(48),
                'referrer' => $data['referrer'] ?? null,
                'utm' => $utm ?: null,
            ]);
        } elseif (! $visitor->last_seen_at || $visitor->last_seen_at->lt(now()->subMinutes(5)) || $visitor->page !== ($data['page'] ?? null)) {
            $visitor->update($seen + ($utm ? ['utm' => $utm] : []));
        }
        $session = $this->current($line, $visitor);

        return response()->json(['data' => [
            'token' => $visitor->token,
            'visitor' => ['name' => $visitor->name, 'phone' => $visitor->phone, 'email' => $visitor->email],
            'config' => $this->lineConfig($line),
        ] + $this->state($line, $visitor, $session, 0)]);
    }

    /** Опрос: v — метка с прошлого ответа; ничего не менялось — ответ из одной метки. */
    public function poll(Request $request, Openline $line): JsonResponse
    {
        $request->validate(['token' => ['required', 'string', 'max:64'], 'v' => ['nullable', 'integer'], 'after' => ['nullable', 'integer']]);
        $visitor = $this->visitor($request);
        $stamp = Openlines::visitorStamp($visitor->id);
        if ($request->filled('v') && (int) $request->input('v') === $stamp) {
            return response()->json(['data' => ['v' => $stamp]]);
        }

        return response()->json(['data' => $this->state($line, $visitor, $this->current($line, $visitor), (int) $request->input('after', 0))]);
    }

    public function send(Request $request, Openline $line): JsonResponse
    {
        $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'body' => ['nullable', 'string', 'max:5000'],
            'after' => ['nullable', 'integer'],
            'files' => ['array', 'max:'.Openlines::FILES],
            'files.*' => ['file', 'max:'.Openlines::FILE_KB],
        ], [
            'files.max' => 'Не больше '.Openlines::FILES.' файлов за раз',
            'files.*.max' => 'Файл до 20 МБ',
        ]);
        $visitor = $this->visitor($request);
        $body = trim((string) $request->input('body', ''));
        $files = $request->file('files', []);
        if ($body === '' && ! $files) {
            throw ValidationException::withMessages(['body' => 'Пустое сообщение']);
        }
        $session = Openlines::openSession($line, $visitor);
        Openlines::visitorMessage($session, $body, $files);

        return response()->json(['data' => $this->state($line, $visitor, $session->fresh(), (int) $request->input('after', 0))], 201);
    }

    public function contacts(Request $request, Openline $line): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:200'],
            'phone' => ['nullable', 'string', 'max:100', 'regex:/^[0-9+()\-\s.]{5,}$/'],
            'email' => ['nullable', 'email', 'max:200'],
        ], ['phone.regex' => 'Проверьте телефон', 'email.email' => 'Проверьте почту']);
        if (empty($data['name']) && empty($data['phone']) && empty($data['email'])) {
            throw ValidationException::withMessages(['name' => 'Заполните хотя бы одно поле']);
        }
        $visitor = $this->visitor($request);
        $session = Openlines::openSession($line, $visitor);
        Openlines::contacts($session, $data);

        return response()->json(['data' => ['ok' => true]]);
    }

    public function rate(Request $request, Openline $line): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'rating' => ['required', 'in:like,dislike'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $visitor = $this->visitor($request);
        $session = OpenlineSession::query()->where('visitor_id', $visitor->id)->where('openline_id', $line->id)->latest('id')->first();
        abort_unless($session && $session->first_message_at, 404);
        abort_if($session->rating, 422, 'Оценка уже есть');
        Openlines::rate($session, $data['rating'], $data['comment'] ?? null);

        return response()->json(['data' => ['ok' => true]]);
    }

    /** Файл из переписки — только своему посетителю. */
    public function file(Request $request, Openline $line, MessageFile $file): Response
    {
        $visitor = $this->visitor($request);
        $chatIds = OpenlineSession::query()->where('visitor_id', $visitor->id)->pluck('chat_id');
        $message = $file->message;
        abort_unless($message && ! $message->trashed() && $chatIds->contains($message->chat_id), 404);
        abort_unless(Storage::disk('local')->exists($file->path), 404);
        $inline = $file->isImage() && ! $request->boolean('download');

        return Storage::disk('local')->response($file->path, $file->name, [
            'Content-Type' => $inline ? $file->mime : 'application/octet-stream',
            'Cache-Control' => 'private, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ], $inline ? 'inline' : 'attachment');
    }

    /** Вебхук Telegram-бота линии (портал по HTTPS). */
    public function telegram(Request $request, Openline $line, string $secret): JsonResponse
    {
        $state = $line->telegram ?? [];
        abort_unless(! empty($state['secret']) && hash_equals((string) $state['secret'], $secret), 404);
        $update = $request->json()->all();
        \App\Support\Telegram::vote($line, $update) || \App\Support\Telegram::update($line, $update);

        return response()->json(['ok' => true]);
    }

    /* ---------- Внутреннее ---------- */

    private function visitor(Request $request): OpenlineVisitor
    {
        $visitor = OpenlineVisitor::query()->where('token', (string) $request->input('token'))->first();
        abort_unless($visitor, 401, 'Откройте чат заново');

        return $visitor;
    }

    private function current(Openline $line, OpenlineVisitor $visitor): ?OpenlineSession
    {
        return OpenlineSession::query()->where('visitor_id', $visitor->id)->where('openline_id', $line->id)->latest('id')->first();
    }

    /** Состояние чата для виджета: сообщения после after, статус, нужна ли оценка. */
    private function state(Openline $line, OpenlineVisitor $visitor, ?OpenlineSession $session, int $after): array
    {
        $messages = [];
        $last = $after;
        if ($session?->chat_id) {
            $rows = Message::query()->where('chat_id', $session->chat_id)->where('id', '>', $after)
                ->with('files')->orderByDesc('id')->limit(100)->get()->reverse()->values();
            $names = User::query()->whereIn('id', $rows->pluck('user_id')->filter()->unique())->get(['id', 'name'])
                ->mapWithKeys(fn (User $u) => [$u->id => Str::before(trim($u->name), ' ') ?: $u->name])->all();
            $last = max($after, (int) $rows->max('id'));
            $messages = $rows->map(fn (Message $m) => Openlines::forVisitor($m, $line, $names))->filter()->values()->all();
        }

        return [
            'v' => Openlines::visitorStamp($visitor->id),
            'status' => $session?->status,
            'online' => $line->isOnline(),
            'vote' => $session && $session->status === 'closed' && ! $session->rating && $line->option('vote') && $session->first_message_at,
            'rating' => $session?->rating,
            'messages' => $messages,
            'last' => $last,
        ];
    }

    private function lineConfig(Openline $line): array
    {
        return [
            'line' => $line->id,
            'title' => (string) $line->widgetValue('title'),
            'subtitle' => (string) $line->widgetValue('subtitle'),
            'button' => (string) $line->widgetValue('button'),
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) $line->widgetValue('color')) ? $line->widgetValue('color') : Openline::WIDGET['color'],
            'position' => $line->widgetValue('position') === 'left' ? 'left' : 'right',
            'askContacts' => (bool) $line->widgetValue('ask_contacts'),
            'online' => $line->isOnline(),
            'offline' => $line->text('offline'),
            'vote' => (bool) $line->option('vote'),
            'texts' => ['vote' => $line->text('vote')],
            'files' => ['max' => Openlines::FILES, 'kb' => Openlines::FILE_KB],
        ];
    }
}
