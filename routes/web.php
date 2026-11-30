<?php

use App\Http\Controllers\AccessController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CrmClientController;
use App\Http\Controllers\CrmController;
use App\Http\Controllers\CrmDocumentController;
use App\Http\Controllers\DocSettingsController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\RequisiteController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\SmartController;
use App\Http\Controllers\DealController;
use App\Http\Controllers\DiskController;
use App\Http\Controllers\DiskPublicController;
use App\Http\Controllers\FeedController;
use App\Http\Controllers\GifController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\MessengerController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RealtimeController;
use App\Http\Controllers\RequestController;
use App\Http\Controllers\RobotController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TelephonyController;
use App\Http\Controllers\TimemanController;
use App\Http\Middleware\BroadcastTaskChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * Портал может лежать и в подпапке, поэтому адреса считаются
 * от базового пути запроса, а не от корня хоста.
 */
Route::get('/', fn (Request $request) => redirect()->to($request->getSchemeAndHttpHost().$request->getBasePath().'/portal/index.html'));

/* Внешние ссылки Диска — без входа (DiskPublicController). */
Route::get('s/{token}/{object?}', [DiskPublicController::class, 'show'])->where('token', '[A-Za-z0-9]{20,40}')->whereNumber('object')->middleware('throttle:120,1');
Route::post('s/{token}', [DiskPublicController::class, 'unlock'])->where('token', '[A-Za-z0-9]{20,40}')->middleware('throttle:10,1');
Route::get('s/{token}/{object}/download', [DiskPublicController::class, 'download'])->where('token', '[A-Za-z0-9]{20,40}')->whereNumber('object')->middleware('throttle:120,1');

/* Контракт экрана входа admin2: GET auth, POST auth/login, POST auth/logout. */
Route::prefix('api')->group(function () {
    /* Диск: личный, общий, отделов и групп (App\Support\Disk). */
    Route::prefix('disk')->middleware('auth')->controller(DiskController::class)->group(function () {
        Route::get('home', 'home');
        Route::post('groups', 'storeGroup');
        Route::patch('storages/{storage}', 'updateStorage')->whereNumber('storage');
        Route::delete('storages/{storage}', 'destroyStorage')->whereNumber('storage');
        Route::get('folders/{object}', 'folder')->whereNumber('object');
        Route::get('folders/{object}/folders', 'folders')->whereNumber('object');
        Route::post('folders/{object}/folders', 'storeFolder')->whereNumber('object');
        Route::post('folders/{object}/files', 'upload')->whereNumber('object');
        Route::post('uploads', 'startUpload');
        Route::post('uploads/{token}', 'chunk')->where('token', '[A-Za-z0-9]{20,40}');
        Route::get('objects/{object}', 'show')->whereNumber('object');
        Route::patch('objects/{object}', 'update')->whereNumber('object');
        Route::get('objects/{object}/download', 'download')->whereNumber('object');
        Route::get('objects/{object}/preview', 'preview')->whereNumber('object');
        Route::get('objects/{object}/thumb', 'thumb')->whereNumber('object');
        Route::get('objects/{object}/rights', 'rights')->whereNumber('object');
        Route::put('objects/{object}/rights', 'saveRights')->whereNumber('object');
        Route::post('objects/{object}/links', 'storeLink')->whereNumber('object');
        Route::delete('links/{link}', 'destroyLink')->whereNumber('link');
        Route::post('move', 'move');
        Route::post('trash', 'trash');
        Route::get('trash', 'trashList');
        Route::post('trash/restore', 'restore');
        Route::post('trash/delete', 'forget');
        Route::post('versions/{version}/restore', 'restoreVersion')->whereNumber('version');
        Route::delete('versions/{version}', 'destroyVersion')->whereNumber('version');
        Route::get('shared', 'shared');
        Route::get('search', 'search');
        Route::get('attachments', 'attachments');
        Route::post('attachments/save', 'saveAttachment');
    });

    Route::get('auth', [AuthController::class, 'show']);
    Route::post('auth/login', [AuthController::class, 'login']);
    Route::post('auth/logout', [AuthController::class, 'logout']);

    /* Открытые линии: диалоги операторов и настройки линий (App\Support\Openlines). */
    Route::prefix('openlines')->middleware('auth')->controller(\App\Http\Controllers\OpenlineController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('sessions', 'sessions');
        Route::get('sessions/{session}', 'show')->whereNumber('session');
        Route::get('sessions/{session}/messages', 'messages')->whereNumber('session');
        Route::post('sessions/{session}/messages', 'send')->whereNumber('session');
        Route::post('sessions/{session}/accept', 'accept')->whereNumber('session');
        Route::post('sessions/{session}/skip', 'skip')->whereNumber('session');
        Route::post('sessions/{session}/transfer', 'transfer')->whereNumber('session');
        Route::post('sessions/{session}/close', 'close')->whereNumber('session');
        Route::post('sessions/{session}/read', 'read')->whereNumber('session');
        Route::patch('sessions/{session}/crm', 'crmLink')->whereNumber('session');
        Route::post('sessions/{session}/lead', 'createLead')->whereNumber('session');
        Route::get('crm-search', 'crmSearch');
        Route::get('files/{file}', 'file')->whereNumber('file');
        Route::get('lines', 'lines');
        Route::post('lines', 'storeLine');
        Route::patch('lines/{line}', 'updateLine')->whereNumber('line');
        Route::delete('lines/{line}', 'destroyLine')->whereNumber('line');
    });

    /* Общий канал обновлений (real-time), см. App\Support\Realtime. */
    Route::get('realtime', [RealtimeController::class, 'sync'])->middleware('auth');

    /* Настройки: сотрудники, роли и права (владелец и администраторы). */
    Route::prefix('access')->middleware('auth')->controller(AccessController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('roles', 'storeRole');
        Route::patch('roles/{role}', 'updateRole');
        Route::delete('roles/{role}', 'destroyRole');
        Route::post('users', 'storeUser');
        Route::patch('users/{user}', 'updateUser');
        Route::post('users/{user}/password', 'password');
    });

    /* Настройки портала: почта и GIF (владелец и администраторы). */
    Route::prefix('settings')->middleware('auth')->controller(SettingsController::class)->group(function () {
        Route::get('/', 'index');
        Route::patch('/', 'update');
        Route::post('mail/test', 'testMail')->middleware('throttle:10,1');
    });

    /* Профили сотрудников и аватары. */
    Route::middleware('auth')->controller(ProfileController::class)->group(function () {
        Route::get('profiles/{user}', 'show');
        Route::patch('profiles/{user}', 'update');
        Route::post('profiles/{user}/avatar', 'uploadAvatar');
        Route::delete('profiles/{user}/avatar', 'deleteAvatar');
        Route::get('avatars/{user}/{version}/{size}', 'avatar')->where(['version' => '[a-z0-9]+', 'size' => '[0-9]+']);
        Route::post('profile/password', 'password');
    });

    /* Мессенджер: только для вошедших. */
    Route::prefix('messenger')->middleware('auth')->controller(MessengerController::class)->group(function () {
        Route::get('users', 'users');
        Route::get('chats', 'chats');
        Route::get('sync', 'sync');
        Route::post('chats', 'createChat');
        Route::post('entity-chats', 'entityChat');
        Route::patch('chats/{chat}', 'updateChat');
        Route::post('chats/{chat}/members', 'addMembers');
        Route::delete('chats/{chat}/members/{user}', 'removeMember');
        Route::post('chats/{chat}/pin', 'pin');
        Route::post('chats/{chat}/flags', 'flags');
        Route::post('chats/{chat}/read', 'read');
        Route::post('chats/{chat}/typing', 'typing');
        Route::get('chats/{chat}/avatar', 'avatar');
        Route::post('chats/{chat}/avatar', 'uploadAvatar');
        Route::delete('chats/{chat}/avatar', 'deleteAvatar');
        Route::get('chats/{chat}/messages', 'messages');
        Route::post('chats/{chat}/messages', 'send');
        Route::patch('messages/{message}', 'edit');
        Route::delete('messages/{message}', 'destroy');
        Route::post('messages/{message}/reactions', 'react');
        Route::post('messages/{message}/forward', 'forward');
        Route::post('messages/{message}/pin', 'pinMessage');
        Route::get('messages/{message}/views', 'views');
        Route::get('files/{file}', 'file');
    });

    /* GIF и стикеры для чатов: поиск через сервис и избранное. */
    Route::middleware('auth')->controller(GifController::class)->group(function () {
        Route::get('gifs', 'search')->middleware('throttle:60,1');
        Route::get('gifs/favorites', 'favorites');
        Route::post('gifs/favorites', 'addFavorite');
        Route::delete('gifs/favorites', 'removeFavorite');
    });

    /* CRM: сделки, воронки, стадии и свои поля (как в Битрикс24). */
    Route::middleware('auth')->group(function () {
        Route::get('crm/schema', [CrmController::class, 'schema']);
        Route::post('crm/pipelines', [CrmController::class, 'storePipeline']);
        Route::post('crm/pipelines/order', [CrmController::class, 'orderPipelines']);
        Route::patch('crm/pipelines/{pipeline}', [CrmController::class, 'updatePipeline']);
        Route::delete('crm/pipelines/{pipeline}', [CrmController::class, 'destroyPipeline']);
        Route::post('crm/pipelines/{pipeline}/stages', [CrmController::class, 'storeStage']);
        Route::post('crm/pipelines/{pipeline}/stages/order', [CrmController::class, 'orderStages']);
        Route::patch('crm/stages/{stage}', [CrmController::class, 'updateStage']);
        Route::delete('crm/stages/{stage}', [CrmController::class, 'destroyStage']);
        Route::post('crm/fields', [CrmController::class, 'storeField']);
        Route::post('crm/fields/order', [CrmController::class, 'orderFields']);
        Route::patch('crm/fields/{field}', [CrmController::class, 'updateField']);
        Route::delete('crm/fields/{field}', [CrmController::class, 'destroyField']);

        Route::get('crm/documents/{document}/file', [CrmDocumentController::class, 'file'])->whereNumber('document');
        Route::get('crm/deals/{deal}/doc-options', [DocumentController::class, 'options']);
        Route::post('crm/deals/{deal}/documents', [DocumentController::class, 'store']);
        Route::get('crm/documents/{document}', [DocumentController::class, 'show'])->whereNumber('document');
        Route::delete('crm/documents/{document}', [DocumentController::class, 'destroy'])->whereNumber('document');
        Route::get('crm/documents/{document}/emails', [DocumentController::class, 'emails'])->whereNumber('document');
        Route::post('crm/documents/{document}/send', [DocumentController::class, 'send'])->whereNumber('document')->middleware('throttle:30,1');
        Route::post('crm/documents/{document}/register', [DocumentController::class, 'register'])->whereNumber('document');
        Route::post('crm/documents/{document}/approve', [DocumentController::class, 'approve'])->whereNumber('document');
        Route::post('crm/documents/{document}/reject', [DocumentController::class, 'reject'])->whereNumber('document');
        Route::get('crm/contracts', [DocumentController::class, 'contracts']);
        Route::get('crm/documents', [DocumentController::class, 'contracts']);
        Route::get('crm/requisites', [RequisiteController::class, 'index']);
        Route::post('crm/requisites', [RequisiteController::class, 'store']);
        Route::patch('crm/requisites/{requisite}', [RequisiteController::class, 'update'])->whereNumber('requisite');
        Route::delete('crm/requisites/{requisite}', [RequisiteController::class, 'destroy'])->whereNumber('requisite');
        Route::post('crm/requisites/{requisite}/banks', [RequisiteController::class, 'storeBank'])->whereNumber('requisite');
        Route::patch('crm/bank-details/{bank}', [RequisiteController::class, 'updateBank'])->whereNumber('bank');
        Route::delete('crm/bank-details/{bank}', [RequisiteController::class, 'destroyBank'])->whereNumber('bank');
        Route::get('crm/doc-settings', [DocSettingsController::class, 'index']);
        Route::post('crm/doc-templates', [DocSettingsController::class, 'storeTemplate']);
        Route::post('crm/doc-templates/{template}', [DocSettingsController::class, 'updateTemplate'])->whereNumber('template');
        Route::delete('crm/doc-templates/{template}', [DocSettingsController::class, 'destroyTemplate'])->whereNumber('template');
        Route::get('crm/doc-templates/{template}/file', [DocSettingsController::class, 'templateFile'])->whereNumber('template');
        Route::get('crm/doc-templates/{template}/placeholders', [DocSettingsController::class, 'placeholders'])->whereNumber('template');
        Route::post('crm/doc-numerators', [DocSettingsController::class, 'storeNumerator']);
        Route::patch('crm/doc-numerators/{numerator}', [DocSettingsController::class, 'updateNumerator'])->whereNumber('numerator');
        Route::delete('crm/doc-numerators/{numerator}', [DocSettingsController::class, 'destroyNumerator'])->whereNumber('numerator');
        Route::post('crm/my-companies/{company}', [DocSettingsController::class, 'updateMine'])->whereNumber('company');
        Route::get('crm/my-companies/{company}/{kind}', [DocSettingsController::class, 'stamp'])->whereNumber('company')->where('kind', 'stamp|sign');
        Route::get('crm/smart-types', [SmartController::class, 'types']);
        Route::get('crm/smart', [SmartController::class, 'index']);
        Route::get('crm/smart/{item}', [SmartController::class, 'show'])->whereNumber('item');
        Route::get('crm/lead-schema', [LeadController::class, 'schema']);
        Route::get('crm/leads', [LeadController::class, 'index']);
        Route::get('crm/leads/{lead}', [LeadController::class, 'show']);
        Route::get('crm/companies', [CrmClientController::class, 'companies']);
        Route::get('crm/companies/{company}', [CrmClientController::class, 'showCompany']);
        Route::get('crm/contacts', [CrmClientController::class, 'contacts']);
        Route::get('crm/contacts/{contact}', [CrmClientController::class, 'showContact']);
        Route::get('crm/deals', [DealController::class, 'index']);
        Route::get('crm/summary', [DealController::class, 'summary']);
        Route::post('crm/deals', [DealController::class, 'store']);
        Route::get('crm/deals/{deal}', [DealController::class, 'show']);
        Route::patch('crm/deals/{deal}', [DealController::class, 'update']);
        Route::post('crm/deals/{deal}/move', [DealController::class, 'move']);
        Route::delete('crm/deals/{deal}', [DealController::class, 'destroy']);

        /* Роботы и триггеры стадий (App\Support\Robots). */
        Route::get('crm/robots', [RobotController::class, 'index']);
        Route::post('crm/robots', [RobotController::class, 'store']);
        Route::post('crm/robots/order', [RobotController::class, 'order']);
        Route::get('crm/robot-runs', [RobotController::class, 'runs']);
        Route::patch('crm/robots/{robot}', [RobotController::class, 'update'])->whereNumber('robot');
        Route::delete('crm/robots/{robot}', [RobotController::class, 'destroy'])->whereNumber('robot');
        Route::post('crm/triggers', [RobotController::class, 'storeTrigger']);
        Route::patch('crm/triggers/{trigger}', [RobotController::class, 'updateTrigger']);
        Route::delete('crm/triggers/{trigger}', [RobotController::class, 'destroyTrigger']);
    });

    /* Внешний вебхук триггера: без входа, по ключу. */
    Route::match(['get', 'post'], 'crm/hook/{token}', [RobotController::class, 'hook'])->where('token', '[A-Za-z0-9]{20,64}')->middleware('throttle:120,1');

    /* Телефония (App\Support\Telephony): вебхук АТС — без входа, по подписи драйвера. */
    Route::post('telephony/hook/{driver}/{method?}', [TelephonyController::class, 'hook'])
        ->where(['driver' => '[a-z0-9_]+', 'method' => '[a-z_]+'])->middleware('throttle:1200,1');
    Route::prefix('telephony')->middleware('auth')->controller(TelephonyController::class)->group(function () {
        Route::get('calls', 'index');
        Route::get('calls/{call}', 'show')->whereNumber('call');
        Route::patch('calls/{call}', 'update')->whereNumber('call');
        Route::get('calls/{call}/record', 'record')->whereNumber('call');
        Route::get('entity/{type}/{id}', 'entity')->where('type', 'lead|deal|contact|company')->whereNumber('id');
        Route::get('lookup', 'lookup');
        Route::post('dial', 'dial')->middleware('throttle:30,1');
        Route::get('settings', 'settings');
        Route::patch('settings', 'saveSettings');
        Route::post('lines', 'storeLine');
        Route::patch('lines/{line}', 'updateLine')->whereNumber('line');
        Route::delete('lines/{line}', 'destroyLine')->whereNumber('line');
    });

    /* Календарь: личные, компании и отделов, приглашения, события CRM (App\Support\Calendar). */
    Route::prefix('calendar')->middleware('auth')->controller(CalendarController::class)->group(function () {
        Route::get('sections', 'sections');
        Route::post('sections', 'storeSection');
        Route::patch('sections/{section}', 'updateSection')->whereNumber('section');
        Route::delete('sections/{section}', 'destroySection')->whereNumber('section');
        Route::get('feed', 'feed');
        Route::get('events', 'index');
        Route::post('events', 'store');
        Route::get('events/{event}', 'show')->whereNumber('event');
        Route::patch('events/{event}', 'update')->whereNumber('event');
        Route::delete('events/{event}', 'destroy')->whereNumber('event');
        Route::post('events/{event}/answer', 'answer')->whereNumber('event');
    });

    /* Заявки: отпуск, командировка, наличные, счёт, исходящие документы. */
    Route::middleware('auth')->controller(RequestController::class)->group(function () {
        Route::get('requests/types', 'types');
        Route::patch('requests/types/{type}', 'updateType')->whereNumber('type');
        Route::get('requests/counter', 'counter');
        Route::get('requests', 'index');
        Route::post('requests', 'store');
        Route::get('requests/{item}', 'show')->whereNumber('item');
        Route::patch('requests/{item}', 'update')->whereNumber('item');
        Route::delete('requests/{item}', 'destroy')->whereNumber('item');
        Route::post('requests/{item}/submit', 'submit')->whereNumber('item');
        Route::post('requests/{item}/decide', 'decide')->whereNumber('item');
        Route::post('requests/{item}/withdraw', 'withdraw')->whereNumber('item');
        Route::post('requests/{item}/comments', 'comment')->whereNumber('item');
        Route::post('requests/{item}/files', 'addFiles')->whereNumber('item');
        Route::get('request-files/{file}', 'getFile')->whereNumber('file');
        Route::delete('request-files/{file}', 'deleteFile')->whereNumber('file');
    });

    /* Учёт рабочего времени: кнопка в шапке, история, отчёт, правка руководителем (App\Support\Timeman). */
    Route::prefix('timeman')->middleware('auth')->controller(TimemanController::class)->group(function () {
        Route::get('status', 'status');
        Route::post('start', 'start');
        Route::post('pause', 'pause');
        Route::post('resume', 'resume');
        Route::post('stop', 'stop');
        Route::get('days', 'days');
        Route::post('days', 'save');
        Route::get('report', 'report');
    });

    /* Живая лента (App\Support\Feed). */
    Route::prefix('feed')->middleware('auth')->controller(FeedController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('targets', 'targets');
        Route::post('files', 'upload');
        Route::get('files/{file}', 'file')->whereNumber('file');
        Route::patch('comments/{comment}', 'updateComment')->whereNumber('comment');
        Route::delete('comments/{comment}', 'deleteComment')->whereNumber('comment');
        Route::post('comments/{comment}/react', 'reactComment')->whereNumber('comment');
        Route::get('{post}', 'show')->whereNumber('post');
        Route::patch('{post}', 'update')->whereNumber('post');
        Route::delete('{post}', 'destroy')->whereNumber('post');
        Route::post('{post}/read', 'read')->whereNumber('post');
        Route::get('{post}/readers', 'readers')->whereNumber('post');
        Route::post('{post}/vote', 'vote')->whereNumber('post');
        Route::post('{post}/react', 'react')->whereNumber('post');
        Route::get('{post}/comments', 'comments')->whereNumber('post');
        Route::post('{post}/comments', 'addComment')->whereNumber('post');
    });

    /* Группы и проекты (App\Support\Groups). */
    Route::prefix('groups')->middleware('auth')->controller(GroupController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('{group}', 'show')->whereNumber('group');
        Route::patch('{group}', 'update')->whereNumber('group');
        Route::delete('{group}', 'destroy')->whereNumber('group');
        Route::get('{group}/avatar', 'avatar')->whereNumber('group');
        Route::post('{group}/avatar', 'uploadAvatar')->whereNumber('group');
        Route::post('{group}/join', 'join')->whereNumber('group');
        Route::post('{group}/leave', 'leave')->whereNumber('group');
        Route::post('{group}/members', 'invite')->whereNumber('group');
        Route::patch('{group}/members/{user}', 'setRole')->whereNumber(['group', 'user']);
        Route::delete('{group}/members/{user}', 'removeMember')->whereNumber(['group', 'user']);
    });

    /* Задачи: только для вошедших. */
    Route::middleware(['auth', BroadcastTaskChanges::class])->controller(TaskController::class)->group(function () {
        Route::get('tasks', 'index');
        Route::post('tasks', 'store');
        Route::get('tasks/{task}', 'show');
        Route::patch('tasks/{task}', 'update');
        Route::delete('tasks/{task}', 'destroy');
        Route::post('tasks/{task}/status', 'status');
        Route::post('tasks/{task}/move', 'move');
        Route::post('tasks/{task}/checklist', 'addCheck');
        Route::post('tasks/{task}/checklist/order', 'orderChecks');
        Route::patch('task-checklist/{item}', 'updateCheck');
        Route::delete('task-checklist/{item}', 'deleteCheck');
        Route::post('tasks/{task}/files', 'addFiles');
        Route::get('task-files/{file}', 'getFile');
        Route::delete('task-files/{file}', 'deleteFile');
        Route::post('tasks/{task}/comments', 'addComment');
        Route::patch('task-comments/{comment}', 'updateComment');
        Route::delete('task-comments/{comment}', 'deleteComment');
        Route::post('tasks/{task}/timer', 'timer');
        Route::post('tasks/{task}/time', 'addTime');
        Route::patch('task-time/{entry}', 'updateTime');
        Route::delete('task-time/{entry}', 'deleteTime');
        Route::post('editor-images', 'uploadImage');
        Route::get('editor-images/{name}', 'image');
    });
});

