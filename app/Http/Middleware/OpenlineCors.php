<?php

namespace App\Http\Middleware;

use App\Models\Openline;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CORS виджета открытой линии: запросы с сайтов из списка линии
 * (openlines.sites; пустой список — с любого сайта). Ответ получает
 * Access-Control-Allow-Origin этого сайта, чужой сайт — 403.
 * Куки не нужны и не принимаются (токен посетителя — в запросе).
 */
class OpenlineCors
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = (string) $request->headers->get('Origin', '');
        $param = $request->route('line');
        $line = $param instanceof Openline ? $param : ($param ? Openline::query()->find((int) $param) : null);
        $lineId = $param ? 1 : 0;
        if ($lineId && (! $line || ! $line->active)) {
            return $this->headers(response()->json(['message' => 'Линия выключена'], 404), $origin);
        }
        if ($line && $origin !== '' && ! $line->allowsOrigin($origin)) {
            return response()->json(['message' => 'Этот сайт не подключён к линии'], 403);
        }
        $response = $request->isMethod('OPTIONS') ? response('', 204) : $next($request);

        return $this->headers($response, $origin);
    }

    private function headers(Response $response, string $origin): Response
    {
        $response->headers->set('Access-Control-Allow-Origin', $origin !== '' ? $origin : '*');
        $response->headers->set('Vary', 'Origin');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Accept, Content-Type');
        $response->headers->set('Access-Control-Max-Age', '86400');

        return $response;
    }
}
