<?php

namespace App\Support;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\QueryException;

/**
 * Права доступа как в Битрикс24: у сотрудника одна роль, у роли — набор
 * прав по разделам. Уровень права — none (нет), own (свои), dept (отдела),
 * all (все); у прав-галочек только none и all.
 *
 * Владелец и администратор — системные роли, им можно всё. Настройки и
 * права правят только они: иначе роль могла бы выдать себе всё.
 *
 * Никакого состояния между запросами (Octane): роль берётся из связи
 * пользователя, а он у каждого запроса свой.
 */
class Access
{
    public const LEVELS = ['none' => 0, 'own' => 1, 'dept' => 2, 'all' => 3];

    private const SCOPE = ['none', 'own', 'dept', 'all'];

    private const FLAG = ['none', 'all'];

    /** Разделы и действия: подпись и допустимые уровни. Порядок — как в настройках. */
    public static function schema(): array
    {
        return [
            'feed' => ['title' => 'Лента', 'actions' => [
                'view' => ['title' => 'Видеть ленту (свои — адресованные мне, все — все записи)', 'levels' => ['none', 'own', 'all']],
                'post' => ['title' => 'Писать в ленту', 'levels' => self::FLAG],
                'announce' => ['title' => 'Публиковать объявления (важные сообщения)', 'levels' => self::FLAG],
                'all' => ['title' => 'Писать всем сотрудникам', 'levels' => self::FLAG],
                'moderate' => ['title' => 'Править и удалять чужие записи и комментарии', 'levels' => self::FLAG],
            ]],
            'groups' => ['title' => 'Группы и проекты', 'actions' => [
                'view' => ['title' => 'Видеть группы (свои — открытые и где участник, все — и скрытые)', 'levels' => ['none', 'own', 'all']],
                'create' => ['title' => 'Создавать группы и проекты', 'levels' => self::FLAG],
                'manage' => ['title' => 'Управлять всеми группами', 'levels' => self::FLAG],
            ]],
            'tasks' => ['title' => 'Задачи', 'actions' => [
                'view' => ['title' => 'Видеть задачи', 'levels' => self::SCOPE],
                'create' => ['title' => 'Ставить задачи', 'levels' => self::FLAG],
                'edit' => ['title' => 'Менять задачи', 'levels' => self::SCOPE],
                'delete' => ['title' => 'Удалять задачи', 'levels' => self::SCOPE],
            ]],
            'crm' => ['title' => 'Сделки и CRM', 'actions' => [
                'view' => ['title' => 'Видеть сделки', 'levels' => self::SCOPE],
                'create' => ['title' => 'Создавать сделки', 'levels' => self::FLAG],
                'edit' => ['title' => 'Менять сделки', 'levels' => self::SCOPE],
                'delete' => ['title' => 'Удалять сделки', 'levels' => self::SCOPE],
                'settings' => ['title' => 'Настраивать воронки, стадии и поля', 'levels' => self::FLAG],
                'robots' => ['title' => 'Настраивать роботов и триггеры', 'levels' => self::FLAG],
            ]],
            'documents' => ['title' => 'Документы и договоры', 'actions' => [
                'create' => ['title' => 'Создавать документы по сделкам и отправлять клиенту', 'levels' => self::FLAG],
                'register' => ['title' => 'Отправлять договоры на регистрацию', 'levels' => self::FLAG],
                'approve' => ['title' => 'Регистрировать договоры (юрист)', 'levels' => self::FLAG],
                'templates' => ['title' => 'Настраивать шаблоны, нумераторы и свои компании', 'levels' => self::FLAG],
            ]],
            'telephony' => ['title' => 'Телефония', 'actions' => [
                'view' => ['title' => 'Видеть звонки и записи разговоров', 'levels' => self::SCOPE],
                'call' => ['title' => 'Звонить из портала', 'levels' => self::FLAG],
                'settings' => ['title' => 'Настраивать телефонию: линии, внутренние номера', 'levels' => self::FLAG],
            ]],
            'staff' => ['title' => 'Сотрудники', 'actions' => [
                'view' => ['title' => 'Видеть список сотрудников и профили', 'levels' => self::FLAG],
                'edit' => ['title' => 'Менять чужие профили, должность и отдел', 'levels' => ['none', 'dept', 'all']],
            ]],
            'messenger' => ['title' => 'Мессенджер', 'actions' => [
                'chats' => ['title' => 'Создавать групповые чаты', 'levels' => self::FLAG],
                'general' => ['title' => 'Писать в общий чат', 'levels' => self::FLAG],
                'moderate' => ['title' => 'Удалять чужие сообщения, править и чистить чужие чаты', 'levels' => self::FLAG],
            ]],
            'openlines' => ['title' => 'Открытые линии', 'actions' => [
                'view' => ['title' => 'Видеть диалоги (свои — своих линий и свои)', 'levels' => ['none', 'own', 'all']],
                'answer' => ['title' => 'Отвечать посетителям, принимать и переводить диалоги', 'levels' => self::FLAG],
                'settings' => ['title' => 'Настраивать линии, очередь и виджет', 'levels' => self::FLAG],
            ]],
            'calendar' => ['title' => 'Календарь', 'actions' => [
                'view' => ['title' => 'Видеть личные календари коллег', 'levels' => self::SCOPE],
                'create' => ['title' => 'Создавать события и приглашать', 'levels' => self::FLAG],
                'edit' => ['title' => 'Менять и удалять события', 'levels' => self::SCOPE],
                'manage' => ['title' => 'Вести календари компании и отделов', 'levels' => self::FLAG],
            ]],
            'timeman' => ['title' => 'Рабочее время', 'actions' => [
                'use' => ['title' => 'Отмечать начало и конец рабочего дня', 'levels' => self::FLAG],
                'view' => ['title' => 'Видеть рабочие дни и отчёт', 'levels' => self::SCOPE],
                'edit' => ['title' => 'Править рабочие дни сотрудников (руководитель)', 'levels' => ['none', 'dept', 'all']],
            ]],
            'requests' => ['title' => 'Заявки', 'actions' => [
                'view' => ['title' => 'Видеть заявки (участники маршрута видят свои всегда)', 'levels' => self::SCOPE],
                'create' => ['title' => 'Подавать заявки', 'levels' => self::FLAG],
                'settings' => ['title' => 'Настраивать типы заявок и согласующих', 'levels' => self::FLAG],
            ]],
            'disk' => ['title' => 'Диск', 'actions' => [
                'use' => ['title' => 'Пользоваться Диском (личный диск, общий диск, диски отделов)', 'levels' => self::FLAG],
                'groups' => ['title' => 'Создавать диски групп', 'levels' => self::FLAG],
                'links' => ['title' => 'Давать внешние ссылки на файлы и папки', 'levels' => self::FLAG],
                'manage' => ['title' => 'Управлять общим диском, дисками отделов и групп', 'levels' => self::FLAG],
            ]],
            'processes' => ['title' => 'Бизнес-процессы', 'actions' => [
                'view' => ['title' => 'Видеть бизнес-процессы', 'levels' => self::FLAG],
                'start' => ['title' => 'Запускать бизнес-процессы', 'levels' => self::FLAG],
                'templates' => ['title' => 'Править шаблоны', 'levels' => self::FLAG],
            ]],
        ];
    }

    /** Набор «Сотрудник» по умолчанию: так портал и работал до ролей. */
    public static function defaults(): array
    {
        return [
            'feed' => ['view' => 'own', 'post' => 'all', 'announce' => 'all', 'all' => 'all', 'moderate' => 'none'],
            'groups' => ['view' => 'own', 'create' => 'all', 'manage' => 'none'],
            'tasks' => ['view' => 'own', 'create' => 'all', 'edit' => 'own', 'delete' => 'own'],
            'crm' => ['view' => 'all', 'create' => 'all', 'edit' => 'own', 'delete' => 'own', 'settings' => 'none', 'robots' => 'none'],
            'documents' => ['create' => 'all', 'register' => 'all', 'approve' => 'none', 'templates' => 'none'],
            'telephony' => ['view' => 'own', 'call' => 'all', 'settings' => 'none'],
            'staff' => ['view' => 'all', 'edit' => 'none'],
            'messenger' => ['chats' => 'all', 'general' => 'all', 'moderate' => 'none'],
            'requests' => ['view' => 'own', 'create' => 'all', 'settings' => 'none'],
            'openlines' => ['view' => 'own', 'answer' => 'all', 'settings' => 'none'],
            'processes' => ['view' => 'all', 'start' => 'all', 'templates' => 'none'],
            'calendar' => ['view' => 'dept', 'create' => 'all', 'edit' => 'own', 'manage' => 'none'],
            'timeman' => ['use' => 'all', 'view' => 'own', 'edit' => 'none'],
            'disk' => ['use' => 'all', 'groups' => 'all', 'links' => 'all', 'manage' => 'none'],
        ];
    }

    /** Всё по максимуму — для владельца и администратора. */
    public static function full(): array
    {
        return array_map(fn ($section) => array_map(fn ($action) => end($action['levels']), $section['actions']), self::schema());
    }

    /** Набор из формы: только известные разделы и уровни, остальное — «нет». */
    public static function normalize(array $input): array
    {
        $out = [];
        foreach (self::schema() as $section => $def) {
            foreach ($def['actions'] as $action => $one) {
                $value = $input[$section][$action] ?? 'none';
                $out[$section][$action] = in_array($value, $one['levels'], true) ? $value : 'none';
            }
        }

        return $out;
    }

    public static function isOwner(?User $user): bool
    {
        return $user?->role === 'owner';
    }

    /** Владелец или администратор: настройки, роли, учётки. */
    public static function isManager(?User $user): bool
    {
        return in_array($user?->role, ['owner', 'admin'], true);
    }

    /** Все права сотрудника — для приложения и проверок. */
    public static function map(User $user): array
    {
        if (self::isManager($user)) {
            return self::full();
        }
        try {
            $stored = $user->roleRecord?->permissions;
            if (! is_array($stored)) {
                /* Роли нет (удалили) — права «Сотрудника». */
                $stored = Role::query()->where('key', 'staff')->value('permissions');
                $stored = is_string($stored) ? json_decode($stored, true) : $stored;
            }
        } catch (QueryException) {
            /* Таблицы ролей ещё нет (код обновили, миграцию — нет): как раньше. */
            $stored = self::defaults();
        }

        return self::fill($stored);
    }

    /** Сохранённый набор, дополненный: новое право, которого в наборе ещё не было, — как у «Сотрудника». */
    public static function fill(mixed $stored): array
    {
        $stored = is_array($stored) ? $stored : [];
        $defaults = self::defaults();
        $out = [];
        foreach (self::schema() as $section => $def) {
            foreach ($def['actions'] as $action => $one) {
                $value = $stored[$section][$action] ?? $defaults[$section][$action] ?? 'none';
                $out[$section][$action] = in_array($value, $one['levels'], true) ? $value : 'none';
            }
        }

        return $out;
    }

    public static function level(?User $user, string $section, string $action): string
    {
        if (! $user || ! $user->is_active) {
            return 'none';
        }
        if (self::isManager($user)) {
            return 'all';
        }

        return self::map($user)[$section][$action] ?? 'none';
    }

    /** Есть ли право хоть на каком-то уровне. */
    public static function allows(?User $user, string $section, string $action, string $at = 'own'): bool
    {
        return self::LEVELS[self::level($user, $section, $action)] >= self::LEVELS[$at];
    }

    /** Коллеги по отделу, включая самого. Без отдела — только сам. */
    public static function colleagues(User $user): array
    {
        if (! $user->department_id) {
            return [$user->id];
        }

        return User::query()->where('department_id', $user->department_id)->pluck('id')->map(fn ($id) => (int) $id)->push($user->id)->unique()->values()->all();
    }
}
