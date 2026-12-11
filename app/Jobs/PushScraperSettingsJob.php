<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\Scraper\ScraperSettingsAgent;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Pushes scraping settings after the CMS `scraping` module is turned on. A CMS
 * mid-deploy answers 502 or times out for a few minutes, so retry a few times.
 */
class PushScraperSettingsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 60;

    public int $uniqueFor = 120;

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
        return [60, 180, 600];
    }

    public function handle(ScraperSettingsAgent $agent): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null) {
            return;
        }

        $error = $agent->push($site, retryConnection: true);
        // Missing config or agent secret will not fix itself by retrying.
        if ($error === null || in_array($error, ['not_configured', 'no_agent_secret', 'no_base_url', 'secret_echoed'], true)) {
            return;
        }

        throw new RuntimeException('Scraping settings push failed for site '.$site->id.'.');
    }
}
