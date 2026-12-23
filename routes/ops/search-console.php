<?php

use App\Http\Controllers\Ops\SearchConsoleSettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/search-console', [SearchConsoleSettingsController::class, 'edit'])->name('ops.search-console.edit');
Route::put('/search-console', [SearchConsoleSettingsController::class, 'update'])->name('ops.search-console.update');
Route::post('/search-console/connect', [SearchConsoleSettingsController::class, 'connect'])->name('ops.search-console.connect');
Route::get('/search-console/callback', [SearchConsoleSettingsController::class, 'callback'])
    ->middleware('throttle:30,1')
    ->name('ops.search-console.callback');
Route::delete('/search-console/connection', [SearchConsoleSettingsController::class, 'disconnect'])->name('ops.search-console.disconnect');
