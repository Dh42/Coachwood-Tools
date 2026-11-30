<?php

namespace App\Console\Commands;

use App\Legacy\ForecastComparison;
use Illuminate\Console\Command;

/** Checks the forecast tools against the old app (Phase 3, batch 4): the copied tables, and PO Forecasting and Stock Forecast recomputed here for the old app's latest run. Counts, hashes and percentages only. */
class CompareForecastCommand extends Command
{
    protected $signature = 'compare:forecast';

    protected $description = 'Compare PO Forecasting, Marketplace Forecast and Stock Forecast data and runs between the old app and this one';

    public function handle(ForecastComparison $comparison): int
    {
        $sections = $comparison->run();

        $this->table(['Section', 'Old rows', 'New rows', 'Old hash', 'New hash', 'Match'], array_map(
            fn (array $s) => [$s['section'], $s['old_rows'], $s['new_rows'], $s['old_hash'], $s['new_hash'], $s['match'] ? 'yes' : 'NO'],
            $sections,
        ));
        foreach ($sections as $s) {
            if (isset($s['note'])) {
                $this->line("{$s['section']}: {$s['note']}");
            }
        }

        $mismatches = count(array_filter($sections, fn (array $s) => ! $s['match']));
        if ($mismatches > 0) {
            $this->warn("{$mismatches} section(s) differ. For the copied tables, run legacy:import-forecast first. For the recomputed runs, run amazon:ingest open-purchase-orders first; a missing day is listed on Data Reliability.");

            return self::FAILURE;
        }

        $this->info('Everything matches.');

        return self::SUCCESS;
    }
}
