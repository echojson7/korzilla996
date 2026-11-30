<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Звонок (App\Support\Telephony\Calls). */
class Call extends Model
{
    protected $guarded = ['id'];

    public const STATUSES = ['ringing' => 'Звонит', 'talking' => 'Разговор', 'answered' => 'Состоялся', 'missed' => 'Пропущен'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'answered_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration' => 'integer',
            'lead_created' => 'boolean',
        ];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(TelephonyLine::class, 'line_id');
    }

    public function finished(): bool
    {
        return in_array($this->status, ['answered', 'missed'], true);
    }
}
