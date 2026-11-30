<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Диск (см. App\Support\Disk, таблица disk_rights). */
class DiskRight extends Model
{
    protected $table = 'disk_rights';

    protected $guarded = ['id'];
}
