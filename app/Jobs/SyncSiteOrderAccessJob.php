<?php

namespace App\Jobs;

use App\Enums\OpsLane;
use App\Jobs\Concerns\OnOpsLane;
use App\Services\SiteOrders\SiteOrderAccess;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Stops the site of a suspended order, or starts it again after a payment (SiteOrderAccess). */
class SyncSiteOrderAccessJob implements ShouldBeUnique, ShouldQueue
{
    use OnOpsLane;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 180;

    public function __construct(public readonly string $orderId)
    {
        $this->onLane(OpsLane::Critical);
    }

    public function uniqueId(): string
    {
        return $this->orderId;
    }

    public function handle(SiteOrderAccess $access): void
    {
        $access->sync($this->orderId);
    }
}
