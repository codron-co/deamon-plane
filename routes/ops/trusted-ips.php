<?php

use App\Http\Controllers\Ops\TrustedAgentIpsController;
use Illuminate\Support\Facades\Route;

// Platform-wide trusted agent IPs (Turnstile skip on every CMS); docs/modules/mcp.md (Trusted agent IPs).
Route::get('/trusted-ips', [TrustedAgentIpsController::class, 'edit'])->name('ops.trusted-ips.edit');
Route::put('/trusted-ips', [TrustedAgentIpsController::class, 'update'])->name('ops.trusted-ips.update');
Route::post('/trusted-ips/push', [TrustedAgentIpsController::class, 'push'])->name('ops.trusted-ips.push');
