<?php

use App\Jobs\AdvanceSiteOrdersJob;
use App\Jobs\CollectComailRateLimitHitsJob;
use App\Jobs\DispatchSiteHealthChecksJob;
use App\Jobs\ExpireMailSubscriptionsJob;
use App\Jobs\KickStalledFleetRolloutsJob;
use App\Jobs\ReconcileComailPushJob;
use App\Jobs\ReconcileDeskronPushJob;
use App\Jobs\ReconcileInstagramPushJob;
use App\Jobs\ReconcileMailPushJob;
use App\Jobs\ReconcileSiteEntitlementsJob;
use App\Jobs\ReconcileSiteSearchIntegrationsJob;
use App\Jobs\ReconcileSiteTurnstileJob;
use App\Jobs\ReconcileTrustedIpsPushJob;
use App\Jobs\RefreshMailCustomerUsageJob;
use App\Jobs\RefreshSearchHostProofsJob;
use App\Jobs\RunSiteAssistantJob;
use App\Jobs\RunSiteOrderBillingJob;
use App\Jobs\StartWaitingDeploysJob;
use App\Models\ComailRateLimitEvent;
use App\Models\OpsNotification;
use App\Models\PushDailyCount;
use App\Models\PushRequest;
use App\Models\SiteAssistantRun;
use App\Models\SitePackageRequestReceipt;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$pollMinutes = (int) config('ops.agent.poll_minutes', 10);
$pollMinutes = min(15, max(5, $pollMinutes));

Schedule::job(new DispatchSiteHealthChecksJob)
    ->cron(sprintf('*/%d * * * *', $pollMinutes))
    ->name('ops-site-agent-health')
    ->withoutOverlapping();

// Coolify env catalogs follow the CMS `.env.production.example` per branch. The GitHub push
// webhook refreshes immediately; this hourly pass covers missed webhooks.
Schedule::command('ops:sync-env-catalog')
    ->hourly()
    ->name('ops-sync-env-catalog')
    ->withoutOverlapping();

// A CMS that was not yet running POST /deskron/configure answered 405 and
// stayed unconfigured with nothing to try again, so its support broke on the
// next deploy. This pass re-pushes to whatever the key has not reached yet.
Schedule::job(new ReconcileDeskronPushJob)
    ->hourly()
    ->name('ops-deskron-push-reconcile')
    ->withoutOverlapping();

// Instagram: a CMS that reaches 1.2.76 after the app was configured reports
// instagram.oauth_configured=false; push it the connect URL.
Schedule::job(new ReconcileInstagramPushJob)
    ->hourly()
    ->name('ops-instagram-push-reconcile')
    ->withoutOverlapping();

// Arama & Analitik: saves push at once (PushSiteSearchIntegrationsJob); this pass
// re-pushes whatever a down or older CMS did not accept yet.
Schedule::job(new ReconcileSiteSearchIntegrationsJob)
    ->hourly()
    ->name('ops-search-integrations-reconcile')
    ->withoutOverlapping();

// Bot koruması (Turnstile): alan adı değişen siteyi widget'larla eşitler, CMS'in
// almadığı ya da health'te farklı anahtar bildirdiği gönderimi yeniden iter.
Schedule::job(new ReconcileSiteTurnstileJob)
    ->hourlyAt(25)
    ->name('ops-turnstile-reconcile')
    ->withoutOverlapping();

// Trusted agent IPs (Turnstile skip for the operator's own agents): re-push the
// platform list to live sites that missed it (CMS down, older CMS now upgraded,
// count drift after a restore).
Schedule::job(new ReconcileTrustedIpsPushJob)
    ->hourlyAt(28)
    ->name('ops-trusted-ips-reconcile')
    ->withoutOverlapping();

// Site packages: push the entitlements to live sites whose CMS is behind (down at save
// time, older CMS now upgraded) or reports another revision. No agreement = no call.
Schedule::job(new ReconcileSiteEntitlementsJob)
    ->hourlyAt(50)
    ->name('ops-site-entitlements-reconcile')
    ->withoutOverlapping();

// Search Console: renew the host proofs of the sites with SEO+ before a request needs them.
Schedule::job(new RefreshSearchHostProofsJob)
    ->hourlyAt(40)
    ->name('ops-search-host-proofs')
    ->withoutOverlapping();

// CoMail: re-push the configure to CMSes with a CoMail domain whose last push
// failed or never happened (older CMS, container down during enrollment).
Schedule::job(new ReconcileComailPushJob)
    ->hourlyAt(35)
    ->name('ops-comail-push-reconcile')
    ->withoutOverlapping();

// CoMail: sends refused by the hourly limit, from mailcow's log (read only). Finds the
// domains that send in bulk; the log is short, so it is read often.
Schedule::job(new CollectComailRateLimitHitsJob)
    ->everyTenMinutes()
    ->name('ops-comail-rate-limit-hits')
    ->withoutOverlapping();

// Mail-only customers: mailbox count and storage of the customer list, from mailcow (read only).
Schedule::call(static fn () => RefreshMailCustomerUsageJob::dispatchAll())
    ->hourlyAt(20)
    ->name('ops-mail-customer-usage')
    ->withoutOverlapping();

// Platform SMTP (password reset, invites, reports, bulletins) and the site's own
// SMTP: re-push to active sites that never accepted them (CMS not up yet at
// provision, older code, container down) or whose last push failed.
Schedule::job(new ReconcileMailPushJob)
    ->hourlyAt(45)
    ->name('ops-mail-push-reconcile')
    ->withoutOverlapping();

// CoMail billing: ended periods -> grace -> default package; stale checkouts and EFT orders expire.
Schedule::job(new ExpireMailSubscriptionsJob)
    ->dailyAt('03:55')
    ->name('ops-comail-billing-expiry')
    ->withoutOverlapping();

// Scraping credits: monthly periods renew per wallet (anchored to its own start, no
// roll-over); expired add-on packs are zeroed. Hourly so a period never waits long.
Schedule::command('scraper:renew-periods')
    ->hourlyAt(15)
    ->name('ops-scraper-renew-periods')
    ->withoutOverlapping();

// Scraping reservations the worker never settled or released are refunded.
Schedule::command('scraper:release-stale')
    ->everyFifteenMinutes()
    ->name('ops-scraper-release-stale')
    ->withoutOverlapping();

// Work left mid-way (killed worker, lost webhook, timeout) is closed or re-read
// so the deploy gate and the operator can move on. Reads Coolify, never mutates it.
Schedule::command('ops:watchdog')
    ->everyFiveMinutes()
    ->name('ops-watchdog')
    ->withoutOverlapping(10);

// Plane deploy line: single-site deploys that found the per-server build cap
// full wait as `waiting` rows. A finishing build kicks the line at once
// (Deployment saved hook); this tick is the safety net for everything else.
Schedule::job(new StartWaitingDeploysJob)
    ->everyMinute()
    ->name('ops-deploy-queue')
    ->withoutOverlapping(5);

// Queued ops alerts keep a delivery record; old rows are dropped after 90 days.
Schedule::command('model:prune', ['--model' => [OpsNotification::class]])
    ->dailyAt('03:10')
    ->timezone(config('app.timezone'))
    ->name('ops-prune-notifications')
    ->withoutOverlapping();

// Refused CoMail sends are kept for 90 days.
Schedule::command('model:prune', ['--model' => [ComailRateLimitEvent::class]])
    ->dailyAt('03:15')
    ->timezone(config('app.timezone'))
    ->name('ops-prune-comail-rate-limit-events')
    ->withoutOverlapping();

// Push gateway: answers are kept for a day, daily counts for 90 days.
Schedule::command('model:prune', ['--model' => [PushRequest::class, PushDailyCount::class]])
    ->dailyAt('03:25')
    ->timezone(config('app.timezone'))
    ->name('ops-prune-push')
    ->withoutOverlapping();

// SEO Pro: answers are kept for a day, usage rows for 13 months. Hourly, so a day stays a day.
Schedule::command('seo-pro:prune')
    ->hourlyAt(5)
    ->name('ops-seo-pro-prune')
    ->withoutOverlapping();

// Bank receipts of decided package requests: approved 1 year, declined 30 days
// (ops.package_requests). Before the nightly dump, so it does not hold them again.
Schedule::command('model:prune', ['--model' => [SitePackageRequestReceipt::class]])
    ->dailyAt('03:20')
    ->timezone(config('app.timezone'))
    ->name('ops-prune-package-receipts')
    ->withoutOverlapping();

// Plane's own database holds every connection credential and site agent secret.
// A nightly dump on its own volume; restore steps: docs/runbooks/plane-db-backup.md.
Schedule::command('ops:backup-db')
    ->dailyAt('03:30')
    ->timezone(config('app.timezone'))
    ->name('ops-backup-db')
    ->withoutOverlapping();

// Sites summary tiles show the change since the previous day. Late evening so
// the row reflects the day's end state; an upsert, so a manual run is harmless.
Schedule::command('ops:snapshot-fleet')
    ->dailyAt('23:50')
    ->timezone(config('app.timezone'))
    ->name('ops-snapshot-fleet')
    ->withoutOverlapping();

// CI-gated fleet rollouts advance by re-queueing themselves; a worker restart or a
// Plane deploy can drop that chain. Every 5 minutes, stalled open rollouts get a tick.
Schedule::job(new KickStalledFleetRolloutsJob)
    ->everyFiveMinutes()
    ->name('ops-fleet-rollout-watchdog')
    ->withoutOverlapping();

// Self-service sites (docs/modules/site-orders.md). All of it returns at once while the switch is off.
Schedule::job(new AdvanceSiteOrdersJob)
    ->everyMinute()
    ->name('ops-site-orders-advance')
    ->withoutOverlapping(5);

Schedule::job(new RunSiteOrderBillingJob)
    ->dailyAt('09:10')
    ->timezone(config('app.timezone'))
    ->name('ops-site-orders-billing')
    ->withoutOverlapping();

// Site assistant (docs/modules/site-assistant.md): one job per site with a waiting request. Off by default.
Schedule::call(static fn () => RunSiteAssistantJob::dispatchWaiting())
    ->everyMinute()
    ->name('ops-site-assistant')
    ->withoutOverlapping(5);

Schedule::command('model:prune', ['--model' => [SiteAssistantRun::class]])
    ->dailyAt('03:15')
    ->timezone(config('app.timezone'))
    ->name('ops-prune-site-assistant-runs')
    ->withoutOverlapping();
