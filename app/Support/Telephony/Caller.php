<?php

namespace App\Support\Telephony;

use App\Models\Call;
use App\Models\CrmCompany;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmLead;
use App\Models\CrmPipeline;
use App\Models\TelephonyLine;
use Illuminate\Support\Facades\DB;

/**
 * Кто звонит: поиск по номеру в CRM и карточка звонящего для всплывающего
 * окна. Порядок как в Битрикс24: контакт (и его компания), потом компания,
 * потом лид — открытый раньше закрытого. Сделка — последняя открытая
 * контакта или компании.
 */
class Caller
{
    /**
     * Привязка к CRM по номеру.
     *
     * @return array{lead_id: ?int, contact_id: ?int, company_id: ?int, deal_id: ?int}
     */
    public static function match(?string $phone): array
    {
        $out = ['lead_id' => null, 'contact_id' => null, 'company_id' => null, 'deal_id' => null];
        $found = PhoneIndex::find((string) $phone);
        if (! $found) {
            return $out;
        }
        if ($contacts = $found['contact'] ?? []) {
            $contact = CrmContact::query()->whereIn('id', $contacts)->orderByDesc('updated_at')->orderByDesc('id')->first(['id', 'company_id']);
            if ($contact) {
                $out['contact_id'] = $contact->id;
                $out['company_id'] = $contact->company_id ? (int) $contact->company_id : null;
            }
        }
        if (! $out['contact_id'] && ($companies = $found['company'] ?? [])) {
            $out['company_id'] = (int) CrmCompany::query()->whereIn('id', $companies)->orderByDesc('updated_at')->orderByDesc('id')->value('id') ?: null;
        }
        if (! $out['contact_id'] && ! $out['company_id'] && ($leads = $found['lead'] ?? [])) {
            $out['lead_id'] = (int) CrmLead::query()->whereIn('id', $leads)->orderBy('closed')->orderByDesc('id')->value('id') ?: null;
        }
        $out['deal_id'] = self::openDeals($out['contact_id'], $out['company_id'], 1)->first()?->id;

        return $out;
    }

    /** Открытые сделки контакта или компании, новые сверху. */
    public static function openDeals(?int $contactId, ?int $companyId, int $limit = 5)
    {
        if (! $contactId && ! $companyId) {
            return collect();
        }

        return CrmDeal::query()->where('closed', false)
            ->where(function ($q) use ($contactId, $companyId) {
                if ($contactId) {
                    $q->orWhere('contact_id', $contactId)
                        ->orWhereIn('id', DB::table('crm_deal_contacts')->where('contact_id', $contactId)->select('deal_id'));
                }
                if ($companyId) {
                    $q->orWhere('company_id', $companyId);
                }
            })
            ->with('stage:id,title,color')
            ->orderByDesc('id')->limit($limit)->get(['id', 'title', 'amount', 'currency', 'stage_id', 'responsible_id']);
    }

    /** Ответственный за карточку звонящего (кому показать звонок, если АТС не сказала). */
    public static function responsible(Call $call): ?int
    {
        foreach ([[CrmDeal::class, $call->deal_id], [CrmContact::class, $call->contact_id], [CrmCompany::class, $call->company_id], [CrmLead::class, $call->lead_id]] as [$model, $id]) {
            if ($id && ($user = $model::query()->whereKey($id)->value('responsible_id'))) {
                return (int) $user;
            }
        }

        return null;
    }

    /**
     * Новый лид на неизвестный входящий номер (если включено в настройках).
     * Ставится первым в стадию «новый» воронки лидов, источник — «Звонок».
     */
    public static function createLead(Call $call, ?int $responsible): ?CrmLead
    {
        $pipeline = CrmPipeline::query()->where('entity', 'lead')->with('stages')->first();
        $stage = $pipeline?->stages->sortBy('sort')->first();
        if (! $stage) {
            return null;
        }
        $pretty = Phone::pretty($call->phone_raw ?: $call->phone);
        $line = $call->line_id ? TelephonyLine::query()->whereKey($call->line_id)->value('title') : null;

        return CrmLead::query()->create([
            'pipeline_id' => $pipeline->id,
            'stage_id' => $stage->id,
            'title' => 'Входящий звонок '.$pretty,
            'phones' => [['value' => $pretty, 'type' => 'WORK']],
            'responsible_id' => $responsible,
            'fields' => ['source' => 'CALL'],
            'comments' => 'Создан автоматически по входящему звонку'.($line ? ' на линию «'.$line.'»' : '').'.',
            'sort' => (float) (CrmLead::query()->where('stage_id', $stage->id)->min('sort') ?? 0) - 1,
            'stage_changed_at' => now(),
        ]);
    }

    /** Карточка звонящего для всплывающего окна и журнала. */
    public static function card(Call $call): array
    {
        $client = null;
        if ($call->contact_id && ($contact = CrmContact::query()->find($call->contact_id, ['id', 'name', 'post', 'company_id']))) {
            $company = $contact->company_id ? CrmCompany::query()->whereKey($contact->company_id)->value('title') : null;
            $client = ['kind' => 'contact', 'id' => $contact->id, 'title' => $contact->name, 'sub' => $company ?: $contact->post];
        } elseif ($call->company_id && ($company = CrmCompany::query()->find($call->company_id, ['id', 'title', 'industry']))) {
            $client = ['kind' => 'company', 'id' => $company->id, 'title' => $company->title, 'sub' => null];
        } elseif ($call->lead_id && ($lead = CrmLead::query()->find($call->lead_id, ['id', 'title', 'name', 'company_title', 'stage_id', 'closed']))) {
            $client = ['kind' => 'lead', 'id' => $lead->id, 'title' => $lead->name ?: $lead->title, 'sub' => $lead->name ? $lead->title : $lead->company_title, 'stage' => $lead->stage?->title, 'closed' => $lead->closed];
        }
        if ($client && $client['kind'] === 'contact' && $call->company_id) {
            $client['companyId'] = (int) $call->company_id;
        }
        $deals = self::openDeals($call->contact_id, $call->company_id)->map(fn (CrmDeal $deal) => [
            'id' => $deal->id, 'title' => $deal->title, 'amount' => (float) $deal->amount, 'currency' => $deal->currency,
            'stage' => $deal->stage?->title, 'color' => $deal->stage?->color, 'responsibleId' => $deal->responsible_id,
        ])->values();

        return [
            'id' => $call->id,
            'status' => $call->status,
            'direction' => $call->direction,
            'phone' => $call->phone ? Phone::pretty($call->phone) : ($call->phone_raw ?: null),
            'line' => $call->line_id ? (TelephonyLine::query()->whereKey($call->line_id)->value('title') ?: $call->line_number) : $call->line_number,
            'userId' => $call->user_id,
            'startedAt' => $call->started_at?->toIso8601String(),
            'answeredAt' => $call->answered_at?->toIso8601String(),
            'duration' => $call->duration,
            'leadCreated' => $call->lead_created,
            'client' => $client,
            'deals' => $deals,
        ];
    }
}
