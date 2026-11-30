<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Запись истории заявки. */
class RequestEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['request_id', 'user_id', 'action', 'comment', 'data', 'created_at'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
