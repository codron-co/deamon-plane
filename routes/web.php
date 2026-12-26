<?php

use App\Http\Controllers\InstagramLiveLoginController;
use App\Http\Controllers\InstagramOAuthController;
use App\Http\Controllers\Ops\AccountController;
use App\Http\Controllers\Ops\ActivityController;
use App\Http\Controllers\Ops\DeamonGitConnectionController;
use App\Http\Controllers\Ops\FleetController;
use App\Http\Controllers\Ops\GithubSettingsController;
use App\Http\Controllers\Ops\OpsJobController;
use App\Http\Controllers\Ops\OpsPaletteController;
use App\Http\Controllers\Ops\PlatformMailUnsubscribeController;
use App\Http\Controllers\Ops\PreferencesController;
use App\Http\Controllers\Ops\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/platform-mail/unsubscribe', [PlatformMailUnsubscribeController::class, 'show'])
    ->middleware('signed')
    ->name('ops.platform-mail.unsubscribe');
Route::post('/platform-mail/unsubscribe', [PlatformMailUnsubscribeController::class, 'show'])
    ->middleware('signed')
    ->name('ops.platform-mail.unsubscribe.post');

// Instagram OAuth broker for CMS sites (customers' browsers, no Plane login).
Route::get('/instagram/connect', [InstagramOAuthController::class, 'connect'])
    ->middleware('throttle:30,1')
    ->name('instagram.oauth.connect');
Route::get('/instagram/callback', [InstagramOAuthController::class, 'callback'])
    ->middleware('throttle:30,1')
    ->name('instagram.oauth.callback');

// Facebook Login of the Instagram live check, same browsers (docs/modules/instagram-live.md).
Route::middleware('throttle:30,1')->group(function (): void {
    Route::get('/instagram-live/connect/{ticket}', [InstagramLiveLoginController::class, 'connect'])
        ->where('ticket', '[0-9a-f]{48}')->name('instagram-live.connect');
    Route::get('/instagram-live/callback', [InstagramLiveLoginController::class, 'callback'])->name('instagram-live.callback');
    Route::get('/instagram-live/select', [InstagramLiveLoginController::class, 'select'])->name('instagram-live.select');
    Route::post('/instagram-live/select', [InstagramLiveLoginController::class, 'store'])->name('instagram-live.store');
});

Route::get('/instagram/veri-silme', [InstagramOAuthController::class, 'dataDeletion'])
    ->name('instagram.data-deletion');
Route::get('/instagram/veri-silme/durum/{code}', [InstagramOAuthController::class, 'deletionStatus'])
    ->where('code', '[A-Z0-9]{12}')
    ->middleware('throttle:30,1')
    ->name('instagram.data-deletion.status');
Route::get('/instagram/gizlilik', [InstagramOAuthController::class, 'privacy'])
    ->name('instagram.privacy');
Route::get('/instagram/kosullar', [InstagramOAuthController::class, 'terms'])
    ->name('instagram.terms');

Route::middleware('auth')->group(function () {
    Route::get('/', [FleetController::class, 'index'])->name('ops.fleet');
    Route::get('/activity', [ActivityController::class, 'index'])->name('ops.activity');
    Route::get('/activity/export', [ActivityController::class, 'export'])->name('ops.activity.export');
    Route::get('/activity/jobs/{job}', [ActivityController::class, 'showJob'])->name('ops.activity.jobs.show');
    Route::get('/activity/audits/{audit}', [ActivityController::class, 'showAudit'])->name('ops.activity.audits.show');
    Route::get('/palette', [OpsPaletteController::class, 'search'])->name('ops.palette');
    Route::get('/jobs', [OpsJobController::class, 'index'])->name('ops.jobs');
    Route::get('/jobs/{job}', [OpsJobController::class, 'show'])->name('ops.jobs.show');
    Route::delete('/jobs/{job}', [OpsJobController::class, 'destroy'])->name('ops.jobs.destroy');
    Route::post('/jobs/deployments/{deployment}/cancel', [OpsJobController::class, 'cancelDeployment'])
        ->name('ops.jobs.deployments.cancel');
    Route::post('/jobs/deployments/{deployment}/force-start', [OpsJobController::class, 'forceStartDeployment'])
        ->name('ops.jobs.deployments.force-start');
    Route::post('/jobs/coolify-deployments/{uuid}/cancel', [OpsJobController::class, 'cancelCoolifyDeployment'])
        ->where('uuid', '[A-Za-z0-9_-]+')
        ->name('ops.jobs.coolify.cancel');
    Route::post('/jobs/coolify-deployments/{uuid}/force-start', [OpsJobController::class, 'forceStartCoolifyDeployment'])
        ->where('uuid', '[A-Za-z0-9_-]+')
        ->name('ops.jobs.coolify.force-start');
    require __DIR__.'/ops/sites.php';
    require __DIR__.'/ops/site-packages.php';
    require __DIR__.'/ops/site-orders.php';
    require __DIR__.'/ops/automation-market.php';
    require __DIR__.'/ops/domains.php';
    require __DIR__.'/ops/coolify.php';
    require __DIR__.'/ops/cloudflare.php';
    require __DIR__.'/ops/mail-customers.php';
    require __DIR__.'/ops/mail-servers.php';
    require __DIR__.'/ops/mail-packages.php';
    require __DIR__.'/ops/billing.php';
    require __DIR__.'/ops/deskron.php';
    require __DIR__.'/ops/trusted-ips.php';
    require __DIR__.'/ops/bot-shield.php';
    require __DIR__.'/ops/site-assistant.php';
    require __DIR__.'/ops/instagram.php';
    require __DIR__.'/ops/instagram-live.php';
    require __DIR__.'/ops/search-console.php';
    require __DIR__.'/ops/seo-pro.php';
    require __DIR__.'/ops/push-gateway.php';
    require __DIR__.'/ops/deamon-mcp.php';
    require __DIR__.'/ops/themes.php';
    require __DIR__.'/ops/rollouts.php';
    require __DIR__.'/ops/databases.php';

    Route::get('/account', [AccountController::class, 'show'])->name('ops.account.show');
    Route::put('/account', [AccountController::class, 'update'])->name('ops.account.update');
    Route::put('/account/password', [AccountController::class, 'updatePassword'])->name('ops.account.password');
    Route::post('/account/avatar', [AccountController::class, 'updateAvatar'])->name('ops.account.avatar');
    Route::delete('/account/avatar', [AccountController::class, 'destroyAvatar'])->name('ops.account.avatar.destroy');
    Route::get('/account/preferences', [PreferencesController::class, 'show'])->name('ops.account.preferences');
    Route::put('/account/preferences', [PreferencesController::class, 'update'])->name('ops.account.preferences.update');
    Route::post('/account/locale', [PreferencesController::class, 'updateLocale'])->name('ops.account.locale');
    Route::get('/account/appearance', fn () => redirect()->route('ops.account.preferences'));
    Route::post('/account/appearance', [PreferencesController::class, 'updateAppearance'])->name('ops.account.appearance');

    Route::get('/settings', [SettingsController::class, 'index'])->name('ops.settings');
    Route::post('/settings', [SettingsController::class, 'update'])->name('ops.settings.update');
    Route::post('/settings/env-defaults/sync', [SettingsController::class, 'syncEnvCatalog'])->name('ops.settings.env.sync');
    Route::post('/settings/automation/{rule}', [SettingsController::class, 'toggleAutomation'])
        ->where('rule', '[a-z_]+')
        ->name('ops.settings.automation');
    Route::post('/settings/ci-gate', [SettingsController::class, 'updateCiGate'])->name('ops.settings.ci_gate');
    Route::post('/settings/coolify/test', [SettingsController::class, 'testConnection'])->name('ops.settings.coolify.test');
    Route::post('/settings/github', [GithubSettingsController::class, 'update'])->name('ops.settings.github.update');
    Route::post('/settings/github/test', [GithubSettingsController::class, 'testConnection'])->name('ops.settings.github.test');

    Route::post('/settings/deamon-git/connect', [DeamonGitConnectionController::class, 'connect'])
        ->name('ops.settings.deamon-git.connect');
    Route::get('/settings/deamon-git/callback', [DeamonGitConnectionController::class, 'callback'])
        ->name('ops.settings.deamon-git.callback');
    Route::post('/settings/deamon-git/disconnect', [DeamonGitConnectionController::class, 'disconnect'])
        ->name('ops.settings.deamon-git.disconnect');
    Route::post('/settings/deamon-git/pat', [DeamonGitConnectionController::class, 'storePat'])
        ->name('ops.settings.deamon-git.pat');
    Route::delete('/settings/deamon-git/pat', [DeamonGitConnectionController::class, 'clearPat'])
        ->name('ops.settings.deamon-git.pat.clear');
});
