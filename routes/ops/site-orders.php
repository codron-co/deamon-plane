<?php

use App\Http\Controllers\Ops\SiteOrderController;
use App\Http\Controllers\Ops\SiteOrderSettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/site-orders', [SiteOrderController::class, 'index'])->name('ops.site-orders.index');
Route::get('/site-orders/create', [SiteOrderController::class, 'create'])->name('ops.site-orders.create');
Route::post('/site-orders', [SiteOrderController::class, 'store'])->name('ops.site-orders.store');
Route::get('/site-orders/settings', [SiteOrderSettingsController::class, 'edit'])->name('ops.site-orders.settings');
Route::put('/site-orders/settings', [SiteOrderSettingsController::class, 'update'])->name('ops.site-orders.settings.update');
Route::get('/site-orders/{order}', [SiteOrderController::class, 'show'])->name('ops.site-orders.show');
Route::post('/site-orders/{order}/retry', [SiteOrderController::class, 'retry'])->name('ops.site-orders.retry');
Route::post('/site-orders/{order}/payment', [SiteOrderController::class, 'payment'])->name('ops.site-orders.payment');
