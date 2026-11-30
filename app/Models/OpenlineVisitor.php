<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Посетитель сайта: узнаём по токену виджета (localStorage) или по чату Telegram. */
class OpenlineVisitor extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['utm' => 'array', 'last_seen_at' => 'datetime'];
    }

    public function label(): string
    {
        return $this->name ?: ($this->phone ?: ($this->email ?: 'Посетитель №'.$this->id));
    }
}
