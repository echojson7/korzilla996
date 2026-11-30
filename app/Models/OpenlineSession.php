<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Диалог открытой линии: переписка — в чате chats.entity = «openline:{id}». */
class OpenlineSession extends Model
{
    public const STATUSES = ['new', 'queued', 'active', 'closed'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'offered_log' => 'array',
            'offered_at' => 'datetime',
            'first_message_at' => 'datetime',
            'first_answer_at' => 'datetime',
            'last_message_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(Openline::class, 'openline_id');
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(OpenlineVisitor::class, 'visitor_id');
    }

    public function chat(): BelongsTo
    {
        return $this->belongsTo(Chat::class);
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function entity(): string
    {
        return 'openline:'.$this->id;
    }
}
