<?php

namespace App\Jobs;

use App\Models\SiteOrder;
use App\Models\SiteOrderSetting;
use App\Services\SiteOrders\SiteOrderAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every minute: orders that are being built, and sites that do not match their order yet. */
class AdvanceSiteOrdersJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function handle(): void
    {
        if (! SiteOrderSetting::isOn()) {
            return;
        }

        SiteOrder::query()->where('status', SiteOrder::LAUNCHING)->orderBy('created_at')->pluck('id')
            ->each(static fn (string $id) => LaunchSiteJob::dispatch($id));
        SiteOrderAccess::pending()->pluck('id')
            ->each(static fn (string $id) => SyncSiteOrderAccessJob::dispatch($id));
    }
}
