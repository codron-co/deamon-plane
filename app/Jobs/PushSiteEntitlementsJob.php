<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\SitePackages\SiteEntitlementsAgent;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Pushes one site's package, modules and limits to its CMS. A CMS that is
 * starting gets a few retries; reasons the same body hits again (older CMS, no
 * agent secret, newer revision on the CMS, validation) are recorded and not
 * retried. The hourly ReconcileSiteEntitlementsJob picks up what is left.
 */
class PushSiteEntitlementsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const BUSY_RELEASE_SECONDS = 15;

    public int $tries = 6;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly string $siteId,
        public readonly bool $ignoreCapability = false,
    ) {}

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

    public function handle(SiteEntitlementsAgent $agent): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null) {
            return;
        }

        $ok = $agent->push($site, retryConnection: true, ignoreCapability: $this->ignoreCapability);
        if ($ok === null) {
            // Another push for this site is running; it may hold an older revision. Try again shortly.
            $this->release(self::BUSY_RELEASE_SECONDS);

            return;
        }

        $error = (string) $site->agreement?->push_error;
        if ($ok || $error === '' || in_array($error, SiteEntitlementsAgent::PERMANENT_ERRORS, true) || str_starts_with($error, 'validation_failed')) {
            return;
        }

        throw new RuntimeException('Entitlement push failed for site '.$site->id.'.');
    }
}
