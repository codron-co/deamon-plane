<?php

use App\Http\Controllers\Ops\AutomationMarketController;
use App\Http\Controllers\Ops\AutomationMarketPublisherController;
use Illuminate\Support\Facades\Route;

// Automation market (docs/modules/automation-market.md). Who may do what: AutomationMarketListingPolicy.
Route::prefix('/automation-market')->name('ops.automation-market.')->group(function (): void {
    Route::get('/', [AutomationMarketController::class, 'index'])->name('index');
    Route::get('/listings/{listing}', [AutomationMarketController::class, 'show'])->name('show');
    Route::post('/listings/{listing}/verify', [AutomationMarketController::class, 'verify'])->name('verify');
    Route::post('/listings/{listing}/unverify', [AutomationMarketController::class, 'unverify'])->name('unverify');
    Route::post('/listings/{listing}/hide', [AutomationMarketController::class, 'hide'])->name('hide');
    Route::post('/listings/{listing}/unhide', [AutomationMarketController::class, 'unhide'])->name('unhide');
    Route::post('/listings/{listing}/reports/{report}/close', [AutomationMarketController::class, 'closeReport'])
        ->whereNumber('report')->name('reports.close');

    Route::get('/publishers', [AutomationMarketPublisherController::class, 'index'])->name('publishers');
    Route::post('/publishers/{site}/official', [AutomationMarketPublisherController::class, 'official'])->name('publishers.official');
    Route::post('/publishers/{site}/block', [AutomationMarketPublisherController::class, 'block'])->name('publishers.block');
    Route::post('/publishers/{site}/unblock', [AutomationMarketPublisherController::class, 'unblock'])->name('publishers.unblock');
});
