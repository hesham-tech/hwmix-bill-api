<?php
namespace Modules\HwnixCash\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Compatibility adapter; both header names share one durable coordinator. */
class IdempotencyMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        return app(\App\Services\RequestIdempotency::class)->handle($request, $next);
    }
}
