<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Заявка: значения полей по типу, маршрут — request_steps, история — request_events. */
class RequestItem extends Model
{
    public const STATUSES = [
        'draft' => 'Черновик',
        'pending' => 'На согласовании',
        'approved' => 'Утверждена',
        'rejected' => 'Отклонена',
        'withdrawn' => 'Отозвана',
    ];

    protected $fillable = ['type_id', 'title', 'author_id', 'department_id', 'status', 'stage', 'values', 'external_id', 'submitted_at', 'finished_at', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['values' => 'array', 'submitted_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(RequestType::class, 'type_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(RequestStep::class, 'request_id')->orderBy('position');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(RequestApproval::class, 'request_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(RequestEvent::class, 'request_id')->orderBy('id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(RequestFile::class, 'request_id');
    }
}
