<?php

namespace App\Jobs;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Services\MailCustomers\MailCustomerUsage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Measures the mailbox use of one mail-only customer (reads mailcow, writes nothing there).
 * One short job per customer, so a long customer list never holds the default lane.
 */
class RefreshMailCustomerUsageJob implements ShouldQueue
{
    use Queueable;

    /** Seconds between two customers of one round. */
    public const SPACING_SECONDS = 3;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public readonly string $siteId) {}

    /**
     * Queues every customer that is not archived.
     */
    public static function dispatchAll(): int
    {
        $ids = Site::mailOnly()->where('status', '!=', SiteStatus::Archived)->orderBy('id')->pluck('id');
        foreach ($ids->values() as $index => $id) {
            self::dispatch((string) $id)->delay(now()->addSeconds($index * self::SPACING_SECONDS));
        }

        return $ids->count();
    }

    public function handle(MailCustomerUsage $usage): void
    {
        $site = Site::mailOnly()->whereKey($this->siteId)->first();
        if ($site instanceof Site) {
            $usage->refreshQuietly($site);
        }
    }
}
