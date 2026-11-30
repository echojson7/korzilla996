<?php

namespace App\Support\Telephony;

use App\Models\Call;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Драйвер провайдера телефонии: проверяет и разбирает его вебхук и звонит
 * по его API. Новый провайдер — класс в Drivers/ и строка в Telephony::DRIVERS.
 */
interface Driver
{
    /** Подпись в настройках. */
    public function title(): string;

    /** Ключи провайдера в .env заданы — звонить можно. */
    public function ready(): bool;

    /** Запрос действительно от АТС (секрет или подпись). */
    public function verify(Request $request): bool;

    /** @return CallEvent[] */
    public function parse(Request $request): array;

    /**
     * Позвонить: сначала сотруднику (его внутренний номер), после ответа —
     * клиенту. Ошибку для людей — RuntimeException с понятным текстом.
     *
     * @return array{id?: string}
     */
    public function call(User $user, string $phone, ?string $line = null): array;

    /** Ссылка на запись разговора (если её нужно запрашивать у провайдера). */
    public function record(Call $call): ?string;
}
