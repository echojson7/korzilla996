<?php

namespace App\Http\Controllers;

use App\Models\CrmDeal;
use App\Models\CrmDealHistory;
use App\Models\User;
use App\Support\Access;
use App\Support\Settings;
use App\Support\DealAccess;
use App\Support\Documents\Generator;
use App\Support\Documents\Numerator;
use App\Support\Documents\Values;
use App\Support\Notify;
use App\Support\Realtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Документы по сделке из шаблонов (как «Документы» в карточке сделки
 * Битрикс24): создать из шаблона от своей компании (ООО или ИП) по
 * реквизитам клиента, отправить клиенту на почту, отправить договор на
 * регистрацию. Реестр «Договоры»: юрист регистрирует или отклоняет с
 * причиной, менеджер получает уведомление; зарегистрированный договор
 * попадает в смарт-процесс «Договоры».
 */
class DocumentController extends Controller
{
    public const STATUSES = ['review' => 'На регистрации', 'approved' => 'Зарегистрирован', 'rejected' => 'Отклонён'];

    /** Что нужно форме «Создать документ»: шаблоны, свои компании, реквизиты клиента. */
    public function options(Request $request, CrmDeal $deal): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(DealAccess::can($me, 'view', $deal), 403, 'Нет доступа к сделке');
        $mine = DB::table('crm_companies')->where('is_mine', true)->orderBy('title')->get();
        $payment = $this->paymentLabel($deal);
        $default = null;
        foreach ($mine as $one) {
            if ($payment && self::sameName($payment, $one->payment_label ?: $one->title)) {
                $default = (int) $one->id;
            }
        }
        $clients = [];
        foreach ([['company', $deal->company_id], ['contact', $deal->contact_id]] as [$type, $id]) {
            if ($id) {
                foreach (RequisiteController::listOf($type, (int) $id) as $one) {
                    $clients[] = $one + ['owner' => $type === 'company' ? 'Компания' : 'Контакт'];
                }
            }
        }

        return response()->json(['data' => [
            'templates' => DB::table('doc_templates')->where('active', true)->whereNotNull('path')->orderBy('sort')->orderBy('name')->get()
                ->map(fn ($one) => ['id' => (int) $one->id, 'name' => $one->name, 'kind' => $one->kind, 'myCompanyId' => $one->my_company_id ? (int) $one->my_company_id : null,
                    'withStamps' => (bool) $one->with_stamps, 'next' => $one->numerator_id ? Numerator::peek((int) $one->numerator_id) : null])->values(),
            'myCompanies' => $mine->map(fn ($one) => ['id' => (int) $one->id, 'title' => $one->title, 'stamp' => (bool) $one->stamp_path, 'sign' => (bool) $one->sign_path])->values(),
            'defaultMyCompanyId' => $default,
            'payment' => $payment,
            'requisites' => $clients,
            'kinds' => Numerator::KINDS,
            'can' => ['create' => Access::allows($me, 'documents', 'create') && DealAccess::can($me, 'view', $deal)],
        ]]);
    }

    public function store(Request $request, CrmDeal $deal): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(DealAccess::can($me, 'view', $deal) && Access::allows($me, 'documents', 'create'), 403, 'Нет права создавать документы');
        $data = $request->validate([
            'template_id' => ['required', 'integer'],
            'my_company_id' => ['nullable', 'integer'],
            'requisite_id' => ['nullable', 'integer'],
            'bank_id' => ['nullable', 'integer'],
            'stamps' => ['boolean'],
        ]);
        $template = DB::table('doc_templates')->where('id', $data['template_id'])->where('active', true)->first();
        abort_unless($template, 422, 'Шаблон не найден');
        $myCompany = ! empty($data['my_company_id']) ? DB::table('crm_companies')->where('id', $data['my_company_id'])->where('is_mine', true)->first() : null;
        abort_if(! empty($data['my_company_id']) && ! $myCompany, 422, 'Это не своя компания');
        $requisite = null;
        if (! empty($data['requisite_id'])) {
            $requisite = DB::table('crm_requisites')->find($data['requisite_id']);
            $own = $requisite && (($requisite->entity_type === 'company' && (int) $requisite->entity_id === (int) $deal->company_id) || ($requisite->entity_type === 'contact' && (int) $requisite->entity_id === (int) $deal->contact_id));
            abort_unless($own, 422, 'Реквизиты не клиента этой сделки');
        } else {
            $requisite = ($deal->company_id ? Values::defaultRequisite('company', (int) $deal->company_id) : null) ?? ($deal->contact_id ? Values::defaultRequisite('contact', (int) $deal->contact_id) : null);
        }
        $bank = null;
        if ($requisite) {
            $bank = ! empty($data['bank_id']) ? DB::table('crm_bank_details')->where('requisite_id', $requisite->id)->where('id', $data['bank_id'])->first() : null;
            $bank ??= DB::table('crm_bank_details')->where('requisite_id', $requisite->id)->orderBy('sort')->orderBy('id')->first();
        }
        $id = Generator::create($deal, $template, $myCompany, $requisite, $bank, $me, (bool) ($data['stamps'] ?? $template->with_stamps));
        $title = DB::table('crm_documents')->where('id', $id)->value('title');
        CrmDealHistory::query()->create(['deal_id' => $deal->id, 'user_id' => $me->id, 'field' => 'document', 'old' => null, 'new' => 'создан «'.$title.'»', 'created_at' => now()]);
        $this->changed($deal);

        return response()->json(['data' => $this->row(DB::table('crm_documents')->find($id), $me)], 201);
    }

    /** Отправить клиенту на почту: PDF (или DOCX) вложением. */
    public function send(Request $request, int $document): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'documents', 'create'), 403, 'Нет права отправлять документы');
        [$one, $deal] = $this->document($me, $document);
        $data = $request->validate([
            'to' => ['required', 'array', 'min:1', 'max:10'], 'to.*' => ['required', 'email:rfc'],
            'subject' => ['required', 'string', 'max:250'], 'text' => ['nullable', 'string', 'max:10000'],
            'format' => ['nullable', 'in:pdf,docx'],
        ]);
        $path = ($data['format'] ?? 'pdf') === 'docx' && $one->docx_path ? $one->docx_path : $one->path;
        $disk = Storage::disk('local');
        abort_unless($path && $disk->exists($path), 422, 'Файла нет');
        abort_unless(Settings::mailReady(), 422, 'Почта портала не настроена: письма не уходят. Владелец или администратор включает её в «Настройки → Почта».');
        $name = preg_replace('~\.(pdf|docx)$~', '', (string) $one->file_name).'.'.pathinfo($path, PATHINFO_EXTENSION);
        Settings::mailer()->raw($data['text'] ?? '', function ($mail) use ($data, $disk, $path, $name, $me) {
            $mail->to($data['to'])->subject($data['subject'])->attach($disk->path($path), ['as' => $name]);
            if ($me->email) {
                $mail->replyTo($me->email, $me->name);
            }
        });
        DB::table('crm_documents')->where('id', $one->id)->update(['sent_at' => now(), 'sent_to' => mb_substr(implode(', ', $data['to']), 0, 500)]);
        Generator::log($one->id, $me->id, 'sent', implode(', ', $data['to']));
        if ($deal) {
            CrmDealHistory::query()->create(['deal_id' => $deal->id, 'user_id' => $me->id, 'field' => 'document', 'old' => null, 'new' => '«'.$one->title.'» отправлен на '.implode(', ', $data['to']), 'created_at' => now()]);
            $this->changed($deal);
        }

        return response()->json(['data' => $this->row(DB::table('crm_documents')->find($one->id), $me)]);
    }

    /** Отправить договор на регистрацию юристу. */
    public function register(Request $request, int $document): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'documents', 'register'), 403, 'Нет права отправлять договоры на регистрацию');
        [$one, $deal] = $this->document($me, $document);
        abort_unless($deal, 422, 'Договор не привязан к сделке');
        $this->sendToRegistration($one, $deal, $me, trim((string) $request->input('comment')));

        return response()->json(['data' => $this->row(DB::table('crm_documents')->find($one->id), $me)]);
    }

    /** Договор → юристу на регистрацию (кнопка в карточке и робот «Отправить договор на регистрацию»). */
    public function sendToRegistration(object $one, CrmDeal $deal, User $me, string $comment = ''): void
    {
        abort_if(in_array($one->status, ['review', 'approved'], true), 422, $one->status === 'review' ? 'Договор уже на регистрации' : 'Договор уже зарегистрирован');
        DB::table('crm_documents')->where('id', $one->id)->update(['status' => 'review', 'registered_by' => $me->id, 'registered_at' => now(), 'reviewed_by' => null, 'reviewed_at' => null, 'review_comment' => null, 'updated_at' => now()]);
        Generator::log($one->id, $me->id, 'review', $comment ?: null);
        CrmDealHistory::query()->create(['deal_id' => $deal->id, 'user_id' => $me->id, 'field' => 'document', 'old' => null, 'new' => '«'.$one->title.'» отправлен на регистрацию', 'created_at' => now()]);
        $client = $this->clientName($deal);
        $text = 'Зарегистрировать договор № '.($one->number ?: $one->id).($client ? ' с '.$client : '')."\n\n".($comment ? $comment."\n\n" : '')
            .'Сумма сделки: '.Values::money((float) $deal->amount).' руб.'."\n"
            .'[Открыть реестр договоров]('.$this->url('/documents?status=review&open='.$one->id).') · [Сделка «'.$deal->title.'»]('.$this->url('/deals?open='.$deal->id).')';
        Notify::send(array_diff($this->lawyers(), [$me->id]), $me->id, $text);
        $this->changed($deal);
    }

    public function approve(Request $request, int $document): JsonResponse
    {
        return $this->decide($request, $document, true);
    }

    public function reject(Request $request, int $document): JsonResponse
    {
        return $this->decide($request, $document, false);
    }

    /** Юрист: зарегистрировать (договор → смарт-процесс «Договоры») или отклонить с причиной. */
    private function decide(Request $request, int $document, bool $ok): JsonResponse
    {
        $me = $this->me($request);
        abort_unless(Access::allows($me, 'documents', 'approve'), 403, 'Регистрировать договоры может только юрист');
        $one = DB::table('crm_documents')->find($document);
        abort_unless($one, 404, 'Документа нет');
        abort_unless($one->status === 'review', 422, 'Договор не на регистрации');
        $comment = trim((string) $request->input('comment'));
        abort_if(! $ok && $comment === '', 422, 'Напишите причину отказа');
        $deal = $one->owner_type === 'deal' ? CrmDeal::query()->find($one->owner_id) : null;
        $smart = $ok && $deal ? $this->toContracts($one, $deal, $me) : null;
        DB::table('crm_documents')->where('id', $one->id)->update([
            'status' => $ok ? 'approved' : 'rejected', 'reviewed_by' => $me->id, 'reviewed_at' => now(),
            'review_comment' => $comment !== '' ? mb_substr($comment, 0, 2000) : null, 'smart_item_id' => $smart ?? $one->smart_item_id, 'updated_at' => now(),
        ]);
        Generator::log($one->id, $me->id, $ok ? 'approved' : 'rejected', $comment ?: null);
        $number = $one->number ?: $one->id;
        $client = $deal ? $this->clientName($deal) : null;
        if ($deal) {
            CrmDealHistory::query()->create(['deal_id' => $deal->id, 'user_id' => $me->id, 'field' => 'document', 'old' => null,
                'new' => '«'.$one->title.'» '.($ok ? 'зарегистрирован' : 'не зарегистрирован: '.$comment), 'created_at' => now()]);
            $this->changed($deal);
        }
        $text = $ok
            ? 'Договор № '.$number.($client ? ' с '.$client : '').' зарегистрирован.'.($comment ? "\n\n".$comment : '')
            : 'Договор № '.$number.($client ? ' с '.$client : '').' не зарегистрирован по причине: '.$comment;
        $link = $deal ? "\n\n[Сделка «".$deal->title.'»]('.$this->url('/deals?open='.$deal->id).')' : '';
        Notify::send(array_filter([(int) $one->registered_by, $deal ? (int) $deal->responsible_id : 0], fn ($id) => $id && $id !== $me->id), $me->id, $text.$link);

        return response()->json(['data' => $this->row(DB::table('crm_documents')->find($one->id), $me)]);
    }

    /**
     * Раздел «Документы»: все документы (созданные из шаблонов и перенесённые
     * из Битрикс24) с поиском и фильтрами; status — реестр регистрации
     * договоров. Видно то, что видно по сделке (у счёта — по его сделке);
     * документы без сделки — тем, кто видит всю CRM.
     */
    public function contracts(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $query = DB::table('crm_documents as d')
            ->leftJoin('crm_invoices as inv', fn ($join) => $join->on('inv.id', '=', 'd.owner_id')->where('d.owner_type', '=', 'invoice'))
            ->leftJoin('crm_deals as deal', 'deal.id', '=', DB::raw("(CASE WHEN d.owner_type = 'deal' THEN d.owner_id WHEN d.owner_type = 'invoice' THEN inv.deal_id END)"))
            ->select('d.*', 'deal.id as deal_ref');
        $status = (string) $request->input('status', '');
        if (isset(self::STATUSES[$status])) {
            $query->where('d.status', $status);
        } elseif ($status === 'any') {
            $query->whereNotNull('d.status');
        }
        if ($kind = (string) $request->input('kind')) {
            $query->where('d.kind', $kind);
        }
        if ($from = $request->input('from')) {
            $query->where('d.created_at', '>=', Carbon::parse((string) $from)->startOfDay()->toDateTimeString());
        }
        if ($to = $request->input('to')) {
            $query->where('d.created_at', '<=', Carbon::parse((string) $to)->endOfDay()->toDateTimeString());
        }
        if ($company = (int) $request->input('company')) {
            $query->where(fn ($q) => $q->where('deal.company_id', $company)->orWhere('inv.company_id', $company));
        }
        if ($dealId = (int) $request->input('deal')) {
            $query->where('deal.id', $dealId);
        }
        if ($request->boolean('mine')) {
            $query->where(fn ($q) => $q->where('d.creator_id', $me->id)->orWhere('deal.responsible_id', $me->id));
        }
        $level = Access::allows($me, 'documents', 'approve') ? 'all' : Access::level($me, 'crm', 'view');
        if ($level !== 'all') {
            $ids = $level === 'dept' ? Access::colleagues($me) : [$me->id];
            $query->where(fn ($q) => $q->whereIn('deal.responsible_id', $ids)->orWhereIn('deal.creator_id', $ids)->orWhereIn('d.registered_by', $ids)->orWhereIn('d.creator_id', $ids));
        }
        $q = trim((string) $request->input('q'));
        if ($q !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($q)).'%';
            $query->where(fn ($w) => $w->whereRaw('lower(d.title) like ?', [$like])->orWhereRaw('lower(d.number) like ?', [$like])->orWhereRaw('lower(d.template) like ?', [$like])
                ->orWhereRaw('lower(deal.title) like ?', [$like])->orWhereRaw('lower(deal.company) like ?', [$like]));
        }
        $total = (clone $query)->count();
        $page = max(1, (int) $request->input('page', 1));
        $query = isset(self::STATUSES[$status]) || $status === 'any'
            ? $query->orderByRaw("CASE d.status WHEN 'review' THEN 0 ELSE 1 END")->orderByDesc('d.registered_at')->orderByDesc('d.id')
            : $query->orderByDesc('d.created_at')->orderByDesc('d.id');
        $rows = $query->forPage($page, 50)->get();
        $counts = DB::table('crm_documents')->whereNotNull('status')->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        return response()->json(['data' => [
            'rows' => $rows->map(fn ($one) => $this->row($one, $me, true))->values(), 'total' => $total, 'per' => 50,
            'counts' => ['review' => (int) ($counts['review'] ?? 0), 'approved' => (int) ($counts['approved'] ?? 0), 'rejected' => (int) ($counts['rejected'] ?? 0)],
            'kinds' => Numerator::KINDS,
            'canApprove' => Access::allows($me, 'documents', 'approve'),
        ]]);
    }

    public function show(Request $request, int $document): JsonResponse
    {
        $me = $this->me($request);
        [$one] = $this->document($me, $document);

        return response()->json(['data' => $this->row($one, $me, true) + [
            'log' => DB::table('crm_document_log')->where('document_id', $one->id)->orderBy('id')->get()
                ->map(fn ($l) => ['id' => (int) $l->id, 'userId' => $l->user_id ? (int) $l->user_id : null, 'action' => $l->action, 'text' => $l->text, 'at' => $l->created_at ? Carbon::parse($l->created_at)->toIso8601String() : null])->values(),
        ]]);
    }

    public function destroy(Request $request, int $document): JsonResponse
    {
        $me = $this->me($request);
        [$one, $deal] = $this->document($me, $document);
        abort_unless($one->template_id, 422, 'Документы из Битрикс24 не удаляются');
        abort_if(in_array($one->status, ['review', 'approved'], true), 422, 'Договор на регистрации или зарегистрирован — удалить нельзя');
        abort_unless((int) $one->creator_id === $me->id || ($deal && DealAccess::can($me, 'edit', $deal)), 403, 'Удалить может автор или тот, кто может менять сделку');
        $disk = Storage::disk('local');
        foreach (array_filter([$one->path, $one->docx_path]) as $path) {
            $disk->delete($path);
        }
        DB::table('crm_documents')->where('id', $one->id)->delete();
        if ($deal) {
            CrmDealHistory::query()->create(['deal_id' => $deal->id, 'user_id' => $me->id, 'field' => 'document', 'old' => null, 'new' => 'удалён «'.$one->title.'»', 'created_at' => now()]);
            $this->changed($deal);
        }

        return response()->json(['ok' => true]);
    }

    /* ---------- Для карточки сделки ---------- */

    public static function rowOf(object $one, ?User $me = null): array
    {
        return [
            'id' => (int) $one->id, 'title' => $one->title, 'number' => $one->number, 'template' => $one->template,
            'kind' => $one->kind ?? null, 'generated' => (bool) ($one->template_id ?? null),
            'file' => $one->path ? ['name' => $one->file_name, 'mime' => $one->mime, 'size' => (int) $one->size] : null,
            'docx' => (bool) ($one->docx_path ?? null),
            'createdAt' => $one->created_at ? Carbon::parse($one->created_at)->toIso8601String() : null,
            'creatorId' => $one->creator_id ? (int) $one->creator_id : null,
            'status' => $one->status ?? null,
            'registeredBy' => ($one->registered_by ?? null) ? (int) $one->registered_by : null,
            'registeredAt' => ($one->registered_at ?? null) ? Carbon::parse($one->registered_at)->toIso8601String() : null,
            'reviewedBy' => ($one->reviewed_by ?? null) ? (int) $one->reviewed_by : null,
            'reviewedAt' => ($one->reviewed_at ?? null) ? Carbon::parse($one->reviewed_at)->toIso8601String() : null,
            'reviewComment' => $one->review_comment ?? null,
            'sentAt' => ($one->sent_at ?? null) ? Carbon::parse($one->sent_at)->toIso8601String() : null,
            'sentTo' => $one->sent_to ?? null,
            'myCompany' => ($one->my_company_id ?? null) ? DB::table('crm_companies')->where('id', $one->my_company_id)->value('title') : null,
        ];
    }

    private function row(object $one, User $me, bool $withDeal = false): array
    {
        $row = self::rowOf($one, $me);
        $dealId = $one->deal_ref ?? ($one->owner_type === 'deal' ? $one->owner_id : null);
        if ($withDeal && $one->owner_type === 'invoice' && ! $dealId) {
            $dealId = DB::table('crm_invoices')->where('id', $one->owner_id)->value('deal_id');
        }
        $row['owner'] = $one->owner_type ? ['type' => $one->owner_type, 'id' => (int) $one->owner_id] : null;
        if ($withDeal && $dealId) {
            $deal = DB::table('crm_deals')->where('id', $dealId)->first(['id', 'title', 'company', 'company_id', 'amount', 'currency', 'responsible_id']);
            $row['deal'] = $deal ? ['id' => (int) $deal->id, 'title' => $deal->title, 'company' => $deal->company, 'companyId' => $deal->company_id ? (int) $deal->company_id : null,
                'amount' => (float) $deal->amount, 'currency' => $deal->currency, 'responsibleId' => $deal->responsible_id ? (int) $deal->responsible_id : null] : null;
        }
        return $row;
    }

    /** Почты клиента сделки — подсказка в форме отправки. */
    public function emails(Request $request, int $document): JsonResponse
    {
        $me = $this->me($request);
        [$one, $deal] = $this->document($me, $document);
        $out = [];
        if ($deal) {
            foreach ([['crm_companies', $deal->company_id], ['crm_contacts', $deal->contact_id]] as [$table, $id]) {
                $emails = $id ? json_decode((string) DB::table($table)->where('id', $id)->value('emails'), true) : [];
                foreach ((array) $emails as $email) {
                    $value = trim((string) (is_array($email) ? ($email['value'] ?? '') : $email));
                    if ($value !== '' && ! in_array($value, $out, true)) {
                        $out[] = $value;
                    }
                }
            }
            $extra = trim((string) (($deal->fields ?? [])['uf_crm_email_home'] ?? ''));
            if ($extra !== '' && filter_var($extra, FILTER_VALIDATE_EMAIL) && ! in_array($extra, $out, true)) {
                $out[] = $extra;
            }
        }

        return response()->json(['data' => [
            'emails' => $out,
            'subject' => $one->title.($deal && $deal->company ? ' — '.$deal->company : ''),
            'text' => "Здравствуйте!\n\nНаправляем документ «".$one->title."» во вложении.\n\nС уважением,\n".$me->name.($me->position ? ', '.$me->position : ''),
            'mailReady' => Settings::mailReady(),
        ]]);
    }

    /* ---------- Внутреннее ---------- */

    /** Документ и его сделка, с проверкой доступа. */
    private function document(User $me, int $id): array
    {
        $one = DB::table('crm_documents')->find($id);
        abort_unless($one, 404, 'Документа нет');
        $dealId = match ($one->owner_type) {
            'deal' => $one->owner_id,
            'invoice' => DB::table('crm_invoices')->where('id', $one->owner_id)->value('deal_id'),
            default => null,
        };
        $deal = $dealId ? CrmDeal::query()->find($dealId) : null;
        if ($deal) {
            abort_unless(DealAccess::can($me, 'view', $deal) || Access::allows($me, 'documents', 'approve'), 403, 'Нет доступа к сделке');
        } else {
            abort_unless(Access::level($me, 'crm', 'view') === 'all', 403, 'Нет доступа');
        }

        return [$one, $deal];
    }

    /** Зарегистрированный договор — элемент смарт-процесса «Договоры». */
    private function toContracts(object $one, CrmDeal $deal, User $me): ?int
    {
        $type = DB::table('crm_smart_types')->where('bitrix_type', 181)->first() ?? DB::table('crm_smart_types')->where('title', 'Договоры')->first();
        if (! $type) {
            return null;
        }
        $pipeline = DB::table('crm_pipelines')->where('entity', 'smart:'.$type->id)->orderByDesc('is_default')->orderBy('sort')->value('id');
        $stage = $pipeline ? DB::table('crm_stages')->where('pipeline_id', $pipeline)->orderBy('sort')->first(['id', 'pipeline_id']) : null;
        $fields = [];
        foreach (DB::table('crm_fields')->where('entity', 'smart:'.$type->id)->get(['code', 'title', 'type']) as $field) {
            if ($field->type === 'boolean' && mb_stripos($field->title, 'зарегистрирован') !== false) {
                $fields[$field->code] = true;
            }
            if ($field->type === 'string' && mb_stripos($field->title, 'номер договора') !== false) {
                $fields[$field->code] = $one->number;
            }
        }
        $client = $this->clientName($deal);
        $now = now();

        return DB::table('crm_smart_items')->insertGetId([
            'type_id' => $type->id, 'pipeline_id' => $stage->pipeline_id ?? null, 'stage_id' => $stage->id ?? null,
            'title' => mb_substr(trim(($one->number ?: $one->title).' '.($client ?? '')), 0, 250),
            'amount' => (float) $deal->amount, 'currency' => $deal->currency ?: 'RUB',
            'responsible_id' => $deal->responsible_id, 'creator_id' => $me->id, 'deal_id' => $deal->id,
            'company_id' => $deal->company_id, 'contact_id' => $deal->contact_id,
            'begin_date' => $now->toDateString(), 'closed' => false,
            'fields' => $fields ? json_encode($fields, JSON_UNESCAPED_UNICODE) : null,
            'search' => mb_strtolower(trim(($one->number ?? '').' '.($client ?? '').' '.$deal->title)),
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** Юристы — у кого право «Регистрировать договоры» (владельцы и администраторы — если таких нет). */
    private function lawyers(): array
    {
        $users = User::query()->where('is_active', true)->with('roleRecord')->get();
        $ids = $users->filter(fn (User $u) => ! Access::isManager($u) && Access::allows($u, 'documents', 'approve'))->pluck('id')->all();

        return $ids ?: $users->filter(fn (User $u) => Access::isManager($u))->pluck('id')->all();
    }

    private function clientName(CrmDeal $deal): ?string
    {
        $requisite = $deal->company_id ? Values::defaultRequisite('company', (int) $deal->company_id) : null;

        return $requisite?->company_name ?: ($deal->company ?: ($deal->contact ?: null));
    }

    /** Своя компания по полю «Способ оплаты» сделки (ООО или ИП), как в форме «Создать документ». */
    public function myCompanyFor(CrmDeal $deal): ?object
    {
        $payment = $this->paymentLabel($deal);
        $found = null;
        foreach (DB::table('crm_companies')->where('is_mine', true)->orderBy('title')->get() as $one) {
            if ($payment && self::sameName($payment, $one->payment_label ?: $one->title)) {
                $found = $one;
            }
        }

        return $found;
    }

    private function paymentLabel(CrmDeal $deal): ?string
    {
        $field = DB::table('crm_fields')->where('entity', 'deal')->where('title', 'Способ оплаты')->first(['code', 'options']);
        $value = $field ? (($deal->fields ?? [])[$field->code] ?? null) : null;
        if ($value === null || $value === '') {
            return null;
        }

        return collect(json_decode((string) $field->options, true) ?: [])->firstWhere('id', (string) $value)['label'] ?? (string) $value;
    }

    /** «ИП Верховых» и «ИП Верховых Евгений Андреевич» — одна компания. */
    public static function sameName(string $a, string $b): bool
    {
        $norm = fn ($s) => trim(preg_replace('~[^\pL\pN]+~u', ' ', mb_strtolower(str_replace('ё', 'е', $s))));
        [$a, $b] = [$norm($a), $norm($b)];

        return $a !== '' && $b !== '' && (str_starts_with($a, $b) || str_starts_with($b, $a));
    }

    private function url(string $path): string
    {
        return rtrim((string) config('app.url'), '/').'/portal/#'.$path;
    }

    private function changed(CrmDeal $deal): void
    {
        Realtime::changed('deal', \App\Support\DealAccess::audience([$deal->id => $deal->ownerIds()]));
    }

    private function me(Request $request): User
    {
        /** @var User|null $me */
        $me = $request->user();
        abort_unless($me && $me->is_active, 401);
        abort_unless(Access::allows($me, 'crm', 'view'), 403, 'Нет доступа к CRM');

        return $me;
    }
}
