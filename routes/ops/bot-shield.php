<?php

use App\Http\Controllers\Ops\BotShieldController;
use Illuminate\Support\Facades\Route;

// CMS bot shield ("Bot Koruması"), one site or the whole fleet; docs/modules/bot-shield.md.
Route::get('/bot-shield', [BotShieldController::class, 'index'])->name('ops.bot-shield.index');
Route::post('/bot-shield', [BotShieldController::class, 'updateFleet'])->name('ops.bot-shield.fleet');
Route::get('/sites/{site}/bot-shield/panel', [BotShieldController::class, 'panel'])->name('ops.sites.bot-shield.panel');
Route::post('/sites/{site}/bot-shield', [BotShieldController::class, 'update'])->name('ops.sites.bot-shield.update');
