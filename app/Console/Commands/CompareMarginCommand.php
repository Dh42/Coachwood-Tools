<?php

namespace App\Console\Commands;

use App\Legacy\MarginComparison;
use Illuminate\Console\Command;

/** Checks the margin tools' tables and weekly cost totals against the old app (Phase 3, batch 2). Counts, hashes and percentages only. */
class CompareMarginCommand extends Command
{
    protected $signature = 'compare:margin';

    protected $description = 'Compare Net Realized Price, Net PPM and Deal Funding data between the old app and this one';

    public function handle(MarginComparison $comparison): int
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
            $this->warn("{$mismatches} section(s) differ. For the tables, run legacy:import-margin and legacy:import-cost-changes first.");

            return self::FAILURE;
        }

        $this->info('Everything matches.');

        return self::SUCCESS;
    }
}
