<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\TrustedIps\SiteTrustedIpsAgent;
use App\Services\TrustedIps\TrustedAgentIpState;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Pushes the trusted agent IP list to one site. A CMS still booting after a
 * deploy gets a few retries; reasons the same body hits again (older CMS, no
 * agent secret, validation) are recorded and not retried. Whatever stays behind
 * is picked up by the hourly ReconcileTrustedIpsPushJob.
 */
class PushTrustedIpsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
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

    public function handle(SiteTrustedIpsAgent $agent): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null) {
            return;
        }

        $ok = $agent->push($site, retryConnection: true, ignoreCapability: $this->ignoreCapability);
        if ($ok === null) {
            // Another push for this site is running; it may hold an older list. Try again shortly.
            $this->release(self::BUSY_RELEASE_SECONDS);

            return;
        }

        if ($ok) {
            return;
        }

        $error = (string) $site->getAttribute('trusted_ips_push_error');
        if ($error === '' || in_array($error, TrustedAgentIpState::PERMANENT_ERRORS, true) || str_starts_with($error, 'validation_failed')) {
            return;
        }

        throw new RuntimeException('Trusted agent IP push failed for site '.$site->id.'.');
    }
}
