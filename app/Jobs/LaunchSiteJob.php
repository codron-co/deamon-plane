<?php

namespace App\Jobs;

use App\Enums\OpsLane;
use App\Jobs\Concerns\OnOpsLane;
use App\Services\SiteOrders\SiteLauncher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One go at the open steps of an order (SiteLauncher). It never retries itself: the next minute
 * AdvanceSiteOrdersJob sends another one while the order is launching.
 */
class LaunchSiteJob implements ShouldBeUnique, ShouldQueue
{
    use OnOpsLane;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 150;

    public int $uniqueFor = 180;

    public function __construct(public readonly string $orderId)
    {
        $this->onLane(OpsLane::Critical);
    }

    public function uniqueId(): string
    {
        return $this->orderId;
    }

    public function handle(SiteLauncher $launcher): void
    {
        $launcher->advance($this->orderId);
    }
}
