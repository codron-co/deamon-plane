<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Internal\SiteAutomationMarketController;
use App\Services\AutomationMarket\MarketSubmission;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Before the signature check: an oversized body is refused without hashing it. */
class LimitAutomationMarketBody
{
    public function handle(Request $request, Closure $next): Response
    {
        $tooLarge = (int) $request->header('Content-Length', '0') > MarketSubmission::MAX_BODY_BYTES
            || strlen($request->getContent()) > MarketSubmission::MAX_BODY_BYTES;

        return $tooLarge
            ? SiteAutomationMarketController::error('validation_failed', 'Otomasyon çok büyük: en çok 64 KB olabilir.', 422)
            : $next($request);
    }
}
