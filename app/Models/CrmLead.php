<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CrmLead extends Model
{
    protected $table = 'crm_leads';

    protected $guarded = ['id'];

    /* Строка поиска (App\Support\CrmSearch) — при каждой записи. */
    protected static function booted(): void
    {
        static::saving(fn (self $one) => $one->search = \App\Support\CrmSearch::of('crm_leads', $one->getAttributes()));
        /* Номера для поиска звонящего (App\Support\Telephony\PhoneIndex). */
        static::saved(function (self $one) {
            if ($one->wasRecentlyCreated || $one->wasChanged('phones')) {
                \App\Support\Telephony\PhoneIndex::sync('lead', $one->id, $one->getAttributes()['phones'] ?? null);
            }
        });
        static::deleted(fn (self $one) => \App\Support\Telephony\PhoneIndex::forget('lead', $one->id));
    }

    protected function casts(): array
    {
        return ['phones' => 'array', 'emails' => 'array', 'webs' => 'array', 'fields' => 'array', 'amount' => 'float', 'closed' => 'boolean', 'stage_changed_at' => 'datetime'];
    }

    public function stage(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(CrmStage::class, 'stage_id');
    }
}
