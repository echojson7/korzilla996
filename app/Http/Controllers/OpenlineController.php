<?php

namespace App\Http\Controllers;

use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmLead;
use App\Models\Message;
use App\Models\MessageFile;
use App\Models\Openline;
use App\Models\OpenlineSession;
use App\Models\User;
use App\Support\Access;
use App\Support\CrmSearch;
use App\Support\DealAccess;
use App\Support\Openlines;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Раздел «Открытые линии» для операторов: диалоги (новые, мои, все,
 * история), переписка, принять / перевести / закрыть, привязка к CRM,
 * настройки линий. Логика — App\Support\Openlines, права — раздел
 * openlines в App\Support\Access.
 */
class OpenlineController extends Controller
{
    private const PER = 50;

    /** Линии (кратко), счётчики вкладок и мои права. */
    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        Openlines::sweep();
        $base = $this->visible($me);

        return response()->json(['data' => [
            'lines' => Openline::query()->orderBy('sort')->orderBy('id')->get()->map(fn (Openline $line) => [
                'id' => $line->id, 'title' => $line->title, 'active' => $line->active, 'color' => $line->widgetValue('color'),
                'operators' => Openlines::queue($line),
            ]),
            'counts' => [
                'new' => (clone $base)->where('status', 'queued')->count(),
                'mine' => OpenlineSession::query()->where('operator_id', $me->id)->where('status', 'active')->count(),
                'offered' => OpenlineSession::query()->where('status', 'queued')->where('offered_to', $me->id)->count(),
            ],
            'myLines' => Openlines::myLines($me),
            'can' => [
                'answer' => Access::allows($me, 'openlines', 'answer', 'all'),
                'settings' => Access::allows($me, 'openlines', 'settings', 'all'),
                'all' => Access::level($me, 'openlines', 'view') === 'all',
            ],
        ]]);
    }

    /** Диалоги вкладки: new — очередь, mine — мои, all — открытые, closed — история. */
    public function sessions(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $request->validate(['tab' => ['nullable', 'in:new,mine,all,closed'], 'line' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer'], 'ids' => ['nullable', 'string', 'max:2000']]);
        $query = $this->visible($me)->with(['visitor', 'line']);
        if ($request->filled('ids')) {
            $ids = array_slice(array_filter(array_map('intval', explode(',', (string) $request->input('ids')))), 0, 200);
            $rows = $query->whereIn('openline_sessions.id', $ids)->get();

            return response()->json(['data' => ['rows' => $this->briefs($rows), 'ids' => $ids]]);
        }
        match ((string) $request->input('tab', 'new')) {
            'mine' => $query->where('operator_id', $me->id)->where('status', 'active'),
            'all' => $query->whereIn('status', ['queued', 'active']),
            'closed' => $query->where('status', 'closed'),
            default => $query->where('status', 'queued'),
        };
        if ($request->filled('line')) {
            $query->where('openline_id', (int) $request->input('line'));
        }
        $q = trim((string) $request->input('q'));
        if ($q !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
            $query->whereHas('visitor', fn ($v) => $v->where('name', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('email', 'like', $like));
        }
        $total = (clone $query)->count();
        $page = max(1, (int) $request->input('page', 1));
        $rows = $query->orderByDesc('last_message_at')->orderByDesc('id')->forPage($page, self::PER)->get();

        return response()->json(['data' => ['rows' => $this->briefs($rows), 'total' => $total, 'per' => self::PER]]);
    }

    /** Диалог: карточка посетителя, CRM и последние сообщения. */
    public function show(Request $request, OpenlineSession $session): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Openlines::canView($me, $session), 403);
        $session->load(['visitor', 'line']);
        $messages = $session->chat_id
            ? Message::withTrashed()->where('chat_id', $session->chat_id)->with('files')->orderByDesc('id')->limit(100)->get()->reverse()->values()
            : collect();

        return response()->json(['data' => [
            'session' => $this->briefs(collect([$session]))[0],
            'visitor' => [
                'id' => $session->visitor->id,
                'name' => $session->visitor->name,
                'phone' => $session->visitor->phone,
                'email' => $session->visitor->email,
                'page' => $session->visitor->page,
                'referrer' => $session->visitor->referrer,
                'utm' => $session->visitor->utm,
                'ip' => $session->visitor->ip,
                'userAgent' => $session->visitor->user_agent,
                'since' => $session->visitor->created_at?->toIso8601String(),
                'sessions' => OpenlineSession::query()->where('visitor_id', $session->visitor_id)->count(),
            ],
            'crm' => $this->crm($session),
            'messages' => $messages->map(fn (Message $m) => Openlines::forOperator($m))->values(),
            'hasMore' => $messages->count() === 100,
            'canAnswer' => $this->canAnswer($me, $session),
        ]]);
    }

    /** Сообщения: after — новые, before — постраничная история вверх. */
    public function messages(Request $request, OpenlineSession $session): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Openlines::canView($me, $session), 403);
        $request->validate(['after' => ['nullable', 'integer'], 'before' => ['nullable', 'integer']]);
        if (! $session->chat_id) {
            return response()->json(['data' => ['messages' => [], 'hasMore' => false]]);
        }
        $query = Message::withTrashed()->where('chat_id', $session->chat_id)->with('files');
        if ($request->filled('after')) {
            $rows = $query->where('id', '>', (int) $request->input('after'))->orderBy('id')->limit(200)->get();
        } else {
            if ($request->filled('before')) {
                $query->where('id', '<', (int) $request->input('before'));
            }
            $rows = $query->orderByDesc('id')->limit(100)->get()->reverse()->values();
        }

        return response()->json(['data' => [
            'messages' => $rows->map(fn (Message $m) => Openlines::forOperator($m))->values(),
            'hasMore' => ! $request->filled('after') && $rows->count() === 100,
        ]]);
    }

    public function send(Request $request, OpenlineSession $session): JsonResponse
    {
        $me = $this->me($request);
        $this->answerable($me, $session);
        abort_if($session->status === 'closed', 422, 'Диалог закрыт: посетитель получит ответ, только если напишет снова');
        $request->validate([
            'body' => ['nullable', 'string', 'max:10000'],
            'files' => ['array', 'max:'.Openlines::FILES],
            'files.*' => ['file', 'max:'.Openlines::FILE_KB],
        ], ['files.*.max' => 'Файл до 20 МБ']);
        $body = trim((string) $request->input('body', ''));
        $files = $request->file('files', []);
        if ($body === '' && ! $files) {
            throw ValidationException::withMessages(['body' => 'Пустое сообщение']);
        }
        $message = Openlines::operatorMessage($session, $me, $body, $files);
        \App\Support\Telegram::deliver($session, $message);

        return response()->json(['data' => Openlines::forOperator($message->load('files'))], 201);
    }

    public function accept(Request $request, OpenlineSession $session): JsonResponse
    {
        $me = $this->me($request);
        $this->answerable($me, $session);
        Openlines::accept($session, $me);

        return $this->fresh($session);
    }

    public function skip(Request $request, OpenlineSession $session): JsonResponse
    {
        $me = $this->me($request);
        $this->answerable($me, $session);
        Openlines::skip($session, $me);

        return $this->fresh($session);
    }

    public function transfer(Request $request, OpenlineSession $session): JsonResponse
    {
        $me = $this->me($request);
        $this->answerable($me, $session);
        $data = $request->validate([
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'line_id' => ['nullable', 'integer', 'exists:openlines,id'],
        ]);
        if (empty($data['user_id']) && empty($data['line_id'])) {
            throw ValidationException::withMessages(['user_id' => 'Выберите оператора или линию']);
        }
        $to = ! empty($data['user_id']) ? User::query()->find($data['user_id']) : null;
        abort_if($to && ! Access::allows($to, 'openlines', 'answer', 'all'), 422, 'Этот сотрудник не может отвечать в открытых линиях');
        Openlines::transfer($session, $me, $to, ! empty($data['line_id']) ? Openline::query()->find($data['line_id']) : null);

        return $this->fresh($session);
    }

    public function close(Request $request, OpenlineSession $session): JsonResponse
    {
        $me = $this->me($request);
        $this->answerable($me, $session);
        Openlines::close($session, $me);
        \App\Support\Telegram::closed($session);

        return $this->fresh($session);
    }

    /** Прочитано оператором до последнего сообщения. */
    public function read(Request $request, OpenlineSession $session): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Openlines::canView($me, $session), 403);
        if ($session->operator_id === $me->id || ! $session->operator_id) {
            $session->forceFill(['operator_read_id' => max((int) $session->operator_read_id, (int) $session->last_visitor_message_id)])->save();
        }

        return response()->json(['data' => ['ok' => true]]);
    }

    /** Привязка к лиду, контакту, сделке (null — отвязать). */
    public function crmLink(Request $request, OpenlineSession $session): JsonResponse
    {
        $me = $this->me($request);
        $this->answerable($me, $session);
        $data = $request->validate([
            'lead_id' => ['nullable', 'integer', 'exists:crm_leads,id'],
            'contact_id' => ['nullable', 'integer', 'exists:crm_contacts,id'],
            'deal_id' => ['nullable', 'integer', 'exists:crm_deals,id'],
        ]);
        $patch = array_intersect_key($data, array_flip(['lead_id', 'contact_id', 'deal_id']));
        $session->forceFill($patch)->save();
        $labels = ['lead_id' => 'лид', 'contact_id' => 'контакт', 'deal_id' => 'сделку'];
        foreach ($patch as $key => $value) {
            Openlines::system($session, $me, $value ? "{$me->name} привязывает {$labels[$key]} №{$value}" : "{$me->name} отвязывает {$labels[$key]}");
        }
        Openlines::touched($session, false);

        return response()->json(['data' => $this->crm($session->fresh())]);
    }

    /** Создать лид по диалогу сейчас (если автосоздание выключено). */
    public function createLead(Request $request, OpenlineSession $session): JsonResponse
    {
        $me = $this->me($request);
        $this->answerable($me, $session);
        abort_unless(Access::allows($me, 'crm', 'create', 'all'), 403, 'Нет права создавать в CRM');
        abort_if($session->lead_id, 422, 'Лид уже привязан');
        if (! $session->operator_id) {
            $session->operator_id = $me->id;
        }
        $lead = Openlines::autoLead($session);
        abort_unless($lead || $session->lead_id, 422, 'Не получилось создать лид: нет воронки лидов');
        Openlines::touched($session, false);

        return response()->json(['data' => $this->crm($session->fresh())]);
    }

    /** Поиск лида, контакта или сделки для привязки. */
    public function crmSearch(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate(['type' => ['required', 'in:lead,contact,deal'], 'q' => ['nullable', 'string', 'max:100']]);
        abort_unless(Access::allows($me, 'crm', 'view'), 403);
        $q = trim((string) ($data['q'] ?? ''));
        [$query, $title] = match ($data['type']) {
            'lead' => [DealAccess::visible(CrmLead::query(), $me), 'title'],
            'deal' => [DealAccess::visible(CrmDeal::query(), $me), 'title'],
            'contact' => [CrmContact::query(), 'name'],
        };
        if (ctype_digit($q)) {
            $query->whereKey((int) $q);
        } else {
            CrmSearch::apply($query, $q);
        }
        $rows = $query->orderByDesc('id')->limit(20)->get(['id', $title]);

        return response()->json(['data' => $rows->map(fn ($row) => ['id' => $row->id, 'title' => (string) $row->{$title}])]);
    }

    public function file(Request $request, MessageFile $file): StreamedResponse
    {
        $me = $this->me($request);
        $message = $file->message;
        abort_unless($message, 404);
        $session = OpenlineSession::query()->where('chat_id', $message->chat_id)->first();
        abort_unless($session && Openlines::canView($me, $session), 404);
        abort_unless(Storage::disk('local')->exists($file->path), 404);
        $inline = $file->isImage() && ! $request->boolean('download');

        return Storage::disk('local')->response($file->path, $file->name, [
            'Content-Type' => $inline ? $file->mime : 'application/octet-stream',
            'Cache-Control' => 'private, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ], $inline ? 'inline' : 'attachment');
    }

    /* ---------- Настройки линий ---------- */

    public function lines(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $this->settings($me);
        $base = $request->getSchemeAndHttpHost().$request->getBasePath();

        return response()->json(['data' => [
            'lines' => Openline::query()->orderBy('sort')->orderBy('id')->get()->map(fn (Openline $line) => $this->lineFull($line, $base)),
            'defaults' => ['texts' => Openline::TEXTS, 'widget' => Openline::WIDGET, 'options' => Openline::OPTIONS, 'worktime' => Openline::WORKTIME],
        ]]);
    }

    public function storeLine(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $this->settings($me);
        $data = $request->validate(['title' => ['required', 'string', 'max:250']]);
        $line = Openline::query()->create(['title' => $data['title'], 'sort' => (int) Openline::query()->max('sort') + 10]);

        return response()->json(['data' => $this->lineFull($line, $request->getSchemeAndHttpHost().$request->getBasePath())], 201);
    }

    public function updateLine(Request $request, Openline $line): JsonResponse
    {
        $me = $this->me($request);
        $this->settings($me);
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:250'],
            'active' => ['sometimes', 'boolean'],
            'queue_type' => ['sometimes', Rule::in(Openline::QUEUE_TYPES)],
            'queue_time' => ['sometimes', 'integer', 'min:10', 'max:3600'],
            'crm_mode' => ['sometimes', Rule::in(Openline::CRM_MODES)],
            'sites' => ['sometimes', 'array', 'max:50'],
            'sites.*' => ['string', 'max:200'],
            'operators' => ['sometimes', 'array', 'max:200'],
            'operators.*' => ['integer', 'exists:users,id'],
            'texts' => ['sometimes', 'array'],
            'texts.*' => ['nullable', 'string', 'max:2000'],
            'widget' => ['sometimes', 'array'],
            'widget.color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'widget.position' => ['nullable', 'in:left,right'],
            'widget.ask_contacts' => ['nullable', 'boolean'],
            'widget.*' => ['nullable'],
            'options' => ['sometimes', 'array'],
            'options.welcome' => ['nullable', 'boolean'],
            'options.vote' => ['nullable', 'boolean'],
            'options.auto_close_time' => ['nullable', 'integer', 'min:0'],
            'worktime' => ['sometimes', 'array'],
            'worktime.enabled' => ['nullable', 'boolean'],
            'worktime.from' => ['nullable', 'regex:/^\d{1,2}[:.]\d{2}$/'],
            'worktime.to' => ['nullable', 'regex:/^\d{1,2}[:.]\d{2}$/'],
            'worktime.timezone' => ['nullable', 'timezone'],
            'worktime.dayoff' => ['nullable', 'array'],
            'worktime.dayoff.*' => ['in:MO,TU,WE,TH,FR,SA,SU'],
            'worktime.holidays' => ['nullable', 'array'],
            'worktime.holidays.*' => ['regex:/^\d{2}\.\d{2}$/'],
            'telegram_token' => ['sometimes', 'nullable', 'string', 'max:200', 'regex:/^\d+:[A-Za-z0-9_-]{20,}$/'],
        ], ['telegram_token.regex' => 'Токен бота выглядит как 123456:ABC…', 'worktime.holidays.*.regex' => 'Праздники — ДД.ММ']);
        DB::transaction(function () use ($line, $data) {
            $patch = array_intersect_key($data, array_flip(['title', 'active', 'queue_type', 'queue_time', 'crm_mode']));
            if (array_key_exists('sites', $data)) {
                $patch['sites'] = array_values(array_unique(array_filter(array_map(fn ($s) => Openline::host(str_contains($s, '://') ? $s : 'http://'.trim($s)), $data['sites']))));
            }
            foreach (['texts' => Openline::TEXTS, 'widget' => Openline::WIDGET, 'options' => Openline::OPTIONS, 'worktime' => Openline::WORKTIME] as $key => $known) {
                if (array_key_exists($key, $data)) {
                    $patch[$key] = array_merge($line->{$key} ?? [], array_intersect_key($data[$key], $known));
                }
            }
            $line->update($patch);
            if (array_key_exists('operators', $data)) {
                $ids = array_values(array_unique(array_map('intval', $data['operators'])));
                DB::table('openline_operators')->where('openline_id', $line->id)->whereNotIn('user_id', $ids ?: [0])->delete();
                foreach ($ids as $sort => $id) {
                    DB::table('openline_operators')->updateOrInsert(['openline_id' => $line->id, 'user_id' => $id], ['sort' => $sort, 'updated_at' => now(), 'created_at' => now()]);
                }
            }
        });
        if (array_key_exists('telegram_token', $data)) {
            \App\Support\Telegram::connect($line, $data['telegram_token'], $request->getSchemeAndHttpHost().$request->getBasePath());
        }

        return response()->json(['data' => $this->lineFull($line->fresh(), $request->getSchemeAndHttpHost().$request->getBasePath())]);
    }

    public function destroyLine(Request $request, Openline $line): JsonResponse
    {
        $me = $this->me($request);
        $this->settings($me);
        abort_if($line->sessions()->exists(), 422, 'В линии есть диалоги — выключите её вместо удаления');
        \App\Support\Telegram::connect($line, null, '');
        $line->delete();

        return response()->json(null, 204);
    }

    /* ---------- Внутреннее ---------- */

    private function me(Request $request): User
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user && $user->is_active, 401);
        abort_unless(Access::allows($user, 'openlines', 'view'), 403, 'Нет доступа к открытым линиям');

        return $user;
    }

    private function settings(User $me): void
    {
        abort_unless(Access::allows($me, 'openlines', 'settings', 'all'), 403, 'Настраивать линии могут администраторы и роли с правом «Настраивать линии»');
    }

    private function canAnswer(User $me, OpenlineSession $session): bool
    {
        if (! Access::allows($me, 'openlines', 'answer', 'all') || ! Openlines::canView($me, $session)) {
            return false;
        }
        /* Чужой принятый диалог — только тем, кто видит все (руководитель линии). */
        return ! $session->operator_id || $session->operator_id === $me->id || Access::level($me, 'openlines', 'view') === 'all' || $session->status !== 'active';
    }

    private function answerable(User $me, OpenlineSession $session): void
    {
        abort_unless(Openlines::canView($me, $session), 403);
        abort_unless($this->canAnswer($me, $session), 403, 'Диалог ведёт другой оператор');
    }

    private function visible(User $me): Builder
    {
        $query = OpenlineSession::query()->where('status', '!=', 'new');
        if (Access::level($me, 'openlines', 'view') !== 'all') {
            $lines = Openlines::myLines($me);
            $query->where(fn ($q) => $q->whereIn('openline_id', $lines ?: [0])->orWhere('operator_id', $me->id)->orWhere('offered_to', $me->id));
        }

        return $query;
    }

    private function fresh(OpenlineSession $session): JsonResponse
    {
        return response()->json(['data' => $this->briefs(collect([$session->fresh(['visitor', 'line'])]))[0]]);
    }

    /** Строки списка: посетитель, линия, статус, последнее сообщение, непрочитанное. */
    private function briefs(Collection $rows): array
    {
        $chatIds = $rows->pluck('chat_id')->filter()->all();
        $lastIds = $chatIds ? Message::query()->whereIn('chat_id', $chatIds)->where('kind', 'text')->groupBy('chat_id')->select(DB::raw('max(id) as id'))->pluck('id') : collect();
        $last = $lastIds->isNotEmpty() ? Message::query()->whereIn('id', $lastIds)->withCount('files')->get()->keyBy('chat_id') : collect();

        return $rows->map(function (OpenlineSession $s) use ($last) {
            $m = $last[$s->chat_id] ?? null;

            return [
                'id' => $s->id,
                'lineId' => $s->openline_id,
                'lineTitle' => $s->line?->title,
                'status' => $s->status,
                'source' => $s->source,
                'visitor' => $s->visitor?->label() ?? 'Посетитель',
                'visitorId' => $s->visitor_id,
                'phone' => $s->visitor?->phone,
                'operatorId' => $s->operator_id,
                'offeredTo' => $s->offered_to,
                'offeredAt' => $s->offered_at?->toIso8601String(),
                'last' => $m ? ['from' => $m->meta['from'] ?? ($m->user_id ? 'operator' : 'visitor'), 'text' => $m->body ? Str::limit($m->body, 120) : ($m->files_count ? 'Файл' : '')] : null,
                'lastAt' => $s->last_message_at?->toIso8601String(),
                'unread' => $s->last_visitor_message_id > $s->operator_read_id,
                'answerSeconds' => $s->answer_seconds,
                'rating' => $s->rating,
                'leadId' => $s->lead_id,
                'contactId' => $s->contact_id,
                'dealId' => $s->deal_id,
                'createdAt' => $s->created_at?->toIso8601String(),
                'closedAt' => $s->closed_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    private function crm(OpenlineSession $session): array
    {
        $lead = $session->lead_id ? CrmLead::query()->find($session->lead_id, ['id', 'title', 'stage_id', 'closed']) : null;
        $contact = $session->contact_id ? CrmContact::query()->find($session->contact_id, ['id', 'name']) : null;
        $deal = $session->deal_id ? CrmDeal::query()->find($session->deal_id, ['id', 'title', 'stage_id']) : null;

        return [
            'lead' => $lead ? ['id' => $lead->id, 'title' => $lead->title, 'stage' => DB::table('crm_stages')->where('id', $lead->stage_id)->value('title')] : null,
            'contact' => $contact ? ['id' => $contact->id, 'title' => $contact->name] : null,
            'deal' => $deal ? ['id' => $deal->id, 'title' => $deal->title, 'stage' => DB::table('crm_stages')->where('id', $deal->stage_id)->value('title')] : null,
        ];
    }

    private function lineFull(Openline $line, string $base): array
    {
        $tg = $line->telegram ?? [];

        return [
            'id' => $line->id,
            'bitrixId' => $line->bitrix_id,
            'title' => $line->title,
            'active' => $line->active,
            'queue_type' => $line->queue_type,
            'queue_time' => $line->queue_time,
            'crm_mode' => $line->crm_mode,
            'sites' => $line->sites ?? [],
            'operators' => Openlines::queue($line),
            'texts' => array_merge(Openline::TEXTS, $line->texts ?? []),
            'widget' => array_merge(Openline::WIDGET, $line->widget ?? []),
            'options' => array_merge(Openline::OPTIONS, $line->options ?? []),
            'worktime' => $line->worktimeSettings(),
            'telegram' => ['connected' => ! empty($tg['token']), 'bot' => $tg['bot'] ?? null, 'error' => $tg['error'] ?? null],
            'snippet' => Openlines::snippet($line, $base),
            'sessions' => $line->sessions()->count(),
        ];
    }
}
