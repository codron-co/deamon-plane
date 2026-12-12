<?php

use App\Http\Controllers\Internal\SiteAutomationMarketController;
use App\Http\Middleware\EnsureSiteMailSignature;
use App\Http\Middleware\LimitAutomationMarketBody;
use Illuminate\Support\Facades\Route;

// CMS → Plane automation market, prefix internal/site/v1/automation-market (docs/modules/automation-market.md).
// Same order as CoMail: IP ceiling, body size, signature, then the quota of the verified site.
Route::middleware(['throttle:site-automation-market-ip', LimitAutomationMarketBody::class, EnsureSiteMailSignature::class, 'throttle:site-automation-market'])->group(function (): void {
    Route::get('/listings', [SiteAutomationMarketController::class, 'index']);
    Route::post('/listings', [SiteAutomationMarketController::class, 'store']);
    Route::get('/listings/{listing}', [SiteAutomationMarketController::class, 'show']);
    Route::put('/listings/{listing}', [SiteAutomationMarketController::class, 'update']);
    Route::post('/listings/{listing}/withdraw', [SiteAutomationMarketController::class, 'withdraw']);
    Route::post('/listings/{listing}/installed', [SiteAutomationMarketController::class, 'installed']);
    Route::post('/listings/{listing}/report', [SiteAutomationMarketController::class, 'report']);
    Route::get('/mine', [SiteAutomationMarketController::class, 'mine']);
});
