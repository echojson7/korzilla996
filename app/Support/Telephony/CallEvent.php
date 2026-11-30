<?php

namespace App\Support\Telephony;

use Carbon\CarbonImmutable;

/**
 * Событие звонка от АТС, уже переведённое драйвером в общий вид.
 * kind: start — звонок начался (звонит), answer — сняли трубку,
 * end — закончился, record — готова запись.
 */
class CallEvent
{
    public function __construct(
        public string $kind,
        public string $externalId,
        public ?string $direction = null, // in | out
        public ?string $phone = null,     // номер клиента
        public ?string $line = null,      // номер (линия) компании
        public ?string $ext = null,       // внутренний номер сотрудника
        public ?CarbonImmutable $at = null,
        public ?int $duration = null,     // секунды разговора
        public ?string $status = null,    // answered | missed — если АТС сказала сама
        public ?string $recordUrl = null,
        public ?string $recordId = null,
        public ?string $reason = null,
    ) {}
}
