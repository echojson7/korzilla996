<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Файл записи или комментария ленты; path пустой — ещё в Битрикс24 (remote_id). */
class FeedFile extends Model
{
    protected $guarded = ['id'];
}
