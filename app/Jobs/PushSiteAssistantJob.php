<?php

namespace App\Jobs;

use App\Enums\OpsLane;
use App\Jobs\Concerns\OnOpsLane;
use App\Models\Site;
use App\Services\SiteAssistant\AssistantSwitch;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Tells one site whether the assistant may work there. The choice is read when the job runs, so a late
 * retry sends the current one. After the last try the health poll takes over.
 */
class PushSiteAssistantJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use OnOpsLane;
    use Queueable;

    public int $tries = 6;

    public int $timeout = 60;

    public int $uniqueFor = 900;

    public function __construct(public readonly string $siteId)
    {
        // A stop must not wait behind long work.
        $this->onLane(OpsLane::Critical);
    }

    public function uniqueId(): string
    {
        return $this->siteId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 60, 180, 600];
    }

    public function handle(AssistantSwitch $switch): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site !== null && ! $switch->push($site)) {
            throw new RuntimeException('Site assistant push failed for site '.$this->siteId.'.');
        }
    }
}
