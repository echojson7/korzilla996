<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Событие календаря. Время — UTC; «весь день» — даты (полночь UTC),
 * ends_at — последний день события. Повтор — rrule (App\Support\Calendar).
 */
class CalendarEvent extends Model
{
    protected $fillable = [
        'section_id', 'title', 'description', 'location', 'starts_at', 'ends_at', 'all_day', 'rrule', 'exdates', 'repeat_until',
        'private', 'importance', 'color', 'organizer_id', 'deal_id', 'lead_id', 'contact_id', 'company_id', 'external_id',
    ];

    protected $attributes = ['all_day' => false, 'private' => false, 'importance' => 'normal'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'repeat_until' => 'datetime',
            'all_day' => 'boolean',
            'private' => 'boolean',
            'rrule' => 'array',
            'exdates' => 'array',
        ];
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(CalendarSection::class, 'section_id');
    }

    public function attendees(): HasMany
    {
        return $this->hasMany(CalendarAttendee::class, 'event_id');
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(CrmDeal::class, 'deal_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(CrmLead::class, 'lead_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(CrmContact::class, 'contact_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(CrmCompany::class, 'company_id');
    }

    /** Организатор и все приглашённые. */
    public function peopleIds(): array
    {
        return $this->attendees->pluck('user_id')->push($this->organizer_id)->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
