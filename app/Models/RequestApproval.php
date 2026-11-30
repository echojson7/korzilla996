<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Участник шага и его решение: approved, rejected, done; null — ещё не решил. */
class RequestApproval extends Model
{
    protected $fillable = ['request_id', 'step_id', 'user_id', 'decision', 'comment', 'decided_at'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }
}
