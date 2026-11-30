<?php

namespace App\Support\Bitrix;

use App\Models\TelephonyLine;
use App\Models\User;

/**
 * Линии и внутренние номера из телефонии Битрикс24 (Voximplant):
 * voximplant.line.get — номера и SIP-подключения, voximplant.sip.get —
 * сервер подключения (по нему — провайдер), UF_PHONE_INNER сотрудников —
 * их внутренние номера. Пароли SIP не берём. Повтор обновляет, не плодит.
 */
class ImportTelephony
{
    public static function run(Client $client): array
    {
        $report = ['lines' => 0, 'exts' => 0];
        $sips = [];
        foreach ((array) ($client->call('voximplant.sip.get')['result'] ?? []) as $sip) {
            $sips['reg'.($sip['REG_ID'] ?? '')] = $sip;
        }
        foreach ((array) ($client->call('voximplant.line.get')['result'] ?? []) as $key => $title) {
            $key = (string) $key;
            $title = trim((string) $title);
            $sip = $sips[$key] ?? null;
            $server = strtolower((string) ($sip['SERVER'] ?? ''));
            $provider = str_ends_with($server, '.rt.ru') ? 'rostelecom' : null;
            $digits = preg_replace('/\D/', '', $sip ? $title : $key);
            /* Номер линии: цифры, если это похоже на номер, иначе подпись как есть — поправят в настройках. */
            $number = strlen($digits) >= 10 ? $digits : ($sip ? $title : $key);
            $line = TelephonyLine::query()->where('external_id', $key)->first()
                ?? TelephonyLine::query()->where('number', $number)->first()
                ?? new TelephonyLine(['active' => true]);
            $line->fill([
                'number' => $number,
                'title' => $sip ? $title.' ('.($provider === 'rostelecom' ? 'Ростелеком' : (str_contains($server, 'beeline') ? 'Билайн' : $server)).')' : $title.' (номер Битрикс24)',
                'provider' => $line->provider ?? $provider,
                'external_id' => $key,
            ])->save();
            $report['lines']++;
        }
        foreach ($client->each('user.get', ['FILTER' => ['ACTIVE' => true], 'SELECT' => ['ID', 'UF_PHONE_INNER']]) as $row) {
            $ext = trim((string) ($row['UF_PHONE_INNER'] ?? ''));
            if ($ext !== '' && preg_match('/^[0-9*#+]{1,20}$/', $ext)) {
                $report['exts'] += User::query()->where('bitrix_id', (int) $row['ID'])->whereNull('phone_ext')->update(['phone_ext' => $ext]);
            }
        }

        return $report;
    }
}
