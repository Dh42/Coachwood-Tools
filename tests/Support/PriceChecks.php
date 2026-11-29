<?php

namespace Tests\Support;

use App\Legacy\PriceMonitorImporter;
use App\Models\PriceObservation;

/**
 * For the Price Monitor tests ported from the old app (Phase 2 plan, step 3):
 * they made old `price_checks` rows, and this stores the same values as a
 * `price_observations` row, mapped as the import maps them (old status ->
 * evaluation, a new status from the seller column, checked_at ->
 * observed_at). So each old test body stays as it was, apart from the call.
 */
trait PriceChecks
{
    /** @param  array<string, mixed>  $check  an old price_checks row's values */
    protected function priceCheck(array $check): PriceObservation
    {
        $check += ['price' => null, 'seller' => null, 'blocked' => false, 'status' => 'ok', 'checked_at' => now()];

        return PriceObservation::create([
            'scan_run_id' => $check['scan_run_id'],
            'product_id' => $check['product_id'],
            'province_code' => $check['province_code'],
            'observed_at' => $check['checked_at'],
            'source' => 'old_app',
            'status' => PriceMonitorImporter::statusFor($check),
            'evaluation' => $check['status'],
            'price' => $check['price'],
            'page_list_price' => $check['page_list_price'] ?? null,
            'seller' => $check['seller'],
            'delivery_text' => $check['delivery_text'] ?? null,
            'delivery_days' => $check['delivery_days'] ?? null,
            'discount_pct' => $check['discount_pct'] ?? null,
            'over_cost_pct' => $check['over_cost_pct'] ?? null,
        ]);
    }
}
