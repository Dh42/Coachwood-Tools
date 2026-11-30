<?php

namespace Tests\Feature\Console;

use App\Models\Product;
use App\Models\StockForecast;
use App\Services\StockForecast\StockForecastBlocked;
use App\Services\StockForecast\StockForecastService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `stock-forecast:run`, ported from the old app. The old tests faked
 * SP-API's sales and inventory reports and Vendor Orders; the inputs are now
 * rows in this app's daily facts, ingestion coverage and open PO lines.
 * Every value is invented.
 *
 * Today is 2026-08-25, so the sales window is 2026-07-24 to 2026-08-22 and
 * the inventory window 2026-08-15 to 2026-08-22.
 */
class StockForecastRunCommandTest extends TestCase
{
    use RefreshDatabase;

    private int $requestId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-08-25 06:00:00');
        $this->requestId = DB::table('amazon_report_requests')->insertGetId([
            'source_key' => 'vendor-sales-daily', 'source_system' => 'reports_api', 'requested_grain' => 'DAY', 'status' => 'done',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Sales coverage for every day of the window, marked $status, and each
     * ASIN's ordered units spread evenly over the 30 days ($unitsPerDay each).
     *
     * @param  array<string, int>  $unitsPerDayByAsin
     */
    private function salesWindow(array $unitsPerDayByAsin = [], string $from = '2026-07-24', string $to = '2026-08-22', string $status = 'complete'): void
    {
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            foreach ($unitsPerDayByAsin as $asin => $units) {
                $this->sales($asin, $d->toDateString(), $units);
            }
            DB::table('amazon_ingestion_coverage')->insert([
                'request_id' => $this->requestId, 'metric_family' => 'sales_daily', 'period_start' => $d->toDateString(), 'period_end' => $d->toDateString(),
                'expected_grain' => 'DAY', 'status' => $status, 'published_at' => $status === 'missing' ? null : now(),
            ]);
        }
    }

    private function sales(string $asin, string $date, int $units): void
    {
        DB::table('amazon_asin_daily_facts')->updateOrInsert(
            $this->factKey($asin, $date),
            ['ordered_units' => $units, 'sales_request_id' => $this->requestId, 'sales_quality' => 'complete', 'sales_observed_at' => now()],
        );
    }

    private function inventory(string $asin, int $units, string $date = '2026-08-22'): void
    {
        DB::table('amazon_asin_daily_facts')->updateOrInsert(
            $this->factKey($asin, $date),
            ['sellable_on_hand_units' => $units, 'inventory_quality' => 'complete', 'inventory_observed_at' => now()],
        );
    }

    /** @return array<string, string> */
    private function factKey(string $asin, string $date): array
    {
        return ['marketplace_id' => 'A2EUQ1WTGCTBG2', 'vendor_code' => 'ALL', 'asin' => $asin, 'fact_date' => $date, 'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING'];
    }

    /**
     * The latest open-PO pull, $pulledAt (2 hours ago by default). With no
     * lines given it holds one line for an ASIN that isn't ours, since a pull
     * is dated only by its lines.
     *
     * @param  list<array{asin: string, window_end: ?string, qty: int}>  $lines
     */
    private function openPos(array $lines = [], ?string $pulledAt = null): void
    {
        $pulledAt ??= now()->subHours(2)->format('Y-m-d H:i:s');
        // The pull is dated by its published coverage in the ledger, so a pull with no open POs still counts.
        DB::table('amazon_ingestion_coverage')->insert([
            'request_id' => $this->requestId, 'metric_family' => 'open_purchase_orders', 'period_start' => substr($pulledAt, 0, 10), 'period_end' => substr($pulledAt, 0, 10),
            'expected_grain' => 'SNAPSHOT', 'status' => 'complete', 'published_at' => $pulledAt,
        ]);
        foreach ($lines as $i => $line) {
            DB::table('amazon_open_po_lines')->insert([
                'po_number' => 'PO'.($i + 1), 'asin' => $line['asin'], 'status' => 'Acknowledged', 'order_date' => '2026-07-01',
                'window_start' => $line['window_end'], 'window_end' => $line['window_end'], 'requested_quantity' => $line['qty'], 'pulled_at' => $pulledAt,
            ]);
        }
    }

    private function product(string $asin, bool $active = true): Product
    {
        return Product::create([
            'asin' => $asin, 'sku' => $asin.'-SKU', 'title' => 'Test '.$asin, 'type' => 'DRINK_FLAVORED', 'active' => $active,
        ]);
    }

    // ---- Ported from the old app ----

    public function test_computes_and_persists_a_forecast_row_per_active_product(): void
    {
        $this->product('B1TEST');
        $this->salesWindow(['B1TEST' => 10]); // 300 over 30 days = 10/day
        $this->inventory('B1TEST', 50);
        $this->openPos();

        $this->artisan('stock-forecast:run')->assertSuccessful();

        $row = StockForecast::firstWhere('asin', 'B1TEST');
        $this->assertNotNull($row);
        $this->assertSame(10.0, $row->avg_daily_sales);
        $this->assertSame(50, $row->current_inventory_units);
        $this->assertSame('2026-08-22', $row->inventory_as_of_date->toDateString());
        $this->assertSame(5.0, $row->simple_days_of_stock);
        $this->assertSame('at_risk', $row->risk_status); // runs out well within 90 days, nothing incoming
        $this->assertNull($row->fetch_error);
    }

    /**
     * Regression (old app): the inventory window is 7 days back from the
     * newest day, so one missed day doesn't take every product's forecast
     * down with it, and the freshest day per ASIN wins.
     */
    public function test_inventory_uses_the_freshest_of_several_days_in_the_window(): void
    {
        $this->product('B1TEST');
        $this->salesWindow(['B1TEST' => 10]);
        $this->inventory('B1TEST', 999, '2026-08-18'); // older, must lose
        $this->inventory('B1TEST', 50, '2026-08-22'); // freshest
        $this->openPos();

        $this->artisan('stock-forecast:run')->assertSuccessful();

        $row = StockForecast::firstWhere('asin', 'B1TEST');
        $this->assertSame(50, $row->current_inventory_units);
        $this->assertSame('2026-08-22', $row->inventory_as_of_date->toDateString());
    }

    public function test_no_inventory_data_when_the_asin_has_no_inventory_report_row(): void
    {
        $this->product('B1NOINV');
        $this->salesWindow(['B1NOINV' => 10]);
        $this->inventory('B1OTHER', 40); // some inventory arrived, just none for this ASIN
        $this->openPos();

        $this->artisan('stock-forecast:run')->assertSuccessful();

        $row = StockForecast::firstWhere('asin', 'B1NOINV');
        $this->assertSame('no_inventory_data', $row->risk_status);
        $this->assertSame(0, $row->current_inventory_units);
        $this->assertNotNull($row->fetch_error);
    }

    public function test_no_sales_data_when_the_asin_has_zero_ordered_units(): void
    {
        $this->product('B1NOSALES');
        $this->salesWindow(); // every day pulled, no sales rows for this ASIN -> 0 ordered units
        $this->inventory('B1NOSALES', 20);
        $this->openPos();

        $this->artisan('stock-forecast:run')->assertSuccessful();

        $row = StockForecast::firstWhere('asin', 'B1NOSALES');
        $this->assertSame('no_sales_data', $row->risk_status);
        $this->assertSame(0.0, $row->avg_daily_sales);
        $this->assertNull($row->simple_days_of_stock);
    }

    public function test_an_open_po_arriving_in_time_results_in_ok(): void
    {
        $this->product('B1COVERED');
        $this->salesWindow(['B1COVERED' => 10]); // 10/day
        $this->inventory('B1COVERED', 50);
        // Ship window end 2026-07-24 + 35 days = 2026-08-28: a future date (today is
        // 2026-08-25) that still lands before the naive stockout at 2026-08-31.
        $this->openPos([['asin' => 'B1COVERED', 'window_end' => '2026-07-24', 'qty' => 1000]]);

        $this->artisan('stock-forecast:run')->assertSuccessful();

        $row = StockForecast::firstWhere('asin', 'B1COVERED');
        $this->assertSame('ok', $row->risk_status);
        $this->assertSame('2026-08-28', $row->next_po_arrival_date->toDateString());
        $this->assertSame(1000, $row->next_po_incoming_units);
    }

    public function test_inactive_products_are_excluded(): void
    {
        $this->product('B1ACTIVE', active: true);
        $this->product('B1INACTIVE', active: false);
        $this->salesWindow(['B1ACTIVE' => 10, 'B1INACTIVE' => 10]);
        $this->inventory('B1ACTIVE', 50);
        $this->inventory('B1INACTIVE', 50);
        $this->openPos();

        $this->artisan('stock-forecast:run')->assertSuccessful();

        $this->assertNotNull(StockForecast::firstWhere('asin', 'B1ACTIVE'));
        $this->assertNull(StockForecast::firstWhere('asin', 'B1INACTIVE'));
    }

    public function test_running_again_the_same_day_upserts_rather_than_duplicating(): void
    {
        $this->product('B1TEST');
        $this->salesWindow(['B1TEST' => 10]);
        $this->inventory('B1TEST', 50);
        $this->openPos();

        $this->artisan('stock-forecast:run')->assertSuccessful();

        // Amazon restates the figures before the second run.
        DB::table('amazon_asin_daily_facts')->where('asin', 'B1TEST')->whereNotNull('ordered_units')->update(['ordered_units' => 20]);
        $this->inventory('B1TEST', 80);
        $this->artisan('stock-forecast:run')->assertSuccessful();

        $this->assertSame(1, StockForecast::where('asin', 'B1TEST')->count());
        $row = StockForecast::firstWhere('asin', 'B1TEST');
        $this->assertSame(20.0, $row->avg_daily_sales);
        $this->assertSame(80, $row->current_inventory_units);
    }

    // ---- Item 1: inputs from this app ----

    /**
     * The old service's report chunks were [−33, −20], [−20, −7], [−7, −3],
     * each including its end day, so it summed the 31 days 07-23 to 08-22
     * with 08-05 and 08-18 counted twice: 210 here, 7.0 a day. The window is
     * now the 30 days 07-24 to 08-22, each once.
     */
    public function test_sales_are_the_30_days_ending_3_days_ago_each_counted_once(): void
    {
        $this->product('B1WINDOW');
        $this->salesWindow();
        foreach (['2026-07-23', '2026-07-24', '2026-08-05', '2026-08-18', '2026-08-22', '2026-08-23'] as $date) {
            $this->sales('B1WINDOW', $date, 30);
        }
        $this->inventory('B1WINDOW', 500);
        $this->openPos();

        $this->artisan('stock-forecast:run')->assertSuccessful();

        // 07-24, 08-05, 08-18 and 08-22: 120 units / 30 days.
        $this->assertSame(4.0, StockForecast::firstWhere('asin', 'B1WINDOW')->avg_daily_sales);
    }

    public function test_inventory_is_the_freshest_day_from_10_to_3_days_ago(): void
    {
        $this->product('B1TOOOLD');
        $this->product('B1OLDEST');
        $this->product('B1TOONEW');
        $this->salesWindow(['B1TOOOLD' => 1, 'B1OLDEST' => 1, 'B1TOONEW' => 1]);
        $this->inventory('B1TOOOLD', 70, '2026-08-14');
        $this->inventory('B1OLDEST', 60, '2026-08-15');
        $this->inventory('B1TOONEW', 50, '2026-08-23');
        $this->openPos();

        $this->artisan('stock-forecast:run')->assertSuccessful();

        $this->assertSame('no_inventory_data', StockForecast::firstWhere('asin', 'B1TOOOLD')->risk_status);
        $this->assertSame('no_inventory_data', StockForecast::firstWhere('asin', 'B1TOONEW')->risk_status);
        $oldest = StockForecast::firstWhere('asin', 'B1OLDEST');
        $this->assertSame([60, '2026-08-15'], [$oldest->current_inventory_units, $oldest->inventory_as_of_date->toDateString()]);
    }

    public function test_open_po_lines_are_summed_per_arrival_day_and_past_arrivals_ignored(): void
    {
        $this->product('B1PO');
        $this->salesWindow(['B1PO' => 10]);
        $this->inventory('B1PO', 50);
        $this->openPos([
            ['asin' => 'B1PO', 'window_end' => '2026-07-10', 'qty' => 5000], // arrived 08-14, in the past: ignored
            ['asin' => 'B1PO', 'window_end' => '2026-07-26', 'qty' => 15], // 08-30
            ['asin' => 'B1PO', 'window_end' => '2026-07-26', 'qty' => 25], // 08-30, same day
            ['asin' => 'B1PO', 'window_end' => null, 'qty' => 900], // no ship window: left out
        ]);

        $this->artisan('stock-forecast:run')->assertSuccessful();

        $row = StockForecast::firstWhere('asin', 'B1PO');
        $this->assertSame(['2026-08-30', 40], [$row->next_po_arrival_date->toDateString(), $row->next_po_incoming_units]);
        $this->assertSame('at_risk', $row->risk_status);
    }

    // ---- Item 2: missing data blocks the run (B.1) ----

    public function test_a_missing_sales_day_blocks_the_run_and_nothing_is_written(): void
    {
        $p = $this->product('B1TEST');
        StockForecast::create([
            'product_id' => $p->id, 'run_date' => '2026-08-24', 'asin' => 'B1TEST', 'sku' => 'B1TEST-SKU',
            'avg_daily_sales' => 3, 'current_inventory_units' => 30, 'risk_status' => 'ok', 'created_at' => now()->subDay(),
        ]);
        $this->salesWindow(['B1TEST' => 10], '2026-07-24', '2026-08-21'); // 08-22 never pulled
        $this->inventory('B1TEST', 50);
        $this->openPos();

        $this->artisan('stock-forecast:run')
            ->expectsOutputToContain('1 of 30 sales day(s) from 2026-07-24 to 2026-08-22 are missing, quarantined or not pulled yet')
            ->assertFailed();

        $this->assertSame(1, StockForecast::count());
        $this->assertSame('2026-08-24', StockForecast::first()->run_date->toDateString());
    }

    public function test_a_quarantined_sales_day_blocks_the_run(): void
    {
        $this->product('B1TEST');
        $this->salesWindow(['B1TEST' => 10]);
        DB::table('amazon_ingestion_coverage')->whereIn('period_start', ['2026-08-01', '2026-08-02'])->update(['status' => 'quarantined', 'published_at' => null]);
        $this->inventory('B1TEST', 50);
        $this->openPos();

        $this->artisan('stock-forecast:run')->expectsOutputToContain('2 of 30 sales day(s)')->assertFailed();

        $this->assertSame(0, StockForecast::count());
    }

    public function test_no_open_po_pull_blocks_the_run(): void
    {
        $this->product('B1TEST');
        $this->salesWindow(['B1TEST' => 10]);
        $this->inventory('B1TEST', 50);

        $this->artisan('stock-forecast:run')
            ->expectsOutputToContain('open purchase orders have not been pulled')
            ->assertFailed();

        $this->assertSame(0, StockForecast::count());
    }

    public function test_an_open_po_pull_older_than_30_hours_blocks_the_run(): void
    {
        $this->product('B1TEST');
        $this->salesWindow(['B1TEST' => 10]);
        $this->inventory('B1TEST', 50);
        $this->openPos(pulledAt: now()->subHours(31)->format('Y-m-d H:i:s'));

        $this->artisan('stock-forecast:run')
            ->expectsOutputToContain('the latest open purchase order pull is 31 hour(s) old (the limit is 30)')
            ->assertFailed();

        $this->assertSame(0, StockForecast::count());
    }

    public function test_an_open_po_pull_29_hours_old_is_fresh_enough(): void
    {
        $this->product('B1TEST');
        $this->salesWindow(['B1TEST' => 10]);
        $this->inventory('B1TEST', 50);
        $this->openPos(pulledAt: now()->subHours(29)->format('Y-m-d H:i:s'));

        $this->artisan('stock-forecast:run')->assertSuccessful();

        $this->assertSame(1, StockForecast::count());
    }

    public function test_no_inventory_at_all_blocks_the_run(): void
    {
        $this->product('B1TEST');
        $this->salesWindow(['B1TEST' => 10]);
        $this->inventory('B1TEST', 50, '2026-08-10'); // outside the window
        $this->openPos();

        $this->artisan('stock-forecast:run')
            ->expectsOutputToContain('no ASIN has Amazon inventory from 2026-08-15 to 2026-08-22')
            ->assertFailed();

        $this->assertSame(0, StockForecast::count());
    }

    public function test_every_problem_is_listed_with_counts_only(): void
    {
        $this->product('B1SECRET');
        $this->salesWindow(['B1SECRET' => 10], '2026-07-24', '2026-08-19');

        $exitCode = Artisan::call('stock-forecast:run');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Stock forecast not run, nothing written: 3 of 30 sales day(s)', $output);
        $this->assertStringContainsString('have not been pulled', $output);
        $this->assertStringContainsString('no ASIN has Amazon inventory', $output);
        $this->assertStringNotContainsString('B1SECRET', $output);
    }

    // ---- Item 3: compute without writing ----

    public function test_forecast_rows_returns_the_days_rows_without_writing(): void
    {
        $p = $this->product('B1TEST');
        $this->product('B1NOINV');
        $this->salesWindow(['B1TEST' => 10]);
        $this->inventory('B1TEST', 50);
        $this->openPos();

        $rows = app(StockForecastService::class)->forecastRows(Carbon::today());

        $this->assertSame(0, StockForecast::count());
        $this->assertCount(2, $rows);
        $this->assertSame([
            'product_id' => $p->id, 'run_date' => '2026-08-25', 'asin' => 'B1TEST', 'sku' => 'B1TEST-SKU', 'avg_daily_sales' => 10.0,
            'current_inventory_units' => 50, 'inventory_as_of_date' => '2026-08-22', 'simple_days_of_stock' => 5.0,
            'projected_stockout_date' => '2026-08-31', 'next_po_arrival_date' => null, 'next_po_incoming_units' => null,
            'risk_status' => 'at_risk', 'fetch_error' => null,
        ], $rows[0]);
        $this->assertSame('no_inventory_data', $rows[1]['risk_status']);
    }

    public function test_forecast_rows_throws_when_an_input_is_missing(): void
    {
        $this->product('B1TEST');
        $this->salesWindow(['B1TEST' => 10]);
        $this->inventory('B1TEST', 50);

        $this->expectException(StockForecastBlocked::class);

        app(StockForecastService::class)->forecastRows(Carbon::today());
    }

    public function test_the_command_writes_exactly_what_forecast_rows_returns(): void
    {
        $this->product('B1A');
        $this->product('B1B');
        $this->salesWindow(['B1A' => 3, 'B1B' => 7]);
        $this->inventory('B1A', 400);
        $this->inventory('B1B', 20);
        $this->openPos([['asin' => 'B1B', 'window_end' => '2026-07-30', 'qty' => 100]]);

        $rows = app(StockForecastService::class)->forecastRows(Carbon::today());
        $this->artisan('stock-forecast:run')->assertSuccessful();

        foreach ($rows as $expected) {
            $saved = StockForecast::where('product_id', $expected['product_id'])->where('run_date', $expected['run_date'])->firstOrFail();
            $this->assertSame($expected, [
                'product_id' => $saved->product_id, 'run_date' => $saved->run_date->toDateString(), 'asin' => $saved->asin, 'sku' => $saved->sku,
                'avg_daily_sales' => $saved->avg_daily_sales, 'current_inventory_units' => $saved->current_inventory_units,
                'inventory_as_of_date' => $saved->inventory_as_of_date?->toDateString(), 'simple_days_of_stock' => $saved->simple_days_of_stock,
                'projected_stockout_date' => $saved->projected_stockout_date?->toDateString(), 'next_po_arrival_date' => $saved->next_po_arrival_date?->toDateString(),
                'next_po_incoming_units' => $saved->next_po_incoming_units, 'risk_status' => $saved->risk_status, 'fetch_error' => $saved->fetch_error,
            ]);
        }
    }
}
