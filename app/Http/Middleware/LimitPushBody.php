<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Internal\SitePushController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Before the signature check: an oversized body is refused without hashing it. */
class LimitPushBody
{
    /** 100 device tokens and a 4 KB message fit several times. */
    public const BYTES = 256 * 1024;

    public function handle(Request $request, Closure $next): Response
    {
        return (int) $request->header('Content-Length', '0') <= self::BYTES && strlen($request->getContent()) <= self::BYTES
            ? $next($request)
            : SitePushController::error('invalid', 422);
    }
}
