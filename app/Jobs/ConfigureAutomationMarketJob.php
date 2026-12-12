<?php

namespace App\Jobs;

use App\Models\AutomationMarketSite;
use App\Models\Site;
use App\Services\AutomationMarket\AutomationMarketConfigurer;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * After a deploy: gives the CMS the automation market address. A CMS that is still starting
 * gets a few retries; an older CMS is recorded and left alone.
 */
class ConfigureAutomationMarketJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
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

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(AutomationMarketConfigurer $configurer): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null || ! AutomationMarketConfigurer::needsPush($site) || $configurer->push($site, retryConnection: true)) {
            return;
        }

        $error = (string) AutomationMarketSite::query()->whereKey($site->id)->value('configure_error');
        if (! in_array($error, AutomationMarketConfigurer::PERMANENT_ERRORS, true)) {
            throw new RuntimeException('Automation market configure failed for site '.$site->id.'.');
        }
    }
}
