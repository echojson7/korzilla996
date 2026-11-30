<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FeedComment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['edited_at' => 'datetime'];
    }

    public function files(): HasMany
    {
        return $this->hasMany(FeedFile::class, 'comment_id');
    }
}
