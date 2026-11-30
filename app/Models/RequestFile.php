<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Файл поля заявки: в storage/app/private/requests/{заявка}/ или ссылка на Битрикс24 (external_url). */
class RequestFile extends Model
{
    protected $fillable = ['request_id', 'field', 'user_id', 'name', 'path', 'size', 'mime', 'external_url'];
}
