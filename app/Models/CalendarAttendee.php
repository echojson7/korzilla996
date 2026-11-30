<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Участник события: host — организатор, accepted, declined, pending — ждёт ответа. */
class CalendarAttendee extends Model
{
    public const STATUSES = ['host' => 'Организатор', 'accepted' => 'Придёт', 'declined' => 'Отказался', 'pending' => 'Ждёт ответа'];

    public $timestamps = false;

    protected $fillable = ['event_id', 'user_id', 'status', 'answered_at'];

    protected function casts(): array
    {
        return ['answered_at' => 'datetime'];
    }
}
