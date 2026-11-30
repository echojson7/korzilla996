<?php

/*
 * Телефония портала. Секреты — только здесь, из .env (в базе не храним):
 *   TELEPHONY_WEBHOOK_SECRET — общий секрет вебхука событий АТС
 *     (/index.php/api/telephony/hook/{драйвер}); без него вебхук закрыт;
 *   TELEPHONY_RT_CLIENT_ID, TELEPHONY_RT_SIGN_KEY — ключи API
 *     «Виртуальной АТС» Ростелекома (раздел «Интеграция» в личном кабинете ВАТС);
 *   TELEPHONY_GENERIC_CALL_URL — адрес своей АТС (Asterisk и т. п.) для
 *     звонка из портала драйвером generic, запрос подписан тем же секретом.
 * Выбор драйвера, автосоздание лидов и прочее без секретов — в «Настройках»
 * портала (вкладка «Телефония», App\Support\Settings), .env — значения по умолчанию.
 */
return [
    'driver' => env('TELEPHONY_DRIVER', 'none'),
    'auto_lead' => (bool) env('TELEPHONY_AUTO_LEAD', false),
    'missed_task' => (bool) env('TELEPHONY_MISSED_TASK', false),
    'webhook_secret' => env('TELEPHONY_WEBHOOK_SECRET'),

    'rostelecom' => [
        'api_url' => env('TELEPHONY_RT_API_URL', 'https://api.cloudpbx.rt.ru'),
        'client_id' => env('TELEPHONY_RT_CLIENT_ID'),
        'sign_key' => env('TELEPHONY_RT_SIGN_KEY'),
    ],

    'generic' => [
        'call_url' => env('TELEPHONY_GENERIC_CALL_URL'),
    ],
];
