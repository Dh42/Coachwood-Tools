<?php

namespace App\Services\Ppm;

use App\Models\Product;
use App\Models\ProductCostChange;
use App\Models\ScanRun;
use Illuminate\Support\Facades\DB;

/**
 * The old MarketplaceForecastService's belowCostAsins() and costWatchlist(),
 * which Net Realized Price and the Net PPM watchlist reuse. Ported here
 * unchanged in logic until Marketplace Forecast is rebuilt (batch 4):
 *
 * - below cost: the latest price scan, from `price_observations` (the old
 *   price_checks; `evaluation` keeps the old app's status)
 * - cost changes: `product_cost_changes`, copied from the old app
 */
class CostWatchlist
{
    /** ASINs currently below cost per the price scanner's latest run. */
    public function belowCostAsins(): array
    {
        $latestRun = ScanRun::latest('id')->first();
        if (! $latestRun) {
            return [];
        }

        return DB::table('price_observations')->where('scan_run_id', $latestRun->id)->where('evaluation', 'belowcost')
            ->join('products', 'products.id', '=', 'price_observations.product_id')
            ->distinct()->pluck('products.asin')->all();
    }

    /**
     * The overlap between "we just raised cost" and "already selling below
     * cost" is concentrated PO-cessation risk. Overlap rows sort first.
     */
    public function costWatchlist(): array
    {
        $belowCost = array_flip($this->belowCostAsins());
        $costChanges = ProductCostChange::where('is_active', true)->orderByDesc('effective_date')->get();
        $productsByAsin = Product::all()->keyBy('asin');

        $rows = [];
        $seen = [];
        foreach ($costChanges as $cc) {
            $seen[$cc->asin] = true;
            $p = $productsByAsin[$cc->asin] ?? null;
            $rows[] = [
                'asin' => $cc->asin, 'sku' => $p?->sku, 'title' => $p?->title, 'cost_change_id' => $cc->id,
                'has_cost_increase' => true, 'old_cost' => $cc->old_cost, 'new_cost' => $cc->new_cost,
                'effective_date' => $cc->effective_date, 'expected_demand_impact' => $cc->expected_demand_impact,
                'is_below_cost' => isset($belowCost[$cc->asin]), 'overlap' => isset($belowCost[$cc->asin]),
            ];
        }
        foreach (array_keys($belowCost) as $asin) {
            if (isset($seen[$asin])) {
                continue;
            }
            $p = $productsByAsin[$asin] ?? null;
            $rows[] = [
                'asin' => $asin, 'sku' => $p?->sku, 'title' => $p?->title, 'cost_change_id' => null,
                'has_cost_increase' => false, 'old_cost' => null, 'new_cost' => null, 'effective_date' => null, 'expected_demand_impact' => null,
                'is_below_cost' => true, 'overlap' => false,
            ];
        }
        usort($rows, fn ($a, $b) => (int) $b['overlap'] <=> (int) $a['overlap']);

        return $rows;
    }
}
