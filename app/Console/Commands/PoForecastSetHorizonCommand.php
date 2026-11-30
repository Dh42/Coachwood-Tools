<?php

namespace App\Console\Commands;

use App\Models\PoForecastParams;
use Illuminate\Console\Command;

/**
 * A one-time config change, not a migration — po_forecast_params is a
 * versioned table (PoForecastService::currentParams() reads the latest row
 * with effective_from <= now()), and a migration inserting a params row would
 * out-date any test's own deliberately past-dated row under RefreshDatabase.
 *
 * Run once per environment (`php artisan po-forecast:set-horizon`) — safe
 * to re-run, a no-op if the current horizon already matches.
 */
class PoForecastSetHorizonCommand extends Command
{
    protected $signature = 'po-forecast:set-horizon {days=270 : New forecast horizon in days}';

    protected $description = 'Inserts a new po_forecast_params version with an updated horizon_days, carrying every other current value forward unchanged';

    public function handle(): int
    {
        $days = (int) $this->argument('days');

        $current = PoForecastParams::query()->orderByDesc('effective_from')->orderByDesc('id')->first();
        if (! $current) {
            $this->error('No po_forecast_params row found — run legacy:import-forecast first (or seed an initial row) before setting a horizon.');

            return self::FAILURE;
        }

        if ((int) $current->horizon_days === $days) {
            $this->info("horizon_days is already {$days} — nothing to do.");

            return self::SUCCESS;
        }

        PoForecastParams::create([
            'horizon_days' => $days,
            'overstock_suppression_days' => $current->overstock_suppression_days,
            'velocity_window_days' => $current->velocity_window_days,
            'range_width_pct' => $current->range_width_pct,
            'default_coverage_weeks' => $current->default_coverage_weeks,
            'min_events_for_inference' => $current->min_events_for_inference,
            'simulator' => $current->simulator,
            'default_lead_time_days' => $current->default_lead_time_days,
            'reporting_lag_days' => $current->reporting_lag_days,
            'open_po_arrival_days' => $current->open_po_arrival_days,
            'reason' => "Horizon changed from {$current->horizon_days} to {$days} days via po-forecast:set-horizon.",
            'effective_from' => now(),
        ]);

        $this->info("Forecast horizon changed from {$current->horizon_days} to {$days} days, effective now. Re-run po:forecast-run (or wait for the daily run) to see it reflected.");

        return self::SUCCESS;
    }
}
