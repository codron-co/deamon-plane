<?php

namespace App\Console\Commands;

use App\Services\Scraper\ScraperLedger;
use Illuminate\Console\Command;

/**
 * Scraping credits: starts the next monthly period of every wallet whose period
 * ended (leftover free / package credits expire, nothing rolls over) and zeroes
 * expired add-on packs. Wallets also renew lazily on the next worker call; this
 * sweep keeps the panel and the ledger current for idle sites.
 */
class ScraperRenewPeriodsCommand extends Command
{
    protected $signature = 'scraper:renew-periods';

    protected $description = 'Renew ended scraping credit periods and expire old add-on packs';

    public function handle(ScraperLedger $ledger): int
    {
        $renewed = $ledger->renewDue();
        $expired = $ledger->expirePacks();

        $this->info(sprintf('Renewed %d wallet(s), expired %d pack(s).', $renewed, $expired));

        return self::SUCCESS;
    }
}
