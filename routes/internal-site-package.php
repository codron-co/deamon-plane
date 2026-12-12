<?php

use App\Http\Controllers\Internal\SitePackageRequestController;
use App\Http\Middleware\EnsureSiteMailSignature;
use App\Http\Middleware\LimitSitePackageBody;
use Illuminate\Support\Facades\Route;

// CMS → Plane package requests, prefix internal/site/v1/package (docs/modules/site-packages.md).
// Same order as CoMail: IP ceiling, body size, signature, then the quota of the verified site.
Route::middleware(['throttle:site-package-ip', LimitSitePackageBody::class, EnsureSiteMailSignature::class, 'throttle:site-package'])->group(function (): void {
    Route::get('/options', [SitePackageRequestController::class, 'options']);
    Route::post('/requests', [SitePackageRequestController::class, 'store']);
    Route::post('/requests/{packageRequest}/receipt', [SitePackageRequestController::class, 'receipt']);
    Route::post('/requests/{packageRequest}/cancel', [SitePackageRequestController::class, 'cancel']);
});
