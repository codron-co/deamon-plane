<?php

namespace App\Jobs;

use App\Enums\OpsLane;
use App\Jobs\Concerns\OnOpsLane;
use App\Models\Site;
use App\Models\TrustedAgentIpSetting;
use App\Services\TrustedIps\SiteTrustedIpsAgent;
use App\Services\TrustedIps\TrustedAgentIpState;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Hourly: push the trusted agent IP list to live sites that do not have the
 * current one. Covers a CMS that was down at save time, a site that was on an
 * older CMS and has since reported `trusted_ips` in health, and a CMS whose
 * reported count drifted from Plane's list (restored database).
 *
 * Pushes inline like ReconcileDeskronPushJob: a site that keeps failing records
 * its reason instead of filling failed_jobs every hour.
 */
class ReconcileTrustedIpsPushJob implements ShouldQueue
{
    use OnOpsLane;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct()
    {
        $this->onLane(OpsLane::Long);
    }

    public function handle(SiteTrustedIpsAgent $agent): void
    {
        $setting = TrustedAgentIpSetting::current();
        if (! $setting->exists) {
            return;
        }

        $count = count($setting->ips());

        Site::query()
            ->whereIn('status', TrustedAgentIpState::liveStatuses())
            ->orderBy('id')
            ->each(function (Site $site) use ($agent, $setting, $count): void {
                $state = TrustedAgentIpState::forSite($site, $setting);
                $push = match ($state) {
                    TrustedAgentIpState::PENDING, TrustedAgentIpState::FAILED => true,
                    // Older CMS until its health reports the capability after a deploy.
                    TrustedAgentIpState::CMS_TOO_OLD => $site->supportsTrustedIps(),
                    TrustedAgentIpState::IN_SYNC => ($site->reportedTrustedIps()['count'] ?? $count) !== $count,
                    default => false,
                };

                if (! $push) {
                    return;
                }

                try {
                    $agent->push($site);
                } catch (Throwable) {
                    // One site's agent error must not stop the pass; the row keeps the reason.
                }
            });
    }
}
