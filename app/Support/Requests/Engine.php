<?php

namespace App\Support\Requests;

use App\Http\Controllers\MessengerController;
use App\Models\Chat;
use App\Models\ChatMember;
use App\Models\Department;
use App\Models\Message;
use App\Models\RequestApproval;
use App\Models\RequestEvent;
use App\Models\RequestFile;
use App\Models\RequestItem;
use App\Models\RequestStep;
use App\Models\RequestType;
use App\Models\User;
use App\Support\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Движок маршрутов согласования заявок — упрощённые БП Битрикс24 на данных.
 *
 * Маршрут типа (request_types.route) — список шагов:
 *   {title, kind: approve|review|info, who: {...}, mode: any|all,
 *    on_reject: reject|back, fields: [ключи полей для info], note}
 * who:
 *   {type: chain, role: manager} — руководители по структуре, снизу вверх,
 *       пока не дойдёт до «директора» (роль типа), как цикл «Дошли до
 *       руководства» в Битриксе; автор сам директор — шаг не нужен;
 *       начальника нет — сразу директор;
 *   {type: role, role: bookkeeper} — сотрудники роли типа (request_types.roles);
 *   {type: author} — сам автор (принести документы и т. п.);
 *   {type: users, users: [id…]} — конкретные сотрудники.
 * Никого не нашлось (роль не назначена, сотрудники уволены) — шаг уходит
 * владельцам портала, чтобы заявка не зависла.
 *
 * Маршрут разворачивается при отправке в request_steps / request_approvals:
 * в карточке сразу видно, кто и в каком порядке согласует.
 *
 * Без состояния между запросами (Octane): всё — из аргументов.
 */
class Engine
{
    /** Отложенные уведомления: [получатели, текст, от кого]. Шлются после транзакции. */
    private array $outbox = [];

    private function __construct(private User $actor) {}

    public static function as(User $actor): self
    {
        return new self($actor);
    }

    /* ---------- Действия ---------- */

    /** Отправить черновик на согласование. */
    public function submit(RequestItem $item): RequestItem
    {
        abort_unless($item->status === 'draft', 422, 'Заявка уже отправлена');
        $type = $item->type;
        $files = RequestFile::query()->where('request_id', $item->id)->selectRaw('field, count(*) n')->groupBy('field')->pluck('n', 'field')->all();
        $values = Fields::clean($type, [], null, true, $item->values ?? [], $files);
        $author = $item->author ?? $this->actor;
        $plan = $this->plan($type, $author);

        DB::transaction(function () use ($item, $values, $plan) {
            $item->steps()->delete();
            foreach ($plan as $position => $step) {
                $row = RequestStep::query()->create([
                    'request_id' => $item->id, 'position' => $position, 'title' => $step['title'], 'kind' => $step['kind'],
                    'mode' => $step['mode'], 'on_reject' => $step['on_reject'], 'fields' => $step['fields'] ?: null, 'status' => 'waiting',
                ]);
                $now = now();
                RequestApproval::query()->insert(array_map(fn ($id) => [
                    'request_id' => $item->id, 'step_id' => $row->id, 'user_id' => $id, 'created_at' => $now, 'updated_at' => $now,
                ], $step['users']));
            }
            $item->update(['values' => $values, 'status' => 'pending', 'submitted_at' => now(), 'finished_at' => null]);
            $this->log($item, 'submitted');
            $this->advance($item, 0);
        });
        $this->flush($item);

        return $item->refresh();
    }

    /**
     * Решение участника активного шага: approved / rejected (согласование),
     * done (ознакомление, выполнение, заполнение полей — $values).
     */
    public function decide(RequestItem $item, string $decision, ?string $comment, array $values = []): RequestItem
    {
        abort_unless($item->status === 'pending', 422, 'Заявка не на согласовании');
        $step = $this->activeStep($item);
        abort_unless($step, 422, 'Нет активного шага');
        $mine = RequestApproval::query()->where('step_id', $step->id)->where('user_id', $this->actor->id)->whereNull('decision')->first();
        abort_unless($mine, 403, 'Это решение принимает другой сотрудник');
        $allowed = $step->kind === 'approve' ? ['approved', 'rejected'] : ['done'];
        abort_unless(in_array($decision, $allowed, true), 422, 'Такого решения на этом шаге нет');
        $comment = trim((string) $comment) ?: null;
        if ($decision === 'rejected' && ! $comment) {
            throw ValidationException::withMessages(['comment' => 'Напишите, почему отклоняете']);
        }
        $filled = [];
        if ($step->kind === 'info' && $step->fields) {
            $files = RequestFile::query()->where('request_id', $item->id)->selectRaw('field, count(*) n')->groupBy('field')->pluck('n', 'field')->all();
            $clean = Fields::clean($item->type, $values, $step->fields, true, $item->values ?? [], $files);
            $filled = array_intersect_key($clean, array_flip($step->fields));
            $values = $clean;
        }

        DB::transaction(function () use ($item, $step, $mine, $decision, $comment, $filled, $values) {
            $mine->update(['decision' => $decision, 'comment' => $comment, 'decided_at' => now()]);
            if ($filled) {
                $item->update(['values' => $values, 'title' => Fields::title($item->type, $values, (string) $item->author?->name)]);
            }
            $this->log($item, $decision, $comment, ['step' => $step->title, 'values' => $filled ?: null]);

            if ($decision === 'rejected') {
                $this->rejectStep($item, $step, $comment);

                return;
            }
            $open = RequestApproval::query()->where('step_id', $step->id)->whereNull('decision')->count();
            if ($step->mode === 'all' && $open > 0) {
                return;
            }
            $this->finishStep($step, 'done');
            $this->tellAuthor($item, $this->doneText($item, $step, $comment, $filled));
            $this->advance($item, $step->position + 1);
        });
        $this->flush($item);

        return $item->refresh();
    }

    /** Автор отзывает заявку с согласования. */
    public function withdraw(RequestItem $item, ?string $comment): RequestItem
    {
        abort_unless($item->status === 'pending', 422, 'Отозвать можно только заявку на согласовании');
        $step = $this->activeStep($item);
        DB::transaction(function () use ($item, $step, $comment) {
            if ($step) {
                $this->finishStep($step, 'cancelled');
                $waiting = RequestApproval::query()->where('step_id', $step->id)->whereNull('decision')->pluck('user_id')->all();
                $this->queue($waiting, '↩️ '.$this->actor->name.' отзывает заявку '.$this->link($item).($comment ? "\n\n{$comment}" : ''));
            }
            RequestStep::query()->where('request_id', $item->id)->where('status', 'waiting')->update(['status' => 'cancelled']);
            $item->update(['status' => 'withdrawn', 'stage' => null, 'finished_at' => now()]);
            $this->log($item, 'withdrawn', trim((string) $comment) ?: null);
        });
        $this->flush($item);

        return $item->refresh();
    }

    /** Комментарий в историю: видят все участники, получают автор и тот, чей сейчас шаг. */
    public function comment(RequestItem $item, string $text): void
    {
        $this->log($item, 'comment', $text);
        $to = [$item->author_id];
        if ($step = $this->activeStep($item)) {
            $to = array_merge($to, RequestApproval::query()->where('step_id', $step->id)->whereNull('decision')->pluck('user_id')->all());
        }
        $this->queue($to, '💬 '.$this->actor->name.' к заявке '.$this->link($item).":\n\n".$text);
        $this->flush($item);
    }

    /* ---------- Маршрут ---------- */

    /**
     * Маршрут типа для автора: шаги с конкретными людьми.
     *
     * @return array<int, array{title: string, kind: string, mode: string, on_reject: string, fields: array, users: int[]}>
     */
    public function plan(RequestType $type, User $author): array
    {
        $plan = [];
        foreach ($type->route ?? [] as $def) {
            $base = [
                'kind' => in_array($def['kind'] ?? '', ['approve', 'review', 'info'], true) ? $def['kind'] : 'approve',
                'mode' => ($def['mode'] ?? 'any') === 'all' ? 'all' : 'any',
                'on_reject' => ($def['on_reject'] ?? 'reject') === 'back' ? 'back' : 'reject',
                'fields' => array_values($def['fields'] ?? []),
            ];
            $who = $def['who'] ?? ['type' => 'role', 'role' => 'manager'];
            if (($who['type'] ?? '') === 'chain') {
                foreach ($this->chain($type, $author, $who['role'] ?? 'manager') as [$title, $users]) {
                    $plan[] = $base + ['title' => $title ?? ($def['title'] ?? 'Согласование'), 'users' => $users];
                }

                continue;
            }
            $plan[] = $base + ['title' => $def['title'] ?? 'Шаг', 'users' => $this->people($type, $who, $author)];
        }

        return $plan;
    }

    /**
     * Руководители автора снизу вверх до «директора»: [[название шага, [id]], …].
     * Названия: «Руководитель: Отдел продаж»; последний шаг (директор) — null,
     * берётся название шага из маршрута.
     */
    public function chain(RequestType $type, User $author, string $role): array
    {
        $managers = $this->roleUsers($type, $role);
        if (in_array($author->id, $managers, true)) {
            return [];
        }
        $steps = [];
        $seen = [$author->id => true];
        $deptId = $author->department_id;
        for ($depth = 0; $deptId && $depth < 12; $depth++) {
            $dept = Department::query()->find($deptId, ['id', 'name', 'head_id', 'parent_id']);
            if (! $dept) {
                break;
            }
            $head = $dept->head_id ? User::query()->where('id', $dept->head_id)->where('is_active', true)->value('id') : null;
            if ($head && ! isset($seen[$head])) {
                $seen[$head] = true;
                if (in_array((int) $head, $managers, true)) {
                    $steps[] = [null, [(int) $head]];

                    return $steps;
                }
                $steps[] = ['Руководитель: '.$dept->name, [(int) $head]];
            }
            $deptId = $dept->parent_id;
        }
        $steps[] = [null, $managers ?: $this->owners()];

        return $steps;
    }

    /** Люди шага по описанию who. */
    public function people(RequestType $type, array $who, User $author): array
    {
        $ids = match ($who['type'] ?? 'role') {
            'author' => [$author->id],
            'users' => User::query()->whereIn('id', array_map('intval', $who['users'] ?? []))->where('is_active', true)->pluck('id')->all(),
            default => $this->roleUsers($type, $who['role'] ?? 'manager'),
        };
        $ids = array_values(array_unique(array_map('intval', $ids)));

        return $ids ?: $this->owners();
    }

    /** Сотрудники роли типа (директор, бухгалтер…), только работающие. */
    public function roleUsers(RequestType $type, string $role): array
    {
        $ids = array_map('intval', $type->roles[$role]['users'] ?? []);

        return $ids ? User::query()->whereIn('id', $ids)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
    }

    private function owners(): array
    {
        return User::query()->where('role', 'owner')->where('is_active', true)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /* ---------- Внутреннее ---------- */

    private function activeStep(RequestItem $item): ?RequestStep
    {
        return RequestStep::query()->where('request_id', $item->id)->where('status', 'active')->orderBy('position')->first();
    }

    /** Запустить шаг с позиции $from; шагов больше нет — заявка утверждена. */
    private function advance(RequestItem $item, int $from): void
    {
        $step = RequestStep::query()->where('request_id', $item->id)->where('position', '>=', $from)->orderBy('position')->first();
        if (! $step) {
            $item->update(['status' => 'approved', 'stage' => null, 'finished_at' => now()]);
            $this->log($item, 'approved_all');
            $this->queue([$item->author_id], '✅ Заявка '.$this->link($item).' утверждена', null);

            return;
        }
        $step->update(['status' => 'active', 'started_at' => now(), 'finished_at' => null]);
        RequestApproval::query()->where('step_id', $step->id)->update(['decision' => null, 'comment' => null, 'decided_at' => null]);
        $item->update(['stage' => $step->title]);
        $users = RequestApproval::query()->where('step_id', $step->id)->pluck('user_id')->all();
        $what = match ($step->kind) {
            'approve' => 'Нужно ваше согласование',
            'info' => 'Нужно заполнить данные',
            default => 'Нужно ваше действие',
        };
        $this->queue($users, "📝 {$what}: «{$step->title}»\n\n".$this->link($item)."\n".$this->summary($item));
    }

    private function finishStep(RequestStep $step, string $status): void
    {
        $step->update(['status' => $status, 'finished_at' => now()]);
    }

    /** Отклонили: вернуть на прошлый шаг (on_reject = back) или закрыть заявку. */
    private function rejectStep(RequestItem $item, RequestStep $step, ?string $comment): void
    {
        $prev = $step->on_reject === 'back'
            ? RequestStep::query()->where('request_id', $item->id)->where('position', '<', $step->position)->orderByDesc('position')->first()
            : null;
        if ($prev) {
            $step->update(['status' => 'waiting', 'started_at' => null]);
            RequestApproval::query()->where('step_id', $step->id)->update(['decision' => null, 'comment' => null, 'decided_at' => null]);
            $this->log($item, 'returned', $comment, ['step' => $prev->title]);
            $this->advance($item, $prev->position);

            return;
        }
        $this->finishStep($step, 'rejected');
        RequestStep::query()->where('request_id', $item->id)->where('status', 'waiting')->update(['status' => 'cancelled']);
        $item->update(['status' => 'rejected', 'stage' => null, 'finished_at' => now()]);
        $this->queue([$item->author_id], '⛔ '.$this->actor->name.' отклоняет заявку '.$this->link($item).($comment ? "\n\nПричина: {$comment}" : ''));
    }

    private function doneText(RequestItem $item, RequestStep $step, ?string $comment, array $filled): string
    {
        $verb = match ($step->kind) { 'approve' => 'согласует', 'info' => 'заполняет', default => 'выполняет' };
        $text = '☑️ '.$this->actor->name." {$verb} «{$step->title}» — ".$this->link($item);
        $defs = Fields::byKey($item->type);
        foreach ($filled as $key => $value) {
            if (isset($defs[$key]) && ($line = Fields::text($defs[$key], $value)) !== '') {
                $text .= "\n".($defs[$key]['label'] ?? $key).': '.$line;
            }
        }

        return $comment ? "{$text}\n\n{$comment}" : $text;
    }

    private function tellAuthor(RequestItem $item, string $text): void
    {
        if ($item->author_id && $item->author_id !== $this->actor->id) {
            $this->queue([$item->author_id], $text);
        }
    }

    /** Поля заявки строками — для уведомления. */
    private function summary(RequestItem $item): string
    {
        $lines = [];
        if ($item->author_id && $item->author_id !== $this->actor->id) {
            $lines[] = 'Автор: '.($item->author?->name ?? '');
        }
        foreach (Fields::form($item->type) as $field) {
            if (($field['type'] ?? '') === 'file') {
                continue;
            }
            $text = Fields::text($field, $item->values[$field['key']] ?? null);
            if ($text !== '') {
                $lines[] = ($field['label'] ?? $field['key']).': '.Str::limit($text, 300);
            }
        }

        return implode("\n", $lines);
    }

    public function link(RequestItem $item): string
    {
        return '[№'.$item->id.' «'.Str::limit($item->title, 120).'»]('.rtrim((string) config('app.url'), '/').'/portal/#/requests?open='.$item->id.')';
    }

    public function log(RequestItem $item, string $action, ?string $comment = null, ?array $data = null): void
    {
        RequestEvent::query()->create([
            'request_id' => $item->id, 'user_id' => $this->actor->id, 'action' => $action,
            'comment' => $comment, 'data' => $data ? array_filter($data, fn ($v) => $v !== null) : null, 'created_at' => now(),
        ]);
    }

    private function queue(array $userIds, string $text, ?int $from = -1): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($ids) {
            $this->outbox[] = [$ids, $text, $from === -1 ? $this->actor->id : $from];
        }
    }

    /**
     * После транзакции: уведомления в чат «Заявки» каждого получателя
     * (папка «Процессы» мессенджера) и real-time всем участникам.
     */
    private function flush(RequestItem $item): void
    {
        foreach ($this->outbox as [$ids, $text, $from]) {
            foreach ($ids as $id) {
                try {
                    self::notify($id, $text, $from === $id ? null : $from);
                } catch (\Throwable $error) {
                    report($error);
                }
            }
        }
        $this->outbox = [];
        self::broadcast($item);
    }

    /** Сообщение в личный чат уведомлений о заявках. */
    public static function notify(int $userId, string $text, ?int $from): void
    {
        $chat = DB::transaction(function () use ($userId) {
            $chat = Chat::query()->firstOrCreate(['entity' => 'process:requests-'.$userId], ['type' => 'group', 'title' => 'Заявки']);
            ChatMember::query()->firstOrCreate(['chat_id' => $chat->id, 'user_id' => $userId]);

            return $chat;
        });
        if ($chat->wasRecentlyCreated) {
            Realtime::emit([$userId], 'chat', ['chatId' => $chat->id]);
        }
        $message = $chat->messages()->create(['user_id' => $from, 'kind' => 'text', 'body' => Str::limit($text, 20000, '')]);
        $chat->update(['last_message_at' => $message->created_at]);
        $payload = app(MessengerController::class)->message(Message::query()->with(['files', 'reactions', 'replyTo'])->find($message->id));
        Realtime::emit([$userId], 'message', ['chatId' => $chat->id, 'message' => $payload, 'new' => true]);
    }

    /** Заявка поменялась: автору, участникам маршрута и тем, кто видит все заявки. */
    public static function broadcast(RequestItem $item): void
    {
        $ids = RequestApproval::query()->where('request_id', $item->id)->pluck('user_id')->push($item->author_id)
            ->merge(Visibility::seeAll())->filter()->map(fn ($id) => (int) $id)->unique()->all();
        Realtime::changed('request', array_fill_keys($ids, [$item->id]));
    }
}
