<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Диск (см. App\Support\Disk, таблица disk_links). */
class DiskLink extends Model
{
    protected $table = 'disk_links';

    protected $guarded = ['id'];

    protected $casts = ['expires_at' => 'datetime'];

    protected $hidden = ['password'];
}
