<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Диск (см. App\Support\Disk, таблица disk_versions). */
class DiskVersion extends Model
{
    protected $table = 'disk_versions';

    protected $guarded = ['id'];
}
