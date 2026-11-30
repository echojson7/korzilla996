<?php

namespace App\Support\Requests;

use Illuminate\Support\Facades\DB;

/**
 * Типы заявок по умолчанию — из процессов Битрикс24 (списки
 * bitrix_processes и их шаблоны БП, выгрузка bitrix24-export):
 *
 *   iblock 20 «Заявление на отпуск»       — БП 24
 *   iblock 22 «Заявление на командировку» — БП 26
 *   iblock 14 «Выдача наличных»           — БП 18
 *   iblock 18 «Счет на оплату»            — БП 22
 *   iblock 16 «Исходящие документы»       — БП 20
 *
 * Поля — свойства списков (bitrix — код свойства), маршрут — шаги
 * утверждения из шаблонов: цикл «руководитель → … → директор»
 * (GetUserActivity boss + константа Manager), ознакомление и оформление
 * бухгалтером (ReviewActivity), запросы данных (RequestInformationActivity).
 * Роли маршрута — константы шаблонов (Manager, Bookkeeper, BookkeeperPay):
 * кто в них — по Битриксу (users.bitrix_id), потом правится в настройках.
 *
 * Сид идемпотентный: есть тип с таким ключом — не трогает.
 */
class Catalog
{
    public static function types(): array
    {
        $manager = ['title' => 'Кто утверждает', 'hint' => 'Директор или заместитель: на нём заканчивается согласование', 'bitrix' => [6]];
        $bookkeeper = ['title' => 'Кто оформляет', 'hint' => 'Бухгалтер или главный бухгалтер', 'bitrix' => [690]];

        return [
            [
                'key' => 'vacation', 'title' => 'Отпуск', 'icon' => 'palmtree', 'sort' => 10, 'bitrix_iblock_id' => 20,
                'description' => 'Заявление на отпуск: согласует руководитель, оформляет бухгалтерия (приказ и отпускные).',
                'title_template' => '{author} — отпуск с {date_from} по {date_to}',
                'fields' => [
                    ['key' => 'date_from', 'label' => 'Дата начала', 'type' => 'date', 'required' => true, 'bitrix' => 'FROM'],
                    ['key' => 'date_to', 'label' => 'Дата окончания', 'type' => 'date', 'required' => true, 'after' => 'date_from', 'bitrix' => 'TO'],
                    ['key' => 'comment', 'label' => 'Комментарий', 'type' => 'text', 'wide' => true, 'bitrix' => 'PREVIEW_TEXT'],
                ],
                'route' => [
                    ['title' => 'Утверждение руководством', 'kind' => 'approve', 'who' => ['type' => 'chain', 'role' => 'manager']],
                    ['title' => 'Оформить отпуск: приказ и отпускные', 'kind' => 'review', 'who' => ['type' => 'role', 'role' => 'bookkeeper']],
                ],
                'roles' => ['manager' => $manager, 'bookkeeper' => $bookkeeper],
            ],
            [
                'key' => 'trip', 'title' => 'Командировка', 'icon' => 'plane', 'sort' => 20, 'bitrix_iblock_id' => 22,
                'description' => 'Заявление на командировку: согласование руководством, бухгалтерия, отчётные документы после поездки.',
                'title_template' => '{author} — командировка с {date_from} по {date_to}[, {place}]',
                'fields' => [
                    ['key' => 'place', 'label' => 'Куда', 'type' => 'string', 'required' => true, 'bitrix' => 'WHERE'],
                    ['key' => 'date_from', 'label' => 'Дата начала', 'type' => 'date', 'required' => true, 'bitrix' => 'FROM'],
                    ['key' => 'date_to', 'label' => 'Дата окончания', 'type' => 'date', 'required' => true, 'after' => 'date_from', 'bitrix' => 'TO'],
                    ['key' => 'purpose', 'label' => 'Цель поездки', 'type' => 'text', 'required' => true, 'wide' => true, 'bitrix' => 'PREVIEW_TEXT'],
                    ['key' => 'documents', 'label' => 'Отчётные документы', 'type' => 'file', 'required' => true, 'step' => true, 'bitrix' => 'DOCUMENTS'],
                ],
                'route' => [
                    ['title' => 'Утверждение руководством', 'kind' => 'approve', 'who' => ['type' => 'chain', 'role' => 'manager']],
                    ['title' => 'Бухгалтерия: ознакомиться с командировкой', 'kind' => 'review', 'who' => ['type' => 'role', 'role' => 'bookkeeper']],
                    ['title' => 'Предоставить отчётные документы', 'kind' => 'info', 'who' => ['type' => 'author'], 'fields' => ['documents'], 'note' => 'В течение трёх дней после окончания командировки'],
                    ['title' => 'Проверка отчётных документов', 'kind' => 'approve', 'who' => ['type' => 'role', 'role' => 'bookkeeper'], 'on_reject' => 'back'],
                ],
                'roles' => ['manager' => $manager, 'bookkeeper' => $bookkeeper],
            ],
            [
                'key' => 'cash', 'title' => 'Выдача наличных', 'icon' => 'banknote', 'sort' => 30, 'bitrix_iblock_id' => 14,
                'description' => 'Деньги под отчёт: утверждает директор, выдаёт бухгалтерия, после — отчёт о расходах.',
                'title_template' => '{author} — наличные {amount}',
                'fields' => [
                    ['key' => 'amount', 'label' => 'Необходимая сумма', 'type' => 'money', 'required' => true, 'bitrix' => 'SUM'],
                    ['key' => 'need_date', 'label' => 'Дата, на которую нужны деньги', 'type' => 'date', 'bitrix' => 'DATE'],
                    ['key' => 'purpose', 'label' => 'Содержание заявки', 'type' => 'text', 'required' => true, 'wide' => true, 'bitrix' => 'PREVIEW_TEXT'],
                    ['key' => 'report', 'label' => 'Отчёт', 'type' => 'text', 'required' => true, 'step' => true, 'wide' => true, 'bitrix' => 'DETAIL_TEXT'],
                ],
                'route' => [
                    ['title' => 'Утверждение выдачи', 'kind' => 'approve', 'who' => ['type' => 'role', 'role' => 'manager']],
                    ['title' => 'Выдать наличные', 'kind' => 'review', 'who' => ['type' => 'role', 'role' => 'bookkeeper']],
                    ['title' => 'Отчёт о расходах', 'kind' => 'info', 'who' => ['type' => 'author'], 'fields' => ['report']],
                    ['title' => 'Принять отчёт', 'kind' => 'approve', 'who' => ['type' => 'role', 'role' => 'bookkeeper'], 'on_reject' => 'back'],
                ],
                'roles' => ['manager' => $manager, 'bookkeeper' => $bookkeeper],
            ],
            [
                'key' => 'invoice', 'title' => 'Счёт на оплату', 'icon' => 'receipt', 'sort' => 40, 'bitrix_iblock_id' => 18,
                'description' => 'Входящий счёт: утверждение руководством, подтверждение и оплата бухгалтерией, сбор закрывающих документов.',
                'title_template' => 'Счёт[ №{number}] «{subject}» — {amount}[ {currency}]',
                'fields' => [
                    ['key' => 'subject', 'label' => 'За что платим', 'type' => 'string', 'required' => true, 'wide' => true, 'bitrix' => 'NAME'],
                    ['key' => 'number', 'label' => 'Номер счёта', 'type' => 'string', 'bitrix' => 'NUMBER'],
                    ['key' => 'invoice_date', 'label' => 'Дата счёта', 'type' => 'date', 'bitrix' => 'DATE'],
                    ['key' => 'amount', 'label' => 'Сумма', 'type' => 'number', 'required' => true, 'bitrix' => 'SUM'],
                    ['key' => 'currency', 'label' => 'Валюта', 'type' => 'select', 'default' => 'RUB', 'bitrix' => 'CURRENCY', 'options' => [
                        ['value' => 'RUB', 'label' => '₽', 'bitrix' => '54'], ['value' => 'USD', 'label' => '$', 'bitrix' => '56'],
                        ['value' => 'EUR', 'label' => '€', 'bitrix' => '58'], ['value' => 'UAH', 'label' => '₴', 'bitrix' => '60'],
                    ]],
                    ['key' => 'file', 'label' => 'Копия счёта (файл)', 'type' => 'file', 'required' => true, 'wide' => true, 'bitrix' => 'FILE'],
                    ['key' => 'pay_date', 'label' => 'Дата оплаты', 'type' => 'date', 'required' => true, 'step' => true, 'bitrix' => 'DATE_PAY'],
                    ['key' => 'pay_number', 'label' => 'Номер п/п', 'type' => 'string', 'required' => true, 'step' => true, 'bitrix' => 'NUMBER_PP'],
                    ['key' => 'docs', 'label' => 'Закрывающие документы', 'type' => 'file', 'step' => true, 'bitrix' => 'DOCS'],
                ],
                'route' => [
                    ['title' => 'Утверждение руководством', 'kind' => 'approve', 'who' => ['type' => 'chain', 'role' => 'manager']],
                    ['title' => 'Подтвердить оплату', 'kind' => 'approve', 'mode' => 'all', 'who' => ['type' => 'role', 'role' => 'payer']],
                    ['title' => 'Оплатить счёт', 'kind' => 'info', 'who' => ['type' => 'role', 'role' => 'payer'], 'fields' => ['pay_date', 'pay_number']],
                    ['title' => 'Собрать закрывающие документы', 'kind' => 'info', 'who' => ['type' => 'author'], 'fields' => ['docs'], 'note' => 'Акт, накладная, оригинал счёта — в бухгалтерию в течение 5 дней после оплаты'],
                    ['title' => 'Получение документов', 'kind' => 'approve', 'who' => ['type' => 'role', 'role' => 'payer'], 'on_reject' => 'back'],
                ],
                'roles' => ['manager' => $manager, 'payer' => ['title' => 'Кто оплачивает', 'hint' => 'Бухгалтер или заместитель', 'bitrix' => [690]]],
            ],
            [
                'key' => 'outgoing', 'title' => 'Исходящий документ', 'icon' => 'file-output', 'sort' => 50, 'bitrix_iblock_id' => 16,
                'description' => 'Исходящий документ: ответственный за реестр присваивает номер, автору приходит уведомление.',
                'title_template' => 'Исходящий документ[ №{number}] от {doc_date}',
                'fields' => [
                    ['key' => 'doc_date', 'label' => 'Дата документа', 'type' => 'date', 'required' => true, 'bitrix' => 'DATE'],
                    ['key' => 'about', 'label' => 'О документе', 'type' => 'text', 'wide' => true, 'bitrix' => 'PREVIEW_TEXT'],
                    ['key' => 'file', 'label' => 'Файл', 'type' => 'file', 'wide' => true, 'bitrix' => 'FILE'],
                    ['key' => 'number', 'label' => 'Номер по реестру', 'type' => 'string', 'required' => true, 'step' => true, 'bitrix' => 'NUM'],
                ],
                'route' => [
                    ['title' => 'Зафиксировать в реестре', 'kind' => 'info', 'who' => ['type' => 'role', 'role' => 'registrar'], 'fields' => ['number']],
                ],
                'roles' => ['registrar' => ['title' => 'Кто фиксирует', 'hint' => 'Ведёт реестр исходящих документов', 'bitrix' => [6]]],
            ],
        ];
    }

    /** Завести недостающие типы; роли — по Битриксу, если такие сотрудники перенесены. */
    public static function seed(): int
    {
        $made = 0;
        $now = now();
        foreach (self::types() as $type) {
            if (DB::table('request_types')->where('key', $type['key'])->exists()) {
                continue;
            }
            $roles = [];
            foreach ($type['roles'] as $key => $role) {
                $users = DB::table('users')->whereIn('bitrix_id', $role['bitrix'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all();
                unset($role['bitrix']);
                $roles[$key] = $role + ['users' => $users];
            }
            DB::table('request_types')->insert([
                'key' => $type['key'], 'title' => $type['title'], 'description' => $type['description'], 'icon' => $type['icon'],
                'sort' => $type['sort'], 'is_active' => true, 'fields' => json_encode($type['fields'], JSON_UNESCAPED_UNICODE),
                'route' => json_encode($type['route'], JSON_UNESCAPED_UNICODE), 'roles' => json_encode($roles, JSON_UNESCAPED_UNICODE),
                'title_template' => $type['title_template'], 'bitrix_iblock_id' => $type['bitrix_iblock_id'],
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $made++;
        }

        return $made;
    }
}
