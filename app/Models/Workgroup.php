<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Группа или проект (см. App\Support\Groups). */
class Workgroup extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_open' => 'boolean', 'is_visible' => 'boolean', 'is_project' => 'boolean', 'is_archived' => 'boolean',
            'date_start' => 'date', 'date_finish' => 'date', 'activity_at' => 'datetime',
        ];
    }

    public function members(): HasMany
    {
        return $this->hasMany(WorkgroupMember::class, 'group_id');
    }
}
