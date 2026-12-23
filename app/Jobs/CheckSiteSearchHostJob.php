<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\SearchConsole\SiteSearchHosts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Renews the host proof of one site, so its search requests need not wait for it. */
class CheckSiteSearchHostJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public readonly string $siteId) {}

    public function handle(SiteSearchHosts $hosts): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site instanceof Site && $hosts->isDue($site)) {
            $hosts->refresh($site);
        }
    }
}
