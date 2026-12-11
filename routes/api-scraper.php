<?php

use App\Http\Controllers\Internal\ScraperLedgerController;
use App\Http\Middleware\EnsureScraperServiceToken;
use Illuminate\Support\Facades\Route;

// deamon-scraper worker → Plane credit ledger, prefix api/scraper (docs/modules/scraper-credits.md).
// IP throttle first (cheap against junk), then the service token (constant-time compare).
Route::middleware(['throttle:scraper-api', EnsureScraperServiceToken::class])->group(function (): void {
    Route::post('/reserve', [ScraperLedgerController::class, 'reserve'])->name('api.scraper.reserve');
    Route::post('/settle', [ScraperLedgerController::class, 'settle'])->name('api.scraper.settle');
    Route::post('/release', [ScraperLedgerController::class, 'release'])->name('api.scraper.release');
    Route::get('/balance', [ScraperLedgerController::class, 'balance'])->name('api.scraper.balance');
});
