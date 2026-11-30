<?php

/*
 * Настройки портала, которых нет у Laravel.
 *
 * timezone — часовой пояс компании: в нём считаются повторы событий
 * календаря («каждый понедельник»), рабочие дни и опоздания. База и API —
 * в UTC, браузер показывает в своём поясе.
 *
 * timeman — учёт рабочего времени: начало дня по графику, сколько часов
 * в норме, через сколько минут после начала считается опоздание.
 */
return [
    /* Название в меню, на входе и в заголовке вкладки. */
    'name' => env('PORTAL_NAME', 'Korzilla CRM'),

    /* Почта: enabled и encryption (ssl | tls | none) задаются в «Настройках»;
       пока их там нет, работает MAIL_* из .env. */
    'mail' => [
        'enabled' => null,
        'encryption' => null,
    ],

    'timezone' => env('PORTAL_TIMEZONE', 'Europe/Moscow'),

    'timeman' => [
        'start' => env('TIMEMAN_START', '09:00'),
        'hours' => (float) env('TIMEMAN_HOURS', 8),
        'late_after' => (int) env('TIMEMAN_LATE_AFTER', 0),
    ],
];
