<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Диск (см. App\Support\Disk, таблица disk_storages). */
class DiskStorage extends Model
{
    protected $table = 'disk_storages';

    protected $guarded = ['id'];
}
