<?php

use App\Scheduling\TaskRegistry;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3, batch 5: the Forecast Accuracy Lab and the engine's tasks. Every
 * task reads this app's data and writes only its own tables (no outside
 * system), so they start switched on, in shadow: the live demand model stays
 * flat90 until an admin switches it (decision 2026-11-30).
 *
 * On Mondays, after the weekend's sales pulls: events 11:05 (daily), the
 * backtest 11:10, the runs 11:20, then po:forecast-run at 11:30 reads the
 * live model's run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('forecast_params')->count() === 0) {
            DB::table('forecast_params')->insert([
                'reason' => 'Initial parameters: the spec 9.1 and 9.7 assumptions',
                'effective_from' => '2020-01-01 00:00:00', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        ToolRegistry::register([
            'slug' => 'forecast-accuracy-lab',
            'name' => 'Forecast Accuracy Lab',
            'description' => 'The new demand models scored against the current forecast by horizon and family, the gates a model must pass to go live, demand events, and the Amazon supply export.',
            'group' => 'Amazon · Forecast',
            'icon' => 'bars',
            'url' => '/tools/forecast-accuracy-lab',
        ]);

        TaskRegistry::register([
            'command' => 'forecast:sync-demand-events',
            'name' => 'Forecast: demand events',
            'description' => 'Turns Pricing Intelligence price events and coupon or deal badges, and Deal Funding event dates, into demand events for the forecast.',
            'cron_expression' => '5 11 * * *',
        ]);
        TaskRegistry::register([
            'command' => 'forecast:backtest',
            'name' => 'Forecast: backtest',
            'description' => 'Scores every demand model, and the PO simulators, against what happened, for the Accuracy Lab, the gates and the forecast ranges.',
            'cron_expression' => '10 11 * * 1',
        ]);
        TaskRegistry::register([
            'command' => 'forecast:run',
            'name' => 'Forecast: weekly run',
            'description' => 'Forecasts weekly demand per active ASIN for 26 weeks with every model. The live model\'s run feeds the corrected PO simulator and the supply export; the others run in shadow.',
            'cron_expression' => '20 11 * * 1',
        ]);
    }

    public function down(): void
    {
        foreach (['forecast:run', 'forecast:backtest', 'forecast:sync-demand-events'] as $command) {
            TaskRegistry::unregister($command);
        }
        ToolRegistry::unregister('forecast-accuracy-lab');
    }
};
