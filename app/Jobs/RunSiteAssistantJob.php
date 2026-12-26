<?php

namespace App\Jobs;

use App\Enums\OpsLane;
use App\Jobs\Concerns\OnOpsLane;
use App\Models\Site;
use App\Models\SiteAssistantSetting;
use App\Services\SiteAssistant\AssistantQueue;
use App\Services\SiteAssistant\Worker\AssistantAlerts;
use App\Services\SiteAssistant\Worker\AssistantLedger;
use App\Services\SiteAssistant\Worker\AssistantPause;
use App\Services\SiteAssistant\Worker\AssistantWorker;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Prepares the oldest free request of one site. Never tried again by the queue: the claim on the site and
 * the money are the run's own, and what is left waiting is picked up by the next minute's dispatch.
 */
class RunSiteAssistantJob implements ShouldBeUnique, ShouldQueue
{
    use OnOpsLane;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 960;

    public function __construct(public readonly string $siteId)
    {
        $this->onLane(OpsLane::Assistant);
    }

    public function uniqueId(): string
    {
        return $this->siteId;
    }

    /** Once a minute (routes/console.php). While the worker is off this is one small query. */
    public static function dispatchWaiting(): void
    {
        if (AssistantWorker::blocked() !== null || AssistantPause::reason() !== null) {
            return;
        }
        foreach (app(AssistantQueue::class)->waitingSites() as $site) {
            if (! AssistantPause::holds($site)) {
                self::dispatch((string) $site->id);
            }
        }
    }

    public function handle(AssistantQueue $queue, AssistantWorker $worker, AssistantLedger $ledger, AssistantAlerts $alerts): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null || AssistantWorker::blocked() !== null || AssistantPause::reason() !== null || AssistantPause::holds($site)) {
            return;
        }
        $model = SiteAssistantSetting::current()->modelId();
        // Known here already: the site is not even asked.
        $limit = $ledger->full($site, $model);
        if ($limit !== null) {
            $alerts->limit($site, $limit);

            return;
        }
        // A site that does not answer steps aside by itself (AssistantQueue).
        $requests = $queue->requests($site);
        foreach ($requests->data['requests'] ?? [] as $row) {
            // One that used up its own limit is not claimed again, also when the site did not hand it over.
            if ($ledger->full($site, $model, $row['id']) === null) {
                $worker->run($site, $row['id']);

                return;
            }
        }
        if (($requests->data['requests'] ?? []) !== []) {
            AssistantPause::site($site);
        }
    }
}
