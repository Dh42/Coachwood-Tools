<?php

namespace App\Console\Commands;

use App\Legacy\PriceMonitorComparison;
use Illuminate\Console\Command;

/**
 * Lesley runs this on the server after `legacy:import-price-monitor`, and
 * `legacy:sync` runs it. It prints row counts and hashes only.
 */
class ComparePriceMonitorCommand extends Command
{
    protected $signature = 'compare:price-monitor';

    protected $description = 'Compare the Amazon.ca Price Monitor\'s scans, price checks and alert settings between the old app and this one';

    public function handle(PriceMonitorComparison $comparison): int
    {
        $sections = $comparison->run();

        $this->table(['Section', 'Old rows', 'New rows', 'Old hash', 'New hash', 'Match'], array_map(
            fn (array $s) => [$s['section'], $s['old_rows'], $s['new_rows'], $s['old_hash'], $s['new_hash'], $s['match'] ? 'yes' : 'NO'],
            $sections,
        ));

        $mismatches = count(array_filter($sections, fn (array $s) => ! $s['match']));
        if ($mismatches > 0) {
            $this->warn("{$mismatches} section(s) differ. The old app scans every two hours, so run the import again first; if they still differ, run it with --full.");

            return self::FAILURE;
        }

        $this->info('Everything matches.');

        return self::SUCCESS;
    }
}
