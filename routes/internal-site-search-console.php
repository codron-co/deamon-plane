<?php

use App\Http\Controllers\Internal\SiteSearchConsoleController;
use App\Http\Middleware\EnsureSiteMailSignature;
use App\Http\Middleware\LimitSitePackageBody;
use Illuminate\Support\Facades\Route;

// CMS → Plane search data, prefix internal/site/v1/search-console (docs/modules/search-console.md).
// Same order as the package API: IP ceiling, body size, signature, then the quota of the verified site.
Route::middleware(['throttle:site-search-console-ip', LimitSitePackageBody::class, EnsureSiteMailSignature::class, 'throttle:site-search-console'])->group(function (): void {
    Route::get('/status', [SiteSearchConsoleController::class, 'status']);
    Route::post('/query', [SiteSearchConsoleController::class, 'query']);
    Route::post('/inspect', [SiteSearchConsoleController::class, 'inspect']);
    Route::get('/sitemaps', [SiteSearchConsoleController::class, 'sitemaps']);
    Route::post('/sitemaps', [SiteSearchConsoleController::class, 'submitSitemap']);
});
