<?php

namespace App\Support\Telephony;

use App\Support\Telephony\Drivers\GenericDriver;
use App\Support\Telephony\Drivers\RostelecomDriver;

/** Драйверы провайдеров телефонии (App\Support\Telephony\Driver). */
class Telephony
{
    public const DRIVERS = [
        'rostelecom' => RostelecomDriver::class,
        'generic' => GenericDriver::class,
    ];

    public static function driver(?string $name): ?Driver
    {
        $class = self::DRIVERS[(string) $name] ?? null;

        return $class ? new $class : null;
    }

    /** Драйвер для звонков из портала (выбран в настройках). */
    public static function current(): ?Driver
    {
        return self::driver((string) config('telephony.driver'));
    }
}
