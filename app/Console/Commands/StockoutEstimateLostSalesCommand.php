<?php

namespace App\Console\Commands;

use App\Console\Concerns\PicksLostSalesStore;
use App\Services\Stockout\LostSalesEstimationService;
use Illuminate\Console\Command;

/**
 * Run manually after stockout:derive-intervals and stockout:import-shopifyql-sales-history.
 * Never deletes prior runs (per the brief's "recomputed, never edited in
 * place, keep prior runs" rule) — always inserts a fresh batch tagged with
 * its own model_version/computed_at.
 */
class StockoutEstimateLostSalesCommand extends Command
{
    use PicksLostSalesStore;

    protected $signature = 'stockout:estimate-lost-sales {--store=BS : BS (BioSteel) or CP (Canadian Protein)}';

    protected $description = 'Computes gross lost-sales estimates for every stockout interval using a trailing in-stock-day sales baseline';

    public function handle(LostSalesEstimationService $service): int
    {
        if (($store = $this->lostSalesStore()) === null || $this->refusedBeforeTheMove($store)) {
            return self::FAILURE;
        }

        $this->info('Estimating lost sales...');

        try {
            $result = $service->forStore($store)->estimate();
        } catch (\Throwable $e) {
            $this->error("  FAILED: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("  {$result['estimates_written']} estimate(s) written, {$result['skipped_no_baseline']} interval(s) skipped (no usable baseline), {$result['fully_substituted']} interval(s) fully covered by an RTD/PET successor (zero real lost days).");

        return self::SUCCESS;
    }
}
