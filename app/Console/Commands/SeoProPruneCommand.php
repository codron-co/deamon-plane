<?php

namespace App\Console\Commands;

use App\Services\SeoPro\SeoProLedger;
use Illuminate\Console\Command;

class SeoProPruneCommand extends Command
{
    protected $signature = 'seo-pro:prune';

    protected $description = 'Drop SEO Pro answers after a day and usage rows after 13 months';

    public function handle(SeoProLedger $ledger): int
    {
        $ledger->prune();

        return self::SUCCESS;
    }
}
