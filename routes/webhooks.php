<?php

use App\Http\Controllers\Webhooks\CoolifyWebhookController;
use App\Http\Controllers\Webhooks\GitHubWebhookController;
use App\Http\Controllers\Webhooks\InstagramLiveMetaController;
use App\Http\Controllers\Webhooks\InstagramMetaController;
use App\Http\Controllers\Webhooks\SiteOrderWebhookController;
use App\Http\Middleware\VerifyCoolifyWebhook;
use App\Http\Middleware\VerifyGitHubWebhook;
use App\Http\Middleware\VerifySiteOrderWebhook;
use Illuminate\Support\Facades\Route;

Route::post('/coolify', CoolifyWebhookController::class)
    ->middleware(['throttle:60,1', VerifyCoolifyWebhook::class])
    ->name('coolify');

Route::post('/github', GitHubWebhookController::class)
    ->middleware(['throttle:60,1', VerifyGitHubWebhook::class])
    ->name('github');

// Meta (Instagram business login settings): signed_request, verified in the controller.
Route::post('/instagram/deauthorize', [InstagramMetaController::class, 'deauthorize'])
    ->middleware('throttle:60,1')
    ->name('instagram.deauthorize');

Route::post('/instagram/data-deletion', [InstagramMetaController::class, 'dataDeletion'])
    ->middleware('throttle:60,1')
    ->name('instagram.data-deletion');

// Meta (Facebook Login of the Instagram live check): signed_request, verified in the controller.
Route::post('/instagram-live/deauthorize', [InstagramLiveMetaController::class, 'deauthorize'])
    ->middleware('throttle:60,1')
    ->name('instagram-live.deauthorize');
Route::post('/instagram-live/data-deletion', [InstagramLiveMetaController::class, 'dataDeletion'])
    ->middleware('throttle:60,1')
    ->name('instagram-live.data-deletion');

// Paid orders and renewals of the shop (docs/modules/site-orders.md). 404 until a secret is stored.
Route::post('/site-orders', SiteOrderWebhookController::class)
    ->middleware(['throttle:60,1', VerifySiteOrderWebhook::class])
    ->name('site-orders');
