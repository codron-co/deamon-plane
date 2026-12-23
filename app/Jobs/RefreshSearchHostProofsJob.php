<?php

namespace App\Jobs;

use App\Models\SearchConsoleSetting;
use App\Models\Site;
use App\Services\SearchConsole\SiteSearchConsole;
use App\Services\SearchConsole\SiteSearchHosts;
use App\Services\SitePackages\SiteEntitlements;
use App\Services\TrustedIps\TrustedAgentIpState;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Hourly: queue a check for each live site whose package has SEO+ and whose host proof is due
 * (docs/modules/search-console.md). Spaced, because the sites share one host.
 */
class RefreshSearchHostProofsJob implements ShouldQueue
{
    use Queueable;

    public const SPACING_SECONDS = 10;

    public int $tries = 1;

    public int $timeout = 60;

    public function handle(SiteSearchHosts $hosts): void
    {
        if (! SearchConsoleSetting::current()->isConnected()) {
            return;
        }

        $index = 0;
        Site::query()
            ->whereIn('status', TrustedAgentIpState::liveStatuses())
            ->whereHas('agreement')
            ->with('agreement')
            ->eachById(function (Site $site) use ($hosts, &$index): void {
                if (SiteEntitlements::forSite($site)?->allowsModule(SiteSearchConsole::MODULE) === true && $hosts->isDue($site)) {
                    CheckSiteSearchHostJob::dispatch((string) $site->id)->delay(now()->addSeconds($index++ * self::SPACING_SECONDS));
                }
            });
    }
}
