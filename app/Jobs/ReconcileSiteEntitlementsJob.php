<?php

namespace App\Jobs;

use App\Enums\OpsLane;
use App\Jobs\Concerns\OnOpsLane;
use App\Models\Site;
use App\Services\AutomationMarket\AutomationMarketConfigurer;
use App\Services\SitePackages\SiteEntitlementsAgent;
use App\Services\SitePackages\SiteEntitlementsDrift;
use App\Services\TrustedIps\TrustedAgentIpState;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Hourly: push entitlements to live sites whose CMS is behind Plane's revision
 * or reports another one in health. Sites without an agreement are never
 * touched. Pushes inline, one after the other: a site that keeps failing records
 * its reason instead of filling failed_jobs, and the shared host sees one call
 * at a time. The same pass then gives a few sites the automation market address they
 * miss (AutomationMarketConfigurer), so that needs no schedule of its own.
 */
class ReconcileSiteEntitlementsJob implements ShouldQueue
{
    use OnOpsLane;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct()
    {
        $this->onLane(OpsLane::Long);
    }

    public function handle(SiteEntitlementsAgent $agent): void
    {
        Site::query()
            ->whereIn('status', TrustedAgentIpState::liveStatuses())
            ->whereHas('agreement')
            ->with('agreement')
            ->eachById(function (Site $site) use ($agent): void {
                if (! SiteEntitlementsDrift::needsPush($site)) {
                    return;
                }

                try {
                    $agent->push($site);
                } catch (Throwable) {
                    // One site's agent error must not stop the pass; the row keeps the reason.
                }
            });

        app(AutomationMarketConfigurer::class)->reconcile();
    }
}
