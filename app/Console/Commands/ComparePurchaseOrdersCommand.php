<?php

namespace App\Console\Commands;

use App\Legacy\PurchaseOrdersComparison;
use Illuminate\Console\Command;

/** Checks the PO tools' tables and classifier against the old app (Phase 3, batch 1). Counts and hashes only. */
class ComparePurchaseOrdersCommand extends Command
{
    protected $signature = 'compare:purchase-orders';

    protected $description = 'Compare PO Checker, PO Classification and PO Stats data between the old app and this one, and the classifier on the old app\'s lines';

    public function handle(PurchaseOrdersComparison $comparison): int
    {
        $sections = $comparison->run();

        $this->table(['Section', 'Old rows', 'New rows', 'Old hash', 'New hash', 'Match'], array_map(
            fn (array $s) => [$s['section'], $s['old_rows'], $s['new_rows'], $s['old_hash'], $s['new_hash'], $s['match'] ? 'yes' : 'NO'],
            $sections,
        ));

        $mismatches = count(array_filter($sections, fn (array $s) => ! $s['match']));
        if ($mismatches > 0) {
            $this->warn("{$mismatches} section(s) differ. For the tables, run legacy:import-purchase-orders first. A classification difference means the port disagrees with the old classifier.");

            return self::FAILURE;
        }

        $this->info('Everything matches.');

        return self::SUCCESS;
    }
}
