<?php

use App\Http\Controllers\Internal\SiteAssistantController;
use App\Http\Middleware\EnsureSiteMailSignature;
use App\Http\Middleware\LimitSitePackageBody;
use Illuminate\Support\Facades\Route;

// CMS → Plane, prefix internal/site/v1/assistant (docs/modules/site-assistant.md).
Route::middleware(['throttle:site-assistant-ip', LimitSitePackageBody::class, EnsureSiteMailSignature::class, 'throttle:site-assistant'])
    ->post('/waiting', [SiteAssistantController::class, 'waiting']);
