<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Internal\SitePushController;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Around the signature check: counts only what it refused, per IP. Sites share an address, so a
 * correctly signed request always passes, however many forged ones came from there. The claimed
 * site id is not a part of the key: changing it gives no new allowance.
 */
class LimitForgedPush
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($response->getStatusCode() !== 401 || $request->attributes->has('mailSite')) {
            return $response;
        }

        $key = 'site-push-forged:'.$request->ip();
        if (RateLimiter::hit($key) <= max(1, (int) config('ops.push.forged_per_minute', 60))) {
            return $response;
        }

        return SitePushController::error('rate_limited', 429, max(1, RateLimiter::availableIn($key)));
    }
}
