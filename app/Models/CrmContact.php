<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CrmContact extends Model
{
    protected $table = 'crm_contacts';

    protected $guarded = ['id'];

    /* Строка поиска (App\Support\CrmSearch) — при каждой записи. */
    protected static function booted(): void
    {
        static::saving(fn (self $one) => $one->search = \App\Support\CrmSearch::of('crm_contacts', $one->getAttributes()));
        /* Номера для поиска звонящего (App\Support\Telephony\PhoneIndex). */
        static::saved(function (self $one) {
            if ($one->wasRecentlyCreated || $one->wasChanged('phones')) {
                \App\Support\Telephony\PhoneIndex::sync('contact', $one->id, $one->getAttributes()['phones'] ?? null);
            }
        });
        static::deleted(fn (self $one) => \App\Support\Telephony\PhoneIndex::forget('contact', $one->id));
    }

    protected function casts(): array
    {
        return [
            'phones' => 'array',
            'emails' => 'array',
            'fields' => 'array',
            'birthday' => 'date',
        ];
    }

    public function deals(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CrmDeal::class, 'contact_id');
    }

    public function company(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(CrmCompany::class, 'company_id');
    }
}
