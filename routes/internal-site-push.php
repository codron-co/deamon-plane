<?php

use App\Http\Controllers\Internal\SitePushController;
use App\Http\Middleware\EnsureSiteMailSignature;
use App\Http\Middleware\LimitPushBody;
use Illuminate\Support\Facades\Route;

// CMS → Plane push notifications, prefix internal/site/v1/push (docs/modules/push-gateway.md).
// Same order as the other site APIs: IP ceiling, body size, signature, then the quota of the verified
// site. An archived site may sign, so it is told `site_inactive` instead of a wrong signature.
Route::middleware(['throttle:site-push-ip', LimitPushBody::class, EnsureSiteMailSignature::class.':with-archived', 'throttle:site-push'])->group(function (): void {
    Route::post('/status', [SitePushController::class, 'status']);
    Route::post('/send', [SitePushController::class, 'send']);
});
