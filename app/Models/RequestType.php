<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Тип заявки (отпуск, командировка…): поля формы, маршрут согласования
 * и «роли» маршрута — кто директор, кто бухгалтер (App\Support\Requests).
 */
class RequestType extends Model
{
    protected $fillable = ['key', 'title', 'description', 'icon', 'sort', 'is_active', 'fields', 'route', 'roles', 'title_template', 'bitrix_iblock_id'];

    protected function casts(): array
    {
        return ['fields' => 'array', 'route' => 'array', 'roles' => 'array', 'is_active' => 'boolean'];
    }
}
