<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Правка рабочего дня руководителем: кто, почему, что было и что стало. */
class WorkDayEdit extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['day_id', 'user_id', 'reason', 'before', 'after'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array'];
    }
}
