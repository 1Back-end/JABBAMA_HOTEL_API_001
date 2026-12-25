<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ApiResponseTimeMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $sqlTimeMs = 0.0;
        $sqlCount = 0;

        DB::listen(function ($query) use (&$sqlTimeMs, &$sqlCount) {
            $sqlTimeMs += $query->time;
            $sqlCount++;
        });

        $handlerStart = microtime(true);
        $response = $next($request);
        $handlerMs = round((microtime(true) - $handlerStart) * 1000, 2);
        $totalMs = round((microtime(true) - LARAVEL_START) * 1000, 2);
        $sqlMs = round($sqlTimeMs, 2);

        if (isset($response->headers)) {
            $response->headers->set('X-Response-Time', $totalMs . 'ms');
            $response->headers->set('X-SQL-Count', (string) $sqlCount);
            $response->headers->set('X-SQL-Time', $sqlMs . 'ms');
        }

        $context = [
            'method'      => $request->method(),
            'route'       => $request->getRequestUri(),
            'total_ms'    => $totalMs,
            'handler_ms'  => $handlerMs,
            'sql_count'   => $sqlCount,
            'sql_ms'      => $sqlMs,
            'user_id'     => auth()->id(),
        ];

        if ($totalMs > 500) {
            Log::warning('Route lente détectée', $context);
        } else {
            Log::info('Route exécutée', $context);
        }

        return $response;
    }
}
