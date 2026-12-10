<?php

namespace App\Console\Concerns;

use App\Cutover\Cutover;
use App\Services\Stockout\StockoutStore;
use InvalidArgumentException;

/**
 * The `--store` option of the stockout:* commands: BS (BioSteel, the
 * default) or another store from config/stockout.php.
 */
trait PicksLostSalesStore
{
    /** The store's key, or null after printing why it isn't one. */
    protected function lostSalesStore(): ?string
    {
        try {
            return StockoutStore::key($this->option('store'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return null;
        }
    }

    /**
     * Intervals and estimates are copied whole from the old app, IDs
     * included, until BioSteel Lost Sales moves (`legacy:import-lost-sales`).
     * Another store's rows written before then would be overwritten or
     * deleted by the next import, so they wait for the move.
     */
    protected function refusedBeforeTheMove(string $store): bool
    {
        if ($store === StockoutStore::DEFAULT || Cutover::hasMoved('lost-sales')) {
            return false;
        }

        $this->error('Not yet: intervals and estimates are still copied from the old app, and the next copy would remove '.StockoutStore::label($store).'\'s. Run `cutover:move lost-sales` first.');

        return true;
    }
}
