<?php

use App\Models\Role;
use App\Models\User;
use App\Support\Realtime;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

/*
 * Учётки сотрудников заводят владелец и администраторы — в настройках
 * портала или здесь, в консоли. Формы регистрации у портала нет, иначе он
 * стоял бы с открытой дверью до первого вошедшего.
 */
Artisan::command('staff:create {email} {name} {--role=staff : owner, admin, staff или ключ своей роли} {--position=} {--department=}', function () {
    $email = mb_strtolower(trim($this->argument('email')));
    $role = $this->option('role');
    if (! isset(User::ROLES[$role]) && ! Role::query()->where('key', $role)->exists()) {
        $this->error('Роль — owner, admin, staff или ключ своей роли из настроек.');

        return 1;
    }
    if (User::query()->where('email', $email)->exists()) {
        $this->error("Учётка {$email} уже есть. Новый пароль — staff:password {$email}.");

        return 1;
    }
    $password = Str::password(16, symbols: false);
    User::query()->create([
        'email' => $email,
        'name' => $this->argument('name'),
        'role' => $role,
        'position' => $this->option('position'),
        'department' => $this->option('department'),
        'password' => $password,
    ]);
    $this->info("Учётка заведена: {$email}");
    $this->line("Пароль: {$password}");
})->purpose('Завести учётку сотрудника портала');

Artisan::command('staff:password {email}', function () {
    $user = User::query()->where('email', mb_strtolower(trim($this->argument('email'))))->first();
    if (! $user) {
        $this->error('Такой учётки нет.');

        return 1;
    }
    $password = Str::password(16, symbols: false);
    $user->update(['password' => $password]);
    $this->info("Новый пароль для {$user->email}: {$password}");
})->purpose('Выдать сотруднику новый пароль');

Artisan::command('staff:disable {email}', function () {
    /* Через модель, не одним UPDATE: так учётка выбывает и из общего чата. */
    $user = User::query()->where('email', mb_strtolower(trim($this->argument('email'))))->first();
    $user?->update(['is_active' => false]);
    $this->info($user ? 'Учётка выключена.' : 'Такой учётки нет.');
})->purpose('Выключить учётку сотрудника');

/*
 * Планировщик. На стенде его раз в минуту запускает таймер systemd --user
 * korzilla996-schedule (deploy/systemd/), команда — artisan schedule:run.
 * Сюда же дальше — напоминания о сроках задач, дни рождения и прочее «по времени».
 */
Artisan::command('realtime:prune', function () {
    $this->info('Убрано событий: '.Realtime::prune());
})->purpose('Убрать журнал real-time старше трёх суток');

Schedule::command('realtime:prune')->hourly()->withoutOverlapping();

/* Отложенные роботы CRM (App\Support\Robots\Automation): созревшие — пачкой. */
Artisan::command('crm:robots {--limit=200}', function () {
    $n = \App\Support\Robots\Automation::runDue((int) $this->option('limit'));
    if ($n) {
        $this->info('Выполнено роботов: '.$n);
    }
})->purpose('Выполнить отложенных роботов CRM, срок которых пришёл');

Schedule::command('crm:robots')->everyMinute()->withoutOverlapping(10);

/* Журнал запусков роботов — 90 дней. */
Schedule::call(fn () => \App\Models\CrmRobotRun::query()->whereNotIn('status', ['pending', 'running'])->where('updated_at', '<', now()->subDays(90))->delete())
    ->name('crm:robot-runs-prune')->daily()->withoutOverlapping();

/*
 * Запись в канал «Changelog» мессенджера: Markdown из файла (или «-» —
 * со стандартного ввода). Автор — сам портал, без сотрудника.
 */
Artisan::command('changelog:post {file : путь к .md или «-» для stdin} {--at= : время записи, например «2026-11-26 10:05» (по умолчанию — сейчас)} {--media=* : картинка или видео к записи (PNG, JPEG, WebP, GIF, MP4, WebM); первая — обложка}', function () {
    $file = $this->argument('file');
    $body = trim($file === '-' ? stream_get_contents(STDIN) : (is_file($file) ? file_get_contents($file) : ''));
    if ($body === '') {
        $this->error('Пустая запись: нужен непустой Markdown-файл.');

        return 1;
    }
    if (mb_strlen($body) > 10000) {
        $this->error('Слишком длинно: до 10 000 знаков.');

        return 1;
    }
    \App\Support\GeneralChat::sync();
    $chat = \App\Support\GeneralChat::chat(\App\Support\GeneralChat::CHANGELOG);
    $media = $this->option('media');
    foreach ($media as $path) {
        if (! is_file($path)) {
            $this->error("Нет файла: {$path}");

            return 1;
        }
    }
    $message = $chat->messages()->create(['user_id' => null, 'kind' => 'text', 'body' => $body]);
    foreach ($media as $path) {
        $mime = mime_content_type($path) ?: 'application/octet-stream';
        $size = str_starts_with($mime, 'image/') ? @getimagesize($path) : false;
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION) ?: 'bin');
        $stored = 'messenger/'.$chat->id.'/'.\Illuminate\Support\Str::random(40).'.'.$ext;
        \Illuminate\Support\Facades\Storage::disk('local')->put($stored, file_get_contents($path));
        $message->files()->create(['name' => basename($path), 'path' => $stored, 'mime' => $mime, 'size' => filesize($path), 'width' => $size ? $size[0] : null, 'height' => $size ? $size[1] : null]);
    }
    if ($this->option('at')) {
        $at = \Illuminate\Support\Carbon::parse($this->option('at'));
        $message->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
    }
    $chat->update(['last_message_at' => $chat->messages()->max('created_at')]);
    $payload = app(\App\Http\Controllers\MessengerController::class)->message($message->load(['files', 'reactions', 'replyTo']));
    $ids = $chat->members()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    \App\Support\Realtime::emit($ids, 'message', ['chatId' => $chat->id, 'message' => $payload, 'new' => true]);
    $this->info("Опубликовано в Changelog: сообщение #{$message->id}");
})->purpose('Опубликовать запись в канал Changelog');

/* Убрать все записи портала из Changelog (например, чтобы переложить их заново). */
Artisan::command('changelog:clear {--force : без вопроса}', function () {
    $chat = \App\Support\GeneralChat::chat(\App\Support\GeneralChat::CHANGELOG);
    $query = $chat->messages()->withTrashed()->whereNull('user_id')->where('kind', 'text');
    $count = (clone $query)->count();
    if (! $count || (! $this->option('force') && ! $this->confirm("Удалить записей: {$count}?"))) {
        $this->info('Ничего не удалено.');

        return 0;
    }
    /* Вместе со строками — и сами файлы, иначе они остаются в storage. */
    $query->with('files')->get()->each(function ($message) {
        \Illuminate\Support\Facades\Storage::disk('local')->delete($message->files->pluck('path')->all());
        $message->forceDelete();
    });
    $chat->members()->update(['last_read_id' => 0]);
    $chat->update(['last_message_at' => $chat->messages()->max('created_at')]);
    \App\Support\Realtime::emit($chat->members()->pluck('user_id')->map(fn ($id) => (int) $id)->all(), 'chat', ['chatId' => $chat->id]);
    $this->info("Удалено записей: {$count}");
})->purpose('Удалить записи портала из канала Changelog');

/* Чаты задач, у которых задачи больше нет (остались от удалённых до исправления). */
Artisan::command('chats:prune-orphans {--force : удалить, без этого только показать}', function () {
    $orphans = \App\Models\Chat::query()->where('entity', 'like', 'task:%')->get()
        ->reject(fn ($chat) => \App\Models\Task::query()->whereKey((int) substr($chat->entity, 5))->exists());
    foreach ($orphans as $chat) {
        $this->line("#{$chat->id} {$chat->entity} «{$chat->title}», сообщений: ".$chat->messages()->withTrashed()->count());
    }
    if (! $this->option('force') || $orphans->isEmpty()) {
        $this->info('Найдено: '.$orphans->count().($orphans->isEmpty() ? '' : '. Удалить — с --force'));

        return 0;
    }
    $orphans->each->drop();
    $this->info('Удалено чатов: '.$orphans->count());
})->purpose('Показать или удалить чаты задач без задачи');

/* Личные чаты «… теперь в команде» между всеми сотрудниками — задним числом, без дублей. */
Artisan::command('staff:greet-all', function () {
    $this->info('Заведено личных чатов: '.\App\Support\GeneralChat::greetAll());
})->purpose('Завести недостающие личные чаты между сотрудниками («… теперь в команде»)');

/* Настройки CRM из Битрикс24: воронки, стадии, поля сделок (см. App\Support\BitrixImport). */
Artisan::command('crm:import-bitrix {--dir= : папка с deal-stages.json и deal-fields.json (по умолчанию database/bitrix24)}', function () {
    $dir = rtrim($this->option('dir') ?: database_path('bitrix24'), '/');
    $read = function (string $name) use ($dir) {
        $path = "{$dir}/{$name}";
        if (! is_file($path)) {
            throw new RuntimeException("Нет файла {$path}");
        }

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    };
    $report = (new App\Support\BitrixImport)->run($read('deal-stages.json'), $read('deal-fields.json'));
    $this->info("Воронок: +{$report['pipelines']}, стадий: +{$report['stages']}, полей: +{$report['fields']}.");
    if ($report['skipped']) {
        $this->line('Не перенесены (привязки к CRM, товары, бронь — этап 2): '.implode('; ', $report['skipped']));
    }
    App\Support\Realtime::changed('crm', App\Support\DealAccess::everyone());
})->purpose('Перенести воронки, стадии и поля сделок из выгрузки Битрикс24');

/* Сотрудники и отделы из Битрикс24 по вебхуку: новые — выключенными (см. App\Support\Bitrix\ImportUsers). */
Artisan::command('bitrix:users {--no-photos : без фото} {--dry : только посчитать, ничего не записывать}', function () {
    $report = (new App\Support\Bitrix\ImportUsers(App\Support\Bitrix\Client::fromConfig(), ! $this->option('no-photos'), (bool) $this->option('dry')))->run();
    $this->info(($this->option('dry') ? 'Пробно. ' : '')."Отделов новых: {$report['departments']}. Сотрудников заведено выключенными: {$report['created']}, найдено по почте: {$report['linked']}, дописано полей у прежних: {$report['updated']}, фото: {$report['photos']}, пропущено без имени и почты: {$report['skipped']}.");
})->purpose('Перенести сотрудников и отделы из Битрикс24 (новые учётки выключены)');


/* Компании, контакты и сделки из Битрикс24 по вебхуку (см. App\Support\Bitrix\ImportCrm). Сначала bitrix:users и crm:import-bitrix. */
Artisan::command('bitrix:crm {--only=* : companies, contacts, deals, deal_contacts, leads, products (по умолчанию компании, контакты, сделки)} {--leads=all : all — все лиды, year — рабочие и провалы за год, work — рабочие} {--update : переписать уже перенесённые из Битрикса}', function () {
    ini_set('memory_limit', '512M');
    Illuminate\Support\Facades\DB::disableQueryLog();
    $webhook = (string) config('services.bitrix24.webhook');
    $parts = parse_url($webhook);
    $portal = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
    $labels = ['companies' => 'Компании', 'contacts' => 'Контакты', 'deals' => 'Сделки', 'leads' => 'Лиды', 'products' => 'Товары (каталог)',
        'lead_contacts' => 'Контакты лидов', 'deal_contacts' => 'Контакты сделок', 'product_rows_deal' => 'Товары сделок', 'product_rows_lead' => 'Товары лидов'];
    $only = $this->option('only') ?: ['companies', 'contacts', 'deals'];
    $started = microtime(true);
    $import = new App\Support\Bitrix\ImportCrm(App\Support\Bitrix\Client::fromConfig(), $portal, (bool) $this->option('update'), function ($key, $done, $total) use ($labels, $started) {
        $this->line(sprintf('%s: %d из %d (%d с)', $labels[$key] ?? $key, $done, $total, microtime(true) - $started));
    });
    $import->leads = (string) $this->option('leads');
    $report = $import->run($only);
    foreach ($labels as $key => $label) {
        if (isset($report[$key]) && is_array($report[$key])) {
            $one = $report[$key];
            $this->info("{$label}: в Битриксе {$one['total']}, новых {$one['new']}, обновлено {$one['updated']}, уже были {$one['kept']}.");
        }
    }
    foreach (['lead_contacts' => 'Связей лид — контакт', 'deal_contacts' => 'Связей сделка — контакт', 'product_rows' => 'Строк товаров'] as $key => $label) {
        isset($report[$key]) && $this->info("{$label}: {$report[$key]}.");
    }
    if (! empty($report['deals_no_pipeline'])) {
        $this->warn("Сделок без известной воронки (не перенесены): {$report['deals_no_pipeline']}.");
    }
})->purpose('Перенести компании, контакты и сделки из Битрикс24');

/* Задачи из Битрикс24 по вебхуку (см. App\Support\Bitrix\ImportTasks). Сначала bitrix:users и bitrix:crm. */
Artisan::command('bitrix:tasks {--no-checklists : без чек-листов}', function () {
    ini_set('memory_limit', '512M');
    Illuminate\Support\Facades\DB::disableQueryLog();
    $started = microtime(true);
    $labels = ['tasks' => 'Задачи', 'checklists' => 'Чек-листы (задач)'];
    $report = (new App\Support\Bitrix\ImportTasks(App\Support\Bitrix\Client::fromConfig(), ! $this->option('no-checklists'), function ($key, $done, $total) use ($labels, $started) {
        $this->line(sprintf('%s: %d из %d (%d с)', $labels[$key], $done, $total, microtime(true) - $started));
    }))->run();
    $this->info("Задачи: в Битриксе {$report['total']}, новых {$report['new']}, уже были {$report['kept']}. Участников {$report['members']}, со сделкой {$report['deals']}, подзадач {$report['parents']}, пунктов чек-листов {$report['checklists']}.");
})->purpose('Перенести задачи из Битрикс24');

/*
 * Обсуждения из Битрикс24 в чаты карточек (см. App\Support\Bitrix\ImportDiscussions):
 * комментарии и чаты задач, таймлайн и дела CRM (звонки без записи), открытые линии, файлы.
 * Сначала bitrix:tasks и bitrix:crm. Можно прерывать и запускать снова — продолжит.
 */
Artisan::command('bitrix:discussions {--only=* : tasks, task-chats, timeline, activities, openlines, flush, tidy, files (по умолчанию все, кроме openlines)} {--download-up-to= : файлы крупнее стольких МБ не качать, а оставить ссылкой (0 — все ссылкой, скачаются при открытии)}', function () {
    ini_set('memory_limit', '1024M');
    Illuminate\Support\Facades\DB::disableQueryLog();
    $parts = parse_url((string) config('services.bitrix24.webhook'));
    $portal = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
    /* openlines (переписка в текст дела) — не по умолчанию: историю линий переносит раздел «Открытые линии» в свои таблицы. */
    $steps = $this->option('only') ?: ['tasks', 'task-chats', 'timeline', 'activities', 'flush', 'tidy', 'files'];
    $started = microtime(true);
    $shown = 0.0;
    $import = new App\Support\Bitrix\ImportDiscussions(App\Support\Bitrix\Client::fromConfig(), $portal, function ($label, $done, $total) use ($started, &$shown) {
        if (microtime(true) - $shown < 20) {
            return;
        }
        $shown = microtime(true);
        $this->line(sprintf('[%s] %s: %d%s (%d мин)', date('H:i'), $label, $done, $total ? " из {$total}" : '', (microtime(true) - $started) / 60));
    });
    if ($this->option('download-up-to') !== null) {
        $import->downloadUpTo = (int) round((float) $this->option('download-up-to') * 1024 * 1024);
    }
    $report = $import->run($steps);
    foreach ($report as $key => $value) {
        $this->info("{$key}: {$value}");
    }
})->purpose('Перенести обсуждения задач и CRM из Битрикс24 в чаты карточек');

/* Статусы и поля лидов из Битрикс24 по вебхуку (как crm:import-bitrix для сделок). */
Artisan::command('bitrix:lead-settings', function () {
    $bitrix = App\Support\Bitrix\Client::fromConfig();
    $statuses = iterator_to_array($bitrix->each('crm.status.list', ['order' => ['SORT' => 'ASC']]), false);
    $fields = $bitrix->call('crm.lead.fields')['result'] ?? [];
    $report = (new App\Support\BitrixImport)->lead($statuses, $fields);
    $this->info("Статусов лидов: +{$report['stages']}, полей: +{$report['fields']}.");
    if ($report['skipped']) {
        $this->line('Не перенесены: '.implode('; ', $report['skipped']));
    }
})->purpose('Перенести статусы и поля лидов из Битрикс24');

/*
 * Роботы стадий из бизнес-процесса сделок Битрикс24 (см. App\Support\Bitrix\ImportRobots).
 * Файл — выгрузка bizproc.workflow.template.list (bp-templates.json). Роботы приходят
 * выключенными; --active включает перенесённые целиком. Сначала crm:import-bitrix и bitrix:users.
 */
Artisan::command('bitrix:robots {file? : bp-templates.json} {--template=260 : номер шаблона БП} {--active : включить перенесённых целиком} {--update : переписать уже перенесённых} {--untouched : с --update — только тех, что не правили руками} {--report= : куда записать отчёт (Markdown)}', function () {
    $file = $this->argument('file') ?: (getenv('HOME') ?: '').'/korzillax-env/bitrix24-export/bp-templates.json';
    $list = is_file($file) ? json_decode(file_get_contents($file), true) : null;
    $template = collect($list ?? [])->firstWhere('ID', (string) $this->option('template')) ?? collect($list ?? [])->firstWhere('ID', (int) $this->option('template'));
    if (! $template) {
        $this->error("Нет шаблона №{$this->option('template')} в {$file}");

        return 1;
    }
    try {
        $client = App\Support\Bitrix\Client::fromConfig();
    } catch (Throwable) {
        $client = null;
    }
    $result = (new App\Support\Bitrix\ImportRobots((bool) $this->option('active'), (bool) $this->option('update'), $client, (bool) $this->option('untouched')))->run($template);
    $this->info("Роботов создано: {$result['created']}, обновлено: {$result['updated']}, уже были: {$result['skipped']}. Перенесены целиком: {$result['active']}, ждут настройки: {$result['todo']}.");
    if ($path = $this->option('report')) {
        $pipelines = App\Models\CrmPipeline::query()->with('stages')->get()->keyBy('id');
        $md = "# Роботы из БП Битрикс24 №{$template['ID']} «{$template['NAME']}»\n\n";
        $md .= "Создано {$result['created']}, обновлено {$result['updated']}. Готовы: {$result['active']}, нужно настроить: {$result['todo']}.\n";
        foreach ($result['report'] as $pipelineId => $stages) {
            $pipeline = $pipelines[$pipelineId];
            $md .= "\n## {$pipeline->title}\n";
            foreach ($pipeline->stages as $stage) {
                if (empty($stages[$stage->id])) {
                    continue;
                }
                $md .= "\n**{$stage->title}**\n\n";
                foreach ($stages[$stage->id] as $one) {
                    $md .= '- '.($one['complete'] ? '✅' : '⚠️')." {$one['title']}";
                    $extra = trim(preg_replace('/^Перенесено из БП Битрикс24 №\d+\.\s*/u', '', (string) $one['note']));
                    $md .= $extra !== '' && ! $one['complete'] ? ' — '.str_replace("\n", '; ', $extra) : '';
                    $md .= "\n";
                }
            }
        }
        file_put_contents($path, $md);
        $this->info("Отчёт: {$path}");
    }

    return 0;
})->purpose('Перенести роботов стадий из бизнес-процесса сделок Битрикс24');

/* Счета из Битрикс24: старые и смарт-счета (см. App\Support\Bitrix\ImportInvoices). Сначала bitrix:crm (сделки, лиды). */
Artisan::command('bitrix:invoices', function () {
    ini_set('memory_limit', '512M');
    Illuminate\Support\Facades\DB::disableQueryLog();
    $started = microtime(true);
    $labels = ['old' => 'Старые счета', 'new' => 'Новые счета'];
    $report = (new App\Support\Bitrix\ImportInvoices(App\Support\Bitrix\Client::fromConfig(), function ($key, $done, $total) use ($labels, $started) {
        $this->line(sprintf('%s: %d из %d (%d с)', $labels[$key], $done, $total, microtime(true) - $started));
    }))->run();
    $this->info("Счета: старых {$report['old']}, новых {$report['new']}, уже были {$report['kept']}, строк товаров {$report['rows']}.");
    if (! empty($report['new_error'])) {
        $this->warn('Новые счета не перенеслись: '.$report['new_error']);
    }
})->purpose('Перенести счета из Битрикс24');

/* Документы из шаблонов Битрикс24 с файлами (см. App\Support\Bitrix\ImportDocuments). Сначала bitrix:crm и bitrix:invoices. */
Artisan::command('bitrix:documents {--no-files : только записи, без скачивания файлов}', function () {
    ini_set('memory_limit', '512M');
    Illuminate\Support\Facades\DB::disableQueryLog();
    $started = microtime(true);
    $report = (new App\Support\Bitrix\ImportDocuments(App\Support\Bitrix\Client::fromConfig(), ! $this->option('no-files'), function ($key, $done, $total) use ($started) {
        $this->line(sprintf('Документы: %d из %d (%d с)', $done, $total, microtime(true) - $started));
    }))->run();
    $this->info(sprintf('Документы: новых %d, уже были %d, привязано к переехавшим владельцам %d, файлов %d (%.1f МБ), без файла %d.', $report['new'], $report['kept'], $report['linked'], $report['files'], $report['bytes'] / 1048576, $report['no_file']));
})->purpose('Перенести документы из шаблонов Битрикс24 вместе с файлами');

/* Смарт-процессы Битрикс24: типы, стадии, поля, элементы (см. App\Support\Bitrix\ImportSmart). После bitrix:crm и bitrix:documents. */
Artisan::command('bitrix:smart', function () {
    ini_set('memory_limit', '512M');
    Illuminate\Support\Facades\DB::disableQueryLog();
    $parts = parse_url((string) config('services.bitrix24.webhook'));
    $started = microtime(true);
    $report = (new App\Support\Bitrix\ImportSmart(App\Support\Bitrix\Client::fromConfig(), ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? ''), function ($key, $done, $total) use ($started) {
        $this->line(sprintf('Смарт-процесс %s: %d из %d (%d с)', $key, $done, $total, microtime(true) - $started));
    }))->run();
    $this->info("Смарт-процессы: типов +{$report['types']}, стадий +{$report['stages']}, полей +{$report['fields']}, элементов {$report['items']} (уже были {$report['kept']}), документов привязано {$report['documents']}.");
})->purpose('Перенести смарт-процессы из Битрикс24');

/* Старые заявки из Битрикс24 (списки bitrix_processes) и руководители отделов (см. App\Support\Bitrix\ImportRequests). Сначала bitrix:users. */
Artisan::command('bitrix:requests {--no-heads : не переносить руководителей отделов} {--dry : только посчитать, ничего не записывать}', function () {
    $report = (new App\Support\Bitrix\ImportRequests(App\Support\Bitrix\Client::fromConfig(), ! $this->option('no-heads'), (bool) $this->option('dry')))->run();
    foreach ($report['types'] as $one) {
        $this->line("{$one['title']}: в Битриксе {$one['total']}, новых {$one['new']}.");
    }
    $this->info(($this->option('dry') ? 'Пробно. ' : '')."Заявок в Битриксе: {$report['total']}, перенесено новых: {$report['new']}, уже были: {$report['kept']}, без автора в портале: {$report['no_author']}, файлов-ссылок: {$report['files']}. Руководителей отделов: {$report['heads']}.");
    if (! $this->option('dry') && $report['new']) {
        App\Support\Realtime::changed('request', array_fill_keys(App\Support\Requests\Visibility::seeAll(), [0]));
    }
})->purpose('Перенести старые заявки (отпуск, командировка, наличные, счета, исходящие) и руководителей отделов из Битрикс24');
/* Реквизиты компаний и контактов из Битрикс24 со своими компаниями, адресами и банками (см. App\Support\Bitrix\ImportRequisites). После bitrix:crm. */
Artisan::command('bitrix:requisites', function () {
    ini_set('memory_limit', '512M');
    Illuminate\Support\Facades\DB::disableQueryLog();
    $started = microtime(true);
    $report = (new App\Support\Bitrix\ImportRequisites(App\Support\Bitrix\Client::fromConfig(), function ($key, $done, $total) use ($started) {
        $this->line(sprintf('%s: %d из %d (%d с)', $key, $done, $total, microtime(true) - $started));
    }))->run();
    $this->info("Реквизиты: {$report['requisites']} (без компании или контакта у нас {$report['skipped']}), адресов {$report['addresses']}, банковских {$report['banks']}, своих компаний {$report['mine']}, своих полей {$report['fields']}.");
})->purpose('Перенести реквизиты компаний и контактов из Битрикс24');

/* Шаблоны документов (DOCX) и нумераторы из Битрикс24 (см. App\Support\Bitrix\ImportDocTemplates). После bitrix:requisites и bitrix:documents. */
Artisan::command('bitrix:doc-templates', function () {
    $report = (new App\Support\Bitrix\ImportDocTemplates(App\Support\Bitrix\Client::fromConfig()))->run();
    $this->info("Шаблоны: {$report['templates']} (файлов {$report['files']}), новых нумераторов {$report['numerators']}.");
})->purpose('Перенести шаблоны документов и нумераторы из Битрикс24');

/* События календаря из Битрикс24: календари компании и личные, события с повторами, участники, привязки к CRM (см. App\Support\Bitrix\ImportCalendar). Сначала bitrix:users и bitrix:crm. */
Artisan::command('bitrix:calendar {--from=2010-01-01 : с какой даты} {--to=2031-12-31 : по какую дату}', function () {
    ini_set('memory_limit', '1024M');
    Illuminate\Support\Facades\DB::disableQueryLog();
    $started = microtime(true);
    $report = (new App\Support\Bitrix\ImportCalendar(App\Support\Bitrix\Client::fromConfig(), (string) $this->option('from'), (string) $this->option('to'), function ($done, $total) use ($started) {
        if ($done % 20 === 0 || $done === $total) {
            $this->line(sprintf('Календари сотрудников: %d из %d (%d с)', $done, $total, microtime(true) - $started));
        }
    }))->run();
    $this->info("Календарей новых: {$report['sections']} (уже были {$report['sections_kept']}). Строк из Битрикса: {$report['rows']}. Событий перенесено: {$report['events']}, из них с повтором {$report['recurring']}, с привязкой к CRM {$report['crm']}; участников {$report['attendees']}. Копии встреч и уже перенесённые: {$report['kept']}, без календаря в портале: {$report['skipped']}.");
    foreach ($report['errors'] as $error) {
        $this->warn($error);
    }
    App\Support\Calendar::broadcast([0]);
})->purpose('Перенести календари и события из Битрикс24');

/* Учёт рабочего времени: забытые открытыми дни прошлых дат — закрыть (App\Support\Timeman). */
Artisan::command('timeman:close', function () {
    $n = App\Support\Timeman::closeForgotten();
    if ($n) {
        $this->info('Закрыто забытых рабочих дней: '.$n);
    }
})->purpose('Закрыть рабочие дни, которые забыли закончить');

Schedule::command('timeman:close')->dailyAt('03:00')->timezone(config('portal.timezone', 'Europe/Moscow'))->withoutOverlapping();

/* Диск Битрикс24 → Диск портала (см. App\Support\Bitrix\ImportDisk). Содержимое — при первом открытии или --download. */
Artisan::command('bitrix:disk {--only=* : user, common, group (по умолчанию все)} {--calls : и записи звонков (VI_CALLS)} {--no-uploaded : без папок «Загруженные файлы» (вложения чатов, задач, CRM)} {--download=* : сразу скачать содержимое дисков: user, common, group}', function () {
    ini_set('memory_limit', '1G');
    Illuminate\Support\Facades\DB::disableQueryLog();
    $started = microtime(true);
    $kinds = array_values(array_intersect($this->option('only') ?: ['user', 'common', 'group'], ['user', 'common', 'group']));
    $download = array_values(array_intersect((array) $this->option('download'), ['user', 'common', 'group']));
    $report = (new App\Support\Bitrix\ImportDisk(App\Support\Bitrix\Client::fromConfig(), $kinds, (bool) $this->option('calls'), $download, fn ($line) => $this->line(sprintf('[%d с] %s', microtime(true) - $started, $line)), ! $this->option('no-uploaded')))->run();
    $this->info(sprintf(
        'Диск: дисков %d (пропущено %d), новых папок %d, файлов %d (%.1f ГБ), уже были %d, папок звонков пропущено %d. Скачано %d (%.2f ГБ), не хватило места %d.',
        $report['storages'], $report['skipped_storages'], $report['folders'], $report['files'], $report['bytes'] / 1e9, $report['kept'], $report['skipped_calls'],
        $report['downloaded'], $report['downloaded_bytes'] / 1e9, $report['no_space'],
    ));
})->purpose('Перенести Диск Битрикс24: личные диски, общий диск, диски групп');

/* Корзина Диска: старше 30 дней — навсегда, брошенные загрузки по частям — стереть. */
Artisan::command('disk:purge', function () {
    $this->info('Стёрто из корзины: '.App\Support\Disk::purgeTrash());
})->purpose('Почистить корзину Диска');
Schedule::command('disk:purge')->dailyAt('04:10')->withoutOverlapping();

/* Телефония: номера CRM для поиска звонящего (App\Support\Telephony\PhoneIndex).
   Карточки сами обновляют свои номера; перенос из Битрикса пишет в базу
   напрямую — его догоняет пересборка раз в сутки. */
Artisan::command('telephony:phones', function () {
    $this->info('Номеров в поиске: '.\App\Support\Telephony\PhoneIndex::rebuild());
})->purpose('Пересобрать номера CRM для поиска звонящего');

Schedule::command('telephony:phones')->dailyAt('04:40')->withoutOverlapping();

/* Линии и внутренние номера из телефонии Битрикс24 (voximplant.line.get,
   voximplant.sip.get, UF_PHONE_INNER сотрудников). Секреты SIP не переносим. */
Artisan::command('bitrix:telephony', function () {
    $report = \App\Support\Bitrix\ImportTelephony::run(\App\Support\Bitrix\Client::fromConfig());
    foreach ($report as $key => $value) {
        $this->line($key.': '.$value);
    }
})->purpose('Перенести линии и внутренние номера сотрудников из Битрикс24');

/* Открытые линии (App\Support\Openlines): очередь — следующему оператору, автозакрытие. */
Artisan::command('openlines:sweep', function () {
    $n = \App\Support\Openlines::sweep();
    if ($n) {
        $this->info('Диалогов обработано: '.$n);
    }
})->purpose('Открытые линии: передать непринятые диалоги следующему оператору, закрыть забытые');

Schedule::command('openlines:sweep')->everyMinute()->withoutOverlapping(5);

/* Telegram-боты линий без вебхука (портал по HTTP): забрать сообщения. */
Artisan::command('openlines:telegram {--seconds=50}', function () {
    $n = \App\Support\Telegram::poll((int) $this->option('seconds'));
    if ($n) {
        $this->info('Сообщений из Telegram: '.$n);
    }
})->purpose('Открытые линии: забрать сообщения Telegram-ботов (getUpdates)');

Schedule::command('openlines:telegram')->everyMinute()->withoutOverlapping(2)->runInBackground();

Artisan::command('bitrix:openlines {file? : выгрузка настроек, по умолчанию ~/korzillax-env/bitrix24-export/openlines-config.json} {--update : переписать уже перенесённые линии}', function () {
    $file = $this->argument('file') ?: (getenv('HOME').'/korzillax-env/bitrix24-export/openlines-config.json');
    if (! is_file($file)) {
        $this->error('Нет файла '.$file);

        return 1;
    }
    $report = (new \App\Support\Bitrix\ImportOpenlines)->config(json_decode(file_get_contents($file), true) ?: [], (bool) $this->option('update'));
    $this->info("Линий: новых {$report['created']}, обновлено {$report['updated']}, пропущено {$report['skipped']}; операторов в очередях: {$report['operators']}");
    if ($report['missing']) {
        $this->warn('Нет сотрудников с ID Битрикса: '.implode(', ', $report['missing']).' — перенесите сотрудников (bitrix:users) и повторите с --update');
    }
})->purpose('Открытые линии из Битрикс24: настройки, очереди, вид виджета');

/* Группы и проекты Битрикс24: состав, чат, диск, задачи групп (см. App\Support\Bitrix\ImportGroups). После bitrix:users, bitrix:tasks и bitrix:disk. */
Artisan::command('bitrix:groups {--no-avatars : без аватаров}', function () {
    ini_set('memory_limit', '512M');
    Illuminate\Support\Facades\DB::disableQueryLog();
    $started = microtime(true);
    $r = (new App\Support\Bitrix\ImportGroups(App\Support\Bitrix\Client::fromConfig(), ! $this->option('no-avatars'), fn ($line) => $this->line(sprintf('[%d с] %s', microtime(true) - $started, $line))))->run();
    $this->info("Группы: в Битриксе {$r['total']}, новых {$r['new']}, обновлено {$r['updated']}. Участников {$r['members']} (пропущено без учётки в портале: {$r['skipped_members']}), аватаров {$r['avatars']}. Диски: привязано {$r['disks_linked']}, новых {$r['disks_new']}. Задач привязано к группам: {$r['tasks']}.");
})->purpose('Перенести группы и проекты из Битрикс24');

/* Живая лента Битрикс24: записи, адресаты, комментарии, файлы — лениво (см. App\Support\Bitrix\ImportFeed). После bitrix:groups. */
Artisan::command('bitrix:feed', function () {
    ini_set('memory_limit', '512M');
    Illuminate\Support\Facades\DB::disableQueryLog();
    $started = microtime(true);
    $r = (new App\Support\Bitrix\ImportFeed(App\Support\Bitrix\Client::fromConfig(), fn ($line) => $this->line(sprintf('[%d с] %s', microtime(true) - $started, $line))))->run();
    $this->info("Лента: записей {$r['total']} (новых {$r['new']}, обновлено {$r['updated']}), из них благодарностей {$r['thanks']}, объявлений {$r['announcements']}, опросов {$r['polls']} (перенесены сообщениями: голоса через REST недоступны). Комментариев {$r['comments']} (новых {$r['comments_new']}), файлов {$r['files']} (скачаются при открытии), отметок «прочитано» {$r['reads']}. Авторов нет в портале: {$r['no_author']}.");
})->purpose('Перенести живую ленту из Битрикс24');

/* Переписка открытых линий из Битрикс24 — в наши диалоги (повторный запуск дописывает новое). */
Artisan::command('bitrix:openlines-history {--from=1 : с какого сеанса Битрикса} {--to= : по какой (по умолчанию — последний из дел CRM)} {--link : только связать дела в карточках CRM с перенесёнными диалогами}', function () {
    $import = new \App\Support\Bitrix\ImportOpenlines;
    if ($this->option('link')) {
        $this->info('Связано дел: '.$import->linkCards());

        return;
    }
    $started = microtime(true);
    $report = $import->history(\App\Support\Bitrix\Client::fromConfig(), (int) $this->option('from'), $this->option('to') ? (int) $this->option('to') : null,
        function (int $done, int $last, array $report) use ($started) {
            if ($done % 500 < 50 || $done >= $last) {
                $this->line(sprintf('  сеансы до %d из %d: новых %d, сообщений %d (%d с)', $done, $last, $report['sessions'], $report['messages'], microtime(true) - $started));
            }
        });
    $this->info("Диалогов: новых {$report['sessions']}, дописано {$report['updated']}; сообщений {$report['messages']}; пустых номеров {$report['empty']}; без линии {$report['no_line']}; обрезано (больше страницы) {$report['truncated']}; связано дел в карточках {$report['linked']}");
})->purpose('Перенести переписку открытых линий из Битрикс24');
