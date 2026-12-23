<?php

namespace App\Services\Sites;

use App\Jobs\ConfigureAutomationMarketJob;
use App\Jobs\ConfigureSiteAppJob;
use App\Jobs\ConfigureSiteMailJob;
use App\Jobs\PushPlatformMailJob;
use App\Jobs\PushSiteEntitlementsJob;
use App\Jobs\PushTrustedIpsJob;
use App\Models\PlatformMailSetting;
use App\Models\Site;
use App\Services\AutomationMarket\AutomationMarketConfigurer;
use App\Services\SiteApps\SiteAppConfigurer;
use App\Services\SitePackages\SiteEntitlementsDrift;
use App\Services\TrustedIps\TrustedAgentIpState;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Agent pushes a new CMS still needs once its container answers.
 *
 * The agent secret is written before the first build, but the CMS only exists
 * after the provision deploy finishes. Settings Plane pushes over the signed
 * agent therefore have to wait for that moment: pushed at provision start they
 * hit a site that is not up yet, and pushes without an hourly retry stayed
 * unconfigured for good (2026-10-27: four new sites never got the platform SMTP,
 * so password reset, admin invites, weekly reports and bulletins did not send).
 *
 * DeskRon, Turnstile and CoMail have their own delayed push and hourly reconcile;
 * Search Console / analytics and Instagram are pushed when an operator sets them.
 * Here: the platform SMTP, when the site has a mail server its own SMTP, and the
 * platform trusted agent IP list, the site package and the automation market address (all
 * three also after every finished deploy, see the dispatch* methods: an upgraded CMS learns them
 * without waiting an hour).
 * Each only when the site has not accepted it yet, so a later deploy pushes nothing.
 * ReconcileMailPushJob catches anything this first attempt misses.
 */
class SiteSettingsAfterDeploy
{
    public function dispatch(Site $site): void
    {
        try {
            $delay = now()->addSeconds(max(0, (int) config('ops.provision.settings_push_delay_seconds', 60)));

            if (self::needsPlatformMail($site)) {
                PushPlatformMailJob::dispatch((string) $site->id)->delay($delay);
            }

            if (self::needsSiteMail($site)) {
                ConfigureSiteMailJob::dispatch((string) $site->id)->delay($delay);
            }

            if (self::needsTrustedIps($site)) {
                PushTrustedIpsJob::dispatch((string) $site->id, ignoreCapability: true)->delay($delay);
            }

            $this->dispatchEntitlements($site);
            $this->dispatchAutomationMarket($site);
            $this->dispatchMobileApp($site);
        } catch (Throwable $exception) {
            // A settings push never fails the deploy that triggered it.
            Log::warning('site.settings_push_dispatch_failed', [
                'site_id' => $site->id,
                'site_slug' => $site->slug,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Any finished deploy: push the trusted agent IP list when the site does not have
     * the current one. The stored health still describes the CMS before the deploy,
     * so the job tries regardless and records an older CMS from its 404.
     */
    public function dispatchTrustedIps(Site $site): void
    {
        try {
            if (self::needsTrustedIps($site)) {
                $delay = now()->addSeconds(max(0, (int) config('ops.provision.settings_push_delay_seconds', 60)));
                PushTrustedIpsJob::dispatch((string) $site->id, ignoreCapability: true)->delay($delay);
            }
        } catch (Throwable $exception) {
            Log::warning('site.trusted_ips_push_dispatch_failed', [
                'site_id' => $site->id,
                'site_slug' => $site->slug,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Any finished deploy: push the site package when the CMS does not have the current
     * revision. A site without an agreement gets nothing.
     */
    public function dispatchEntitlements(Site $site): void
    {
        try {
            if (SiteEntitlementsDrift::needsPush($site, afterDeploy: true)) {
                $delay = now()->addSeconds(max(0, (int) config('ops.provision.settings_push_delay_seconds', 60)));
                PushSiteEntitlementsJob::dispatch((string) $site->id, ignoreCapability: true)->delay($delay);
            }
        } catch (Throwable $exception) {
            Log::warning('site.entitlements_push_dispatch_failed', [
                'site_id' => $site->id,
                'site_slug' => $site->slug,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Any finished deploy: give the CMS the automation market address it does not hold yet.
     */
    public function dispatchAutomationMarket(Site $site): void
    {
        try {
            if (AutomationMarketConfigurer::needsPush($site)) {
                $delay = now()->addSeconds(max(0, (int) config('ops.provision.settings_push_delay_seconds', 60)));
                ConfigureAutomationMarketJob::dispatch((string) $site->id)->delay($delay);
            }
        } catch (Throwable $exception) {
            Log::warning('site.automation_market_push_dispatch_failed', [
                'site_id' => $site->id,
                'site_slug' => $site->slug,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /** Any finished deploy: give the CMS the identity of its mobile app when it does not hold the current one. */
    public function dispatchMobileApp(Site $site): void
    {
        try {
            if (SiteAppConfigurer::needsPush($site)) {
                $delay = now()->addSeconds(max(0, (int) config('ops.provision.settings_push_delay_seconds', 60)));
                ConfigureSiteAppJob::dispatch((string) $site->id)->delay($delay);
            }
        } catch (Throwable $exception) {
            Log::warning('site.mobile_app_push_dispatch_failed', [
                'site_id' => $site->id,
                'site_slug' => $site->slug,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * A trusted agent IP list is saved in Plane and the site does not carry it:
     * never pushed, older list, last push failed, or an older CMS (a deploy may
     * have upgraded it).
     */
    public static function needsTrustedIps(Site $site): bool
    {
        return in_array(TrustedAgentIpState::forSite($site), [
            TrustedAgentIpState::PENDING,
            TrustedAgentIpState::FAILED,
            TrustedAgentIpState::CMS_TOO_OLD,
        ], true);
    }

    /**
     * The platform SMTP is ready in Plane and this site never accepted it, or
     * its last push failed.
     */
    public static function needsPlatformMail(Site $site): bool
    {
        if (! $site->hasAgentSecret()) {
            return false;
        }

        $settings = PlatformMailSetting::current();
        if (! $settings->exists || ! $settings->isReady()) {
            return false;
        }

        return self::pending($site->platform_mail_pushed_at, $site->platform_mail_push_failed_at);
    }

    /**
     * The site has a mail server and its SMTP never reached the CMS, or the last
     * attempt failed.
     */
    public static function needsSiteMail(Site $site): bool
    {
        if (! $site->hasAgentSecret() || blank($site->mail_server_id)) {
            return false;
        }

        return self::pending($site->mail_configured_at, $site->mail_configure_failed_at);
    }

    private static function pending(mixed $pushedAt, mixed $failedAt): bool
    {
        if ($pushedAt === null) {
            return true;
        }

        return $failedAt !== null && $failedAt > $pushedAt;
    }
}
