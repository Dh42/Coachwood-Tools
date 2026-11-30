<?php

namespace Tests\Unit\Services\Marketplace;

use App\Models\MktBtrRampProfile;
use App\Models\MktEolCandidate;
use App\Models\MktForecastAdjustment;
use App\Models\MktForecastParams;
use App\Models\MktNewProductRamp;
use App\Models\PoClassificationParams;
use App\Models\PoForecastParams;
use App\Models\PoForecastResult;
use App\Models\PoForecastRun;
use App\Models\PoLineClassification;
use App\Models\PoOverride;
use App\Models\Product;
use App\Models\VcPoLine;
use App\Services\Marketplace\MarketplaceForecastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ported from the old app's
 * tests/Unit/Services/Marketplace/MarketplaceForecastServiceTest.php. The PO
 * lines are this app's amazon_po_lines (the old vc_po_lines).
 */
class MarketplaceForecastServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): MarketplaceForecastService
    {
        return app(MarketplaceForecastService::class);
    }

    private function mktParams(): MktForecastParams
    {
        return MktForecastParams::create([
            'effective_from' => now()->subDay(), 'overstock_suppression_days' => 90, 'eol_no_po_weeks_threshold' => 26,
        ]);
    }

    public function test_apply_adjustments_compounds_pct_multiplicatively_then_adds_absolute(): void
    {
        $this->mktParams();
        $pct = MktForecastAdjustment::create([
            'asin' => 'B1', 'layer' => 'sales_in', 'period_start' => '2026-01-01', 'period_end' => '2026-01-31',
            'adjustment_type' => 'pct', 'adjustment_value' => 20, 'reason_code' => 'promotion', 'is_active' => true,
        ]);
        $absolute = MktForecastAdjustment::create([
            'asin' => 'B1', 'layer' => 'sales_in', 'period_start' => '2026-01-01', 'period_end' => '2026-01-31',
            'adjustment_type' => 'absolute', 'adjustment_value' => 50, 'reason_code' => 'supply_issue', 'is_active' => true,
        ]);

        $result = $this->service()->applyAdjustments(100.0, collect([$pct, $absolute]), '2026-01');

        // 100 * 1.20 + 50 = 170
        $this->assertSame(170, $result['approved']);
        $this->assertTrue($result['has_adjustment']);
        $this->assertCount(2, $result['notes']);
    }

    public function test_apply_adjustments_ignores_adjustments_outside_the_month(): void
    {
        $outOfRange = new MktForecastAdjustment([
            'asin' => 'B1', 'layer' => 'sales_in', 'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'adjustment_type' => 'pct', 'adjustment_value' => 50, 'reason_code' => 'promotion', 'is_active' => true,
        ]);

        $result = $this->service()->applyAdjustments(100.0, collect([$outOfRange]), '2026-01');

        $this->assertSame(100, $result['approved']);
        $this->assertFalse($result['has_adjustment']);
    }

    public function test_ramp_monthly_units_falls_back_to_linear_ramp_without_an_analog(): void
    {
        $ramp = MktNewProductRamp::create([
            'asin' => 'B1', 'launch_month' => '2026-01-01', 'initial_monthly_units' => 100,
            'ramp_profile_source_asin' => null, 'ramp_period_months' => 4, 'is_active' => true,
        ]);

        $this->assertSame(100, $this->service()->rampMonthlyUnits($ramp, '2026-01'));
        $this->assertSame(150, $this->service()->rampMonthlyUnits($ramp, '2026-03')); // 2 months in, halfway to 2x
        $this->assertSame(200, $this->service()->rampMonthlyUnits($ramp, '2026-06')); // past ramp_period_months -> steady 2x
        $this->assertNull($this->service()->rampMonthlyUnits($ramp, '2025-12')); // before launch
    }

    public function test_detect_eol_candidates_never_overwrites_an_already_reviewed_row(): void
    {
        $this->mktParams();
        Product::factory()->create(['asin' => 'B1', 'sku' => 'SKU-1', 'type' => 'DRINK', 'active' => true]);
        // No PO history at all -> trips 'no_po_in_window' every detection pass.

        MktEolCandidate::create([
            'asin' => 'B1', 'detection_signal' => 'no_po_in_window', 'detail' => 'stale detail',
            'status' => 'confirmed_eol', 'detected_at' => now()->subDays(30),
        ]);

        $this->service()->detectEolCandidates();

        $row = MktEolCandidate::where('asin', 'B1')->where('detection_signal', 'no_po_in_window')->firstOrFail();
        $this->assertSame('confirmed_eol', $row->status);
        $this->assertSame('stale detail', $row->detail); // untouched, not refreshed
    }

    public function test_detect_eol_candidates_refreshes_a_still_pending_row(): void
    {
        $this->mktParams();
        Product::factory()->create(['asin' => 'B1', 'sku' => 'SKU-1', 'type' => 'DRINK', 'active' => true]);

        MktEolCandidate::create([
            'asin' => 'B1', 'detection_signal' => 'no_po_in_window', 'detail' => 'old detail',
            'status' => 'pending', 'detected_at' => now()->subDays(30),
        ]);

        $this->service()->detectEolCandidates();

        $row = MktEolCandidate::where('asin', 'B1')->where('detection_signal', 'no_po_in_window')->firstOrFail();
        $this->assertSame('No PO history at all', $row->detail);
    }

    public function test_bulk_buy_candidates_falls_back_to_pooled_average_for_thin_history_asins(): void
    {
        $this->mktParams();
        $classificationParams = PoClassificationParams::create([
            'discount_threshold_pct' => -5, 'lead_days_threshold' => 30, 'replenishment_weekday' => 'Monday',
            'standard_cost_window_days' => 90, 'standard_cost_min_lines' => 5, 'effective_from' => now()->subDay(),
        ]);

        // ASIN with its OWN bulk-buy history (>=4 algorithmic events + a real bulk_buy-classified PO).
        VcPoLine::create(['source' => 'seed_csv', 'po_number' => 'PO-BULK-1', 'asin' => 'B-RICH', 'order_date' => '2026-01-05', 'requested_quantity' => 500, 'pulled_at' => now()]);
        PoLineClassification::create(['po_number' => 'PO-BULK-1', 'asin' => 'B-RICH', 'parameter_version_id' => $classificationParams->id, 'line_classification' => 'bulk_buy', 'computed_at' => now()]);
        foreach (range(0, 3) as $i) {
            VcPoLine::create(['source' => 'seed_csv', 'po_number' => "PO-ALGO-{$i}", 'asin' => 'B-RICH', 'order_date' => now()->addWeeks($i)->toDateString(), 'requested_quantity' => 10, 'pulled_at' => now()]);
            PoLineClassification::create(['po_number' => "PO-ALGO-{$i}", 'asin' => 'B-RICH', 'parameter_version_id' => $classificationParams->id, 'line_classification' => 'algorithmic', 'computed_at' => now()]);
        }

        // ASIN with NO bulk-buy history of its own -> must use the pooled average.
        Product::factory()->create(['asin' => 'B-THIN', 'sku' => 'SKU-THIN']);
        $run = PoForecastRun::create(['parameter_version_id' => PoForecastParams::create([
            'horizon_days' => 90, 'overstock_suppression_days' => 90, 'velocity_window_days' => 90,
            'range_width_pct' => 25, 'default_coverage_weeks' => 4, 'min_events_for_inference' => 5, 'effective_from' => now()->subDay(),
        ])->id, 'run_at' => now(), 'asin_count' => 1]);
        PoForecastResult::create([
            'run_id' => $run->id, 'asin' => 'B-THIN', 'baseline_weekly_velocity' => 50, 'current_inventory_units' => 100,
            'coverage_weeks_used' => 4, 'coverage_source' => 'default', 'algorithmic_events_json' => [['date' => now()->addDays(10)->toDateString(), 'units' => 100]],
            'bulk_buy_units_in_horizon' => 0, 'total_units_low' => 75, 'total_units_mid' => 100, 'total_units_high' => 125,
            'is_overstock_suppressed' => false, 'fetch_error' => null,
        ]);

        $candidates = $this->service()->bulkBuyCandidates();
        $thin = collect($candidates)->firstWhere('asin', 'B-THIN');

        $this->assertNotNull($thin);
        $this->assertFalse($thin['suppression_is_asin_specific']);
    }

    public function test_derive_btr_ramp_profiles_skips_launches_with_fewer_than_three_distinct_po_weeks(): void
    {
        // Only 2 distinct order dates for this "launch" -> below the minimum, no profile derived.
        VcPoLine::create(['source' => 'seed_csv', 'po_number' => 'PO-BTR-1', 'asin' => 'B-SPARSE', 'order_date' => '2026-01-05', 'requested_quantity' => 50, 'pulled_at' => now()]);
        VcPoLine::create(['source' => 'seed_csv', 'po_number' => 'PO-BTR-2', 'asin' => 'B-SPARSE', 'order_date' => '2026-01-12', 'requested_quantity' => 60, 'pulled_at' => now()]);
        PoOverride::create(['po_number' => 'PO-BTR-1', 'override_type' => 'born_to_run', 'changed_at' => now()]);
        PoOverride::create(['po_number' => 'PO-BTR-2', 'override_type' => 'born_to_run', 'changed_at' => now()]);

        $derived = $this->service()->deriveBtrRampProfiles();

        $this->assertSame(0, $derived);
        $this->assertSame(0, MktBtrRampProfile::where('source_asin', 'B-SPARSE')->count());
    }
}
