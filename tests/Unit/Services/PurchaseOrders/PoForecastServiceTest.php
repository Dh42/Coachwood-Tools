<?php

namespace Tests\Unit\Services\PurchaseOrders;

use App\Models\PoClassificationParams;
use App\Models\PoCoverageTarget;
use App\Models\PoForecastResult;
use App\Models\PoForecastRun;
use App\Models\PoLineClassification;
use App\Models\PoOverride;
use App\Models\PoVelocityModifier;
use App\Models\Product;
use App\Models\VcPoLine;
use App\Services\PurchaseOrders\PoForecastBlocked;
use App\Services\PurchaseOrders\PoForecastService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PoForecastFixtures;
use Tests\TestCase;

/** PoForecastService: the old app's tests first, then the batch 4 changes. Every value is invented. */
class PoForecastServiceTest extends TestCase
{
    use PoForecastFixtures;
    use RefreshDatabase;

    private const ASIN = 'B0MADEUP01';

    private function service(): PoForecastService
    {
        return app(PoForecastService::class);
    }

    // ---- Ported from the old app ----

    public function test_simulation_only_evaluates_the_trigger_on_the_replenishment_weekday(): void
    {
        // Steady velocity, no bulk buys, no holidays — the trigger check
        // can fire at most once per week over a 90-day horizon (~13 Mondays).
        $events = $this->service()->simulateAlgorithmicForecast(
            currentInventory: 100.0,
            weeklyVelocity: 200.0,
            coverageTargetWeeks: 2.0,
            bulkBuyEvents: [],
            today: Carbon::parse('2026-01-01'), // a Thursday
            horizonDays: 90,
            overstockSuppressionDays: 365,
            replenishmentWeekday: 'Monday',
            holidays: [],
            velocityModifiers: $this->service()->getActiveVelocityModifiers('NO-MODIFIERS'),
        );

        $this->assertNotEmpty($events);
        $this->assertLessThanOrEqual(13, count($events));
        foreach ($events as $event) {
            $this->assertSame('Monday', Carbon::parse($event['date'])->format('l'));
        }
    }

    public function test_a_velocity_modifier_of_minus_100_percent_predicts_no_orders_for_those_days_instead_of_crashing(): void
    {
        // Found issue 47: the old simulator divided by the modified velocity,
        // so a -100% modifier (a product paused) stopped the whole run.
        PoVelocityModifier::create(['asin' => 'B0PAUSED01', 'adjustment_pct' => -100, 'effective_from' => '2026-01-01', 'effective_to' => '2026-01-31', 'is_active' => true]);
        $run = fn (string $today) => $this->service()->simulateAlgorithmicForecast(
            currentInventory: 100.0, weeklyVelocity: 200.0, coverageTargetWeeks: 2.0, bulkBuyEvents: [],
            today: Carbon::parse($today), horizonDays: 60, overstockSuppressionDays: 365, replenishmentWeekday: 'Monday', holidays: [],
            velocityModifiers: $this->service()->getActiveVelocityModifiers('B0PAUSED01'),
        );

        $paused = $run('2026-01-01');
        $this->assertNotEmpty($paused, 'ordering resumes after the pause');
        $this->assertGreaterThanOrEqual('2026-02-01', $paused[0]['date'], 'no order while velocity is zero');

        // Paused only later in the horizon: no order on those days either.
        $later = $run('2025-12-15');
        $this->assertSame([], array_filter($later, fn ($e) => $e['date'] >= '2026-01-01' && $e['date'] <= '2026-01-31'));
    }

    public function test_simulation_returns_no_events_when_starting_coverage_exceeds_overstock_threshold(): void
    {
        $events = $this->service()->simulateAlgorithmicForecast(
            currentInventory: 100000.0,
            weeklyVelocity: 10.0,
            coverageTargetWeeks: 4.0,
            bulkBuyEvents: [],
            today: Carbon::parse('2026-01-01'),
            horizonDays: 90,
            overstockSuppressionDays: 90,
            replenishmentWeekday: 'Monday',
            holidays: [],
            velocityModifiers: $this->service()->getActiveVelocityModifiers('NO-MODIFIERS'),
        );

        $this->assertSame([], $events);
    }

    public function test_effective_velocity_last_created_modifier_wins_on_overlap(): void
    {
        PoVelocityModifier::create(['asin' => 'B1', 'adjustment_pct' => 10, 'effective_from' => '2026-01-01', 'effective_to' => '2026-12-31', 'is_active' => true]);
        PoVelocityModifier::create(['asin' => 'B1', 'adjustment_pct' => -20, 'effective_from' => '2026-01-01', 'effective_to' => '2026-12-31', 'is_active' => true]);

        $service = $this->service();
        $modifiers = $service->getActiveVelocityModifiers('B1');

        $this->assertEquals(80.0, $service->effectiveVelocity(100.0, $modifiers, '2026-06-15'));
    }

    public function test_get_algorithmic_events_excludes_a_po_overridden_away_from_algorithmic(): void
    {
        $params = $this->classificationParams();
        VcPoLine::create(['source' => 'seed_csv', 'po_number' => 'PO-1', 'asin' => 'B1', 'order_date' => '2026-01-05', 'requested_quantity' => 10, 'pulled_at' => now()]);
        PoLineClassification::create(['po_number' => 'PO-1', 'asin' => 'B1', 'parameter_version_id' => $params->id, 'line_classification' => 'algorithmic', 'computed_at' => now()]);

        $service = $this->service();

        $this->assertArrayHasKey('B1', $service->getAlgorithmicEventsByAsin($params->id));

        PoOverride::create(['po_number' => 'PO-1', 'override_type' => 'bulk_buy', 'changed_at' => now()]);

        $this->assertArrayNotHasKey('B1', $service->getAlgorithmicEventsByAsin($params->id));
    }

    public function test_get_algorithmic_events_includes_a_po_overridden_into_algorithmic(): void
    {
        $params = $this->classificationParams();
        VcPoLine::create(['source' => 'seed_csv', 'po_number' => 'PO-2', 'asin' => 'B2', 'order_date' => '2026-01-06', 'requested_quantity' => 10, 'pulled_at' => now()]);
        PoLineClassification::create(['po_number' => 'PO-2', 'asin' => 'B2', 'parameter_version_id' => $params->id, 'line_classification' => 'review_queue', 'computed_at' => now()]);

        $service = $this->service();

        $this->assertArrayNotHasKey('B2', $service->getAlgorithmicEventsByAsin($params->id));

        PoOverride::create(['po_number' => 'PO-2', 'override_type' => 'algorithmic', 'changed_at' => now()]);

        $this->assertArrayHasKey('B2', $service->getAlgorithmicEventsByAsin($params->id));
    }

    // ---- Batch 4: inputs from this app, compute and run ----

    /** 2026-03-10 is a Tuesday. A 13-day window (02-25 to 03-09), lag 3, inventory on 03-07. */
    private function today(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-03-10');
    }

    private function seedInputs(int $unitsPerDay = 10, int $inventory = 20, array $params = []): void
    {
        $this->travelTo('2026-03-10 12:00:00');
        $this->classificationParams();
        $this->forecastParams($params);
        $today = $this->today();
        $this->salesDays(self::ASIN, $today->subDays(13), $today->subDay(), $unitsPerDay);
        $this->salesCoverage($today->subDays(13), $today->subDays(4));
        $this->inventoryOn(self::ASIN, $today->subDays(3), $inventory);
    }

    public function test_current_velocity_runs_to_yesterday_and_divides_by_the_full_window(): void
    {
        $this->seedInputs();
        // The last three days aren't reported yet: none sold.
        $today = $this->today();
        $this->salesDays(self::ASIN, $today->subDays(3), $today->subDay(), 0);

        $row = $this->service()->compute('current', $today)->rows[self::ASIN];

        $this->assertEqualsWithDelta(100 / 13 * 7, $row['baseline_weekly_velocity'], 0.0001);
        $this->assertSame(20, $row['current_inventory_units']);
        $this->assertNull($row['open_po_units']);
        $this->assertNull($row['lead_time_days']);
    }

    public function test_corrected_velocity_stops_before_the_reporting_lag_and_divides_by_the_days_in_it(): void
    {
        $this->seedInputs();
        $today = $this->today();
        $this->salesDays(self::ASIN, $today->subDays(3), $today->subDay(), 0);

        $row = $this->service()->compute('corrected', $today)->rows[self::ASIN];

        // 02-25 to 03-06: ten days of 10 units.
        $this->assertEqualsWithDelta(70.0, $row['baseline_weekly_velocity'], 0.0001);
    }

    public function test_inventory_is_the_freshest_day_in_the_week_ending_three_days_ago(): void
    {
        $this->seedInputs();
        $today = $this->today();
        $this->inventoryOn(self::ASIN, $today->subDays(9), 999);
        $this->inventoryOn(self::ASIN, $today->subDays(2), 555); // inside the reporting lag: not used

        $this->assertSame(20, $this->service()->compute('current', $today)->rows[self::ASIN]['current_inventory_units']);
    }

    public function test_compute_writes_nothing_and_keeps_the_old_result_row_shape(): void
    {
        $this->seedInputs();

        $computation = $this->service()->compute('current', $this->today());

        $this->assertSame(0, PoForecastRun::count());
        $this->assertSame(0, PoForecastResult::count());
        $this->assertSame(0, PoCoverageTarget::count());
        $this->assertSame([
            'asin', 'baseline_weekly_velocity', 'current_inventory_units', 'open_po_units', 'lead_time_days',
            'coverage_weeks_used', 'coverage_source', 'algorithmic_events_json', 'bulk_buy_units_in_horizon',
            'total_units_low', 'total_units_mid', 'total_units_high', 'is_overstock_suppressed', 'fetch_error',
        ], array_keys($computation->rows[self::ASIN]));
        $this->assertSame(1, $computation->asinCount());
        $this->assertGreaterThan(0, $computation->rows[self::ASIN]['total_units_mid']);
    }

    public function test_a_missing_sales_day_blocks_the_run_with_only_a_count(): void
    {
        $this->seedInputs();
        $today = $this->today();
        $this->salesCoverage($today->subDays(8), $today->subDays(8), 'quarantined');
        $this->salesCoverage($today->subDays(6), $today->subDays(6), 'quarantined');

        try {
            $this->service()->run('current');
            $this->fail('The run was not blocked.');
        } catch (PoForecastBlocked $e) {
            $this->assertStringContainsString('2 day(s)', $e->getMessage());
            $this->assertStringNotContainsString('2026-', $e->getMessage());
        }

        $this->assertSame(0, PoForecastRun::count());
        $this->assertSame(0, PoForecastResult::count());
    }

    public function test_a_day_never_pulled_blocks_the_run_but_the_reporting_lag_does_not(): void
    {
        $this->seedInputs();
        // seedInputs covers the window only up to today − 4: the lag's three days are never checked.
        $this->assertNotEmpty($this->service()->compute('current', $this->today())->rows);

        DB::table('amazon_ingestion_coverage')->where('period_start', $this->today()->subDays(10)->toDateString())->delete();

        $this->expectException(PoForecastBlocked::class);
        $this->expectExceptionMessage('1 day(s)');
        $this->service()->compute('current', $this->today());
    }

    public function test_no_inventory_at_all_blocks_the_run(): void
    {
        $this->seedInputs();
        DB::table('amazon_asin_daily_facts')->update(['sellable_on_hand_units' => null, 'inventory_observed_at' => null]);

        $this->expectException(PoForecastBlocked::class);
        $this->expectExceptionMessage('no Amazon inventory');
        $this->service()->compute('current', $this->today());
    }

    public function test_every_active_product_gets_a_row(): void
    {
        $this->seedInputs();
        Product::factory()->create(['asin' => 'B0MADEUP09', 'active' => true]);
        Product::factory()->create(['asin' => 'B0MADEUP08', 'active' => false]);

        $rows = $this->service()->compute('current', $this->today())->rows;

        $this->assertSame('no sales velocity', $rows['B0MADEUP09']['fetch_error']);
        $this->assertSame(0, $rows['B0MADEUP09']['total_units_mid']);
        $this->assertArrayNotHasKey('B0MADEUP08', $rows);

        $run = $this->service()->run('current');
        $this->assertSame(1, $run->asin_count);
        $this->assertSame(2, $run->results()->count());
    }

    public function test_the_live_run_saves_the_coverage_inference_and_a_shadow_run_does_not(): void
    {
        $this->seedInputs(params: ['min_events_for_inference' => 2]);
        $classification = PoClassificationParams::first();
        foreach (['2026-02-02', '2026-02-09'] as $i => $date) {
            VcPoLine::create(['source' => 'api', 'po_number' => "POMADEUP{$i}", 'asin' => self::ASIN, 'order_date' => $date, 'requested_quantity' => 140, 'pulled_at' => now()]);
            PoLineClassification::create(['po_number' => "POMADEUP{$i}", 'asin' => self::ASIN, 'parameter_version_id' => $classification->id, 'line_classification' => 'algorithmic', 'computed_at' => now()]);
        }

        $computation = $this->service()->compute('current', $this->today());
        // 140 units per reorder at 70 a week: two weeks.
        $this->assertEquals(['inferred_weeks' => 2.0, 'inferred_from_events' => 2], $computation->inference[self::ASIN]);
        $this->assertSame('inferred', $computation->rows[self::ASIN]['coverage_source']);
        $this->assertSame(0, PoCoverageTarget::count());

        $shadow = $this->service()->run('corrected', shadow: true);
        $this->assertTrue($shadow->is_shadow);
        $this->assertSame('corrected', $shadow->simulator);
        $this->assertSame(0, PoCoverageTarget::count());

        $live = $this->service()->run('current');
        $this->assertFalse($live->is_shadow);
        $this->assertEquals(2.0, PoCoverageTarget::find(self::ASIN)->inferred_weeks);
        $this->assertIsArray($live->results()->first()->algorithmic_events_json);
    }

    // ---- The corrected simulator (spec 9.3 changes 1, 2 and 3) ----

    private function simulateCorrected(float $inventory, array $openPos = [], int $leadTime = 0, int $horizon = 28, int $overstock = 365, float $velocity = 70.0, float $target = 2.0): array
    {
        return $this->service()->simulateCorrectedForecast(
            currentInventory: $inventory,
            openPoArrivals: $openPos,
            weeklyVelocity: $velocity,
            coverageTargetWeeks: $target,
            bulkBuyEvents: [],
            today: CarbonImmutable::parse('2026-03-08'), // a Sunday: Mondays are days 1, 8, 15 and 22
            horizonDays: $horizon,
            overstockSuppressionDays: $overstock,
            leadTimeDays: $leadTime,
            replenishmentWeekday: 'Monday',
            holidays: [],
            velocityModifiers: collect(),
        );
    }

    public function test_corrected_counts_open_po_units_in_the_position(): void
    {
        // 140 on hand at 10 a day, two weeks' cover wanted: a top-up every Monday.
        $this->assertSame([
            ['date' => '2026-03-09', 'units' => 10], ['date' => '2026-03-16', 'units' => 70],
            ['date' => '2026-03-23', 'units' => 70], ['date' => '2026-03-30', 'units' => 70],
        ], $this->simulateCorrected(140));

        // Another 140 on order, arriving on the 9th: no order until the position falls below two weeks.
        $this->assertSame([
            ['date' => '2026-03-23', 'units' => 10], ['date' => '2026-03-30', 'units' => 70],
        ], $this->simulateCorrected(140, [['date' => '2026-03-09', 'units' => 140]]));

        // An open PO due before today is left out.
        $this->assertSame($this->simulateCorrected(140), $this->simulateCorrected(140, [['date' => '2026-03-07', 'units' => 140]]));
    }

    public function test_corrected_orders_join_the_position_at_once_and_reach_on_hand_after_the_lead_time(): void
    {
        // Ordered on the 9th, on hand on the 23rd. The order counts at once,
        // so the 16th doesn't order again; nothing sells until it arrives,
        // so the 23rd only tops up one day's sales.
        $this->assertSame([
            ['date' => '2026-03-09', 'units' => 140], ['date' => '2026-03-23', 'units' => 10], ['date' => '2026-03-30', 'units' => 70],
        ], $this->simulateCorrected(0, leadTime: 14));
    }

    public function test_corrected_checks_overstock_at_every_reorder_date(): void
    {
        // 1,000 units at 10 a day: 100 days of cover, over the 90-day threshold.
        $current = $this->service()->simulateAlgorithmicForecast(1000.0, 70.0, 4.0, [], CarbonImmutable::parse('2026-03-08'), 120, 90, 'Monday', [], collect());
        $corrected = $this->simulateCorrected(1000, horizon: 120, overstock: 90, target: 4.0);

        $this->assertSame([], $current, 'the current simulator suppresses the whole horizon');
        $this->assertNotEmpty($corrected);
        // The first order comes once cover has fallen below four weeks (28 days), about 73 days in.
        $this->assertGreaterThanOrEqual('2026-05-18', $corrected[0]['date']);

        // Still above the threshold on a reorder date: no order that day.
        $this->assertSame([], $this->simulateCorrected(1000, horizon: 7, overstock: 90, target: 20.0));
    }

    public function test_corrected_run_stores_open_po_units_and_lead_time(): void
    {
        $this->seedInputs(inventory: 20, params: ['default_lead_time_days' => 21, 'open_po_arrival_days' => 35]);
        $today = $this->today();
        Product::factory()->create(['asin' => 'B0MADEUP02', 'active' => true]);
        $this->salesDays('B0MADEUP02', $today->subDays(13), $today->subDay(), 5);
        $this->inventoryOn('B0MADEUP02', $today->subDays(3), 30);
        $this->leadTimeOn(self::ASIN, $today->subDays(5), 9.6);
        // Arrives 03-11 (window end + 35): counted. Arrived 03-05: left out.
        $this->openPo(self::ASIN, $today->subDays(34), 40, 'POMADEUP1');
        $this->openPo(self::ASIN, $today->subDays(40), 500, 'POMADEUP2');

        $run = $this->service()->run('corrected', shadow: true);
        $rows = $run->results()->get()->keyBy('asin');

        $this->assertSame(40, $rows[self::ASIN]->open_po_units);
        $this->assertSame(10, $rows[self::ASIN]->lead_time_days);
        $this->assertSame(0, $rows['B0MADEUP02']->open_po_units);
        $this->assertSame(21, $rows['B0MADEUP02']->lead_time_days);

        $current = $this->service()->compute('current', $today)->rows[self::ASIN];
        $this->assertLessThan($current['total_units_mid'], $rows[self::ASIN]->total_units_mid, 'stock on order means fewer units ordered');
    }
}
