<?php

namespace App\Jobs;

use App\Enums\OpsLane;
use App\Jobs\Concerns\OnOpsLane;
use App\Models\Site;
use App\Services\SiteAssistant\AssistantQueue;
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

    public function handle(AssistantQueue $queue, AssistantWorker $worker): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null || AssistantWorker::blocked() !== null || AssistantPause::reason() !== null || AssistantPause::holds($site)) {
            return;
        }
        $requests = $queue->requests($site);
        if (! $requests->ok) {
            AssistantPause::site($site);

            return;
        }
        $first = $requests->data['requests'][0]['id'] ?? null;
        if ($first === null) {
            return;
        }
        $outcome = $worker->run($site, $first);
        // The site takes no claim now (limit of the day, switched off there): no use asking every minute.
        if ($outcome->requestText === null && in_array($outcome->reason, ['daily_limit', 'assistant_disabled', 'not_there', 'timeout', 'already_claimed'], true)) {
            AssistantPause::site($site);
        }
    }
}
