<?php

namespace App\Console\Commands;

use App\Services\Marketplace\MarketplaceForecastService;
use App\Services\PurchaseOrders\PoForecastBlocked;
use App\Services\PurchaseOrders\PoForecastService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Cron entrypoint for PoForecastService::run(). Reads this app's sales,
 * inventory and PO history; pulls nothing from Amazon.
 *
 * Runs the live simulator (`po_forecast_params.simulator`) first, then the
 * other one as a shadow run for the Shadow tab (decision 2026-11-29: the
 * corrected simulator runs in shadow until Lesley switches it on). B.1: when
 * sales days are missing or there is no inventory, nothing is saved and the
 * command fails.
 *
 * After the live run it saves Marketplace Forecast's Sales-In run (B.1: the
 * old app saved it only on days someone opened the page). A failed save or
 * shadow run leaves the live run in place and fails the command, so the
 * scheduler emails admins.
 */
class PoForecastRunCommand extends Command
{
    protected $signature = 'po:forecast-run';

    protected $description = 'Runs the PO forecast from this app\'s sales, inventory and PO history: the live simulator, then the other one in shadow';

    public function handle(PoForecastService $service, MarketplaceForecastService $marketplace): int
    {
        $live = $service->currentParams()->simulator;
        $shadow = $live === 'corrected' ? 'current' : 'corrected';

        try {
            $run = $service->run($live, shadow: false);
        } catch (PoForecastBlocked $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Forecast run #%d complete (%s simulator): %d ASIN(s) forecasted.', $run->id, $live, $run->asin_count));

        $failed = false;
        try {
            $salesIn = $marketplace->persistSalesInRun();
            $this->info($salesIn === null
                ? 'Marketplace Forecast Sales-In: today\'s run was already saved, or there was nothing to save.'
                : sprintf('Marketplace Forecast Sales-In run #%d saved: %d ASIN(s).', $salesIn->id, $salesIn->asin_count));
        } catch (Throwable $e) {
            $this->error('The live run was saved, but Marketplace Forecast\'s Sales-In run was not: '.$e->getMessage());
            $failed = true;
        }

        try {
            $shadowRun = $service->run($shadow, shadow: true);
        } catch (Throwable $e) {
            $this->error(sprintf('The live run was saved, but the shadow run (%s simulator) failed: %s', $shadow, $e->getMessage()));

            return self::FAILURE;
        }

        $this->info(sprintf('Shadow run #%d complete (%s simulator): %d ASIN(s) forecasted.', $shadowRun->id, $shadow, $shadowRun->asin_count));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
