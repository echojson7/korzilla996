<?php

namespace App\Http\Controllers;

use App\Models\Call;
use App\Models\CrmCompany;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmLead;
use App\Models\TelephonyLine;
use App\Models\User;
use App\Support\Access;
use App\Support\DealAccess;
use App\Support\Settings;
use App\Support\Telephony\Caller;
use App\Support\Telephony\Calls;
use App\Support\Telephony\Phone;
use App\Support\Telephony\Telephony;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Телефония: вебхук событий АТС (без входа, по секрету драйвера), журнал
 * звонков, звонки в карточках CRM, звонок из портала и настройки
 * (линии, внутренние номера сотрудников). Права — раздел telephony.
 */
class TelephonyController extends Controller
{
    private const PER = 50;

    /* ---------- Вебхук АТС ---------- */

    public function hook(Request $request, string $driver, ?string $method = null)
    {
        $one = Telephony::driver($driver);
        abort_unless($one, 404);
        if (! $one->verify($request)) {
            Log::warning("Телефония: вебхук {$driver} без верной подписи с ".$request->ip());
            abort(403, 'Неверная подпись');
        }
        /* Ростелеком перед распределением входящего спрашивает, кому его отдать. */
        if ($request->route('method') === 'get_number_info') {
            $match = Caller::match($one instanceof \App\Support\Telephony\Drivers\RostelecomDriver ? \App\Support\Telephony\Drivers\RostelecomDriver::number($request->input('from_number')) : (string) $request->input('from_number'));
            $probe = new Call($match);
            $card = Caller::card($probe);
            $responsible = Caller::responsible($probe);

            return response()->json(array_filter([
                'result' => 0, 'resultMessage' => '',
                'displayName' => $card['client']['title'] ?? null,
                'PIN' => $responsible ? User::query()->whereKey($responsible)->value('phone_ext') : null,
            ], fn ($v) => $v !== null));
        }
        $out = [];
        foreach ($one->parse($request) as $event) {
            $call = Calls::handle($driver, $event);
            $responsible = Caller::responsible($call);
            $out[] = [
                'call' => $call->id,
                'status' => $call->status,
                /* Своя АТС может направить входящий ответственному за клиента. */
                'responsible_ext' => $responsible ? User::query()->whereKey($responsible)->value('phone_ext') : null,
            ];
        }

        return response()->json(['ok' => true, 'result' => 0, 'resultMessage' => '', 'events' => $out]);
    }

    /* ---------- Журнал ---------- */

    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $query = $this->visible(Call::query(), $me);
        $direction = (string) $request->input('direction');
        if (in_array($direction, ['in', 'out'], true)) {
            $query->where('direction', $direction);
        }
        if ($request->input('status') === 'missed') {
            $query->where('status', 'missed');
        }
        if ($request->filled('user')) {
            $query->where('user_id', (int) $request->input('user'));
        }
        if ($request->filled('line')) {
            $query->where('line_id', (int) $request->input('line'));
        }
        $tz = config('portal.timezone', 'Europe/Moscow');
        if ($request->filled('from')) {
            $query->where('started_at', '>=', now($tz)->parse((string) $request->input('from'), $tz)->startOfDay()->utc());
        }
        if ($request->filled('to')) {
            $query->where('started_at', '<=', now($tz)->parse((string) $request->input('to'), $tz)->endOfDay()->utc());
        }
        $q = trim((string) $request->input('q'));
        if ($q !== '' && ($digits = preg_replace('/\D/', '', $q)) !== '') {
            $query->where('phone', 'like', '%'.(Phone::normalize($digits) ?? $digits).'%');
        }
        $total = (clone $query)->count();
        $page = max((int) $request->input('page', 1), 1);
        $rows = $query->orderByDesc('started_at')->orderByDesc('id')->forPage($page, self::PER)->get();

        return response()->json(['data' => [
            'rows' => self::rows($rows),
            'total' => $total,
            'per' => self::PER,
            'lines' => TelephonyLine::query()->orderBy('title')->get(['id', 'number', 'title'])->map(fn ($line) => ['id' => $line->id, 'title' => $line->title ?: $line->number]),
            'canCall' => Access::allows($me, 'telephony', 'call', 'all'),
        ]]);
    }

    public function show(Request $request, Call $call): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($this->sees($me, $call), 403, 'Нет доступа к звонку');

        return response()->json(['data' => Calls::row($call)]);
    }

    public function update(Request $request, Call $call): JsonResponse
    {
        $me = $this->me($request);
        abort_unless($this->sees($me, $call), 403, 'Нет доступа к звонку');
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:5000']]);
        $call->update(['comment' => $data['comment'] ?? null]);

        return response()->json(['data' => Calls::row($call)]);
    }

    /** Запись разговора: ссылка провайдера (у некоторых её надо запросить). */
    public function record(Request $request, Call $call)
    {
        $me = $this->me($request);
        abort_unless($this->sees($me, $call), 403, 'Нет доступа к звонку');
        $url = $call->record_url;
        if (! $url && $call->record_id && ($driver = Telephony::driver($call->provider))) {
            try {
                $url = $driver->record($call);
            } catch (RuntimeException $error) {
                abort(502, $error->getMessage());
            }
        }
        abort_unless($url && preg_match('~^https?://~i', $url), 404, 'Записи нет');

        return redirect()->away($url);
    }

    /** Звонки карточки CRM (лид, сделка, контакт, компания). */
    public function entity(Request $request, string $type, int $id): JsonResponse
    {
        $me = $this->me($request);
        $column = ['lead' => 'lead_id', 'deal' => 'deal_id', 'contact' => 'contact_id', 'company' => 'company_id'][$type] ?? null;
        abort_unless($column, 404);
        $this->canSeeEntity($me, $type, $id);
        $rows = Call::query()->where($column, $id)->orderByDesc('started_at')->limit(100)->get();

        return response()->json(['data' => ['rows' => self::rows($rows), 'total' => Call::query()->where($column, $id)->count()]]);
    }

    /** Кто звонит (карточка для номера) — для проверки и ручного поиска. */
    public function lookup(Request $request): JsonResponse
    {
        $this->me($request);
        $phone = Phone::normalize((string) $request->input('phone'));
        abort_unless($phone, 422, 'Нужен номер');
        $call = new Call(['phone' => $phone, 'direction' => 'in', 'status' => 'ringing']);
        $call->fill(Caller::match($phone));

        return response()->json(['data' => Caller::card($call)]);
    }

    /** Звонок из портала: драйвер провайдера соединяет сотрудника с клиентом. */
    public function dial(Request $request): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'telephony', 'call', 'all'), 403, 'Звонить из портала нельзя: нет права');
        $data = $request->validate(['phone' => ['required', 'string', 'max:64'], 'line' => ['nullable', 'integer']]);
        $phone = Phone::normalize($data['phone']);
        abort_unless($phone && strlen($phone) >= 3, 422, 'Неверный номер');
        $line = isset($data['line']) ? TelephonyLine::query()->find($data['line']) : null;
        $driver = Telephony::driver($line?->provider ?: null) ?? Telephony::current();
        if (! $driver) {
            abort(409, 'Телефония не подключена: провайдер не выбран. Администратор подключает её в «Настройках», вкладка «Телефония».');
        }
        try {
            $out = $driver->call($me, $phone, $line?->number);
        } catch (RuntimeException $error) {
            abort(409, $error->getMessage());
        }

        return response()->json(['data' => ['ok' => true, 'phone' => Phone::pretty($phone)] + $out]);
    }

    /* ---------- Настройки ---------- */

    public function settings(Request $request): JsonResponse
    {
        $this->manager($request);

        return response()->json(['data' => $this->state($request)]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $me = $this->manager($request);
        $data = $request->validate([
            'driver' => ['sometimes', 'nullable', Rule::in(array_merge(['none'], array_keys(Telephony::DRIVERS)))],
            'auto_lead' => ['sometimes', 'boolean'],
            'missed_task' => ['sometimes', 'boolean'],
            'exts' => ['sometimes', 'array'],
            'exts.*' => ['nullable', 'string', 'max:20', 'regex:/^[0-9*#+]*$/'],
        ], ['exts.*.regex' => 'Внутренний номер — цифры']);
        $values = [];
        foreach (['driver', 'auto_lead', 'missed_task'] as $key) {
            if (array_key_exists($key, $data)) {
                $values['telephony.'.$key] = $data[$key] ?? 'none';
            }
        }
        if ($values) {
            Settings::put($values, $me->id);
        }
        if (isset($data['exts'])) {
            $taken = [];
            foreach ($data['exts'] as $userId => $ext) {
                $ext = trim((string) $ext);
                if ($ext !== '' && isset($taken[$ext])) {
                    abort(422, "Внутренний номер {$ext} указан у двух сотрудников");
                }
                $taken[$ext] = true;
            }
            foreach ($data['exts'] as $userId => $ext) {
                User::query()->whereKey((int) $userId)->update(['phone_ext' => trim((string) $ext) ?: null]);
            }
        }

        return response()->json(['data' => $this->state($request)]);
    }

    public function storeLine(Request $request): JsonResponse
    {
        $this->manager($request);
        TelephonyLine::query()->create($this->lineData($request));

        return response()->json(['data' => $this->state($request)]);
    }

    public function updateLine(Request $request, TelephonyLine $line): JsonResponse
    {
        $this->manager($request);
        $line->update($this->lineData($request, $line));

        return response()->json(['data' => $this->state($request)]);
    }

    public function destroyLine(Request $request, TelephonyLine $line): JsonResponse
    {
        $this->manager($request);
        $line->delete();

        return response()->json(['data' => $this->state($request)]);
    }

    private function lineData(Request $request, ?TelephonyLine $line = null): array
    {
        $data = $request->validate([
            'number' => ['required', 'string', 'max:40', Rule::unique('telephony_lines', 'number')->ignore($line?->id)],
            'title' => ['nullable', 'string', 'max:120'],
            'provider' => ['nullable', Rule::in(array_keys(Telephony::DRIVERS))],
            'userId' => ['nullable', 'integer', 'exists:users,id'],
            'active' => ['sometimes', 'boolean'],
        ], ['number.unique' => 'Такая линия уже есть']);

        return [
            'number' => trim($data['number']),
            'title' => $data['title'] ?? null,
            'provider' => $data['provider'] ?? null,
            'user_id' => $data['userId'] ?? null,
            'active' => $data['active'] ?? true,
        ];
    }

    private function state(Request $request): array
    {
        $base = rtrim($request->getSchemeAndHttpHost().$request->getBasePath(), '/');

        return [
            'driver' => config('telephony.driver') ?: 'none',
            'autoLead' => (bool) config('telephony.auto_lead'),
            'missedTask' => (bool) config('telephony.missed_task'),
            'drivers' => collect(Telephony::DRIVERS)->map(fn ($class, $key) => [
                'key' => $key, 'title' => ($one = new $class)->title(), 'ready' => $one->ready(),
                'hook' => $base.'/index.php/api/telephony/hook/'.$key,
            ])->values(),
            /* Секреты — только «задан ли» (сами живут в .env). */
            'secret' => (string) config('telephony.webhook_secret') !== '',
            'lines' => TelephonyLine::query()->orderBy('id')->get()->map(fn (TelephonyLine $line) => [
                'id' => $line->id, 'number' => $line->number, 'title' => $line->title, 'provider' => $line->provider,
                'userId' => $line->user_id, 'active' => $line->active, 'externalId' => $line->external_id,
            ]),
            'users' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'phone_ext'])
                ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'ext' => $user->phone_ext]),
            'calls' => Call::query()->count(),
        ];
    }

    /* ---------- Права ---------- */

    private function me(Request $request): User
    {
        /** @var User|null $me */
        $me = $request->user();
        abort_unless($me && $me->is_active, 401);
        abort_unless(Access::allows($me, 'telephony', 'view') || Access::allows($me, 'telephony', 'call', 'all'), 403, 'Нет доступа к телефонии');

        return $me;
    }

    private function manager(Request $request): User
    {
        /** @var User|null $me */
        $me = $request->user();
        abort_unless($me && $me->is_active, 401);
        abort_unless(Access::isManager($me) || Access::allows($me, 'telephony', 'settings', 'all'), 403, 'Настройки телефонии — только для администраторов');

        return $me;
    }

    private function visible(Builder $query, User $me): Builder
    {
        return match (Access::level($me, 'telephony', 'view')) {
            'all' => $query,
            'dept' => $query->whereIn('user_id', Access::colleagues($me)),
            'own' => $query->where('user_id', $me->id),
            default => $query->whereRaw('1 = 0'),
        };
    }

    private function sees(User $me, Call $call): bool
    {
        return match (Access::level($me, 'telephony', 'view')) {
            'all' => true,
            'dept' => in_array((int) $call->user_id, Access::colleagues($me), true),
            'own' => (int) $call->user_id === $me->id,
            default => false,
        };
    }

    /** Звонки карточки видит тот, кто видит саму карточку (и раздел звонков). */
    private function canSeeEntity(User $me, string $type, int $id): void
    {
        abort_unless(Access::allows($me, 'telephony', 'view'), 403, 'Нет доступа к звонкам');
        if ($type === 'deal') {
            $deal = CrmDeal::query()->findOrFail($id);
            abort_unless(DealAccess::can($me, 'view', $deal), 403, 'Нет доступа');

            return;
        }
        $model = ['lead' => CrmLead::class, 'contact' => CrmContact::class, 'company' => CrmCompany::class][$type];
        $one = $model::query()->findOrFail($id, ['id', 'responsible_id', 'creator_id']);
        $owners = array_values(array_filter([(int) $one->responsible_id, (int) $one->creator_id]));
        $ok = match (Access::level($me, 'crm', 'view')) {
            'all' => true,
            'dept' => (bool) array_intersect($owners, Access::colleagues($me)),
            'own' => in_array($me->id, $owners, true),
            default => false,
        };
        abort_unless($ok, 403, 'Нет доступа');
    }

    /**
     * Строки журнала разом: имена клиентов, линии и сделки — по запросу на
     * таблицу, а не по несколько на каждый звонок.
     *
     * @param  Collection<int, Call>  $calls
     */
    public static function rows(Collection $calls): array
    {
        $ids = fn (string $column) => $calls->pluck($column)->filter()->unique()->values()->all();
        $contacts = CrmContact::query()->whereIn('id', $ids('contact_id'))->get(['id', 'name', 'post'])->keyBy('id');
        $companies = CrmCompany::query()->whereIn('id', $ids('company_id'))->pluck('title', 'id');
        $leads = CrmLead::query()->whereIn('id', $ids('lead_id'))->get(['id', 'title', 'name'])->keyBy('id');
        $deals = CrmDeal::query()->whereIn('id', $ids('deal_id'))->pluck('title', 'id');
        $lines = TelephonyLine::query()->whereIn('id', $ids('line_id'))->get(['id', 'number', 'title'])->keyBy('id');

        return $calls->map(function (Call $call) use ($contacts, $companies, $leads, $deals, $lines) {
            $client = null;
            if ($call->contact_id && ($contact = $contacts[$call->contact_id] ?? null)) {
                $client = ['kind' => 'contact', 'id' => $contact->id, 'title' => $contact->name, 'sub' => $companies[$call->company_id] ?? $contact->post];
            } elseif ($call->company_id && isset($companies[$call->company_id])) {
                $client = ['kind' => 'company', 'id' => (int) $call->company_id, 'title' => $companies[$call->company_id], 'sub' => null];
            } elseif ($call->lead_id && ($lead = $leads[$call->lead_id] ?? null)) {
                $client = ['kind' => 'lead', 'id' => $lead->id, 'title' => $lead->name ?: $lead->title, 'sub' => $lead->name ? $lead->title : null];
            }
            $line = $call->line_id ? ($lines[$call->line_id] ?? null) : null;

            return [
                'id' => $call->id,
                'status' => $call->status,
                'direction' => $call->direction,
                'phone' => $call->phone ? Phone::pretty($call->phone) : $call->phone_raw,
                'line' => $line ? ($line->title ?: $line->number) : $call->line_number,
                'userId' => $call->user_id,
                'startedAt' => $call->started_at?->toIso8601String(),
                'duration' => $call->duration,
                'hasRecord' => (bool) ($call->record_url || $call->record_id),
                'leadCreated' => $call->lead_created,
                'client' => $client,
                'deal' => $call->deal_id && isset($deals[$call->deal_id]) ? ['id' => (int) $call->deal_id, 'title' => $deals[$call->deal_id]] : null,
                'comment' => $call->comment,
                'taskId' => $call->task_id,
                'reason' => $call->reason,
            ];
        })->values()->all();
    }
}
