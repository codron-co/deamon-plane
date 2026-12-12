<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\Sites\ThemeDataVolume;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * One-time fill of a freshly mounted theme-data volume, queued by the health poll
 * ({@see ThemeDataVolume::fillFromHealth()}). No queue retries: a site that stays pending
 * (CMS busy, agent down) is queued again by a later poll, and the reason is on the site.
 */
class FillThemeDataJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Below the Redis retry_after (180). */
    public int $timeout = 150;

    /** Delay (60 s) plus timeout, with room for a busy queue. */
    public int $uniqueFor = 900;

    public function __construct(
        public readonly string $siteId,
    ) {}

    public function uniqueId(): string
    {
        return 'theme-data-fill-'.$this->siteId;
    }

    public function handle(ThemeDataVolume $volume): void
    {
        $site = Site::query()->whereNotNull('theme_data_fill_pending_at')->find($this->siteId);
        if ($site === null) {
            return;
        }

        $outcome = $volume->fill($site);

        if ($outcome['result'] !== ThemeDataVolume::FILLED) {
            Log::warning('site.theme_data_fill_pending', [
                'site_id' => $site->id,
                'site_slug' => $site->slug,
                'result' => $outcome['result'],
                'error' => $outcome['error'],
            ]);
        }
    }
}
