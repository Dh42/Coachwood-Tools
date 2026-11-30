<?php

namespace App\Console\Commands;

use App\Forecast\Engine\DemandEventSync;
use Illuminate\Console\Command;

/**
 * forecast:sync-demand-events (decision 2026-11-30): demand events from
 * Pricing Intelligence (price events, coupon and deal badges) and Deal
 * Funding. Manual events, entered on the Accuracy Lab, are left alone.
 */
class ForecastSyncDemandEventsCommand extends Command
{
    protected $signature = 'forecast:sync-demand-events';

    protected $description = 'Writes demand events from Pricing Intelligence and Deal Funding, for the forecast';

    public function handle(DemandEventSync $sync): int
    {
        foreach ($sync->sync() as $source => $count) {
            $this->info("{$source}: {$count} event(s).");
        }

        return self::SUCCESS;
    }
}
