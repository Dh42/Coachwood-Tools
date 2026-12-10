<?php

namespace Tests\Feature\Forecast;

use App\Forecast\Engine\StockRisk;
use App\Models\ForecastParams;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\Tool;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Stock risk (spec 9.4) on the Forecast Accuracy Lab. Every value is made
 * up. StockVerdictTest covers it as Stock Forecast's saved verdict.
 *
 * Today is Saturday 2026-12-05. Inventory is reported for Dec 2 (today − 3).
 * The live model's run has origin Nov 28, so its weeks start Sunday Nov 29,
 * each forecasting 70 units (10 a day).
 */
class StockRiskTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'B0MADEUP01';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-05 12:00:00');
        foreach ([self::A, 'B0MADEUP02', 'B0MADEUP03'] as $asin) {
            Product::create(['asin' => $asin, 'sku' => $asin.'-SKU', 'title' => 'Made-up '.$asin, 'type' => 'DRINK_FLAVORED', 'active' => true]);
        }
    }

    private function forecastRun(array $weeklyByAsin, array $statuses = []): ForecastRun
    {
        $run = ForecastRun::create(['model_key' => ForecastParams::current()->live_model_key, 'origin_date' => '2026-11-28', 'is_live' => true,
            'params_id' => ForecastParams::current()->id, 'status' => 'ok', 'asin_count' => 3, 'created_at' => now()]);
        foreach ($weeklyByAsin as $asin => $mean) {
            DB::table('forecast_result_asins')->insert(['run_id' => $run->id, 'asin' => $asin, 'status' => 'ok']);
            foreach (range(0, 12) as $w) {
                DB::table('forecast_result_weeks')->insert(['run_id' => $run->id, 'asin' => $asin,
                    'week_start' => CarbonImmutable::parse('2026-11-29')->addWeeks($w)->toDateString(), 'mean_units' => $mean]);
            }
        }
        foreach ($statuses as $asin => $status) {
            DB::table('forecast_result_asins')->insert(['run_id' => $run->id, 'asin' => $asin, 'status' => $status]);
        }

        return $run;
    }

    private function onHand(string $asin, int $units, string $date = '2026-12-02'): void
    {
        DB::table('amazon_asin_daily_facts')->insert(['marketplace_id' => 'A2EUQ1WTGCTBG2', 'vendor_code' => 'ALL', 'asin' => $asin, 'fact_date' => $date,
            'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING', 'sellable_on_hand_units' => $units, 'inventory_quality' => 'complete', 'inventory_observed_at' => now()]);
    }

    private function po(string $asin, string $status, string $windowEnd, int $units): void
    {
        DB::table('amazon_open_po_lines')->insert(['po_number' => 'MADEUP'.uniqid(), 'asin' => $asin, 'status' => $status, 'window_end' => $windowEnd,
            'requested_quantity' => $units, 'pulled_at' => now()->subHour()]);
    }

    private function row(string $asin): object
    {
        return collect(app(StockRisk::class)->build()['rows'])->firstWhere('asin', $asin);
    }

    public function test_it_walks_on_hand_forward_on_the_forecast_crediting_only_confirmed_pos_that_havent_passed(): void
    {
        $this->forecastRun([self::A => 70, 'B0MADEUP02' => 70], ['B0MADEUP03' => 'insufficient_history']);
        $this->onHand(self::A, 100);
        $this->onHand('B0MADEUP03', 50);
        $this->po(self::A, 'Acknowledged', '2026-11-05', 50);  // arrives Dec 10
        $this->po(self::A, 'New', '2026-11-07', 200);          // Dec 12, not confirmed
        $this->po(self::A, 'Acknowledged', '2026-10-01', 500); // Nov 5: already past
        DB::table('stock_forecast')->insert(['product_id' => Product::where('asin', self::A)->value('id'), 'run_date' => '2026-12-05', 'asin' => self::A, 'sku' => 'X',
            'avg_daily_sales' => 6.5, 'current_inventory_units' => 100, 'risk_status' => 'ok', 'created_at' => now()]);

        $risk = app(StockRisk::class)->build();
        $a = collect($risk['rows'])->firstWhere('asin', self::A);

        // 100 on Dec 2, 10 a day: 20 left on Dec 10, +50, then out on Dec 18.
        $this->assertSame(['at_risk', '2026-12-18', 10.0, 50, '2026-12-10', 200], [$a->risk, $a->stockout_date, $a->daily_rate, $a->confirmed_units, $a->next_arrival, $a->unconfirmed_units]);
        $this->assertSame(['ok', 6.5, true], [$a->old_risk, $a->old_daily_rate, $a->differs]);
        $this->assertSame(1, $risk['stale_pos']);
        $this->assertSame('no_inventory_data', collect($risk['rows'])->firstWhere('asin', 'B0MADEUP02')->risk);
        $this->assertSame(['no_forecast', 'insufficient_history'], [$this->row('B0MADEUP03')->risk, $this->row('B0MADEUP03')->forecast_status]);
    }

    public function test_beside_a_row_saved_on_the_forecast_it_shows_the_30_day_averages_verdict_not_the_rows_own(): void
    {
        $this->forecastRun([self::A => 70]);
        $this->onHand(self::A, 100);
        DB::table('stock_forecast')->insert(['product_id' => Product::where('asin', self::A)->value('id'), 'run_date' => '2026-12-05', 'asin' => self::A, 'sku' => 'X',
            'avg_daily_sales' => 1, 'current_inventory_units' => 100, 'risk_status' => 'at_risk', 'projected_stockout_date' => '2026-12-12',
            'basis' => 'forecast', 'avg30_risk_status' => 'ok', 'avg30_stockout_date' => null, 'created_at' => now()]);

        $a = $this->row(self::A);

        $this->assertSame(['at_risk', 'ok', null, true], [$a->risk, $a->old_risk, $a->old_stockout_date, $a->differs]);
    }

    public function test_the_arrival_lead_and_horizon_are_versioned_parameters(): void
    {
        $this->forecastRun([self::A => 70]);
        $this->onHand(self::A, 100);
        $this->po(self::A, 'Acknowledged', '2026-11-05', 50);

        ForecastParams::current()->revise(['po_arrival_days' => 40], 'Made-up change', null);
        $this->assertSame(['2026-12-13', '2026-12-15'], [$this->row(self::A)->stockout_date, $this->row(self::A)->next_arrival], 'the PO now lands Dec 15, after it runs out');

        ForecastParams::current()->revise(['po_arrival_days' => 35, 'stock_horizon_days' => 5], 'Made-up change', null);
        $this->assertSame(['ok', null, '2026-12-10'], [$this->row(self::A)->risk, $this->row(self::A)->stockout_date, $this->row(self::A)->walked_to]);
    }

    public function test_no_demand_is_not_ok_and_a_forecast_that_ends_stops_the_walk(): void
    {
        $this->forecastRun([self::A => 0, 'B0MADEUP02' => 7]);
        $this->onHand(self::A, 10);
        $this->onHand('B0MADEUP02', 1000);

        $this->assertSame('no_demand', $this->row(self::A)->risk);
        // 13 weeks from Nov 29 end on Feb 27, before the 90-day horizon (Mar 5).
        $this->assertSame(['ok', '2027-02-27'], [$this->row('B0MADEUP02')->risk, $this->row('B0MADEUP02')->walked_to]);
    }

    public function test_the_lab_tab_shows_it_beside_the_30_day_average_and_an_empty_state_before_a_run(): void
    {
        $user = User::factory()->create()->assignRole('user');
        $user->givePermissionTo(Tool::where('slug', 'forecast-accuracy-lab')->firstOrFail()->permissionName());

        $this->actingAs($user)->get(route('tools.forecast-accuracy-lab.index', ['tab' => 'stock']))->assertOk()->assertSee('No forecast run yet');

        $this->forecastRun([self::A => 70]);
        $this->onHand(self::A, 100);
        $this->po(self::A, 'Acknowledged', '2026-11-05', 50);
        $this->po(self::A, 'Acknowledged', '2026-10-01', 500);
        DB::table('stock_forecast')->insert(['product_id' => Product::where('asin', self::A)->value('id'), 'run_date' => '2026-12-05', 'asin' => self::A, 'sku' => 'X',
            'avg_daily_sales' => 6.5, 'current_inventory_units' => 100, 'risk_status' => 'ok', 'created_at' => now()]);

        $this->actingAs($user)->get(route('tools.forecast-accuracy-lab.index', ['tab' => 'stock']))->assertOk()
            ->assertSee('Runs out Dec 18, 2026')->assertSee('differs')
            ->assertSee('1 PO line was dropped because its expected arrival has passed.')
            ->assertSee('The 30-day average&#039;s verdict is from Stock Forecast&#039;s Dec 5, 2026 run.', false)
            ->assertSee('weeks from Nov 29, 2026');
    }
}
