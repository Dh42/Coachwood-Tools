<?php

namespace Tests\Feature\Forecast;

use App\Forecast\Engine\Backtester;
use App\Forecast\Engine\DemandEngine;
use App\Forecast\Engine\Gates;
use App\Forecast\Engine\PoScorer;
use App\Forecast\Engine\SupplyExport;
use App\Models\DemandEvent;
use App\Models\ForecastBacktest;
use App\Models\ForecastParams;
use App\Models\ForecastRun;
use App\Models\MktNewProductRamp;
use App\Models\PoBulkBuyScenario;
use App\Models\PoForecastResult;
use App\Models\PoForecastRun;
use App\Models\PoLineClassification;
use App\Models\VcPoLine;
use App\Services\PurchaseOrders\PoForecastService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ForecastEngineFixtures;
use Tests\TestCase;

/** forecast:backtest, the gates, forecast:run, the supply export and the event sync (spec 9.1, 9.5-9.7). Every value is invented. */
class ForecastEngineRunTest extends TestCase
{
    use ForecastEngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 12:00:00');
    }

    public function test_the_backtest_scores_each_model_against_flat90_on_the_same_pairs(): void
    {
        // 70 weeks: 10 a week, then 20 a week for the last 18. A model that follows the level does better than 90 days flat.
        $this->product('B0MADEUP01');
        $this->weeklySales('B0MADEUP01', array_merge(array_fill(0, 52, 10), array_fill(0, 18, 20)));
        // Amazon's forecast only from 6 weeks ago: scored from there only.
        $this->amazonForecast('B0MADEUP01', $this->sunday(6), 20, 30);

        $bt = app(Backtester::class)->run(CarbonImmutable::parse('2026-11-30'));

        $this->assertSame('ok', $bt->status);
        $this->assertSame('retrospective reconstruction', $bt->label);
        $this->assertGreaterThan(0, $bt->origin_count);
        $scores = DB::table('forecast_backtest_scores')->where('backtest_id', $bt->id)->where('scope', 'portfolio')->get()->groupBy('model_key');
        $this->assertEqualsCanonicalizing(DemandEngine::MODELS, $scores->keys()->all());
        $flat4 = $scores['flat90']->firstWhere('horizon_weeks', 4);
        $this->assertEqualsWithDelta((float) $flat4->wape, (float) $flat4->benchmark_wape, 0.000001, 'flat90 is its own benchmark');
        $amazon4 = $scores['amazon_mean']->firstWhere('horizon_weeks', 4);
        $this->assertLessThan($flat4->pairs, $amazon4->pairs, 'Amazon scored only from its first generation');
        $this->assertEqualsWithDelta(0.0, (float) $amazon4->wape, 0.000001);
        $this->assertNotNull($bt->damped_alpha);
        $this->assertContains($bt->damped_alpha, ForecastParams::current()->dampedAlphas());
    }

    public function test_the_gates_pass_only_when_every_row_passes(): void
    {
        $p = ForecastParams::current();
        $bt = ForecastBacktest::create(['params_id' => $p->id, 'status' => 'ok', 'context_json' => ['major_families' => []], 'created_at' => now()]);
        foreach ([4, 8, 13, 17] as $H) {
            foreach (['portfolio', 'top80'] as $scope) {
                DB::table('forecast_backtest_scores')->insert(['backtest_id' => $bt->id, 'model_key' => 'e13', 'horizon_weeks' => $H, 'scope' => $scope, 'pairs' => 10,
                    'actual_units' => 100, 'wape' => 0.20, 'bias' => 0.01, 'under_error' => 0.1, 'benchmark_wape' => 0.25, 'benchmark_bias' => 0.05, 'benchmark_under_error' => 0.15]);
            }
        }
        $gates = app(Gates::class);

        $result = $gates->demand('e13', $bt, $p);
        $byKey = collect($result['gates'])->keyBy('key');
        $this->assertTrue($byKey['overall']['pass'], '20% lower');
        $this->assertTrue($byKey['lead_time']['pass']);
        $this->assertTrue($byKey['no_harm']['pass']);
        $this->assertTrue($byKey['bias']['pass']);
        $this->assertTrue($byKey['big_sellers']['pass']);
        $this->assertFalse($byKey['stability']['pass'], 'no weekly runs yet');
        $this->assertFalse($result['passes']);

        foreach ([3, 2, 1, 0] as $k) {
            ForecastRun::create(['model_key' => 'e13', 'origin_date' => $this->sunday($k)->addDays(6), 'params_id' => $p->id, 'status' => 'ok',
                'model_settings_json' => ['model' => 'e13'], 'source_versions_json' => ['sales_to' => 'x'], 'created_at' => now()]);
        }
        $this->assertTrue($gates->demand('e13', $bt, $p)['passes']);

        DB::table('forecast_backtest_scores')->where('horizon_weeks', 8)->where('scope', 'portfolio')->update(['wape' => 0.30]);
        $result = collect($gates->demand('e13', $bt, $p)['gates'])->keyBy('key');
        $this->assertFalse($result['no_harm']['pass'], '8 weeks is 20% worse');
        $this->assertFalse($gates->demand('flat90', $bt, $p)['applicable']);
    }

    public function test_the_weekly_run_writes_a_run_per_model_with_a_row_for_every_active_asin(): void
    {
        $this->product('B0MADEUP01');
        $this->product('B0MADEUP02');
        $this->product('B0MADEUP03');
        $this->weeklySales('B0MADEUP01', array_fill(0, 20, 10));
        MktNewProductRamp::create(['asin' => 'B0MADEUP02', 'launch_month' => '2026-11-01', 'initial_monthly_units' => 300, 'ramp_period_months' => 3, 'is_active' => true]);

        $this->assertSame(0, Artisan::call('forecast:run'));

        $runs = ForecastRun::orderBy('id')->get();
        $this->assertSame(DemandEngine::MODELS, $runs->pluck('model_key')->all());
        $this->assertSame(['flat90'], $runs->where('is_live', true)->pluck('model_key')->values()->all());
        $this->assertSame('2026-11-21', $runs->first()->origin_date->toDateString());
        $b13 = $runs->firstWhere('model_key', 'b13');
        $statuses = DB::table('forecast_result_asins')->where('run_id', $b13->id)->pluck('status', 'asin')->all();
        $this->assertSame(['B0MADEUP01' => 'low_confidence', 'B0MADEUP02' => 'ramp', 'B0MADEUP03' => 'insufficient_history'], $statuses);
        $this->assertSame(26, DB::table('forecast_result_weeks')->where('run_id', $b13->id)->where('asin', 'B0MADEUP01')->count());
        $this->assertSame('2026-11-22', (string) DB::table('forecast_result_weeks')->where('run_id', $b13->id)->min('week_start'));
        $this->assertGreaterThan(0, DB::table('forecast_result_weeks')->where('run_id', $b13->id)->where('asin', 'B0MADEUP02')->count());
        $this->assertSame('no_amazon_forecast', DB::table('forecast_result_asins')->where('run_id', $runs->firstWhere('model_key', 'amazon_mean')->id)->where('asin', 'B0MADEUP01')->value('status'));

        $this->artisan('forecast:run')->expectsOutputToContain('already run')->assertSuccessful();
        $this->assertSame(7, ForecastRun::count());
    }

    public function test_a_week_not_complete_saves_no_numbers_and_fails(): void
    {
        $this->product('B0MADEUP01');
        $this->weeklySales('B0MADEUP01', array_fill(0, 20, 10));
        DB::table('amazon_ingestion_coverage')->where('period_start', '2026-11-20')->update(['status' => 'missing', 'published_at' => null]);

        $this->artisan('forecast:run')->expectsOutputToContain('not complete')->assertFailed();

        $this->assertSame(7, ForecastRun::where('status', 'source_incomplete')->count());
        $this->assertSame(0, DB::table('forecast_result_weeks')->count());
    }

    public function test_the_corrected_po_simulator_reads_the_live_demand_model_and_rounds_to_the_case_pack(): void
    {
        $this->product('B0MADEUP01');
        $p = ForecastParams::current()->revise(['live_model_key' => 'b13'], 'test', null);
        $run = ForecastRun::create(['model_key' => 'b13', 'origin_date' => '2026-11-21', 'is_live' => true, 'params_id' => $p->id, 'status' => 'ok', 'created_at' => now()]);
        for ($k = 0; $k < 10; $k++) {
            DB::table('forecast_result_weeks')->insert(['run_id' => $run->id, 'asin' => 'B0MADEUP01', 'week_start' => CarbonImmutable::parse('2026-11-29')->addWeeks($k)->toDateString(), 'mean_units' => 70]);
        }
        DB::table('product_case_pack_history')->insert(['asin' => 'B0MADEUP01', 'case_pack' => 12, 'effective_from' => '2026-01-01']);
        $service = app(PoForecastService::class);

        $demand = $service->liveDemand();
        $this->assertSame(70.0, $demand['B0MADEUP01']['2026-11-29']);

        $events = $service->simulateCorrectedForecast(0, [], 7.0, 2.0, [], Carbon::parse('2026-11-30'), 14, 365, 0, 'Monday', [], collect(), $demand['B0MADEUP01'], 12);
        $this->assertNotEmpty($events);
        $this->assertSame(144, $events[0]['units'], '2 weeks of 70 a week (not the flat 7), less what was sold, rounded up to cases of 12');
    }

    public function test_the_supply_export_states_its_model_and_gives_mean_low_and_high_by_month(): void
    {
        $this->product('B0MADEUP01');
        $params = $this->forecastParams(['horizon_days' => 90, 'range_width_pct' => 25]);
        $run = PoForecastRun::create(['parameter_version_id' => $params->id, 'run_at' => '2026-11-30 11:30:00', 'asin_count' => 1, 'simulator' => 'current', 'is_shadow' => false]);
        PoForecastResult::create(['run_id' => $run->id, 'asin' => 'B0MADEUP01', 'baseline_weekly_velocity' => 10, 'current_inventory_units' => 5, 'coverage_weeks_used' => 4, 'coverage_source' => 'default',
            'algorithmic_events_json' => [['date' => '2026-12-07', 'units' => 40], ['date' => '2027-01-04', 'units' => 40]],
            'bulk_buy_units_in_horizon' => 0, 'total_units_low' => 60, 'total_units_mid' => 80, 'total_units_high' => 100, 'is_overstock_suppressed' => false]);
        PoBulkBuyScenario::create(['asin' => 'B0MADEUP01', 'expected_date' => '2026-12-20', 'expected_units' => 100, 'is_active' => true]);

        $export = app(SupplyExport::class)->build();
        $table = app(SupplyExport::class)->table($export);

        $this->assertStringContainsString('current simulator, demand from Trailing 90 days (current)', $table[0][0]);
        $this->assertStringContainsString('Run #'.$run->id.' of 2026-11-30', $table[0][0]);
        $this->assertGreaterThanOrEqual(7, count($export['months']), 'at least 26 weeks');
        $this->assertSame(['ASIN', 'SKU', 'Title', '2026-11 mean'], array_slice($table[1], 0, 4));
        $this->assertSame([140.0, 130.0, 150.0], $export['rows'][0]['months']['2026-12'], '40 predicted (30 to 50) plus 100 bulk');
        $this->assertStringStartsWith('PK', app(SupplyExport::class)->xlsx($export));
    }

    public function test_the_event_sync_reads_price_events_badges_and_deal_funding_and_leaves_manual_events_alone(): void
    {
        $product = $this->product('B0MADEUP01');
        $paramsId = DB::table('price_event_params')->value('id');
        $priceEventId = DB::table('price_events')->insertGetId(['product_id' => $product->id, 'province_scope' => 'ALL', 'last_old_observed_at' => '2026-11-01 10:00', 'first_new_observed_at' => '2026-11-02 10:00',
            'deepest_observed_at' => '2026-11-02 10:00', 'last_observed_at' => '2026-11-09 10:00', 'ended_at' => '2026-11-09 10:00', 'old_price' => 40, 'median_30d' => 40, 'new_price' => 34,
            'current_price' => 40, 'depth_pct' => 15, 'vs_30d_median_pct' => -15, 'opened_by' => 'previous', 'alert' => true, 'status' => 'closed', 'algorithm_version' => 'v1',
            'params_id' => $paramsId, 'created_at' => now(), 'updated_at' => now()]);
        $scan = DB::table('scan_runs')->insertGetId(['run_date' => '2026-11-16']);
        foreach (['2026-11-16 08:00', '2026-11-17 08:00', '2026-11-18 08:00'] as $i => $at) {
            DB::table('price_observations')->insert(['scan_run_id' => $scan, 'product_id' => $product->id, 'province_code' => 'ON', 'observed_at' => $at, 'status' => 'ok', 'evaluation' => 'ok',
                'price' => 40, 'coupon_text' => $i < 2 ? 'Save 10%' : null]);
        }
        $askId = DB::table('deal_funding_asks')->insertGetId(['asin' => 'B0MADEUP01', 'event_name' => 'Prime Big Deal Days', 'event_date' => '2027-07-08', 'deal_price' => 30, 'funding_per_unit' => 3,
            'cost_at_time' => 20, 'created_at' => now(), 'updated_at' => now()]);
        DemandEvent::create(['asin' => 'B0MADEUP01', 'event_type' => 'other', 'start_date' => '2027-01-10', 'end_date' => '2027-01-16', 'source' => 'manual', 'note' => 'Made-up launch']);

        $this->artisan('forecast:sync-demand-events')->assertSuccessful();

        $events = DemandEvent::orderBy('id')->get()->keyBy('source_ref');
        $this->assertSame(15.0, $events['price_event:'.$priceEventId]->depth_pct);
        $this->assertSame('2026-11-09', $events['price_event:'.$priceEventId]->end_date->toDateString());
        $this->assertSame('coupon', $events['badge:coupon:'.$product->id.':2026-11-15']->event_type);
        $this->assertSame('prime_day', $events['deal_funding:'.$askId]->event_type);
        $this->assertSame(4, DemandEvent::count());

        DB::table('deal_funding_asks')->delete();
        $this->artisan('forecast:sync-demand-events')->assertSuccessful();
        $this->assertEqualsCanonicalizing(['price_monitor', 'price_monitor', 'manual'], DemandEvent::pluck('source')->all(), 'the removed ask\'s event goes; the manual one stays');
    }

    public function test_the_po_scorer_checks_each_simulators_runs_against_the_reorders_amazon_placed(): void
    {
        $classification = $this->classificationParams();
        $params = $this->forecastParams();
        foreach (['current' => [['date' => '2026-09-14', 'units' => 100]], 'corrected' => [['date' => '2026-09-21', 'units' => 50]]] as $sim => $events) {
            $run = PoForecastRun::create(['parameter_version_id' => $params->id, 'run_at' => '2026-09-07 11:30:00', 'asin_count' => 1, 'simulator' => $sim, 'is_shadow' => $sim === 'corrected']);
            PoForecastResult::create(['run_id' => $run->id, 'asin' => 'B0MADEUP01', 'baseline_weekly_velocity' => 10, 'algorithmic_events_json' => $events,
                'bulk_buy_units_in_horizon' => 0, 'total_units_low' => 0, 'total_units_mid' => 0, 'total_units_high' => 0, 'is_overstock_suppressed' => false]);
        }
        VcPoLine::create(['source' => 'seed_csv', 'po_number' => 'PO-1', 'asin' => 'B0MADEUP01', 'order_date' => '2026-09-15', 'requested_quantity' => 100, 'pulled_at' => now()]);
        PoLineClassification::create(['po_number' => 'PO-1', 'asin' => 'B0MADEUP01', 'parameter_version_id' => $classification->id, 'line_classification' => 'algorithmic', 'computed_at' => now()]);

        $rows = collect(app(PoScorer::class)->score(CarbonImmutable::parse('2026-11-30')))->groupBy('simulator')->map(fn ($r) => $r->keyBy('horizon_weeks'));

        $this->assertSame(0.0, (float) $rows['current'][4]['unit_wape']);
        $this->assertSame(1.0, (float) $rows['current'][4]['timing_hit_share']);
        $this->assertSame(0.5, (float) $rows['corrected@paired'][4]['unit_wape']);
        $this->assertSame(0.0, (float) $rows['current@paired'][4]['unit_wape']);
        $this->assertArrayHasKey('naive', $rows->all());
        $this->assertFalse(app(Gates::class)->po(null, ForecastParams::current())['pass'] ?? false);
    }
}
