<?php

use App\Http\Controllers\Internal\SitePushController;
use App\Http\Middleware\EnsureSiteMailSignature;
use App\Http\Middleware\LimitForgedPush;
use App\Http\Middleware\LimitPushBody;
use Illuminate\Support\Facades\Route;

// CMS → Plane push notifications, prefix internal/site/v1/push (docs/modules/push-gateway.md).
// Order: body size, signature, then the quota of the verified site. Sites share an IP address, so there
// is no ceiling per IP for signed requests; only refused signatures are counted per IP. An archived site may sign, so it is told `site_inactive` instead of a wrong signature.
Route::middleware([LimitPushBody::class, LimitForgedPush::class, EnsureSiteMailSignature::class.':with-archived', 'throttle:site-push'])->group(function (): void {
    Route::post('/status', [SitePushController::class, 'status']);
    Route::post('/send', [SitePushController::class, 'send']);
});
