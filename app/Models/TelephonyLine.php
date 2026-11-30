<?php

namespace App\Models;

use App\Support\Telephony\Phone;
use Illuminate\Database\Eloquent\Model;

/** Линия (номер) компании в телефонии портала. */
class TelephonyLine extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /** Линия по номеру из события АТС: по цифрам или по ключу как есть (reg51478). */
    public static function byNumber(?string $number): ?self
    {
        $number = trim((string) $number);
        if ($number === '') {
            return null;
        }
        $digits = Phone::normalize($number);
        foreach (self::query()->get() as $line) {
            if ($line->number === $number || $line->external_id === $number || ($digits && Phone::normalize($line->number) === $digits)) {
                return $line;
            }
        }

        return null;
    }
}
