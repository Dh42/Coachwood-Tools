<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * For the Amazon Sales Trends tests ported from the old app (Phase 3, batch
 * 3): they made old `amazon_vendor_sales` rows, and this stores the same
 * values as an `amazon_sales_rollups` row, which Sales Trends reads now. So
 * each old test body stays as it was, apart from the call.
 */
trait SalesRollupRows
{
    /** @param  array<string, mixed>  $row  an old amazon_vendor_sales row's values */
    protected function salesRow(array $row): void
    {
        DB::table('amazon_sales_rollups')->insert([
            'asin' => $row['asin'],
            'period_type' => $row['period_type'],
            'period_start' => $row['period_start'],
            'period_end' => $row['period_end'],
            'ordered_units' => $row['ordered_units'] ?? null,
            'ordered_revenue' => $row['ordered_revenue'] ?? null,
            'shipped_units' => $row['shipped_units'] ?? null,
            'shipped_revenue' => $row['shipped_revenue'] ?? null,
            'shipped_cogs' => $row['shipped_cogs'] ?? null,
            'customer_returns' => $row['customer_returns'] ?? null,
            'built_at' => now(),
        ]);
    }
}
