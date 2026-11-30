<?php

namespace Tests\Concerns;

use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The forecast engine's inputs: weekly sales as daily facts, the sales
 * ledger, families, availability and Amazon's forecast. Every value is
 * invented. With "today" 2026-11-30 (a Monday), the last complete week
 * before the 3-day lag is 2026-11-15 to 2026-11-21.
 */
trait ForecastEngineFixtures
{
    use PoForecastFixtures;

    protected const LAST_SUNDAY = '2026-11-15';

    /** The Sunday $weeksBack weeks before the last complete week. */
    protected function sunday(int $weeksBack): CarbonImmutable
    {
        return CarbonImmutable::parse(self::LAST_SUNDAY)->subWeeks($weeksBack);
    }

    /**
     * Weekly units for consecutive weeks ending with the last complete week,
     * sold on each Wednesday; every day of those weeks is in the ledger.
     *
     * @param  list<int>  $units  oldest first
     */
    protected function weeklySales(string $asin, array $units, bool $cover = true): void
    {
        $first = $this->sunday(count($units) - 1);
        $rows = [];
        foreach ($units as $k => $u) {
            $rows[] = [
                'marketplace_id' => 'A2EUQ1WTGCTBG2', 'vendor_code' => 'ALL', 'asin' => $asin, 'fact_date' => $first->addWeeks($k)->addDays(3)->toDateString(),
                'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING', 'ordered_units' => $u, 'ordered_revenue' => $u * 10,
                'sales_request_id' => $this->forecastRequestId(), 'sales_quality' => 'complete', 'sales_observed_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('amazon_asin_daily_facts')->insert($chunk);
        }
        if ($cover && ! DB::table('amazon_ingestion_coverage')->where('metric_family', 'sales_daily')->where('period_start', $first->toDateString())->exists()) {
            $this->coverDays($first, CarbonImmutable::parse(self::LAST_SUNDAY)->addDays(6));
        }
    }

    protected function coverDays(CarbonImmutable $from, CarbonImmutable $to): void
    {
        $rows = [];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $rows[] = ['request_id' => $this->forecastRequestId(), 'metric_family' => 'sales_daily', 'period_start' => $d->toDateString(), 'period_end' => $d->toDateString(),
                'expected_grain' => 'DAY', 'status' => 'complete', 'published_at' => now()];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('amazon_ingestion_coverage')->insert($chunk);
        }
    }

    protected function product(string $asin, ?int $familyId = null): Product
    {
        $product = Product::create(['asin' => $asin, 'sku' => 'SKU-'.$asin, 'title' => 'Made-up '.$asin, 'type' => 'DRINK_FLAVORED', 'active' => true]);
        if ($familyId !== null) {
            DB::table('product_group_members')->insert(['group_id' => $familyId, 'asin' => $asin, 'assigned_by' => 'manual', 'created_at' => now()]);
        }

        return $product;
    }

    protected function family(string $name): int
    {
        $dimension = DB::table('product_group_dimensions')->where('slug', config('catalog.family_dimension'))->value('id')
            ?? DB::table('product_group_dimensions')->insertGetId(['slug' => config('catalog.family_dimension'), 'name' => 'Product line', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('product_groups')->insertGetId(['dimension_id' => $dimension, 'slug' => strtolower($name), 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Amazon's weekly out-of-stock rate for one week (0-100, as stored). */
    protected function outOfStock(string $asin, CarbonImmutable $sunday, float $pct): void
    {
        DB::table('amazon_asin_weekly_metrics')->insert([
            'marketplace_id' => 'A2EUQ1WTGCTBG2', 'vendor_code' => 'ALL', 'asin' => $asin, 'week_start' => $sunday->toDateString(), 'week_end' => $sunday->addDays(6)->toDateString(),
            'sourceable_roos_pct' => $pct, 'traffic_observed_at' => now(),
        ]);
    }

    /** Amazon's forecast generated on $generation, the same mean for $weeks weeks from the next Sunday. */
    protected function amazonForecast(string $asin, CarbonImmutable $generation, float $mean, int $weeks = 26): void
    {
        $sunday = $generation->isSunday() ? $generation : $generation->next(CarbonImmutable::SUNDAY);
        $rows = [];
        for ($k = 0; $k < $weeks; $k++) {
            $rows[] = ['generation_date' => $generation->toDateString(), 'asin' => $asin, 'target_week_start' => $sunday->addWeeks($k)->toDateString(),
                'target_week_end' => $sunday->addWeeks($k)->addDays(6)->toDateString(), 'selling_program' => 'RETAIL', 'revision_number' => 1,
                'mean_units' => $mean, 'p70_units' => $mean * 1.1, 'p80_units' => $mean * 1.2, 'p90_units' => $mean * 1.3, 'pulled_at' => now(), 'payload_hash' => str_repeat('a', 64)];
        }
        DB::table('amazon_forecast_vintages')->insert($rows);
    }
}
