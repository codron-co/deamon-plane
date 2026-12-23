<?php

namespace App\Jobs;

use App\Models\Site;
use App\Models\SiteMobileApp;
use App\Services\SiteApps\SiteAppConfigurer;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/** After a deploy: gives the CMS its app identity when it does not hold the current one. */
class ConfigureSiteAppJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(public readonly string $siteId) {}

    public function uniqueId(): string
    {
        return $this->siteId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(SiteAppConfigurer $configurer): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null || ! SiteAppConfigurer::needsPush($site)) {
            return;
        }
        $app = SiteMobileApp::forSite($site);
        if (! $configurer->push($site, $app, retryConnection: true) && ! in_array($app->configure_error, SiteAppConfigurer::PERMANENT_ERRORS, true)) {
            throw new RuntimeException('Mobile app configure failed for site '.$site->id.'.');
        }
    }
}
