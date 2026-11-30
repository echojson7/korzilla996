<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Адресат записи ленты: all, user, dept, group. */
class FeedTarget extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];
}
