<?php

use App\Http\Controllers\Ops\SiteAssistantController;
use Illuminate\Support\Facades\Route;

// Site assistant: one site, and the stop for all (docs/modules/site-assistant.md).
Route::put('/sites/{site}/assistant', [SiteAssistantController::class, 'update'])->name('ops.sites.assistant.update');
Route::put('/site-assistant', [SiteAssistantController::class, 'stop'])->name('ops.site-assistant.stop');
// Its worker: on or off, and model with limits.
Route::put('/site-assistant/worker', [SiteAssistantController::class, 'worker'])->name('ops.site-assistant.worker');
Route::put('/site-assistant/settings', [SiteAssistantController::class, 'settings'])->name('ops.site-assistant.settings');
