<?php

namespace App\Console\Commands;

use App\Services\Scraper\ScraperLedger;
use Illuminate\Console\Command;

/**
 * Refunds scraping reservations the worker neither settled nor released within
 * `scraper.reservation_ttl_hours` (crashed worker, lost callback).
 */
class ScraperReleaseStaleCommand extends Command
{
    protected $signature = 'scraper:release-stale';

    protected $description = 'Refund scraping credit reservations left open past their TTL';

    public function handle(ScraperLedger $ledger): int
    {
        $count = $ledger->releaseStale();

        $this->info(sprintf('Released %d stale reservation(s).', $count));

        return self::SUCCESS;
    }
}
