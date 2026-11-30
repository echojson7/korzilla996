<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Календарь: личный (type user, owner_id — сотрудник), компании (company)
 * или отдела (dept, owner_id — отдел). У сотрудника личный «Мой календарь»
 * заводится сам при первом обращении (App\Support\Calendar::personal).
 */
class CalendarSection extends Model
{
    public const TYPES = ['user' => 'Личный', 'company' => 'Компании', 'dept' => 'Отдела'];

    protected $fillable = ['type', 'owner_id', 'title', 'color', 'created_by', 'external_id'];

    public function events(): HasMany
    {
        return $this->hasMany(CalendarEvent::class, 'section_id');
    }
}
