<?php

namespace Tests\Feature\Legacy;

use App\Cutover\Cutover;
use App\Legacy\ForecastImporter;
use App\Legacy\PlatformImporter;
use App\Models\Product;
use App\Models\ScheduledTask;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\PoForecastFixtures;
use Tests\TestCase;

/**
 * `legacy:import-forecast` (Phase 3, batch 4) against a made-up old
 * database. Every value is invented.
 */
class ImportForecastTest extends TestCase
{
    use PoForecastFixtures, RefreshDatabase;

    /** Old-app columns this app doesn't keep (B.1: nothing read them). */
    private const DEAD_MKT_PARAMS = ['blend_weight_30d_pct', 'blend_weight_90d_pct', 'blend_weight_365d_pct', 'instock_censor_floor_pct', 'forecast_band_width_pct'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-29 12:00:00');
        $schema = Schema::connection('legacy');
        foreach (array_merge(array_keys(ForecastImporter::TABLES), ['po_coverage_targets', 'product_cost_changes']) as $table) {
            $schema->dropIfExists($table);
        }
        foreach (ForecastImporter::TABLES as $table => $columns) {
            $schema->create($table, function (Blueprint $t) use ($table, $columns) {
                foreach ($columns as $c) {
                    $c === 'id' ? $t->id() : $t->text($c)->nullable();
                }
                if ($table === 'mkt_forecast_params') {
                    foreach (self::DEAD_MKT_PARAMS as $c) {
                        $t->decimal($c, 5, 2)->default(40);
                    }
                }
            });
        }
        $schema->create('po_coverage_targets', function (Blueprint $t) {
            $t->string('asin')->primary();
            foreach (array_slice(ForecastImporter::COVERAGE_TARGETS, 1) as $c) {
                $t->text($c)->nullable();
            }
        });
        $schema->create('product_cost_changes', function (Blueprint $t) {
            $t->id();
            foreach (['asin', 'old_cost', 'new_cost', 'effective_date', 'expected_demand_impact', 'is_active', 'created_by', 'created_at'] as $c) {
                $t->text($c)->nullable();
            }
        });

        $product = Product::create(['asin' => 'B0MADEUP01', 'sku' => 'SKU-MADEUP-1', 'title' => 'Made-up product', 'type' => 'DRINK_FLAVORED', 'active' => true]);

        $old = DB::connection('legacy');
        $old->table('po_forecast_params')->insert(['id' => 3, 'horizon_days' => 90, 'overstock_suppression_days' => 90, 'velocity_window_days' => 90, 'range_width_pct' => 25,
            'default_coverage_weeks' => 4, 'min_events_for_inference' => 5, 'effective_from' => '2026-09-01 00:00:00', 'created_at' => '2026-09-01 00:00:00']);
        $old->table('po_forecast_runs')->insert(['id' => 7, 'parameter_version_id' => 3, 'run_at' => '2026-11-23 06:30:00', 'asin_count' => 1]);
        $old->table('po_forecast_results')->insert(['id' => 11, 'run_id' => 7, 'asin' => 'B0MADEUP01', 'baseline_weekly_velocity' => 14, 'current_inventory_units' => 40,
            'coverage_weeks_used' => 4, 'coverage_source' => 'default', 'algorithmic_events_json' => '[{"date":"2026-11-30","units":20}]', 'bulk_buy_units_in_horizon' => 0,
            'total_units_low' => 15, 'total_units_mid' => 20, 'total_units_high' => 25, 'is_overstock_suppressed' => 0]);
        $old->table('po_bulk_buy_scenarios')->insert(['id' => 2, 'asin' => 'B0MADEUP01', 'expected_date' => '2026-12-15', 'expected_units' => 100, 'is_active' => 1, 'created_at' => '2026-11-01 00:00:00']);
        $old->table('mkt_forecast_params')->insert(['id' => 1, 'effective_from' => '2026-09-01 00:00:00', 'owner' => 'Marketplace', 'overstock_suppression_days' => 90, 'eol_no_po_weeks_threshold' => 26, 'is_confirmed' => 1]);
        $old->table('mkt_forecast_adjustments')->insert(['id' => 4, 'asin' => 'B0MADEUP01', 'layer' => 'sales_in', 'period_start' => '2026-12-01', 'period_end' => '2026-12-31',
            'adjustment_type' => 'pct', 'adjustment_value' => 10, 'reason_code' => 'promo', 'is_active' => 1, 'created_at' => '2026-11-01 00:00:00']);
        $old->table('stock_cin7_params')->insert(['id' => 1, 'min_days_to_expiry' => 120, 'effective_from' => '2026-09-01 00:00:00']);
        $old->table('stock_forecast')->insert(['id' => 9, 'product_id' => $product->id, 'run_date' => '2026-11-28', 'asin' => 'B0MADEUP01', 'sku' => 'SKU-MADEUP-1',
            'avg_daily_sales' => 1.5, 'current_inventory_units' => 40, 'risk_status' => 'ok', 'created_at' => '2026-11-28 05:00:00']);
        $old->table('po_coverage_targets')->insert(['asin' => 'B0MADEUP01', 'inferred_weeks' => 3.5, 'inferred_from_events' => 6, 'computed_at' => '2026-11-23 06:30:00']);
        $old->table('product_cost_changes')->insert(['id' => 5, 'asin' => 'B0MADEUP01', 'new_cost' => 10, 'effective_date' => '2026-12-01', 'is_active' => 1, 'created_at' => '2026-11-01 00:00:00']);
    }

    public function test_it_copies_the_forecast_tables_with_their_ids(): void
    {
        $this->artisan('legacy:import-forecast')->assertSuccessful();

        $this->assertSame(20, (int) DB::table('po_forecast_results')->where('id', 11)->value('total_units_mid'));
        $run = DB::table('po_forecast_runs')->where('id', 7)->sole();
        $this->assertSame(['current', 0], [$run->simulator, (int) $run->is_shadow], 'old runs are the current simulator, live');
        $this->assertSame(100, (int) DB::table('po_bulk_buy_scenarios')->where('id', 2)->value('expected_units'));
        $this->assertSame('promo', DB::table('mkt_forecast_adjustments')->where('id', 4)->value('reason_code'));
        $this->assertSame('ok', DB::table('stock_forecast')->where('id', 9)->value('risk_status'));
        $this->assertSame(3.5, (float) DB::table('po_coverage_targets')->where('asin', 'B0MADEUP01')->value('inferred_weeks'));
        $this->assertSame(1, DB::table('mkt_forecast_params')->count());

        // A second run changes nothing; a target the old app dropped goes.
        DB::connection('legacy')->table('po_coverage_targets')->delete();
        $this->artisan('legacy:import-forecast')->assertSuccessful();
        $this->assertSame(0, DB::table('po_coverage_targets')->count());
        $this->assertSame(1, DB::table('po_forecast_results')->count());
    }

    public function test_the_imports_stop_after_the_move_and_the_runs_stay_off_until_then(): void
    {
        $this->artisan('legacy:import-forecast', ['--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, DB::table('po_forecast_runs')->count());

        foreach (['po:forecast-run', 'stock-forecast:run'] as $task) {
            $this->assertFalse((bool) ScheduledTask::where('command', $task)->sole()->enabled);
            $this->assertContains($task, PlatformImporter::DISABLED_UNTIL_CUTOVER);
            $this->assertSame('forecast', Cutover::groupForTask($task));
        }
        $this->assertSame('30 11 * * 1', PlatformImporter::SHIFTED_UNTIL_CUTOVER['po:forecast-run'], 'weekly as in the old app, after this app\'s pulls');

        Cutover::markMoved('forecast');
        $this->artisan('legacy:import-forecast')->assertFailed();
        $this->artisan('legacy:import-cost-changes')->assertFailed();
        $this->assertSame(0, DB::table('po_forecast_runs')->count());
        $this->assertSame(0, DB::table('product_cost_changes')->count(), 'cost changes are edited only here after the move');
    }

    public function test_the_compare_recomputes_po_forecasting_for_the_old_runs_day(): void
    {
        // The old run of 2026-11-23: 2 units a day for the 90 days to the day
        // before (14 a week), and 40 on hand three days before.
        $day = CarbonImmutable::parse('2026-11-23');
        $this->classificationParams();
        $this->salesDays('B0MADEUP01', $day->subDays(90), $day->subDay(), 2);
        $this->salesCoverage($day->subDays(90), $day->subDay());
        $this->inventoryOn('B0MADEUP01', $day->subDays(3), 40);
        DB::connection('legacy')->table('stock_forecast')->delete();
        // A later old run whose inventory pull had failed: every ASIN "no inventory data", nothing forecast.
        DB::connection('legacy')->table('po_forecast_runs')->insert(['id' => 8, 'parameter_version_id' => 3, 'run_at' => '2026-11-30 06:30:00', 'asin_count' => 0]);
        DB::connection('legacy')->table('po_forecast_results')->insert(['id' => 12, 'run_id' => 8, 'asin' => 'B0MADEUP01', 'fetch_error' => 'no inventory data', 'bulk_buy_units_in_horizon' => 0, 'is_overstock_suppressed' => 0]);
        $this->artisan('legacy:import-forecast')->assertSuccessful();

        $this->assertSame(0, Artisan::call('compare:forecast'));
        $output = Artisan::output();
        $this->assertStringContainsString('run of 2026-11-23, 1 ASINs in both; weekly velocity matching the old app: this app (to yesterday, each day once) 1', $output);
        $this->assertStringContainsString('1 later old run(s) forecast no ASIN', $output);
        $this->assertStringContainsString('Everything matches.', $output);

        // Inventory that differs is a difference, named by count only.
        DB::table('amazon_asin_daily_facts')->where('fact_date', $day->subDays(3)->toDateString())->update(['sellable_on_hand_units' => 41]);
        $this->artisan('compare:forecast')->expectsOutputToContain('inventory matching the old app: this app 0')
            ->doesntExpectOutputToContain('B0MADEUP01')->assertFailed();
    }

    public function test_the_po_compare_finds_the_chunks_the_old_run_received_and_its_empty_inventory_as_zero(): void
    {
        // Found issue 49. The old run of 2026-11-23 pulled 2 units a day in seven
        // 13-day chunks, edges counted twice, and its last chunk (11-11 to 11-23)
        // was lost: (158 + 10) / 90 * 7 = 13.07 a week. Amazon sent the ASIN's
        // inventory row with no on-hand figure, which the old app read as 0.
        $day = CarbonImmutable::parse('2026-11-23');
        $this->classificationParams();
        Product::create(['asin' => 'B0MADEUP02', 'sku' => 'SKU-MADEUP-2', 'title' => 'Another made-up product', 'type' => 'DRINK_FLAVORED', 'active' => true]);
        $this->salesDays('B0MADEUP01', $day->subDays(90), $day->subDay(), 2);
        $this->salesCoverage($day->subDays(90), $day->subDay());
        $this->leadTimeOn('B0MADEUP01', $day->subDays(3), 20);
        $this->inventoryOn('B0MADEUP02', $day->subDays(3), 10);
        DB::connection('legacy')->table('stock_forecast')->delete();
        DB::connection('legacy')->table('po_forecast_results')->update(['baseline_weekly_velocity' => 13.07, 'current_inventory_units' => 0]);
        $this->artisan('legacy:import-forecast')->assertSuccessful();

        $this->assertSame(0, Artisan::call('compare:forecast'));
        $output = Artisan::output();
        $this->assertStringContainsString('this app (to yesterday, each day once) 0, old, every chunk, edges twice 0, old, best fit (chunk 2026-11-11 to 2026-11-23 lost, last 0 day(s) unreported) 1', $output);
        $this->assertStringContainsString('inventory matching the old app: this app 0, old, an empty figure as 0 1', $output);
        $this->assertStringContainsString('errors differing: old none, here no inventory data 1', $output);
        $this->assertStringContainsString('Everything matches.', $output);
    }

    public function test_a_recompute_with_missing_data_fails_the_compare(): void
    {
        $this->classificationParams();
        $this->artisan('legacy:import-forecast')->assertSuccessful();

        $this->artisan('compare:forecast')->doesntExpectOutputToContain('Everything matches.')
            ->doesntExpectOutputToContain('B0MADEUP01')->assertFailed();
    }

    public function test_the_stock_compare_says_which_reading_of_the_old_sales_window_the_old_figures_match(): void
    {
        // The old run of 2026-11-28 (setUp). 3 units a day from 33 to 3 days
        // before: this app's window gives 3.0 a day; the old 13-day chunks,
        // if their end days were counted twice, gave 99 / 30 = 3.3.
        $day = CarbonImmutable::parse('2026-11-28');
        $this->classificationParams();
        DB::connection('legacy')->table('po_forecast_runs')->delete();
        DB::connection('legacy')->table('po_forecast_results')->delete();
        DB::connection('legacy')->table('stock_forecast')->update(['avg_daily_sales' => 3.3]);
        $this->salesDays('B0MADEUP01', $day->subDays(33), $day->subDays(3), 3);
        $this->salesCoverage($day->subDays(33), $day->subDays(3));
        $this->inventoryOn('B0MADEUP01', $day->subDays(3), 40);
        DB::table('amazon_ingestion_coverage')->insert(['request_id' => $this->forecastRequestId(), 'metric_family' => 'open_purchase_orders',
            'period_start' => '2026-11-29', 'period_end' => '2026-11-29', 'expected_grain' => 'SNAPSHOT', 'status' => 'complete', 'published_at' => now()->subHour()]);
        $this->artisan('legacy:import-forecast')->assertSuccessful();

        $this->assertSame(0, Artisan::call('compare:forecast'));
        $output = Artisan::output();
        $this->assertStringContainsString('average daily sales matching the old app: this app (30 days to 3 days ago) 0, old, end day left out 0, old, chunk edges counted twice 1', $output);
        $this->assertStringContainsString('; with the old averages: risk ', $output);
        $this->assertStringContainsString('Everything matches.', $output);
    }
}
