<?php

namespace Tests\Feature\Tools;

use App\Models\GeoSeasonalityIndex;
use App\Models\MktEolCandidate;
use App\Models\MktForecastAdjustment;
use App\Models\MktForecastParams;
use App\Models\MktNewProductRamp;
use App\Models\PoBulkBuyScenario;
use App\Models\PoClassificationParams;
use App\Models\PoForecastParams;
use App\Models\PoForecastResult;
use App\Models\PoForecastRun;
use App\Models\Product;
use App\Models\ProductCostChange;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Ported from the old app's tests/Feature/Tools/MarketplaceForecastTest.php,
 * unchanged apart from the setup this app needs. The old
 * tests/Feature/Console/MktSnapshotCommandTest.php isn't ported: mkt:snapshot
 * is replaced by Phase 1's daily amazon-forecast pull (B.1).
 */
class MarketplaceForecastTest extends TestCase
{
    use RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'marketplace-forecast')->firstOrFail();

        MktForecastParams::create([
            'effective_from' => now()->subDay(), 'overstock_suppression_days' => 90, 'eol_no_po_weeks_threshold' => 26,
        ]);
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    protected function seedForecastResult(string $asin = 'B1TEST'): PoForecastRun
    {
        Product::factory()->create(['asin' => $asin, 'sku' => 'SKU-1', 'cost' => 10, 'cogs' => 4]);
        $params = PoForecastParams::create([
            'horizon_days' => 90, 'overstock_suppression_days' => 90, 'velocity_window_days' => 90,
            'range_width_pct' => 25, 'default_coverage_weeks' => 4, 'min_events_for_inference' => 5, 'effective_from' => now()->subDay(),
        ]);
        $run = PoForecastRun::create(['parameter_version_id' => $params->id, 'run_at' => now(), 'asin_count' => 1]);
        PoForecastResult::create([
            'run_id' => $run->id, 'asin' => $asin, 'baseline_weekly_velocity' => 50, 'current_inventory_units' => 100,
            'coverage_weeks_used' => 4, 'coverage_source' => 'default',
            'algorithmic_events_json' => [['date' => now()->addDays(10)->toDateString(), 'units' => 200]],
            'bulk_buy_units_in_horizon' => 0, 'total_units_low' => 150, 'total_units_mid' => 200, 'total_units_high' => 250,
            'is_overstock_suppressed' => false, 'fetch_error' => null,
        ]);

        return $run;
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.marketplace-forecast.index'))->assertForbidden();
    }

    public function test_sales_in_tab_renders_with_the_latest_po_forecast_run(): void
    {
        $this->seedForecastResult();

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'sales_in']));

        $response->assertOk()->assertSee('B1TEST');
    }

    public function test_expanding_a_sales_in_row_returns_the_detail_partial(): void
    {
        $this->seedForecastResult();

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'sales_in', 'asin' => 'B1TEST', 'ajax' => 1]));

        $response->assertOk()->assertSee('New-product ramp curve');
    }

    public function test_sales_out_tab_renders(): void
    {
        $this->seedForecastResult();

        $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'sales_out']))->assertOk();
    }

    public function test_sales_out_tab_shows_the_geo_sales_seasonality_cross_check_when_data_exists(): void
    {
        $this->seedForecastResult();
        GeoSeasonalityIndex::create([
            'province_code' => 'ON', 'month_of_year' => now()->month, 'seasonal_index' => 115.5, 'based_on_months' => 2,
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'sales_out']));

        $response->assertOk()->assertSee('Regional seasonality cross-check')->assertSee('116'); // rounded from 115.5
    }

    public function test_bulk_buy_tab_renders(): void
    {
        PoClassificationParams::create([
            'discount_threshold_pct' => -5, 'lead_days_threshold' => 30, 'replenishment_weekday' => 'Monday',
            'standard_cost_window_days' => 90, 'standard_cost_min_lines' => 5, 'effective_from' => now()->subDay(),
        ]);

        $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'bulk_buy']))->assertOk();
    }

    public function test_watchlist_tab_renders(): void
    {
        $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'watchlist']))->assertOk();
    }

    public function test_eol_tab_renders(): void
    {
        $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'eol']))->assertOk();
    }

    public function test_add_and_deactivate_adjustment(): void
    {
        $this->seedForecastResult();
        $user = $this->userWithAccess();

        $this->actingAs($user)->postJson(route('tools.marketplace-forecast.adjustments.add'), [
            'asin' => 'B1TEST', 'layer' => 'sales_in', 'period_start' => '2026-01-01', 'period_end' => '2026-01-31',
            'adjustment_type' => 'pct', 'adjustment_value' => 20, 'reason_code' => 'promotion',
        ])->assertOk();

        $adjustment = MktForecastAdjustment::where('asin', 'B1TEST')->firstOrFail();
        $this->assertTrue($adjustment->is_active);

        $this->actingAs($user)->postJson(route('tools.marketplace-forecast.adjustments.deactivate', $adjustment))->assertOk();
        $this->assertFalse($adjustment->fresh()->is_active);
    }

    public function test_set_and_remove_ramp(): void
    {
        $this->seedForecastResult();
        $user = $this->userWithAccess();

        $this->actingAs($user)->postJson(route('tools.marketplace-forecast.ramps.set'), [
            'asin' => 'B1TEST', 'launch_month' => '2026-01-01', 'initial_monthly_units' => 100,
        ])->assertOk();

        $ramp = MktNewProductRamp::where('asin', 'B1TEST')->firstOrFail();
        $this->assertTrue($ramp->is_active);

        $this->actingAs($user)->postJson(route('tools.marketplace-forecast.ramps.remove', $ramp))->assertOk();
        $this->assertFalse($ramp->fresh()->is_active);
    }

    public function test_add_and_deactivate_cost_change(): void
    {
        $user = $this->userWithAccess();

        $this->actingAs($user)->post(route('tools.marketplace-forecast.cost-changes.add'), [
            'asin' => 'B1TEST', 'new_cost' => 12.50, 'effective_date' => now()->toDateString(),
        ])->assertRedirect();

        $costChange = ProductCostChange::where('asin', 'B1TEST')->firstOrFail();
        $this->assertTrue($costChange->is_active);

        $this->actingAs($user)->post(route('tools.marketplace-forecast.cost-changes.deactivate', $costChange))->assertRedirect();
        $this->assertFalse($costChange->fresh()->is_active);
    }

    public function test_run_eol_detection_persists_candidates(): void
    {
        Product::factory()->create(['asin' => 'B-STALE', 'sku' => 'SKU-STALE', 'active' => true]);
        $user = $this->userWithAccess();

        $this->actingAs($user)->post(route('tools.marketplace-forecast.eol.run-detection'))->assertRedirect();

        $this->assertTrue(MktEolCandidate::where('asin', 'B-STALE')->where('detection_signal', 'no_po_in_window')->exists());
    }

    public function test_eol_review_resolves_every_pending_signal_for_the_asin_at_once(): void
    {
        MktEolCandidate::create(['asin' => 'B-MULTI', 'detection_signal' => 'no_po_in_window', 'status' => 'pending', 'detected_at' => now()]);
        MktEolCandidate::create(['asin' => 'B-MULTI', 'detection_signal' => 'not_sold_flag', 'status' => 'pending', 'detected_at' => now()]);
        $user = $this->userWithAccess();

        $this->actingAs($user)->post(route('tools.marketplace-forecast.eol.review'), [
            'asin' => 'B-MULTI', 'status' => 'confirmed_eol',
        ])->assertRedirect();

        $this->assertSame(0, MktEolCandidate::where('asin', 'B-MULTI')->where('status', 'pending')->count());
        $this->assertSame(2, MktEolCandidate::where('asin', 'B-MULTI')->where('status', 'confirmed_eol')->count());
    }

    public function test_bulk_buy_opt_in_writes_to_the_shared_po_bulk_buy_scenarios_table(): void
    {
        $user = $this->userWithAccess();

        $this->actingAs($user)->post(route('tools.marketplace-forecast.bulk-buy.opt-in'), [
            'asin' => 'B1TEST', 'expected_date' => now()->addMonth()->toDateString(), 'expected_units' => 500,
        ])->assertRedirect();

        $this->assertTrue(PoBulkBuyScenario::where('asin', 'B1TEST')->where('expected_units', 500)->exists());
    }

    public function test_csv_export_contains_the_sales_in_matrix(): void
    {
        $this->seedForecastResult();

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.export'));

        $response->assertOk();
        $this->assertStringContainsString('B1TEST', $response->getContent());
    }
}
