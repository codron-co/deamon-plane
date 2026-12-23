<?php

use App\Http\Controllers\Internal\SiteInstagramLiveController;
use App\Http\Middleware\EnsureSiteMailSignature;
use App\Http\Middleware\LimitSitePackageBody;
use Illuminate\Support\Facades\Route;

// CMS → Plane Instagram live state, prefix internal/site/v1/instagram-live (docs/modules/instagram-live.md).
// Same order as the other site APIs: IP ceiling, body size, signature, then the quota of the verified site.
Route::middleware(['throttle:site-instagram-live-ip', LimitSitePackageBody::class, EnsureSiteMailSignature::class, 'throttle:site-instagram-live'])->group(function (): void {
    Route::post('/status', [SiteInstagramLiveController::class, 'status']);
    Route::post('/connect', [SiteInstagramLiveController::class, 'connect']);
    Route::post('/live', [SiteInstagramLiveController::class, 'live']);
    Route::post('/disconnect', [SiteInstagramLiveController::class, 'disconnect']);
});
