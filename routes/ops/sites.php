<?php

use App\Http\Controllers\Ops\DeploymentDiagnosisController;
use App\Http\Controllers\Ops\DeploymentShowController;
use App\Http\Controllers\Ops\SiteAdminController;
use App\Http\Controllers\Ops\SiteAgentPassController;
use App\Http\Controllers\Ops\SiteAppHealthController;
use App\Http\Controllers\Ops\SiteCloudflareController;
use App\Http\Controllers\Ops\SiteController;
use App\Http\Controllers\Ops\SiteCoolifyOpsController;
use App\Http\Controllers\Ops\SiteDetailController;
use App\Http\Controllers\Ops\SiteDomainController;
use App\Http\Controllers\Ops\SiteEnvController;
use App\Http\Controllers\Ops\SiteListPreferencesController;
use App\Http\Controllers\Ops\SiteModuleController;
use App\Http\Controllers\Ops\SitePublishStatusController;
use App\Http\Controllers\Ops\SiteScraperController;
use App\Http\Controllers\Ops\SiteSearchIntegrationsController;
use App\Http\Controllers\Ops\SiteTagController;
use App\Http\Controllers\Ops\SiteThemeController;
use App\Http\Controllers\Ops\SiteTurnstileController;
use App\Http\Controllers\Ops\SiteTwoFactorPolicyController;
use Illuminate\Support\Facades\Route;

Route::get('/sites', [SiteController::class, 'index'])->name('ops.sites');
Route::get('/sites/create', [SiteController::class, 'create'])->name('ops.sites.create');
Route::get('/sites/archived', [SiteController::class, 'archived'])->name('ops.sites.archived');
Route::post('/sites/{site}/restore', [SiteController::class, 'restore'])->withTrashed()->name('ops.sites.restore');
Route::post('/sites', [SiteController::class, 'store'])->name('ops.sites.store');
Route::post('/sites/list-preferences', [SiteListPreferencesController::class, 'update'])->name('ops.sites.list-preferences');
Route::delete('/sites/list-preferences', [SiteListPreferencesController::class, 'destroy'])->name('ops.sites.list-preferences.reset');
Route::post('/sites/list-mode', [SiteListPreferencesController::class, 'updateMode'])->name('ops.sites.list-mode');
Route::post('/sites/list-views', [SiteListPreferencesController::class, 'storeView'])->name('ops.sites.list-views.store');
Route::delete('/sites/list-views/{view}', [SiteListPreferencesController::class, 'destroyView'])->name('ops.sites.list-views.destroy');
Route::post('/sites/bulk/publish-status', [SitePublishStatusController::class, 'bulkUpdate'])->name('ops.sites.bulk.publish-status');
Route::post('/sites/bulk/compose', [SiteCoolifyOpsController::class, 'bulkMigrateCompose'])->name('ops.sites.bulk.compose');
Route::post('/sites/bulk/auto-deploy', [SiteCoolifyOpsController::class, 'bulkAutoDeploy'])->name('ops.sites.bulk.auto-deploy');
Route::post('/sites/bulk/deploy-gate', [SiteCoolifyOpsController::class, 'bulkDeployGate'])->name('ops.sites.bulk.deploy-gate');
Route::post('/sites/bulk/domain-labels', [SiteCoolifyOpsController::class, 'bulkDomainLabels'])->name('ops.sites.bulk.domain-labels');
Route::post('/sites/bulk/deploy', [SiteCoolifyOpsController::class, 'bulkDeploy'])->name('ops.sites.bulk.deploy');
Route::post('/sites/bulk/follow-head', [SiteCoolifyOpsController::class, 'bulkFollowHead'])->name('ops.sites.bulk.follow-head');
Route::post('/sites/bulk/update-head', [SiteCoolifyOpsController::class, 'bulkUpdateHead'])->name('ops.sites.bulk.update-head');
Route::post('/sites/bulk/pin', [SiteCoolifyOpsController::class, 'bulkPin'])->name('ops.sites.bulk.pin');
Route::post('/sites/bulk/channel', [SiteCoolifyOpsController::class, 'bulkChannel'])->name('ops.sites.bulk.channel');
Route::get('/sites/bulk/channel', [SiteCoolifyOpsController::class, 'redirectGetBulkChannel'])->name('ops.sites.bulk.channel.get');
Route::post('/sites/bulk/sync', [SiteCoolifyOpsController::class, 'bulkSync'])->name('ops.sites.bulk.sync');
Route::get('/sites/bulk/sync', [SiteCoolifyOpsController::class, 'redirectGetBulkSync'])->name('ops.sites.bulk.sync.get');
Route::post('/sites/bulk/live-sync', [SiteCoolifyOpsController::class, 'liveSync'])->name('ops.sites.live-sync');
Route::get('/sites/bulk/live-sync', [SiteCoolifyOpsController::class, 'redirectGetLiveSync'])->name('ops.sites.live-sync.get');
Route::post('/sites/bulk/app-health-fix', [SiteAppHealthController::class, 'bulkFix'])->name('ops.sites.bulk.app-health-fix');
Route::post('/sites/bulk/agent-secret', [SiteController::class, 'bulkInjectAgentSecret'])->name('ops.sites.bulk.agent-secret');
Route::post('/sites/bulk/tags', [SiteTagController::class, 'bulk'])->name('ops.sites.bulk.tags');
Route::post('/sites/bulk/importance', [SiteTagController::class, 'bulkImportance'])->name('ops.sites.bulk.importance');
Route::post('/site-tags/{tag}', [SiteTagController::class, 'update'])->name('ops.site-tags.update');
Route::post('/site-tags/{tag}/delete', [SiteTagController::class, 'destroy'])->name('ops.site-tags.destroy');
Route::post('/sites/bulk/purge', [SiteCoolifyOpsController::class, 'bulkPurge'])->name('ops.sites.bulk.purge');
Route::get('/sites/{site}/coolify-ops/panel', [SiteCoolifyOpsController::class, 'panel'])->name('ops.sites.coolify-ops.panel');
Route::get('/sites/{site}/env/panel', [SiteEnvController::class, 'panel'])->name('ops.sites.env.panel');
Route::post('/sites/{site}/env/fix', [SiteEnvController::class, 'fix'])->name('ops.sites.env.fix');
Route::post('/sites/{site}/env', [SiteEnvController::class, 'set'])->name('ops.sites.env.set');
Route::delete('/sites/{site}/env', [SiteEnvController::class, 'destroy'])->name('ops.sites.env.destroy');
Route::post('/sites/{site}/compose', [SiteCoolifyOpsController::class, 'migrateCompose'])->name('ops.sites.compose');
Route::post('/sites/{site}/auto-deploy', [SiteCoolifyOpsController::class, 'autoDeploy'])->name('ops.sites.auto-deploy');
Route::post('/sites/{site}/deploy-gate', [SiteCoolifyOpsController::class, 'deployGate'])->name('ops.sites.deploy-gate');
Route::post('/sites/{site}/deploy-canary', [SiteCoolifyOpsController::class, 'deployCanary'])->name('ops.sites.deploy-canary');
Route::post('/sites/{site}/pin', [SiteCoolifyOpsController::class, 'pin'])->name('ops.sites.pin');
Route::post('/sites/{site}/follow-head', [SiteCoolifyOpsController::class, 'followHead'])->name('ops.sites.follow-head');
Route::post('/sites/{site}/update-head', [SiteCoolifyOpsController::class, 'updateHead'])->name('ops.sites.update-head');
Route::post('/sites/{site}/deploy', [SiteCoolifyOpsController::class, 'deploy'])->name('ops.sites.deploy');
Route::post('/sites/{site}/sync', [SiteCoolifyOpsController::class, 'sync'])->name('ops.sites.sync');
Route::get('/sites/{site}/sync', [SiteCoolifyOpsController::class, 'redirectGetSync'])->name('ops.sites.sync.get');
Route::post('/sites/{site}/live-sync', [SiteCoolifyOpsController::class, 'liveSyncOne'])->name('ops.sites.live-sync.one');
Route::get('/sites/{site}/live-sync', [SiteCoolifyOpsController::class, 'redirectGetLiveSyncOne'])->name('ops.sites.live-sync.one.get');
Route::post('/sites/{site}/activate', [SiteController::class, 'activate'])->name('ops.sites.activate');
Route::post('/sites/{site}/deactivate', [SiteController::class, 'deactivate'])->name('ops.sites.deactivate');
Route::get('/sites/{site}', SiteDetailController::class)->name('ops.sites.show');
Route::get('/sites/{site}/deployments/{deployment}', DeploymentShowController::class)
    ->scopeBindings()
    ->name('ops.sites.deployments.show');
Route::post('/sites/{site}/deployments/{deployment}/diagnose', DeploymentDiagnosisController::class)
    ->scopeBindings()
    ->name('ops.sites.deployments.diagnose');
Route::post('/sites/{site}/deployments/{deployment}/cancel-waiting', [SiteCoolifyOpsController::class, 'cancelWaiting'])
    ->scopeBindings()
    ->name('ops.sites.deployments.cancel-waiting');
Route::get('/sites/{site}/edit', [SiteController::class, 'edit'])->name('ops.sites.edit');
Route::put('/sites/{site}', [SiteController::class, 'update'])->name('ops.sites.update');
Route::post('/sites/{site}/provision', [SiteController::class, 'provision'])->name('ops.sites.provision');
Route::post('/sites/{site}/cloudflare/zone', [SiteCloudflareController::class, 'store'])->name('ops.sites.cloudflare.zone');
Route::post('/sites/{site}/cloudflare/dns', [SiteCloudflareController::class, 'confirmDns'])->name('ops.sites.cloudflare.dns');
Route::post('/sites/{site}/domains', [SiteDomainController::class, 'store'])->name('ops.sites.domains.store');
Route::delete('/sites/{site}/domains/{domain}', [SiteDomainController::class, 'destroy'])
    ->scopeBindings()
    ->name('ops.sites.domains.destroy');
Route::post('/sites/{site}/domains/{domain}/primary', [SiteDomainController::class, 'promote'])
    ->scopeBindings()
    ->name('ops.sites.domains.primary');
Route::patch('/sites/{site}/domains/{domain}/redirect', [SiteDomainController::class, 'redirect'])
    ->scopeBindings()
    ->name('ops.sites.domains.redirect');
Route::post('/sites/{site}/channel', [SiteController::class, 'switchChannel'])->name('ops.sites.channel');
Route::post('/sites/{site}/health', [SiteController::class, 'checkHealth'])->name('ops.sites.health');
Route::post('/sites/{site}/publish-status', [SitePublishStatusController::class, 'update'])->name('ops.sites.publish-status');
Route::post('/sites/{site}/app-health', [SiteAppHealthController::class, 'refresh'])->name('ops.sites.app-health');
Route::post('/sites/{site}/app-health/fix', [SiteAppHealthController::class, 'fix'])->name('ops.sites.app-health.fix');
Route::post('/sites/{site}/agent-secret', [SiteController::class, 'injectAgentSecret'])->name('ops.sites.agent-secret');
Route::post('/sites/{site}/mail', [SiteController::class, 'assignMail'])->name('ops.sites.mail');
Route::post('/sites/{site}/platform-mail', [SiteController::class, 'assignPlatformMail'])->name('ops.sites.platform-mail');
Route::post('/sites/{site}/mail-order', [SiteController::class, 'refreshMailOrder'])->name('ops.sites.mail-order');
Route::post('/sites/{site}/mail-configure', [SiteController::class, 'resendMailConfigure'])->name('ops.sites.mail-configure');
Route::post('/sites/{site}/mailbox-requests/{mailboxRequest}/fulfill', [SiteController::class, 'fulfillMailboxRequest'])->name('ops.sites.mailbox-requests.fulfill');
Route::post('/sites/{site}/mailbox-requests/{mailboxRequest}/reject', [SiteController::class, 'rejectMailboxRequest'])->name('ops.sites.mailbox-requests.reject');
Route::post('/sites/{site}/search-integrations', [SiteSearchIntegrationsController::class, 'update'])->name('ops.sites.search-integrations.update');
Route::post('/sites/{site}/search-integrations/pull', [SiteSearchIntegrationsController::class, 'pull'])->name('ops.sites.search-integrations.pull');
Route::post('/sites/{site}/search-integrations/push', [SiteSearchIntegrationsController::class, 'push'])->name('ops.sites.search-integrations.push');
Route::post('/sites/{site}/two-factor', [SiteTwoFactorPolicyController::class, 'update'])->name('ops.sites.two-factor.update');
Route::post('/sites/{site}/two-factor/pull', [SiteTwoFactorPolicyController::class, 'pull'])->name('ops.sites.two-factor.pull');
Route::post('/sites/{site}/turnstile', [SiteTurnstileController::class, 'update'])->name('ops.sites.turnstile.update');
Route::post('/sites/{site}/turnstile/sync', [SiteTurnstileController::class, 'sync'])->name('ops.sites.turnstile.sync');
Route::post('/sites/{site}/themes', [SiteThemeController::class, 'assign'])->name('ops.sites.themes.assign');
Route::post('/sites/{site}/themes/{installation}/update', [SiteThemeController::class, 'update'])->name('ops.sites.themes.update');
Route::post('/sites/{site}/themes/{installation}/sync', [SiteThemeController::class, 'sync'])->name('ops.sites.themes.sync');
Route::post('/sites/{site}/themes/{installation}/sync-rollback', [SiteThemeController::class, 'rollbackSync'])->name('ops.sites.themes.sync-rollback');
Route::post('/sites/{site}/themes/{installation}/files-rollback', [SiteThemeController::class, 'rollbackFiles'])->name('ops.sites.themes.files-rollback');
Route::post('/sites/{site}/themes/{installation}/activate', [SiteThemeController::class, 'activate'])->name('ops.sites.themes.activate');
Route::post('/sites/{site}/themes/{installation}/reinstall', [SiteThemeController::class, 'reinstall'])->name('ops.sites.themes.reinstall');
Route::delete('/sites/{site}/themes/{installation}', [SiteThemeController::class, 'remove'])->name('ops.sites.themes.remove');
Route::post('/sites/{site}/themes/{installation}/auto-update', [SiteThemeController::class, 'autoUpdate'])->name('ops.sites.themes.auto-update');
Route::get('/sites/{site}/modules/panel', [SiteModuleController::class, 'panel'])->name('ops.sites.modules.panel');
Route::get('/sites/{site}/modules', [SiteModuleController::class, 'index'])->name('ops.sites.modules.index');
Route::post('/sites/{site}/modules', [SiteModuleController::class, 'update'])->name('ops.sites.modules.update');
Route::get('/sites/{site}/scraper', [SiteScraperController::class, 'show'])->name('ops.sites.scraper.show');
Route::post('/sites/{site}/scraper/package', [SiteScraperController::class, 'package'])->name('ops.sites.scraper.package');
Route::post('/sites/{site}/scraper/credits', [SiteScraperController::class, 'grant'])->name('ops.sites.scraper.credits');
Route::post('/sites/{site}/scraper/push', [SiteScraperController::class, 'push'])->name('ops.sites.scraper.push');
Route::get('/sites/{site}/admins/panel', [SiteAdminController::class, 'panel'])->name('ops.sites.admins.panel');
Route::post('/sites/{site}/admins', [SiteAdminController::class, 'store'])->name('ops.sites.admins.store');
Route::post('/sites/{site}/admins/{remoteAdmin}/password', [SiteAdminController::class, 'resetPassword'])->name('ops.sites.admins.password');
Route::post('/sites/{site}/admins/{remoteAdmin}/password-invite', [SiteAdminController::class, 'sendPasswordInvite'])->name('ops.sites.admins.password-invite');
Route::post('/sites/{site}/admins/{remoteAdmin}/deactivate', [SiteAdminController::class, 'deactivate'])->name('ops.sites.admins.deactivate');
Route::post('/sites/{site}/admins/{remoteAdmin}/activate', [SiteAdminController::class, 'activate'])->name('ops.sites.admins.activate');
Route::delete('/sites/{site}/admins/{remoteAdmin}', [SiteAdminController::class, 'destroy'])->name('ops.sites.admins.destroy');
Route::delete('/sites/{site}/purge', [SiteController::class, 'purge'])->withTrashed()->name('ops.sites.purge');
Route::delete('/sites/{site}', [SiteController::class, 'destroy'])->name('ops.sites.destroy');

// Agent pass: one-time Turnstile-free browser session for an agent off the trusted IP list (JSON only; MCP).
Route::get('/sites/{site}/agent-pass', [SiteAgentPassController::class, 'index'])->name('ops.sites.agent-pass.index');
Route::post('/sites/{site}/agent-pass', [SiteAgentPassController::class, 'issue'])->name('ops.sites.agent-pass.issue');
Route::post('/sites/{site}/agent-pass/revoke', [SiteAgentPassController::class, 'revoke'])->name('ops.sites.agent-pass.revoke');
