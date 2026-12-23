<?php

use App\Http\Controllers\Ops\PushGatewayController;
use App\Http\Controllers\Ops\SiteMobileAppController;
use Illuminate\Support\Facades\Route;

// Mobile app of a site and the central push gateway (docs/modules/push-gateway.md).
Route::get('/push-gateway', [PushGatewayController::class, 'edit'])->name('ops.push-gateway.edit');
Route::put('/push-gateway/pause', [PushGatewayController::class, 'pause'])->name('ops.push-gateway.pause');
Route::post('/push-gateway/keys', [PushGatewayController::class, 'store'])->name('ops.push-gateway.keys.store');
Route::put('/push-gateway/keys/{credential}', [PushGatewayController::class, 'replace'])->name('ops.push-gateway.keys.replace');
Route::delete('/push-gateway/keys/{credential}', [PushGatewayController::class, 'destroy'])->name('ops.push-gateway.keys.destroy');
Route::get('/sites/{site}/app', [SiteMobileAppController::class, 'show'])->name('ops.sites.app.show');
Route::put('/sites/{site}/app', [SiteMobileAppController::class, 'update'])->name('ops.sites.app.update');
Route::post('/sites/{site}/app/push', [SiteMobileAppController::class, 'push'])->name('ops.sites.app.push');
