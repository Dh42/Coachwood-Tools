<?php

namespace App\Console\Commands;

use App\Legacy\SalesViewsComparison;
use Illuminate\Console\Command;

/** Checks Amazon Sales Trends' totals and Geo Sales' copied tables against the old app (Phase 3, batch 3). Counts, hashes and percentages only. */
class CompareSalesViewsCommand extends Command
{
    protected $signature = 'compare:sales-views';

    protected $description = 'Compare Amazon Sales Trends weekly and monthly totals and Geo Sales Intelligence data between the old app and this one';

    public function handle(SalesViewsComparison $comparison): int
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
            $this->warn("{$mismatches} section(s) differ. For the Geo tables, run legacy:import-geo-sales first. For the Sales Trends totals, run amazon:rollup-sales --all first.");

            return self::FAILURE;
        }

        $this->info('Everything matches.');

        return self::SUCCESS;
    }
}
