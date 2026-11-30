<?php

namespace Tests\Concerns;

use App\Models\PoClassificationParams;
use App\Models\PoForecastParams;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * PO Forecasting's inputs as this app holds them (ForecastInputs): daily
 * sales and inventory facts, the sales coverage ledger, Amazon's lead time
 * and open POs. Every value is invented.
 */
trait PoForecastFixtures
{
    private ?int $forecastRequestId = null;

    protected function forecastRequestId(): int
    {
        return $this->forecastRequestId ??= DB::table('amazon_report_requests')->insertGetId([
            'source_key' => 'vendor-sales-daily', 'source_system' => 'reports_api', 'requested_grain' => 'DAY', 'status' => 'done',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Each day in [from, to] marked in the sales coverage ledger with $status. */
    protected function salesCoverage(CarbonImmutable $from, CarbonImmutable $to, string $status = 'complete'): void
    {
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            DB::table('amazon_ingestion_coverage')->insert([
                'request_id' => $this->forecastRequestId(), 'metric_family' => 'sales_daily', 'period_start' => $d->toDateString(), 'period_end' => $d->toDateString(),
                'expected_grain' => 'DAY', 'status' => $status, 'published_at' => $status === 'missing' ? null : now(),
            ]);
        }
    }

    /** One ASIN's ordered units for each day in [from, to]. */
    protected function salesDays(string $asin, CarbonImmutable $from, CarbonImmutable $to, int $unitsPerDay): void
    {
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $this->fact($asin, $d, ['ordered_units' => $unitsPerDay, 'sales_request_id' => $this->forecastRequestId(), 'sales_quality' => 'complete', 'sales_observed_at' => now()]);
        }
    }

    protected function inventoryOn(string $asin, CarbonImmutable $date, int $units): void
    {
        $this->fact($asin, $date, ['sellable_on_hand_units' => $units, 'inventory_quality' => 'complete', 'inventory_observed_at' => now()]);
    }

    protected function leadTimeOn(string $asin, CarbonImmutable $date, float $days): void
    {
        $this->fact($asin, $date, ['vendor_lead_time_days' => $days, 'inventory_observed_at' => now()]);
    }

    protected function openPo(string $asin, CarbonImmutable $windowEnd, int $units, string $poNumber = 'POMADEUP1'): void
    {
        DB::table('amazon_open_po_lines')->insert([
            'po_number' => $poNumber, 'asin' => $asin, 'status' => 'Acknowledged', 'order_date' => $windowEnd->subDays(14)->toDateString(),
            'window_start' => $windowEnd->subDays(7)->toDateString(), 'window_end' => $windowEnd->toDateString(),
            'requested_quantity' => $units, 'pulled_at' => now(),
        ]);
    }

    /** @param  array<string, mixed>  $values */
    private function fact(string $asin, CarbonImmutable $date, array $values): void
    {
        DB::table('amazon_asin_daily_facts')->updateOrInsert(
            ['marketplace_id' => 'A2EUQ1WTGCTBG2', 'vendor_code' => 'ALL', 'asin' => $asin, 'fact_date' => $date->toDateString(), 'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING'],
            $values,
        );
    }

    protected function classificationParams(): PoClassificationParams
    {
        return PoClassificationParams::create([
            'discount_threshold_pct' => -5, 'lead_days_threshold' => 30, 'replenishment_weekday' => 'Monday',
            'standard_cost_window_days' => 90, 'standard_cost_min_lines' => 5, 'effective_from' => now()->subDay(),
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    protected function forecastParams(array $overrides = []): PoForecastParams
    {
        return PoForecastParams::create($overrides + [
            'horizon_days' => 30, 'overstock_suppression_days' => 90, 'velocity_window_days' => 13,
            'range_width_pct' => 25, 'default_coverage_weeks' => 4, 'min_events_for_inference' => 5,
            'effective_from' => now()->subDay(),
        ]);
    }
}
