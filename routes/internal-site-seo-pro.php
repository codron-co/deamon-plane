<?php

use App\Http\Controllers\Internal\SiteSeoProController;
use App\Http\Middleware\EnsureSiteMailSignature;
use App\Http\Middleware\LimitSitePackageBody;
use Illuminate\Support\Facades\Route;

// CMS → Plane paid measurements, prefix internal/site/v1/seo-pro (docs/modules/seo-pro.md).
// Same order as the search data API: IP ceiling, body size, signature, then the quota of the verified site.
Route::middleware(['throttle:site-seo-pro-ip', LimitSitePackageBody::class, EnsureSiteMailSignature::class, 'throttle:site-seo-pro'])->group(function (): void {
    Route::get('/status', [SiteSeoProController::class, 'status']);
    Route::post('/keywords', [SiteSeoProController::class, 'keywords']);
    Route::post('/rank', [SiteSeoProController::class, 'rank']);
    Route::post('/backlinks', [SiteSeoProController::class, 'backlinks']);
    Route::post('/map-point', [SiteSeoProController::class, 'mapPoint']);
    Route::post('/ai-answer', [SiteSeoProController::class, 'answer']);
    Route::post('/pagespeed', [SiteSeoProController::class, 'pageSpeed']);
});
