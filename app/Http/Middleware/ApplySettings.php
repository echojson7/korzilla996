<?php

namespace App\Http\Middleware;

use App\Support\Settings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Настройки портала из «Настроек» — поверх config на каждый запрос (см. Settings). */
class ApplySettings
{
    public function handle(Request $request, Closure $next): Response
    {
        Settings::apply();

        return $next($request);
    }
}
