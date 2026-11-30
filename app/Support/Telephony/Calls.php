<?php

namespace App\Support\Telephony;

use App\Models\Call;
use App\Models\Task;
use App\Models\TaskHistory;
use App\Models\TelephonyLine;
use App\Models\User;
use App\Support\Access;
use App\Support\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Журнал звонков: события драйверов (CallEvent) собираются в строку calls.
 *
 * Первое событие звонка заводит строку: номер, линия, сотрудник по
 * внутреннему номеру, привязка к CRM по номеру (Caller::match), для
 * неизвестного входящего — новый лид, если включено. Дальше ответ, конец
 * и запись дописывают ту же строку. События могут прийти не по порядку
 * (запись раньше конца) — каждое меняет только своё.
 *
 * Сотруднику, которому звонят, — событие call в его тему Mercure: фронт
 * показывает карточку звонящего (CallPopup.vue).
 */
class Calls
{
    public static function handle(string $provider, CallEvent $event): Call
    {
        $call = DB::transaction(function () use ($provider, $event) {
            $call = Call::query()->where('provider', $provider)->where('external_id', $event->externalId)->lockForUpdate()->first();
            $new = ! $call;
            /* В базе время — в поясе приложения: АТС присылает со своим смещением. */
            $at = ($event->at ?? now()->toImmutable())->setTimezone(config('app.timezone'));
            if ($new) {
                $call = new Call([
                    'provider' => $provider,
                    'external_id' => $event->externalId,
                    'direction' => $event->direction ?? 'in',
                    'status' => 'ringing',
                    'started_at' => $at,
                ]);
            }
            if ($event->direction && $new) {
                $call->direction = $event->direction;
            }
            if ($event->phone !== null && $event->phone !== '' && ! $call->phone) {
                $call->phone = Phone::normalize($event->phone);
                $call->phone_raw = mb_substr($event->phone, 0, 64);
            }
            if ($event->line && ! $call->line_number) {
                $call->line_number = mb_substr($event->line, 0, 40);
                $call->line_id = TelephonyLine::byNumber($event->line)?->id;
            }
            if ($event->ext && $call->ext !== $event->ext) {
                /* Ответил другой сотрудник (переадресация) — звонок его. */
                $call->ext = mb_substr($event->ext, 0, 20);
                $call->user_id = User::query()->where('phone_ext', $event->ext)->value('id') ?? $call->user_id;
            }

            match ($event->kind) {
                'answer' => self::answer($call, $at),
                'end' => self::end($call, $event, $at),
                'record' => null,
                default => null,
            };
            if ($event->recordUrl) {
                $call->record_url = $event->recordUrl;
            }
            if ($event->recordId) {
                $call->record_id = mb_substr($event->recordId, 0, 120);
            }
            if ($event->reason) {
                $call->reason = $event->reason;
            }

            if ($new && $call->phone) {
                $call->fill(Caller::match($call->phone));
            }
            if (! $call->user_id && $call->line_id) {
                $call->user_id = TelephonyLine::query()->whereKey($call->line_id)->value('user_id');
            }
            $call->save();

            if ($new && $call->direction === 'in' && Phone::isRussian($call->phone)
                && ! $call->lead_id && ! $call->contact_id && ! $call->company_id && config('telephony.auto_lead')) {
                $lead = Caller::createLead($call, $call->user_id);
                if ($lead) {
                    $call->update(['lead_id' => $lead->id, 'lead_created' => true]);
                }
            }

            return $call;
        });

        if ($event->kind === 'end' && $call->status === 'missed' && $call->direction === 'in' && ! $call->task_id && config('telephony.missed_task')) {
            self::callBackTask($call);
        }
        self::announce($call, $event->kind);

        return $call;
    }

    private static function answer(Call $call, $at): void
    {
        if (! $call->answered_at) {
            $call->answered_at = $at;
        }
        if (! $call->finished()) {
            $call->status = 'talking';
        }
    }

    private static function end(Call $call, CallEvent $event, $at): void
    {
        $call->ended_at = $at;
        $duration = $event->duration ?? ($call->answered_at ? max(0, $call->answered_at->diffInSeconds($at, true)) : 0);
        $call->duration = (int) $duration;
        $call->status = $event->status ?? ($call->answered_at || $duration > 0 ? 'answered' : 'missed');
        if ($call->status === 'answered' && ! $call->answered_at) {
            $call->answered_at = $at->subSeconds((int) $duration);
        }
    }

    /**
     * Кому показать звонок: сотрудник по внутреннему номеру или линии,
     * иначе ответственный за клиента, иначе — владельцы и администраторы.
     *
     * @return int[]
     */
    public static function audience(Call $call): array
    {
        if ($call->user_id) {
            return [(int) $call->user_id];
        }
        if ($responsible = Caller::responsible($call)) {
            return [$responsible];
        }

        return User::query()->whereIn('role', ['owner', 'admin'])->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Событие call в Mercure: всплывающая карточка и живой журнал. */
    public static function announce(Call $call, string $kind): void
    {
        $users = User::query()->whereIn('id', self::audience($call))->where('is_active', true)->with('roleRecord')->get()
            ->filter(fn (User $user) => Access::allows($user, 'telephony', 'view'))->pluck('id');
        if ($users->isNotEmpty()) {
            Realtime::emit($users, 'call', ['event' => $kind, 'call' => Caller::card($call)], false);
        }
    }

    /** Задача «Перезвонить» ответственному на пропущенный входящий. */
    public static function callBackTask(Call $call): ?Task
    {
        $responsible = $call->user_id ?: Caller::responsible($call);
        if (! $responsible) {
            return null;
        }
        $card = Caller::card($call);
        $who = $card['client']['title'] ?? null;
        $title = 'Перезвонить: '.($who ? $who.' ('.$card['phone'].')' : $card['phone']);
        $task = DB::transaction(function () use ($call, $responsible, $title, $card) {
            $task = Task::query()->create([
                'title' => Str::limit($title, 250, ''),
                'description' => 'Пропущенный звонок '.$call->started_at->timezone(config('portal.timezone', 'Europe/Moscow'))->format('d.m.Y H:i')
                    .($card['line'] ? ' на линию «'.$card['line'].'»' : '').'.',
                'status' => 'pending',
                'priority' => 'high',
                'creator_id' => $responsible,
                'responsible_id' => $responsible,
                'deadline' => now()->addHours(2),
                'deal_id' => $call->deal_id,
                'sort' => (float) (Task::query()->min('sort') ?? 0) - 1,
            ]);
            TaskHistory::query()->create(['task_id' => $task->id, 'user_id' => $responsible, 'field' => 'created', 'old' => null, 'new' => Str::limit($task->title, 500), 'created_at' => now()]);
            $call->update(['task_id' => $task->id]);

            return $task;
        });
        Realtime::changed('task', collect(array_unique(array_merge([$responsible], Realtime::admins())))->mapWithKeys(fn ($id) => [(int) $id => [$task->id]])->all());

        return $task;
    }

    /** Строка журнала. */
    public static function row(Call $call): array
    {
        return Caller::card($call) + [
            'endedAt' => $call->ended_at?->toIso8601String(),
            'hasRecord' => (bool) ($call->record_url || $call->record_id),
            'reason' => $call->reason,
            'comment' => $call->comment,
            'taskId' => $call->task_id,
            'leadId' => $call->lead_id,
            'contactId' => $call->contact_id,
            'companyId' => $call->company_id,
            'dealId' => $call->deal_id,
            'provider' => $call->provider,
        ];
    }
}
