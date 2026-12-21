<?php

use App\Http\Controllers\Ops\DeamonMcpController;
use Illuminate\Support\Facades\Route;

Route::get('/deamon-mcp', [DeamonMcpController::class, 'index'])->name('ops.deamon-mcp.index');
Route::put('/deamon-mcp/settings', [DeamonMcpController::class, 'updateSettings'])->name('ops.deamon-mcp.settings');
Route::post('/deamon-mcp/connections/{connection}/revoke', [DeamonMcpController::class, 'revoke'])
    ->whereUlid('connection')
    ->name('ops.deamon-mcp.revoke');
