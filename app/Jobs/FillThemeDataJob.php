<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\Sites\ThemeDataVolume;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * One-time fill of a freshly mounted theme-data volume, after the deploy that mounted it.
 * A CMS still booting or holding its theme sync lock gets a few retries. Whatever stays
 * pending is tried again after the next deploy, or by `ops:theme-data-volume fill`.
 */
class FillThemeDataJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** Below the Redis retry_after (180). */
    public int $timeout = 150;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly string $siteId,
    ) {}

    public function uniqueId(): string
    {
        return 'theme-data-fill-'.$this->siteId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 180, 600];
    }

    public function handle(ThemeDataVolume $volume): void
    {
        $site = Site::query()->whereNotNull('theme_data_fill_pending_at')->find($this->siteId);
        if ($site === null) {
            return;
        }

        $outcome = $volume->fill($site);

        if ($outcome['result'] === ThemeDataVolume::FAILED) {
            throw new RuntimeException('Theme data fill failed for site '.$site->slug.'.');
        }
    }
}
