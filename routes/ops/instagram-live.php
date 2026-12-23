<?php

use App\Http\Controllers\Ops\InstagramLiveController;
use Illuminate\Support\Facades\Route;

// Instagram live check of the sites' app notifications (docs/modules/instagram-live.md).
Route::get('/instagram-live', [InstagramLiveController::class, 'edit'])->name('ops.instagram-live.edit');
Route::put('/instagram-live', [InstagramLiveController::class, 'update'])->name('ops.instagram-live.update');
Route::post('/instagram-live/sites', [InstagramLiveController::class, 'site'])->name('ops.instagram-live.sites');
