<?php

namespace Tests\Feature\Tools;

use App\Models\MktEolCandidate;
use App\Models\MktForecastAdjustment;
use App\Models\MktForecastParams;
use App\Models\MktForecastResult;
use App\Models\MktForecastRun;
use App\Models\PoBulkBuyScenario;
use App\Models\PoClassificationParams;
use App\Models\PoForecastParams;
use App\Models\PoForecastResult;
use App\Models\PoForecastRun;
use App\Models\PoOverride;
use App\Models\PriceObservation;
use App\Models\Product;
use App\Models\ProductCostChange;
use App\Models\ScanRun;
use App\Models\Tool;
use App\Models\User;
use App\Models\VcPoLine;
use App\Services\Marketplace\MarketplaceForecastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * What the Marketplace Forecast port changed from the old app (Phase 3,
 * batch 4): build spec appendix B.1 and decision 2026-11-29 ("Fixed, with
 * the split shown"). Each test fails on the old behaviour it names.
 */
class MarketplaceForecastFixesTest extends TestCase
{
    use RefreshDatabase;

    protected Tool $tool;

    protected PoForecastParams $poParams;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'marketplace-forecast')->firstOrFail();

        MktForecastParams::create([
            'effective_from' => now()->subDay(), 'overstock_suppression_days' => 90, 'eol_no_po_weeks_threshold' => 26,
        ]);
        $this->poParams = PoForecastParams::create([
            'horizon_days' => 270, 'overstock_suppression_days' => 90, 'velocity_window_days' => 90,
            'range_width_pct' => 25, 'default_coverage_weeks' => 4, 'min_events_for_inference' => 5, 'effective_from' => now()->subDay(),
        ]);
    }

    private function service(): MarketplaceForecastService
    {
        return app(MarketplaceForecastService::class);
    }

    private function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    private function poRun(array $attributes = []): PoForecastRun
    {
        return PoForecastRun::create($attributes + ['parameter_version_id' => $this->poParams->id, 'run_at' => now(), 'asin_count' => 1]);
    }

    /** @param  list<array{date: string, units: int}>  $events */
    private function poResult(PoForecastRun $run, string $asin, array $events, array $attributes = []): PoForecastResult
    {
        return PoForecastResult::create($attributes + [
            'run_id' => $run->id, 'asin' => $asin, 'baseline_weekly_velocity' => 50, 'current_inventory_units' => 100,
            'coverage_weeks_used' => 4, 'coverage_source' => 'default', 'algorithmic_events_json' => $events,
            'bulk_buy_units_in_horizon' => 0, 'total_units_low' => 150, 'total_units_mid' => 200, 'total_units_high' => 250,
            'is_overstock_suppressed' => false, 'fetch_error' => null,
        ]);
    }

    private function bulkBuy(string $asin, string $date, int $units): PoBulkBuyScenario
    {
        return PoBulkBuyScenario::create(['asin' => $asin, 'expected_date' => $date, 'expected_units' => $units, 'is_active' => true]);
    }

    private function vintage(string $generation, string $asin, string $weekStart, float $mean, int $revision = 1, array $extra = []): void
    {
        DB::table('amazon_forecast_vintages')->insert($extra + [
            'generation_date' => $generation, 'asin' => $asin, 'target_week_start' => $weekStart,
            'target_week_end' => date('Y-m-d', strtotime($weekStart.' +6 days')), 'selling_program' => 'RETAIL',
            'revision_number' => $revision, 'mean_units' => $mean, 'p70_units' => $mean * 1.2, 'p80_units' => $mean * 1.4, 'p90_units' => $mean * 1.6,
            'pulled_at' => now(), 'payload_hash' => str_repeat('a', 64),
        ]);
    }

    /** One ASIN with 200 algorithmic units in Dec 2026, and bulk buys of 100 in Dec 2026 and 500 in Jan 2027. */
    private function seedSalesInWithBulk(array $resultAttributes = []): void
    {
        Product::factory()->create(['asin' => 'B0MADEUP01', 'sku' => 'SKU-MADE-1', 'cost' => 10, 'cogs' => 4]);
        $this->poResult($this->poRun(), 'B0MADEUP01', [['date' => '2026-12-07', 'units' => 200]], $resultAttributes);
        $this->bulkBuy('B0MADEUP01', '2026-12-20', 100);
        $this->bulkBuy('B0MADEUP01', '2027-01-15', 500);
    }

    /** @return list<array<string, string>> */
    private function csvRows(string $csv): array
    {
        $lines = array_map('str_getcsv', array_values(array_filter(explode("\n", $csv), fn ($l) => trim($l) !== '')));
        $head = array_shift($lines);

        return array_map(fn ($line) => array_combine($head, $line), $lines);
    }

    // ---- 1. Amazon's forecast: the latest generation, each week's highest revision ----

    public function test_amazon_forecast_is_the_highest_revision_of_the_latest_generation(): void
    {
        // Old: insertOrIgnore kept the first version under a generation date, so a corrected forecast was lost.
        foreach (['2026-11-16', '2026-11-23', '2026-11-30', '2026-12-07'] as $week) {
            $this->vintage('2026-11-08', 'B0MADEUP01', $week, 100);
            $this->vintage('2026-11-15', 'B0MADEUP01', $week, 10, 1);
            $this->vintage('2026-11-15', 'B0MADEUP01', $week, 40, 2);
        }

        $comparison = $this->service()->salesOutComparison();
        $row = collect($comparison['rows'])->firstWhere('asin', 'B0MADEUP01');

        $this->assertSame('2026-11-15', $comparison['generation_date']);
        $this->assertEqualsWithDelta(40.0, $row['amazon_velocity'], 0.001);
        $this->assertEqualsWithDelta(64.0, $row['amazon_p90'], 0.001);
        $this->assertTrue($row['in_amazon_forecast']);
    }

    public function test_other_selling_programs_are_ignored(): void
    {
        $this->vintage('2026-11-15', 'B0MADEUP01', '2026-11-16', 10);
        $this->vintage('2026-11-22', 'B0MADEUP02', '2026-11-23', 10, 1, ['selling_program' => 'FRESH']);

        $this->assertSame('2026-11-15', $this->service()->getLatestAmazonGeneration());
        $reconciliation = $this->service()->catalogReconciliation('2026-11-15');
        $this->assertSame(['B0MADEUP01'], $reconciliation['forecast_not_tracked']);
    }

    public function test_sales_out_tab_shows_amazons_percentiles_beside_the_mean(): void
    {
        foreach (['2026-11-16', '2026-11-23', '2026-11-30', '2026-12-07'] as $week) {
            $this->vintage('2026-11-15', 'B0MADEUP01', $week, 10);
        }

        $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'sales_out']))
            ->assertOk()->assertSee('Amazon P70 / P80 / P90')->assertSee('12.0 / 14.0 / 16.0');
    }

    // ---- 2. A week crossing a month end is split by day ----

    public function test_a_week_crossing_a_month_end_is_split_by_day(): void
    {
        // Old: the whole week went to the month it started in (March 70, April 14).
        $this->vintage('2026-03-22', 'B0MADEUP01', '2026-03-29', 70); // Mar 29 – Apr 4: 3 days in March, 4 in April
        $this->vintage('2026-03-22', 'B0MADEUP01', '2026-04-05', 14); // all April

        $monthly = $this->service()->getAmazonMonthlyMeanByAsin('2026-03-22');

        $this->assertEqualsWithDelta(30.0, $monthly['B0MADEUP01']['2026-03'], 0.0001);
        $this->assertEqualsWithDelta(54.0, $monthly['B0MADEUP01']['2026-04'], 0.0001);
    }

    public function test_the_monthly_split_uses_the_highest_revision(): void
    {
        $this->vintage('2026-03-22', 'B0MADEUP01', '2026-04-05', 14, 1);
        $this->vintage('2026-03-22', 'B0MADEUP01', '2026-04-05', 21, 2);

        $this->assertEqualsWithDelta(21.0, $this->service()->getAmazonMonthlyMeanByAsin('2026-03-22')['B0MADEUP01']['2026-04'], 0.0001);
    }

    // ---- 3. Sales-In: algorithmic, bulk and total ----

    public function test_a_month_with_only_a_bulk_buy_gets_a_cell_and_total_adds_bulk(): void
    {
        // Old: approved held the algorithmic units only, and January (bulk only) had no cell.
        $this->seedSalesInWithBulk();

        $salesIn = $this->service()->computeSalesIn();
        $row = $salesIn['rows'][0];

        $this->assertSame(['2026-12', '2027-01'], $salesIn['all_month_keys']);
        $this->assertSame(200, $row['monthly']['2026-12']['approved']);
        $this->assertSame(100, $row['monthly']['2026-12']['bulk']);
        $this->assertSame(300, $row['monthly']['2026-12']['total']);
        $this->assertArrayHasKey('2027-01', $row['monthly']);
        $this->assertFalse($row['monthly']['2027-01']['has_algorithmic']);
        $this->assertNull($row['monthly']['2027-01']['approved']);
        $this->assertSame(500, $row['monthly']['2027-01']['total']);
    }

    public function test_adjustments_change_the_algorithmic_part_and_total_adds_bulk_after(): void
    {
        $this->seedSalesInWithBulk();
        MktForecastAdjustment::create([
            'asin' => 'B0MADEUP01', 'layer' => 'sales_in', 'period_start' => '2026-12-01', 'period_end' => '2027-01-31',
            'adjustment_type' => 'pct', 'adjustment_value' => 10, 'reason_code' => 'bfcm', 'is_active' => true,
        ]);

        $row = $this->service()->computeSalesIn()['rows'][0];

        $this->assertSame(220, $row['monthly']['2026-12']['approved']);
        $this->assertSame(320, $row['monthly']['2026-12']['total']);
        // No algorithmic units in January, so nothing to adjust: the bulk buy is a fact.
        $this->assertSame(500, $row['monthly']['2027-01']['total']);
    }

    public function test_export_has_algorithmic_bulk_and_total_columns_per_month(): void
    {
        $this->seedSalesInWithBulk();

        $rows = $this->csvRows($this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.export'))->assertOk()->getContent());

        $this->assertSame([
            'BS SKU', 'AMZ SKU', 'ASIN', 'Title', 'Amazon Retail Price', 'Our Net Cost', 'COGS',
            'Dec 2026 algorithmic', 'Dec 2026 bulk', 'Dec 2026 total', 'Jan 2027 algorithmic', 'Jan 2027 bulk', 'Jan 2027 total',
        ], array_keys($rows[0]));
        $this->assertSame(['200', '100', '300'], [$rows[0]['Dec 2026 algorithmic'], $rows[0]['Dec 2026 bulk'], $rows[0]['Dec 2026 total']]);
        $this->assertSame(['0', '500', '500'], [$rows[0]['Jan 2027 algorithmic'], $rows[0]['Jan 2027 bulk'], $rows[0]['Jan 2027 total']]);
    }

    public function test_export_of_a_suppressed_row_leaves_algorithmic_blank_and_keeps_its_bulk(): void
    {
        // Old: the whole cell was blank, so the booked bulk buy was lost too.
        $this->seedSalesInWithBulk(['is_overstock_suppressed' => true]);

        $rows = $this->csvRows($this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.export'))->getContent());

        $this->assertSame(['', '100', '100'], [$rows[0]['Dec 2026 algorithmic'], $rows[0]['Dec 2026 bulk'], $rows[0]['Dec 2026 total']]);
        $this->assertSame(['', '500', '500'], [$rows[0]['Jan 2027 algorithmic'], $rows[0]['Jan 2027 bulk'], $rows[0]['Jan 2027 total']]);
    }

    public function test_the_sales_in_page_shows_the_split(): void
    {
        $this->seedSalesInWithBulk();

        $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'sales_in']))
            ->assertOk()
            ->assertSee('200 algo + 100 bulk')
            ->assertSeeInOrder(['Jan 2027', 'B0MADEUP01', '300', '500', 'bulk']);

        $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'sales_in', 'asin' => 'B0MADEUP01', 'ajax' => 1]))
            ->assertOk()->assertSee('Approved algorithmic')->assertSeeInOrder(['Jan 2027', '—', '—', '500', '500']);
    }

    public function test_saving_an_adjustment_returns_the_re_rendered_row(): void
    {
        $this->seedSalesInWithBulk();

        $response = $this->actingAs($this->userWithAccess())->postJson(route('tools.marketplace-forecast.adjustments.add'), [
            'asin' => 'B0MADEUP01', 'layer' => 'sales_in', 'period_start' => '2026-12-01', 'period_end' => '2026-12-31',
            'adjustment_type' => 'absolute', 'adjustment_value' => 50, 'reason_code' => 'promotion',
        ])->assertOk();

        $this->assertSame(['2026-12', '2027-01'], $response->json('month_keys'));
        $this->assertStringContainsString('250 algo + 100 bulk', $response->json('row_html'));
    }

    // ---- 4. The run is saved by the PO forecast command, once a day, with its components ----

    public function test_viewing_the_sales_in_tab_saves_no_run(): void
    {
        // Old: the controller saved the run on the first page view of the day, and only then.
        $this->seedSalesInWithBulk();

        $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'sales_in']))->assertOk();

        $this->assertSame(0, MktForecastRun::count());
    }

    public function test_persist_sales_in_run_saves_the_components_once_a_day(): void
    {
        $this->seedSalesInWithBulk();

        $run = $this->service()->persistSalesInRun();

        $this->assertNotNull($run);
        $this->assertSame(1, $run->asin_count);
        $results = MktForecastResult::where('run_id', $run->id)->orderBy('period_start')->get();
        $this->assertCount(2, $results);

        [$december, $january] = [$results[0], $results[1]];
        $this->assertSame('2026-12-01', $december->period_start->toDateString());
        $this->assertSame('2026-12-31', $december->period_end->toDateString());
        $this->assertEquals(200, $december->system_value);
        $this->assertNull($december->adjustment_value);
        $this->assertEquals(300, $december->approved_value);
        $this->assertSame('algorithmic=200 bulk=100 total=300 | algorithmic+bulk_buy', $december->source_detail);

        // Old: a bulk-only month wasn't saved at all.
        $this->assertEquals(0, $january->system_value);
        $this->assertEquals(500, $january->approved_value);
        $this->assertSame('algorithmic=0 bulk=500 total=500 | bulk_buy', $january->source_detail);

        $this->assertNull($this->service()->persistSalesInRun());
        $this->assertSame(1, MktForecastRun::count());
    }

    public function test_a_persisted_adjusted_month_records_the_adjustment(): void
    {
        $this->seedSalesInWithBulk();
        MktForecastAdjustment::create([
            'asin' => 'B0MADEUP01', 'layer' => 'sales_in', 'period_start' => '2026-12-01', 'period_end' => '2026-12-31',
            'adjustment_type' => 'absolute', 'adjustment_value' => -50, 'reason_code' => 'supply_issue', 'note' => 'made up', 'is_active' => true,
        ]);

        $run = $this->service()->persistSalesInRun();
        $december = MktForecastResult::where('run_id', $run->id)->where('period_start', '2026-12-01')->firstOrFail();

        $this->assertEquals(200, $december->system_value);
        $this->assertEquals(-50, $december->adjustment_value);
        $this->assertEquals(250, $december->approved_value);
        $this->assertSame('algorithmic=150 bulk=100 total=250 | algorithmic+bulk_buy+adjustment(Supply issue — made up)', $december->source_detail);
    }

    public function test_a_persisted_suppressed_row_counts_only_its_bulk(): void
    {
        $this->seedSalesInWithBulk(['is_overstock_suppressed' => true]);

        $run = $this->service()->persistSalesInRun();
        $december = MktForecastResult::where('run_id', $run->id)->where('period_start', '2026-12-01')->firstOrFail();

        $this->assertEquals(0, $december->system_value);
        $this->assertEquals(100, $december->approved_value);
        $this->assertSame('algorithmic=withheld:overstock_suppressed bulk=100 total=100 | algorithmic+bulk_buy', $december->source_detail);
    }

    public function test_persist_sales_in_run_saves_nothing_without_a_live_po_forecast_run(): void
    {
        $this->poResult($this->poRun(['is_shadow' => true, 'simulator' => 'corrected']), 'B0MADEUP01', [['date' => '2026-12-07', 'units' => 200]]);

        $this->assertNull($this->service()->persistSalesInRun());
        $this->assertSame(0, MktForecastRun::count());
    }

    // ---- Shadow PO forecast runs are ignored ----

    public function test_sales_in_and_sales_out_ignore_a_newer_shadow_po_forecast_run(): void
    {
        $this->poResult($this->poRun(['run_at' => now()->subHour()]), 'B0MADEUP01', [['date' => '2026-12-07', 'units' => 200]]);
        $this->poResult($this->poRun(['run_at' => now(), 'is_shadow' => true, 'simulator' => 'corrected']), 'B0MADEUP02', [['date' => '2026-12-07', 'units' => 999]]);

        $this->assertSame(['B0MADEUP01'], array_column($this->service()->computeSalesIn()['rows'], 'asin'));
        $this->assertSame(['B0MADEUP01'], array_column($this->service()->salesOutComparison()['rows'], 'asin'));
    }

    // ---- The restyled page, with data on every tab ----

    public function test_bulk_buy_and_eol_tabs_render_their_rows(): void
    {
        PoClassificationParams::create([
            'discount_threshold_pct' => -5, 'lead_days_threshold' => 30, 'replenishment_weekday' => 'Monday',
            'standard_cost_window_days' => 90, 'standard_cost_min_lines' => 5, 'effective_from' => now()->subDay(),
        ]);
        $this->seedSalesInWithBulk();
        foreach (['2026-01-05' => 'PO-BTR-1', '2026-01-19' => 'PO-BTR-2', '2026-02-02' => 'PO-BTR-3'] as $date => $po) {
            VcPoLine::create(['source' => 'api', 'po_number' => $po, 'asin' => 'B0MADEUP09', 'order_date' => $date, 'requested_quantity' => 60, 'pulled_at' => now()]);
            PoOverride::create(['po_number' => $po, 'override_type' => 'born_to_run', 'changed_at' => now()]);
        }
        $this->assertSame(1, $this->service()->deriveBtrRampProfiles());
        MktEolCandidate::create(['asin' => 'B0MADEUP01', 'detection_signal' => 'no_po_in_window', 'detail' => 'No PO history at all', 'detected_at' => now()]);
        MktEolCandidate::create(['asin' => 'B0MADEUP08', 'detection_signal' => 'not_sold_flag', 'status' => 'dismissed', 'reviewed_at' => now(), 'detected_at' => now()]);
        $user = $this->userWithAccess();

        $this->actingAs($user)->get(route('tools.marketplace-forecast.index', ['tab' => 'bulk_buy', 'discount' => 15]))
            ->assertOk()->assertSee('SKU-MADE-1')->assertSee('Profiled (3 weeks)')->assertSee('B0MADEUP09');
        $this->actingAs($user)->get(route('tools.marketplace-forecast.index', ['tab' => 'eol']))
            ->assertOk()->assertSee('No POs in the review window')->assertSee('Recently reviewed')->assertSee('Dismissed');
    }

    // ---- 5. No dead parameters ----

    public function test_the_unread_parameters_are_gone(): void
    {
        foreach (['blend_weight_amazon', 'blend_weight_ours', 'instock_censor_floor_pct', 'forecast_band_width_pct'] as $column) {
            $this->assertFalse(Schema::hasColumn('mkt_forecast_params', $column), $column);
        }

        $sources = [
            app_path('Services/Marketplace/MarketplaceForecastService.php'),
            app_path('Http/Controllers/Tools/MarketplaceForecastController.php'),
            app_path('Models/MktForecastParams.php'),
            ...glob(resource_path('views/tools/marketplace-forecast/*.blade.php')),
        ];
        foreach ($sources as $path) {
            $this->assertDoesNotMatchRegularExpression('/blend_weight|instock_censor|band_width/', file_get_contents($path), $path);
        }
    }

    // ---- 6. Prices, third-party sellers and the watchlist from price_observations ----

    private function scan(string $date): ScanRun
    {
        return ScanRun::create(['run_date' => $date, 'status' => 'complete', 'source' => 'old_app', 'started_at' => now(), 'completed_at' => now()]);
    }

    private function observation(ScanRun $run, Product $product, array $values): PriceObservation
    {
        return PriceObservation::create($values + [
            'scan_run_id' => $run->id, 'product_id' => $product->id, 'province_code' => 'ON', 'observed_at' => now(),
            'source' => 'old_app', 'status' => 'ok', 'evaluation' => 'ok', 'price' => null, 'seller' => null,
        ]);
    }

    public function test_prices_and_third_party_sellers_come_from_the_latest_scan(): void
    {
        $a = Product::factory()->create(['asin' => 'B0MADEUP01']);
        $b = Product::factory()->create(['asin' => 'B0MADEUP02']);
        $c = Product::factory()->create(['asin' => 'B0MADEUP03']);
        $old = $this->scan('2026-11-27');
        $this->observation($old, $a, ['price' => 30.00, 'seller' => 'Another Seller']);
        $latest = $this->scan('2026-11-28');
        $this->observation($latest, $a, ['price' => 25.00, 'seller' => 'Amazon.ca']);
        $this->observation($latest, $b, ['price' => 27.00, 'seller' => 'Another Seller']);
        $this->observation($latest, $c, ['status' => 'fetch_failed', 'evaluation' => 'nodata']);

        $prices = $this->service()->latestPrices();
        $this->assertSame(['price' => 25.0, 'as_of' => '2026-11-28'], $prices['B0MADEUP01']);
        $this->assertArrayNotHasKey('B0MADEUP03', $prices);
        $this->assertSame(['B0MADEUP02'], $this->service()->thirdPartyAsins());

        $this->service()->detectEolCandidates();
        $this->assertTrue(MktEolCandidate::where('asin', 'B0MADEUP02')->where('detection_signal', 'not_sold_flag')->exists());
        $this->assertFalse(MktEolCandidate::where('asin', 'B0MADEUP01')->where('detection_signal', 'not_sold_flag')->exists());
    }

    public function test_sales_in_shows_the_retail_price_from_the_latest_scan(): void
    {
        $this->seedSalesInWithBulk();
        $this->observation($this->scan('2026-11-28'), Product::where('asin', 'B0MADEUP01')->firstOrFail(), ['price' => 25.50, 'seller' => 'Amazon.ca']);

        $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'sales_in']))
            ->assertOk()->assertSee('$25.50');
        $rows = $this->csvRows($this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.export'))->getContent());
        $this->assertSame('25.5', $rows[0]['Amazon Retail Price']);
    }

    public function test_watchlist_flags_below_cost_on_the_latest_scan_with_a_cost_change(): void
    {
        $a = Product::factory()->create(['asin' => 'B0MADEUP01', 'sku' => 'SKU-MADE-1']);
        $this->observation($this->scan('2026-11-28'), $a, ['price' => 9.00, 'seller' => 'Amazon.ca', 'evaluation' => 'belowcost']);
        ProductCostChange::create(['asin' => 'B0MADEUP01', 'old_cost' => 10, 'new_cost' => 11, 'effective_date' => '2026-12-01', 'is_active' => true]);

        $rows = $this->service()->costWatchlist();
        $this->assertTrue($rows[0]['overlap']);

        $this->actingAs($this->userWithAccess())->get(route('tools.marketplace-forecast.index', ['tab' => 'watchlist']))
            ->assertOk()->assertSee('Below cost with a cost increase logged: 1 product.')->assertSee('$10.00 → $11.00');
    }
}
