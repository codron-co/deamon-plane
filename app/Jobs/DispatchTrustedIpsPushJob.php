<?php

namespace App\Jobs;

use App\Models\Site;
use App\Models\TrustedAgentIpSetting;
use App\Services\TrustedIps\TrustedAgentIpState;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fans the trusted agent IP list out to live sites, one PushTrustedIpsJob each.
 * Jobs are spaced out (ops.trusted_ips.push_spacing_seconds): the sites share
 * one CPU-capped host, and the push is light but each CMS still boots a request.
 */
class DispatchTrustedIpsPushJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    /**
     * @param  string|null  $siteId  one site only (re-sync); null = every live site
     */
    public function __construct(public readonly ?string $siteId = null) {}

    public function handle(): void
    {
        $setting = TrustedAgentIpSetting::current();
        if (! $setting->exists) {
            return;
        }

        $spacing = max(0, (int) config('ops.trusted_ips.push_spacing_seconds', 2));
        $index = 0;

        Site::query()
            ->whereIn('status', TrustedAgentIpState::liveStatuses())
            ->when($this->siteId !== null, fn ($query) => $query->whereKey($this->siteId))
            ->orderBy('id')
            ->each(function (Site $site) use (&$index, $spacing): void {
                if (! $site->hasAgentSecret()) {
                    return;
                }

                $job = PushTrustedIpsJob::dispatch((string) $site->id);
                if ($index > 0 && $spacing > 0) {
                    $job->delay(now()->addSeconds($index * $spacing));
                }
                $index++;
            });

        $setting->last_pushed_at = now();
        $setting->save();
    }
}
