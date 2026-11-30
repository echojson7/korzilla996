<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpenlineOperator extends Model
{
    protected $fillable = ['openline_id', 'user_id', 'sort'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
