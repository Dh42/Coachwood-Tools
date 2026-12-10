<?php

namespace Tests\Feature\Forecast;

use App\Models\ForecastParams;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\StockForecast;
use App\Models\Tool;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Stock Forecast's verdict on the forecast engine (decision 2026-12-10):
 * `stock-forecast:run` saves the walk on the live demand model as the row's
 * verdict, with the 30-day average's verdict beside it. Every value is made
 * up.
 *
 * Today is Saturday 2026-12-05. The sales window is Nov 3 to Dec 2, and
 * inventory is reported for Dec 2. The live model's run has origin Nov 28,
 * so its weeks start Sunday Nov 29.
 */
class StockVerdictTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'B0MADEUP01';

    private const B = 'B0MADEUP02';

    private int $requestId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-05 12:00:00');
        foreach ([self::A, self::B] as $asin) {
            Product::create(['asin' => $asin, 'sku' => $asin.'-SKU', 'title' => 'Made-up '.$asin, 'type' => 'DRINK_FLAVORED', 'active' => true]);
        }
        $this->requestId = DB::table('amazon_report_requests')->insertGetId(['source_key' => 'vendor-sales-daily', 'source_system' => 'reports_api',
            'requested_grain' => 'DAY', 'status' => 'done', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('amazon_ingestion_coverage')->insert(['request_id' => $this->requestId, 'metric_family' => 'open_purchase_orders', 'period_start' => '2026-12-05',
            'period_end' => '2026-12-05', 'expected_grain' => 'SNAPSHOT', 'status' => 'complete', 'published_at' => now()->subHours(2)]);
    }

    /** @param  array<string, int>  $unitsPerDay  ordered units a day over the 30-day window, per ASIN */
    private function sales(array $unitsPerDay): void
    {
        for ($d = CarbonImmutable::parse('2026-11-03'); $d->lte(CarbonImmutable::parse('2026-12-02')); $d = $d->addDay()) {
            foreach ($unitsPerDay as $asin => $units) {
                DB::table('amazon_asin_daily_facts')->updateOrInsert($this->factKey($asin, $d->toDateString()),
                    ['ordered_units' => $units, 'sales_request_id' => $this->requestId, 'sales_quality' => 'complete', 'sales_observed_at' => now()]);
            }
            DB::table('amazon_ingestion_coverage')->insert(['request_id' => $this->requestId, 'metric_family' => 'sales_daily', 'period_start' => $d->toDateString(),
                'period_end' => $d->toDateString(), 'expected_grain' => 'DAY', 'status' => 'complete', 'published_at' => now()]);
        }
    }

    private function onHand(string $asin, int $units): void
    {
        DB::table('amazon_asin_daily_facts')->updateOrInsert($this->factKey($asin, '2026-12-02'),
            ['sellable_on_hand_units' => $units, 'inventory_quality' => 'complete', 'inventory_observed_at' => now()]);
    }

    /** @return array<string, string> */
    private function factKey(string $asin, string $date): array
    {
        return ['marketplace_id' => 'A2EUQ1WTGCTBG2', 'vendor_code' => 'ALL', 'asin' => $asin, 'fact_date' => $date, 'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING'];
    }

    private function po(string $asin, string $status, string $windowEnd, int $units): void
    {
        DB::table('amazon_open_po_lines')->insert(['po_number' => 'MADEUP'.uniqid(), 'asin' => $asin, 'status' => $status, 'order_date' => '2026-10-01',
            'window_start' => $windowEnd, 'window_end' => $windowEnd, 'requested_quantity' => $units, 'pulled_at' => now()->subHours(2)]);
    }

    /** @param  array<string, int>  $weeklyByAsin  the live model's weekly forecast, 13 weeks from Nov 29 */
    private function forecastRun(array $weeklyByAsin, string $origin = '2026-11-28'): ForecastRun
    {
        $run = ForecastRun::create(['model_key' => ForecastParams::current()->live_model_key, 'origin_date' => $origin, 'is_live' => true,
            'params_id' => ForecastParams::current()->id, 'status' => 'ok', 'asin_count' => count($weeklyByAsin), 'created_at' => now()]);
        foreach ($weeklyByAsin as $asin => $mean) {
            DB::table('forecast_result_asins')->insert(['run_id' => $run->id, 'asin' => $asin, 'status' => 'ok']);
            foreach (range(0, 12) as $w) {
                DB::table('forecast_result_weeks')->insert(['run_id' => $run->id, 'asin' => $asin,
                    'week_start' => CarbonImmutable::parse($origin)->addDay()->addWeeks($w)->toDateString(), 'mean_units' => $mean]);
            }
        }

        return $run;
    }

    /** A: 3 a day over the last 30 days, 10 a day forecast, 100 on hand, 50 confirmed for Dec 10 and 200 not confirmed for Dec 12. */
    private function productA(): void
    {
        $this->onHand(self::A, 100);
        $this->po(self::A, 'Acknowledged', '2026-11-05', 50);
        $this->po(self::A, 'New', '2026-11-07', 200);
    }

    public function test_the_run_saves_the_forecast_walks_verdict_with_the_30_day_averages_beside_it(): void
    {
        $this->sales([self::A => 3]);
        $this->productA();
        $run = $this->forecastRun([self::A => 70]);

        $this->artisan('stock-forecast:run')->expectsOutputToContain('1 on the forecast')->assertSuccessful();

        $row = StockForecast::where('asin', self::A)->sole();
        // The forecast: 100 on Dec 2 at 10 a day is 20 on Dec 10, +50 confirmed, out on Dec 18. The New PO isn't credited.
        $this->assertSame(['forecast', $run->id, 'at_risk', '2026-12-18'], [$row->basis, $row->forecast_run_id, $row->risk_status, $row->projected_stockout_date->toDateString()]);
        $this->assertSame([10.0, 10.0, 3.0], [$row->forecast_daily_units, $row->simple_days_of_stock, $row->avg_daily_sales]);
        $this->assertSame(['2026-12-10', 50, 200], [$row->next_po_arrival_date->toDateString(), $row->next_po_incoming_units, $row->unconfirmed_po_units]);
        // The 30-day average: 3 a day against 100 + 50 + 200 lasts past the 90 days.
        $this->assertSame(['ok', null], [$row->avg30_risk_status, $row->avg30_stockout_date]);
    }

    public function test_a_product_the_model_has_no_forecast_for_keeps_the_30_day_average(): void
    {
        $this->sales([self::A => 3, self::B => 10]);
        $this->productA();
        $this->onHand(self::B, 50);
        $run = $this->forecastRun([self::A => 70]);
        DB::table('forecast_result_asins')->insert(['run_id' => $run->id, 'asin' => self::B, 'status' => 'insufficient_history']);

        $this->artisan('stock-forecast:run')->expectsOutputToContain('1 on the forecast, 1 on the 30-day average')->assertSuccessful();

        $b = StockForecast::where('asin', self::B)->sole();
        $this->assertSame(['average30', null, null, 'at_risk', '2026-12-11'], [$b->basis, $b->forecast_run_id, $b->forecast_daily_units, $b->risk_status, $b->projected_stockout_date->toDateString()]);
        $this->assertSame(['at_risk', 5.0], [$b->avg30_risk_status, $b->simple_days_of_stock]);
    }

    public function test_a_forecast_of_no_sales_is_no_sales_and_never_ok(): void
    {
        $this->sales([self::A => 3]);
        $this->onHand(self::A, 100);
        $this->forecastRun([self::A => 0]);

        $this->artisan('stock-forecast:run')->assertSuccessful();

        $row = StockForecast::where('asin', self::A)->sole();
        $this->assertSame(['forecast', 'no_sales_data', null, null], [$row->basis, $row->risk_status, $row->simple_days_of_stock, $row->projected_stockout_date]);
    }

    public function test_without_a_forecast_run_in_the_last_14_days_every_product_keeps_the_30_day_average_and_the_run_says_so(): void
    {
        $this->sales([self::A => 3]);
        $this->productA();
        $this->forecastRun([self::A => 70], '2026-11-14'); // 21 days old

        $this->artisan('stock-forecast:run')
            ->expectsOutputToContain('The live demand model has no forecast run since Nov 21, 2026')
            ->assertSuccessful();

        $row = StockForecast::where('asin', self::A)->sole();
        $this->assertSame(['average30', 'ok', 'ok', null], [$row->basis, $row->risk_status, $row->avg30_risk_status, $row->forecast_run_id]);
        // The old tool's own reading is unchanged: it credits the New PO too, on Dec 10 first.
        $this->assertSame(['2026-12-10', 50, 200], [$row->next_po_arrival_date->toDateString(), $row->next_po_incoming_units, $row->unconfirmed_po_units]);
    }

    public function test_the_page_shows_the_forecast_rate_what_decided_each_row_and_unconfirmed_units(): void
    {
        $this->sales([self::A => 3, self::B => 10]);
        $this->productA();
        $this->onHand(self::B, 50);
        $run = $this->forecastRun([self::A => 70]);
        DB::table('forecast_result_asins')->insert(['run_id' => $run->id, 'asin' => self::B, 'status' => 'insufficient_history']);
        $this->artisan('stock-forecast:run')->assertSuccessful();

        $user = User::factory()->create()->assignRole('user');
        $user->givePermissionTo(Tool::where('slug', 'stock-forecast')->firstOrFail()->permissionName());

        $this->actingAs($user)->get(route('tools.stock-forecast.index'))->assertOk()
            ->assertSee('Forecast / Day')
            ->assertSee('weeks from Nov 29, 2026')
            ->assertSee('1 product has no forecast and uses the 30-day average.')
            ->assertSee('200 not confirmed')
            ->assertSee('data-basis="forecast"', false)
            ->assertSee('data-basis="average30"', false);
    }
}
