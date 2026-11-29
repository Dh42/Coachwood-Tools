<?php

namespace App\Console\Commands;

use App\Amazon\Catalog\CatalogRefresher;
use Illuminate\Console\Command;

/** Records every ASIN any Amazon source has returned (Catalog Reconciliation, spec 12.3). */
class CatalogRefreshCommand extends Command
{
    protected $signature = 'catalog:refresh';

    protected $description = 'Updates the list of every ASIN seen in sales, inventory, forecasts, purchase orders and the price monitor';

    public function handle(CatalogRefresher $refresher): int
    {
        $r = $refresher->refresh();
        $this->info("{$r['asins']} ASIN(s), {$r['new']} new; {$r['untracked']} not in products.");

        return self::SUCCESS;
    }
}
