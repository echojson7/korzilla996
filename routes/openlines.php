<?php

use Illuminate\Support\Facades\Route;

/*
 * Открытые линии: публичный API виджета (public/openlines/widget.js) и
 * вебхук Telegram — без входа и без сессии (группа api, подключает
 * bootstrap/app.php), CORS по
 * сайтам линии (OpenlineCors), частота — throttle.
 */
Route::prefix('ol')->middleware([\App\Http\Middleware\OpenlineCors::class])->controller(\App\Http\Controllers\OpenlineWidgetController::class)->group(function () {
    Route::options('lines/{line}/{any?}', fn () => response('', 204))->whereNumber('line')->where('any', '.*');
    Route::get('lines/{line}/config', 'config')->whereNumber('line')->middleware('throttle:60,1');
    Route::post('lines/{line}/start', 'start')->whereNumber('line')->middleware('throttle:30,1');
    Route::get('lines/{line}/poll', 'poll')->whereNumber('line')->middleware('throttle:150,1');
    Route::post('lines/{line}/messages', 'send')->whereNumber('line')->middleware('throttle:30,1');
    Route::post('lines/{line}/contacts', 'contacts')->whereNumber('line')->middleware('throttle:10,1');
    Route::post('lines/{line}/rate', 'rate')->whereNumber('line')->middleware('throttle:10,1');
    Route::get('lines/{line}/files/{file}', 'file')->whereNumber('line')->whereNumber('file')->middleware('throttle:60,1');
    Route::post('telegram/{line}/{secret}', 'telegram')->whereNumber('line')->where('secret', '[A-Za-z0-9]{32}')->middleware('throttle:300,1');
});
