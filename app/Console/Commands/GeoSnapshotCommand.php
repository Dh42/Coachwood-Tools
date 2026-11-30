<?php

namespace App\Console\Commands;

use App\Services\Geo\GeoSalesService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Weekly standing job: pulls the most recent ~5 weeks (overlap intentional
 * — Amazon restates vendor analytics retroactively, so re-pulling a recent
 * week and letting the latest pulled_at win is correct, not wasteful) for
 * country_province and province_city grains. FSA grain is deliberately NOT
 * pulled here — on-demand/drill only, via po:backfill's grain argument,
 * per the legacy build's volume-control guidance (ASIN x ~1,600 FSAs x
 * weekly as a standing job was explicitly ruled out).
 */
class GeoSnapshotCommand extends Command
{
    protected $signature = 'geo:snapshot';

    protected $description = 'Pulls the trailing 5 weeks of Geo Sales Intelligence data (country/province and province/city grains) and refreshes geo_sales_current';

    public function handle(GeoSalesService $service): int
    {
        $end = Carbon::today()->toDateString();
        $start = Carbon::today()->subDays(35)->toDateString();

        foreach (['country_province', 'province_city'] as $grain) {
            $this->info("Pulling {$grain}: {$start} to {$end}...");
            $result = $service->runGrainPull($grain, $start, $end);
            $this->info("  Inserted {$result['inserted']} row(s).");

            $refreshed = $service->refreshCurrentTable($grain);
            $this->info("  geo_sales_current refreshed ({$refreshed} row(s)).");
        }

        return self::SUCCESS;
    }
}
