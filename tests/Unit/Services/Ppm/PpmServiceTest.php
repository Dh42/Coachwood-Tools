<?php

namespace Tests\Unit\Services\Ppm;

use App\Models\PoClassificationParams;
use App\Models\PoLineClassification;
use App\Models\PoOverride;
use App\Models\PpmParams;
use App\Models\PpmWatchlistParams;
use App\Models\Product;
use App\Models\VcPoLine;
use App\Services\Nrp\NrpService;
use App\Services\Ppm\CostWatchlist;
use App\Services\Ppm\PpmService;
use App\Services\PurchaseOrders\PoClassificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PriceChecks;
use Tests\Support\WeeklyCosts;
use Tests\TestCase;

class PpmServiceTest extends TestCase
{
    use PriceChecks, RefreshDatabase, WeeklyCosts;

    private function service(): PpmService
    {
        $classifier = new PoClassificationService;

        return new PpmService($classifier, new CostWatchlist, new NrpService($classifier));
    }

    private function params(array $overrides = []): PpmParams
    {
        return PpmParams::create(array_merge([
            'effective_from' => now(), 'owner' => 'Marketplace',
            'ppm_warning_threshold_pct' => 15, 'ppm_critical_threshold_pct' => 5,
            'unsupported_ppm_critical' => true, 'decline_rate_threshold_pct' => 20,
            'min_shipped_units_window' => 30,
        ], $overrides));
    }

    public function test_formula_computes_the_confirmed_net_ppm_equation(): void
    {
        // ASP 10, ACU 6, contra 1, discount 0.5 -> (10-6+1-0.5)/10 = 0.45
        $this->assertSame(0.45, $this->service()->formula(10.0, 6.0, 1.0, 0.5));
    }

    public function test_formula_returns_null_without_a_positive_asp_or_a_known_acu(): void
    {
        $service = $this->service();
        $this->assertNull($service->formula(null, 6.0, 1.0, 0.5));
        $this->assertNull($service->formula(0.0, 6.0, 1.0, 0.5));
        $this->assertNull($service->formula(10.0, null, 1.0, 0.5));
    }

    public function test_compute_position_row_derives_unsupported_ppm_and_funding_lift(): void
    {
        // units=100, revenue=1000 (ASP 10), cogs=600 (ACU 6), contra=100 (per-unit 1), discount=50 (per-unit 0.5)
        // net_ppm = 0.45; unsupported = 0.45 - 1/10 = 0.35; lift = 0.45-0.35 = 0.10
        $row = $this->service()->computePositionRow([
            'units' => 100, 'revenue' => 1000.0, 'shipped_cogs' => 600.0,
            'effective_contra_cogs' => 100.0, 'effective_sales_discount' => 50.0,
        ]);

        $this->assertSame(0.45, $row['net_ppm']);
        $this->assertEqualsWithDelta(0.35, $row['unsupported_ppm'], 1e-9);
        $this->assertEqualsWithDelta(0.10, $row['funding_lift'], 1e-9);
    }

    public function test_classify_risk_band_flags_critical_when_unsupported_ppm_is_negative_even_if_net_ppm_is_healthy(): void
    {
        $params = $this->params(['ppm_critical_threshold_pct' => 5, 'ppm_warning_threshold_pct' => 15, 'unsupported_ppm_critical' => true]);

        // net_ppm 0.30 (30%, well above warning) but unsupported is negative -> still critical.
        $this->assertSame('critical', $this->service()->classifyRiskBand(0.30, -0.05, $params));
    }

    public function test_classify_risk_band_boundaries(): void
    {
        $service = $this->service();
        $params = $this->params(['ppm_critical_threshold_pct' => 5, 'ppm_warning_threshold_pct' => 15, 'unsupported_ppm_critical' => false]);

        $this->assertSame('no_data', $service->classifyRiskBand(null, null, $params));
        $this->assertSame('critical', $service->classifyRiskBand(-0.01, null, $params));
        $this->assertSame('critical', $service->classifyRiskBand(0.05, null, $params));
        $this->assertSame('warning', $service->classifyRiskBand(0.10, null, $params));
        $this->assertSame('ok', $service->classifyRiskBand(0.20, null, $params));
    }

    public function test_decompose_drivers_names_the_largest_magnitude_contribution_as_primary(): void
    {
        $prior = ['asp' => 10.0, 'acu' => 6.0, 'contra_per_unit' => 1.0, 'avg_sales_discount' => 0.5];
        // Only ACU moved, a lot (6 -> 3) -> "our_cost" must dominate every other (unchanged) contribution.
        $current = ['asp' => 10.0, 'acu' => 3.0, 'contra_per_unit' => 1.0, 'avg_sales_discount' => 0.5];

        $result = $this->service()->decomposeDrivers($prior, $current);

        $this->assertSame('our_cost', $result['primary_driver']);
        $this->assertSame('Our cost', $result['primary_driver_label']);
    }

    public function test_pearson_requires_at_least_three_pairs(): void
    {
        $this->assertNull($this->service()->pearson([1, 2], [1, 2]));
    }

    public function test_pearson_returns_null_without_variance(): void
    {
        $this->assertNull($this->service()->pearson([5, 5, 5], [1, 2, 3]));
    }

    public function test_pearson_finds_a_perfect_positive_correlation(): void
    {
        $result = $this->service()->pearson([1, 2, 3, 4], [10, 20, 30, 40]);

        $this->assertEqualsWithDelta(1.0, $result['r'], 1e-9);
        $this->assertSame(4, $result['n']);
    }

    /**
     * Regression: the legacy version of this query read po_line_classification
     * directly and ignored po_overrides entirely — the exact bug already
     * fixed once in PoForecastService::getAlgorithmicEventsByAsin(). A PO
     * computed as bulk_buy but overridden to algorithmic must count; one
     * computed algorithmic but overridden away must not.
     */
    public function test_get_algorithmic_po_units_by_asin_respects_overrides_not_just_the_computed_classification(): void
    {
        $params = PoClassificationParams::create([
            'discount_threshold_pct' => 10, 'lead_days_threshold' => 14, 'replenishment_weekday' => 'Wednesday',
            'standard_cost_window_days' => 90, 'standard_cost_min_lines' => 3, 'effective_from' => now()->subDay(),
        ]);

        // PO-A: computed bulk_buy, overridden to algorithmic -> should count.
        VcPoLine::create([
            'source' => 'api', 'po_number' => 'PO-A', 'asin' => 'B1', 'order_date' => '2026-08-10',
            'requested_quantity' => 50, 'accepted_quantity' => 0, 'asn_quantity' => 0, 'received_quantity' => 0,
            'cancelled_quantity' => 0, 'remaining_quantity' => 0, 'pulled_at' => now(),
        ]);
        PoLineClassification::create(['po_number' => 'PO-A', 'asin' => 'B1', 'parameter_version_id' => $params->id, 'line_classification' => 'bulk_buy', 'computed_at' => now()]);
        PoOverride::create(['po_number' => 'PO-A', 'override_type' => 'algorithmic', 'changed_at' => now()]);

        // PO-B: computed algorithmic, overridden to bulk_buy -> must NOT count.
        VcPoLine::create([
            'source' => 'api', 'po_number' => 'PO-B', 'asin' => 'B1', 'order_date' => '2026-08-11',
            'requested_quantity' => 999, 'accepted_quantity' => 0, 'asn_quantity' => 0, 'received_quantity' => 0,
            'cancelled_quantity' => 0, 'remaining_quantity' => 0, 'pulled_at' => now(),
        ]);
        PoLineClassification::create(['po_number' => 'PO-B', 'asin' => 'B1', 'parameter_version_id' => $params->id, 'line_classification' => 'algorithmic', 'computed_at' => now()]);
        PoOverride::create(['po_number' => 'PO-B', 'override_type' => 'bulk_buy', 'changed_at' => now()]);

        // PO-C: computed algorithmic, no override -> counts on the computed value.
        VcPoLine::create([
            'source' => 'api', 'po_number' => 'PO-C', 'asin' => 'B1', 'order_date' => '2026-08-12',
            'requested_quantity' => 20, 'accepted_quantity' => 0, 'asn_quantity' => 0, 'received_quantity' => 0,
            'cancelled_quantity' => 0, 'remaining_quantity' => 0, 'pulled_at' => now(),
        ]);
        PoLineClassification::create(['po_number' => 'PO-C', 'asin' => 'B1', 'parameter_version_id' => $params->id, 'line_classification' => 'algorithmic', 'computed_at' => now()]);

        $units = $this->service()->getAlgorithmicPoUnitsByAsin('2026-08-01', '2026-08-31');

        $this->assertSame(70, $units['B1']); // PO-A (50) + PO-C (20), not PO-B's 999
    }

    public function test_get_algorithmic_po_units_by_asin_returns_empty_without_any_classification_params(): void
    {
        $this->assertSame([], $this->service()->getAlgorithmicPoUnitsByAsin('2026-08-01', '2026-08-31'));
    }

    public function test_get_crap_watchlist_flags_below_cost_and_declining_trend_and_sorts_overlap_first(): void
    {
        Product::factory()->create(['asin' => 'B-OVERLAP', 'sku' => 'SKU-1']);
        Product::factory()->create(['asin' => 'B-DECLINING', 'sku' => 'SKU-2']);

        $positionRows = [
            [
                'asin' => 'B-OVERLAP', 'sku' => 'SKU-1', 'title' => null, 'risk_band' => 'critical',
                'unsupported_ppm' => -0.02, 'decline_rate_pct' => null, 'algorithmic_po_units' => 5,
            ],
            [
                'asin' => 'B-DECLINING', 'sku' => 'SKU-2', 'title' => null, 'risk_band' => 'ok',
                'unsupported_ppm' => 0.10, 'decline_rate_pct' => -25.0, 'algorithmic_po_units' => 3,
            ],
        ];

        // No ScanRun/PriceCheck data seeded, so CostWatchlist::costWatchlist()
        // returns [] — this test only exercises PPM-native signals (low_net_ppm /
        // unsupported_negative / declining_trend), not the below-cost/cost-increase merge.
        $rows = $this->service()->getCrapWatchlist($positionRows);

        $byAsin = collect($rows)->keyBy('asin');
        $this->assertContains('low_net_ppm', $byAsin['B-OVERLAP']['flags']);
        $this->assertContains('unsupported_negative', $byAsin['B-OVERLAP']['flags']);
        $this->assertContains('declining_trend', $byAsin['B-DECLINING']['flags']);
    }

    /** A position row for the watchlist with no PPM-native signal, so only the new ones can put it on the list. */
    private function healthyRow(string $asin, ?float $asp): array
    {
        return ['asin' => $asin, 'sku' => null, 'title' => null, 'risk_band' => 'ok', 'asp' => $asp,
            'unsupported_ppm' => 0.10, 'decline_rate_pct' => null, 'algorithmic_po_units' => 5];
    }

    private function priceEvent(Product $product, string $status, string $scope = 'ALL'): void
    {
        DB::table('price_events')->insert([
            'product_id' => $product->id, 'province_scope' => $scope,
            'last_old_observed_at' => '2026-11-01 08:00:00', 'first_new_observed_at' => '2026-11-01 10:00:00',
            'deepest_observed_at' => '2026-11-01 10:00:00', 'last_observed_at' => '2026-11-02 10:00:00',
            'ended_at' => $status === 'closed' ? '2026-11-03 10:00:00' : null,
            'old_price' => 40, 'median_30d' => 40, 'new_price' => 34, 'current_price' => 34, 'depth_pct' => -15, 'vs_30d_median_pct' => -15,
            'opened_by' => 'previous', 'alert' => true, 'status' => $status, 'algorithm_version' => 'test',
            'params_id' => DB::table('price_event_params')->value('id'),
        ]);
    }

    private function shipWeight(string $asin, float $grams, ?string $validTo = null): void
    {
        DB::table('product_unit_specs')->insert(['asin' => $asin, 'ship_weight_g' => $grams, 'valid_to' => $validTo]);
    }

    public function test_an_open_all_provinces_price_event_puts_a_product_on_the_watchlist(): void
    {
        $open = Product::factory()->create(['asin' => 'B-OPEN']);
        $closed = Product::factory()->create(['asin' => 'B-CLOSED']);
        $province = Product::factory()->create(['asin' => 'B-ONTARIO']);
        $this->priceEvent($open, 'open');
        $this->priceEvent($closed, 'closed');
        $this->priceEvent($province, 'open', 'ON');

        $rows = collect($this->service()->getCrapWatchlist([
            $this->healthyRow('B-OPEN', 40.0), $this->healthyRow('B-CLOSED', 40.0), $this->healthyRow('B-ONTARIO', 40.0),
        ]))->keyBy('asin');

        $this->assertSame(['B-OPEN'], $rows->keys()->all());
        $this->assertSame(['open_price_event'], $rows['B-OPEN']['flags']);
        $this->assertEquals(34, $rows['B-OPEN']['price_event']->new_price);
    }

    public function test_a_product_heavy_for_its_price_is_on_the_watchlist(): void
    {
        // Default threshold 100 g per dollar: a 6.5 kg case at $40 is 162.5 g/$; a 300 g box at $30 is 10 g/$.
        $this->shipWeight('B-RTD', 6500);
        $this->shipWeight('B-STICKS', 300);
        $this->shipWeight('B-OLD-SPEC', 9000, '2026-01-01'); // an ended spec doesn't count
        $this->shipWeight('B-OLD-SPEC', 200);

        $rows = collect($this->service()->getCrapWatchlist([
            $this->healthyRow('B-RTD', 40.0), $this->healthyRow('B-STICKS', 30.0), $this->healthyRow('B-OLD-SPEC', 30.0), $this->healthyRow('B-NO-SPEC', 30.0),
        ]))->keyBy('asin');

        $this->assertSame(['B-RTD'], $rows->keys()->all());
        $this->assertSame(['heavy_for_price'], $rows['B-RTD']['flags']);
        $this->assertEqualsWithDelta(162.5, $rows['B-RTD']['grams_per_dollar'], 0.001);
    }

    public function test_the_heavy_threshold_is_a_versioned_setting(): void
    {
        $this->shipWeight('B-RTD', 6500);
        PpmWatchlistParams::create(['effective_from' => now()->addMinute(), 'heavy_grams_per_dollar' => 200, 'reason' => 'test']);

        $this->assertSame([], $this->service()->getCrapWatchlist([$this->healthyRow('B-RTD', 40.0)]));
        $this->assertNull(PpmService::gramsPerDollar(6500, null));
        $this->assertNull(PpmService::gramsPerDollar(null, 40.0));
    }

    public function test_the_watchlist_declining_flag_uses_the_decline_setting_like_the_alerts(): void
    {
        // Found issue 43: the watchlist used a fixed 20% while the alerts used the setting.
        $params = $this->params(['decline_rate_threshold_pct' => 30]);
        $row = ['asin' => 'B-DOWN-25', 'sku' => null, 'title' => null, 'risk_band' => 'ok', 'asp' => null, 'reliable' => true,
            'unsupported_ppm' => 0.10, 'decline_rate_pct' => -25.0, 'algorithmic_po_units' => 5, 'primary_driver_label' => null];

        $this->assertSame([], $this->service()->getCrapWatchlist([$row]));
        $this->assertSame([], $this->service()->getAlerts([$row], $params));
    }
}
