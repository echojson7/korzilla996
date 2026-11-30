<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Шаг маршрута заявки. kind: approve — согласовать/отклонить, review —
 * ознакомиться или выполнить, info — заполнить поля (fields). mode: any —
 * хватит одного, all — нужны все. on_reject: reject — заявка отклонена,
 * back — вернуть на предыдущий шаг (переделать).
 */
class RequestStep extends Model
{
    protected $fillable = ['request_id', 'position', 'title', 'kind', 'mode', 'on_reject', 'fields', 'status', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['fields' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(RequestApproval::class, 'step_id');
    }
}
