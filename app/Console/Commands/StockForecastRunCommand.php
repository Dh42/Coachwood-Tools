<?php

namespace App\Console\Commands;

use App\Forecast\Engine\StockRisk;
use App\Models\StockForecast;
use App\Services\StockForecast\StockForecastBlocked;
use App\Services\StockForecast\StockForecastService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Daily out-of-stock forecast, ported from the old app. For every active
 * product: 30 days of Amazon ordered units (once a unit is ordered it's
 * committed, regardless of when it ships), current sellable on-hand
 * inventory, and Amazon's own open purchase orders (not our tracked PO
 * lines: the legacy tool wanted Amazon's own data here), walked forward 90
 * days by StockForecastService::computeForecast().
 *
 * The inputs are this app's data now, not SP-API (StockForecastService).
 * When one is missing or stale the run writes nothing and fails, so the
 * scheduler emails the admins (B.1). Otherwise it saves one row per product
 * and run date, replacing a same-day run's rows, as before.
 *
 * Since the decision of 2026-12-10 the saved verdict is the forecast engine's
 * (StockRisk::verdictRows): on-hand units walked forward on the live demand
 * model's forecast, crediting only confirmed POs. The 30-day average's
 * verdict is still computed and kept beside it, and still decides a product
 * the model has no forecast for.
 */
class StockForecastRunCommand extends Command
{
    protected $signature = 'stock-forecast:run';

    protected $description = 'Computes daily stockout risk for every active product from Amazon sales, inventory, and open PO data.';

    public function handle(StockForecastService $service, StockRisk $stockRisk): int
    {
        $today = Carbon::today();

        try {
            $inputs = $service->gatherInputs($today);
        } catch (StockForecastBlocked $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Sales data for '.count($inputs['orderedUnits']).' ASIN(s).');
        $this->info('Inventory data for '.count($inputs['inventory']).' ASIN(s).');
        $this->info('Open PO data for '.count($inputs['incoming']).' ASIN(s).');

        $verdict = $stockRisk->verdictRows($service->forecastRows($today, $inputs), CarbonImmutable::parse($today->toDateString()));
        $rows = $verdict['rows'];
        if (! $verdict['usable']) {
            $this->warn(sprintf('The live demand model has no forecast run since %s, so every product uses the 30-day average. Check forecast:run.',
                Carbon::parse($verdict['oldest_usable'])->format('M j, Y')));
        }
        $this->info(sprintf('%d on the forecast, %d on the 30-day average.', $verdict['on_forecast'], $verdict['on_average']));

        $counts = ['at_risk' => 0, 'ok' => 0, 'no_sales_data' => 0, 'no_inventory_data' => 0];
        DB::transaction(function () use ($rows, &$counts) {
            foreach ($rows as $row) {
                StockForecast::updateOrCreate(
                    ['product_id' => $row['product_id'], 'run_date' => $row['run_date']],
                    array_diff_key($row, ['product_id' => true, 'run_date' => true]) + ['created_at' => now()],
                );
                $counts[$row['risk_status']] = ($counts[$row['risk_status']] ?? 0) + 1;
            }
        });

        $this->info('Done. '.json_encode($counts));

        return self::SUCCESS;
    }
}
