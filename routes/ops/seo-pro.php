<?php

use App\Http\Controllers\Ops\SeoProSettingsController;
use App\Models\SeoProProvider;
use Illuminate\Support\Facades\Route;

// Providers, spend cap and use of the paid SEO measurements (docs/modules/seo-pro.md).
Route::get('/seo-pro', [SeoProSettingsController::class, 'edit'])->name('ops.seo-pro.edit');
Route::put('/seo-pro', [SeoProSettingsController::class, 'update'])->name('ops.seo-pro.update');
Route::put('/seo-pro/providers/{provider}', [SeoProSettingsController::class, 'provider'])
    ->whereIn('provider', SeoProProvider::SLUGS)->name('ops.seo-pro.provider');
Route::post('/seo-pro/providers/{provider}/test', [SeoProSettingsController::class, 'test'])
    ->whereIn('provider', SeoProProvider::SLUGS)->middleware('throttle:20,1')->name('ops.seo-pro.test');
