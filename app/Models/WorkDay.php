<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Рабочий день сотрудника (App\Support\Timeman). date — в поясе компании, время — UTC. */
class WorkDay extends Model
{
    protected $fillable = ['user_id', 'date', 'started_at', 'ended_at', 'status', 'break_seconds', 'late_minutes', 'auto_closed', 'edited_by', 'edit_reason', 'edited_at'];

    protected $attributes = ['status' => 'open', 'break_seconds' => 0, 'late_minutes' => 0, 'auto_closed' => false];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'edited_at' => 'datetime',
            'auto_closed' => 'boolean',
            'break_seconds' => 'integer',
            'late_minutes' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function breaks(): HasMany
    {
        return $this->hasMany(WorkBreak::class, 'day_id')->orderBy('started_at');
    }

    public function edits(): HasMany
    {
        return $this->hasMany(WorkDayEdit::class, 'day_id')->orderByDesc('id');
    }
}
