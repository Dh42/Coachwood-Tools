<?php

namespace App\Console\Commands;

use App\Legacy\ProductsComparison;
use Illuminate\Console\Command;

/** Checks the product tables match the old app's before the `products` group moves. Counts and hashes only. */
class CompareProductsCommand extends Command
{
    protected $signature = 'compare:products';

    protected $description = 'Compare the product list, groups, case packs and catalog attributes between the old app and this one';

    public function handle(ProductsComparison $comparison): int
    {
        $sections = $comparison->run();

        $this->table(['Section', 'Old rows', 'New rows', 'Old hash', 'New hash', 'Match'], array_map(
            fn (array $s) => [$s['section'], $s['old_rows'], $s['new_rows'], $s['old_hash'], $s['new_hash'], $s['match'] ? 'yes' : 'NO'],
            $sections,
        ));

        $mismatches = count(array_filter($sections, fn (array $s) => ! $s['match']));
        if ($mismatches > 0) {
            $this->warn("{$mismatches} section(s) differ. Run legacy:import-products first; after the products group moves, differences are expected.");

            return self::FAILURE;
        }

        $this->info('Everything matches.');

        return self::SUCCESS;
    }
}
