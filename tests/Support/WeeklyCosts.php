<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * For the margin tool tests ported from the old app (Phase 3, batch 2): they
 * made old `nrp_cost_current` rows, and this stores the same values as a
 * costs row of `amazon_asin_weekly_metrics`, which the `amazon_weekly_costs`
 * view reads back under the old column names. So each old test body stays as
 * it was, apart from the call.
 */
trait WeeklyCosts
{
    /** @param  array<string, mixed>  $row  an old nrp_cost_current row's values */
    protected function weeklyCost(array $row): void
    {
        DB::table('amazon_asin_weekly_metrics')->insert([
            'marketplace_id' => 'A2EUQ1WTGCTBG2',
            'vendor_code' => 'ALL',
            'asin' => $row['asin'],
            'week_start' => $row['period_start'],
            'week_end' => $row['period_end'],
            'shipped_units' => $row['shipped_units'] ?? 0,
            'shipped_revenue' => $row['shipped_revenue'] ?? null,
            'shipped_cogs' => $row['shipped_cogs'] ?? null,
            'contra_cogs' => $row['effective_contra_cogs'] ?? null,
            'contra_cogs_per_unit' => $row['contra_cogs_per_unit'] ?? null,
            'sales_discount' => $row['effective_sales_discount'] ?? null,
            'average_sales_discount' => $row['average_sales_discount'] ?? null,
            'asp' => $row['average_selling_price'] ?? null,
            'net_ppm' => $row['net_ppm'] ?? null,
            'costs_quality' => 'complete',
            'costs_observed_at' => $row['pulled_at'] ?? now(),
        ]);
    }
}
