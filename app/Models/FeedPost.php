<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Запись живой ленты (см. App\Support\Feed). */
class FeedPost extends Model
{
    public const TYPES = ['message', 'announcement', 'thanks', 'poll'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['to_all' => 'boolean', 'poll_multiple' => 'boolean', 'important_until' => 'datetime', 'edited_at' => 'datetime', 'activity_at' => 'datetime'];
    }

    public function targets(): HasMany
    {
        return $this->hasMany(FeedTarget::class, 'post_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(FeedComment::class, 'post_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(FeedFile::class, 'post_id');
    }
}
