<?php

namespace Tests\Feature\Amazon;

use App\Amazon\Ingestion\AmazonFetcher;
use App\Amazon\Ingestion\Coverage;
use App\Amazon\Ingestion\Fetcher;
use App\Amazon\Ingestion\FetchResult;
use App\Amazon\Ingestion\IngestionPipeline;
use App\Amazon\Ingestion\Sources\AmazonForecast;
use App\Amazon\Ingestion\Sources\PurchaseOrders;
use App\Amazon\Ingestion\Sources\VendorInventoryDaily;
use App\Amazon\Ingestion\Sources\VendorSalesDaily;
use App\Amazon\Ingestion\Sources\WeeklyCosts;
use App\Amazon\Ingestion\Sources\WeeklyTraffic;
use App\Amazon\Ingestion\Window;
use App\Console\Commands\AmazonBackfillDailyCommand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeFetcher;
use Tests\TestCase;

/**
 * The Phase 1 ingestion pipeline (build spec 6.1; Phase 1 plan, section 3)
 * on made-up documents. Amazon is never called: FakeFetcher answers.
 */
class IngestionPipelineTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'B0MADEUP01';

    private const B = 'B0MADEUP02';

    private FakeFetcher $amazon;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 12:00:00');
        Storage::fake('local');
        $this->amazon = new FakeFetcher;
        $this->app->instance(Fetcher::class, $this->amazon);
    }

    /** Sales rows for every day in [from, to] for both ASINs. */
    private function salesDays(string $from, string $to, int $units = 10, array $overrides = []): array
    {
        $rows = [];
        foreach ((Window::of($from, $to))->days() as [$day]) {
            foreach ([self::A, self::B] as $asin) {
                $rows[] = ($overrides[$asin.'|'.$day] ?? []) + ['date' => $day, 'asin' => $asin, 'units' => $units];
            }
        }

        return $rows;
    }

    private function fact(string $asin, string $date): ?object
    {
        return DB::table('amazon_asin_daily_facts')->where('asin', $asin)->where('fact_date', $date)->first();
    }

    public function test_daily_sales_are_published_with_coverage_and_the_raw_document(): void
    {
        // Window: 13 days ending 3 days ago (2026-11-05 to 2026-11-17).
        $this->amazon->push(FetchResult::ok(FakeFetcher::sales($this->salesDays('2026-11-05', '2026-11-17', 10, [self::A.'|2026-11-09' => ['units' => -2, 'revenue' => -20]])), 'report-1', 'doc-1'));

        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertSuccessful();

        $request = $this->amazon->requests[0];
        $this->assertSame('report', $request->kind);
        $this->assertSame(['reportPeriod' => 'DAY', 'sellingProgram' => 'RETAIL', 'distributorView' => 'MANUFACTURING'], $request->payload['body']['reportOptions']);
        $this->assertSame('2026-11-05T00:00:00Z', $request->payload['body']['dataStartTime']);

        $this->assertSame(26, DB::table('amazon_asin_daily_facts')->count());
        $fact = $this->fact(self::A, '2026-11-09');
        $this->assertSame(-2, (int) $fact->ordered_units, 'Negative units are kept (A.1).');
        $this->assertNull($fact->sellable_on_hand_units, 'Inventory was not pulled: unknown, not zero.');

        $coverage = DB::table('amazon_ingestion_coverage')->where('metric_family', 'sales_daily')->orderBy('period_start')->get();
        $this->assertCount(13, $coverage);
        $this->assertSame('complete', $coverage->firstWhere('period_start', '2026-11-12')->status);
        $this->assertSame('provisional', $coverage->firstWhere('period_start', '2026-11-13')->status, 'The last 7 days are provisional.');
        $this->assertEquals(20, (float) $coverage->firstWhere('period_start', '2026-11-10')->units_total);

        $ledger = DB::table('amazon_report_requests')->sole();
        $this->assertSame(['done', 'report-1', 'doc-1'], [$ledger->status, $ledger->amazon_request_id, $ledger->document_id]);
        $stored = gzdecode(Storage::disk('local')->get($ledger->document_path));
        $this->assertSame($ledger->document_sha256, hash('sha256', $stored), 'The document is stored unchanged with its hash.');
        $this->assertTrue(Coverage::isAvailable('sales_daily', 'DAY', CarbonImmutable::parse('2026-11-05'), CarbonImmutable::parse('2026-11-17')));
    }

    public function test_a_failed_request_records_missing_and_blocks_those_periods(): void
    {
        // Phase 1 gate: a simulated failed report yields `missing` and blocks the forecast.
        $this->amazon->push(FetchResult::failed('fatal', 'Report ended FATAL.', 'report-9'));

        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertFailed();

        $this->assertSame(0, DB::table('amazon_asin_daily_facts')->count(), 'A failed report never writes zeros.');
        $this->assertSame(['missing'], DB::table('amazon_ingestion_coverage')->distinct()->pluck('status')->all());
        $this->assertSame(13, DB::table('amazon_ingestion_coverage')->count());
        $this->assertSame(['failed', 'fatal'], [DB::table('amazon_report_requests')->value('status'), DB::table('amazon_report_requests')->value('error_code')]);

        $blocking = Coverage::blocking('sales_daily', 'DAY', CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-17'));
        $this->assertSame('missing', $blocking['2026-11-10']);
        $this->assertSame('never_pulled', $blocking['2026-11-01']);
        $this->assertFalse(Coverage::isAvailable('sales_daily', 'DAY', CarbonImmutable::parse('2026-11-10'), CarbonImmutable::parse('2026-11-10')));
    }

    public function test_a_later_failure_leaves_published_data_usable(): void
    {
        $this->amazon->push(FetchResult::ok(FakeFetcher::sales($this->salesDays('2026-11-05', '2026-11-17'))), FetchResult::failed('timeout', 'Not finished.'));
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertSuccessful();
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertFailed();

        $this->assertTrue(Coverage::isAvailable('sales_daily', 'DAY', CarbonImmutable::parse('2026-11-05'), CarbonImmutable::parse('2026-11-17')));
        $this->assertSame(26, DB::table('amazon_asin_daily_facts')->count());
    }

    public function test_a_restated_value_is_published_with_a_revision_row(): void
    {
        // Phase 1 gate: a restated value produces a revision row.
        $this->amazon->push(
            FetchResult::ok(FakeFetcher::sales($this->salesDays('2026-11-05', '2026-11-17'))),
            FetchResult::ok(FakeFetcher::sales($this->salesDays('2026-11-05', '2026-11-17', 10, [self::A.'|2026-11-15' => ['units' => 11, 'revenue' => 110, 'shipped' => 10]]))),
        );
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertSuccessful();
        $first = (int) DB::table('amazon_report_requests')->min('id');
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertSuccessful();
        $second = (int) DB::table('amazon_report_requests')->max('id');

        $this->assertSame(11, (int) $this->fact(self::A, '2026-11-15')->ordered_units, 'The newest pull wins.');
        $this->assertSame($second, (int) $this->fact(self::A, '2026-11-15')->sales_request_id);

        $revision = DB::table('amazon_fact_revisions')->where('field_name', 'ordered_units')->sole();
        $this->assertSame(['amazon_asin_daily_facts', self::A, '2026-11-15', '10', '11', $first, $second], [
            $revision->fact_table, $revision->asin, substr((string) $revision->period_start, 0, 10), $revision->old_value, $revision->new_value,
            (int) $revision->previous_request_id, (int) $revision->replacement_request_id,
        ]);
        $this->assertSame(1, DB::table('amazon_fact_revisions')->where('field_name', 'ordered_revenue')->count());
        $this->assertSame(2, DB::table('amazon_fact_revisions')->count(), 'Unchanged values make no revision.');
    }

    public function test_a_large_unexplained_change_is_quarantined_until_released(): void
    {
        $this->amazon->push(
            FetchResult::ok(FakeFetcher::sales($this->salesDays('2026-11-05', '2026-11-17', 40))),
            // 2026-11-10 total goes from 80 to 140 units (+75%); the rest is unchanged.
            FetchResult::ok(FakeFetcher::sales($this->salesDays('2026-11-05', '2026-11-17', 40, [self::A.'|2026-11-10' => ['units' => 100]]))),
        );
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertSuccessful();
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertFailed();

        $this->assertSame(40, (int) $this->fact(self::A, '2026-11-10')->ordered_units, 'Not published.');
        $quarantined = DB::table('amazon_ingestion_coverage')->where('status', 'quarantined')->sole();
        $this->assertSame('2026-11-10', substr((string) $quarantined->period_start, 0, 10));
        $this->assertStringContainsString('75.0%', $quarantined->reason);
        $this->assertSame(['2026-11-10' => 'quarantined'], Coverage::blocking('sales_daily', 'DAY', CarbonImmutable::parse('2026-11-05'), CarbonImmutable::parse('2026-11-17')));

        $this->artisan('amazon:ingest-release', ['coverage' => $quarantined->id])->assertSuccessful();

        $this->assertSame(100, (int) $this->fact(self::A, '2026-11-10')->ordered_units);
        $this->assertSame('complete', DB::table('amazon_ingestion_coverage')->find($quarantined->id)->status);
        $this->assertTrue(Coverage::isAvailable('sales_daily', 'DAY', CarbonImmutable::parse('2026-11-05'), CarbonImmutable::parse('2026-11-17')));
    }

    public function test_an_empty_document_is_quarantined_once_the_family_has_had_rows(): void
    {
        $this->amazon->push(FetchResult::ok(FakeFetcher::sales([])), FetchResult::ok(FakeFetcher::sales($this->salesDays('2026-11-05', '2026-11-17'))), FetchResult::ok(FakeFetcher::sales([])));

        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertSuccessful();
        $this->assertSame(['complete'], DB::table('amazon_ingestion_coverage')->distinct()->pluck('status')->all(), 'Never had rows: accepted as empty.');

        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertSuccessful();
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertFailed();

        $last = DB::table('amazon_report_requests')->max('id');
        $this->assertSame(['quarantined'], DB::table('amazon_ingestion_coverage')->where('request_id', $last)->distinct()->pluck('status')->all());
        $this->assertSame(26, DB::table('amazon_asin_daily_facts')->count());
    }

    public function test_rows_in_another_currency_are_invalid_and_the_period_is_partial(): void
    {
        $this->amazon->push(FetchResult::ok(FakeFetcher::sales($this->salesDays('2026-11-05', '2026-11-17', 10, [self::B.'|2026-11-08' => ['currency' => 'USD']]))));

        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertSuccessful();

        $coverage = DB::table('amazon_ingestion_coverage')->where('period_start', '2026-11-08')->sole();
        $this->assertSame(['partial', 1, 1], [$coverage->status, (int) $coverage->valid_row_count, (int) $coverage->invalid_row_count]);
        $this->assertNull($this->fact(self::B, '2026-11-08'), 'A USD row is never stored as CAD (A.1).');
        $this->assertNotNull($this->fact(self::A, '2026-11-08'));
    }

    public function test_a_day_amazon_leaves_out_of_an_inventory_document_is_missing_not_zero(): void
    {
        $rows = [];
        foreach ((Window::of('2026-11-11', '2026-11-17'))->days() as [$day]) {
            if ($day === '2026-11-14') {
                continue;
            }
            $rows[] = ['startDate' => $day, 'endDate' => $day, 'asin' => self::A, 'sellableOnHandInventoryUnits' => 50, 'openPurchaseOrderUnits' => -3,
                'aged90PlusDaysSellableInventoryUnits' => 4, 'sourceableProductOutOfStockRate' => 0.25, 'receiveFillRate' => 1.7,
                'sellableOnHandInventoryCost' => ['amount' => 500, 'currencyCode' => 'CAD']];
        }
        $this->amazon->push(FetchResult::ok(json_encode(['inventoryByAsin' => $rows])));

        $this->artisan('amazon:ingest', ['source' => 'vendor-inventory-daily'])->assertSuccessful();

        $this->assertSame('missing', DB::table('amazon_ingestion_coverage')->where('period_start', '2026-11-14')->value('status'));
        $this->assertNull($this->fact(self::A, '2026-11-14'));
        $fact = $this->fact(self::A, '2026-11-15');
        $this->assertSame([50, -3, 4], [(int) $fact->sellable_on_hand_units, (int) $fact->open_po_units, (int) $fact->aged_90_day_units]);
        $this->assertEquals([0.25, 1.7], [(float) $fact->sourceable_oos_rate, (float) $fact->receive_fill_rate], 'Rates stored as sent; fill rate may exceed 1.');
        $this->assertSame('2026-11-15', substr((string) $fact->inventory_observed_for_date, 0, 10));
        $this->assertNull($fact->ordered_units);
    }

    public function test_weekly_costs_use_per_unit_fields_and_traffic_leaves_costs_alone(): void
    {
        // Today is Friday 2026-11-20; 3 days back is 11-17, so the last whole week ends Saturday 11-14.
        $line = fn (string $start, string $end, array $metrics) => json_encode(['startDate' => $start, 'endDate' => $end, 'metrics' => [['groupByKey' => ['asin' => self::A], 'metrics' => $metrics]]]);
        $costs = $line('2026-11-08', '2026-11-14', [
            'shippedOrders' => ['shippedUnitsWithRevenue' => ['units' => 20, 'value' => ['amount' => 400.0, 'currencyCode' => 'CAD']], 'averageSellingPrice' => ['amount' => 20.0, 'currencyCode' => 'CAD']],
            'costs' => ['shippedCogs' => ['amount' => 240.0, 'currencyCode' => 'CAD'], 'contraCogs' => null, 'contraCogsPerUnit' => ['amount' => 1.5, 'currencyCode' => 'CAD'],
                'netPPM' => 0.31, 'salesDiscount' => null, 'averageSalesDiscount' => ['amount' => 0.25, 'currencyCode' => 'CAD']],
        ]);
        $traffic = $line('2026-11-08', '2026-11-14', ['traffic' => ['glanceViews' => 900, 'lostFeaturedOffer' => 0.05], 'productAvailability' => ['sourceableROOS' => 0.1, 'sellThroughRate' => -0.04]]);
        $this->amazon->push(FetchResult::ok($costs."\n"), FetchResult::ok($traffic."\n"));

        $this->artisan('amazon:ingest', ['source' => 'weekly-costs'])->assertSuccessful();
        $this->artisan('amazon:ingest', ['source' => 'weekly-traffic'])->assertSuccessful();

        $query = $this->amazon->requests[0]->payload['query'];
        $this->assertSame(['WEEK', '2026-10-11', '2026-11-14', 'CAD'], [$query->aggregateBy, $query->startDate, $query->endDate, $query->currencyCode]);

        $row = DB::table('amazon_asin_weekly_metrics')->sole();
        $this->assertEquals([20, 400.0, 30.0, 5.0, 0.31, 20.0], [(int) $row->shipped_units, (float) $row->shipped_revenue, (float) $row->contra_cogs, (float) $row->sales_discount, (float) $row->net_ppm, (float) $row->asp]);
        $this->assertEquals([900, 5.0, 10.0, -4.0], [(int) $row->glance_views, (float) $row->lost_featured_offer_pct, (float) $row->sourceable_roos_pct, (float) $row->sell_through_rate_pct]);
        $this->assertSame('2026-11-14', substr((string) $row->week_end, 0, 10));
        $this->assertNotSame($row->costs_request_id, $row->traffic_request_id);
        $this->assertSame(0, DB::table('amazon_fact_revisions')->count(), 'Traffic never blanked the cost columns.');
        // Four of the five weeks had no rows in a document that had some: missing.
        $this->assertSame(4, DB::table('amazon_ingestion_coverage')->where('metric_family', 'weekly_costs')->where('status', 'missing')->count());
    }

    public function test_a_corrected_forecast_becomes_a_new_revision(): void
    {
        $doc = fn (float $mean) => json_encode(['forecastByAsin' => [
            ['forecastGenerationDate' => '2026-11-15', 'asin' => self::A, 'startDate' => '2026-11-22', 'endDate' => '2026-11-28', 'meanForecastUnits' => $mean, 'p70ForecastUnits' => 12, 'p80ForecastUnits' => 14, 'p90ForecastUnits' => 18],
            ['forecastGenerationDate' => '2026-11-15', 'asin' => self::A, 'startDate' => '2026-11-29', 'endDate' => '2026-12-05', 'meanForecastUnits' => 9, 'p70ForecastUnits' => 11, 'p80ForecastUnits' => 13, 'p90ForecastUnits' => 16],
        ]]);
        $this->amazon->push(FetchResult::ok($doc(10)), FetchResult::ok($doc(10)), FetchResult::ok($doc(11.5)));

        $this->artisan('amazon:ingest', ['source' => 'amazon-forecast'])->assertSuccessful();
        $this->artisan('amazon:ingest', ['source' => 'amazon-forecast'])->assertSuccessful();
        $this->assertSame(2, DB::table('amazon_forecast_vintages')->count(), 'An unchanged forecast adds nothing.');

        $this->artisan('amazon:ingest', ['source' => 'amazon-forecast'])->assertSuccessful();
        $revisions = DB::table('amazon_forecast_vintages')->where('target_week_start', '2026-11-22')->orderBy('revision_number')->get();
        $this->assertSame([1, 2], $revisions->pluck('revision_number')->map(fn ($n) => (int) $n)->all());
        $this->assertEquals([10.0, 11.5], $revisions->pluck('mean_units')->map(fn ($n) => (float) $n)->all());
        $this->assertSame(['reportOptions' => ['sellingProgram' => 'RETAIL']], $this->amazon->requests[0]->payload['body'], 'Only sellingProgram (A.1).');
    }

    public function test_purchase_order_lines_are_appended_with_unknown_quantities_left_null(): void
    {
        $order = fn (string $state) => ['purchaseOrderNumber' => 'PO-MADEUP-1', '_state' => $state, 'orderDetails' => [
            'purchaseOrderDate' => '2026-11-18T10:00:00Z', 'shipWindow' => '2026-11-25T07:00:00Z--2026-12-02T07:00:00Z', 'shipToParty' => ['partyId' => 'YYZ9'],
            'items' => [['amazonProductIdentifier' => self::A, 'vendorProductIdentifier' => 'SKU-1', 'orderedQuantity' => ['amount' => 3, 'unitOfMeasure' => 'Cases', 'unitSize' => 12], 'netCost' => ['amount' => 15.5, 'currencyCode' => 'CAD']]],
        ]];
        $this->amazon->push(FetchResult::ok(json_encode(['orders' => [$order('New')]])), FetchResult::ok(json_encode(['orders' => [$order('Acknowledged')]])));

        $this->artisan('amazon:ingest', ['source' => 'purchase-orders'])->assertSuccessful();
        // The latest line is the latest pull (the old app's rule), and real pulls are a day apart.
        Carbon::setTestNow('2026-11-20 12:05:00');
        $this->artisan('amazon:ingest', ['source' => 'purchase-orders'])->assertSuccessful();

        $this->assertSame(['2026-11-06T00:00:00Z', '2026-11-21T00:00:00Z', ['New', 'Acknowledged', 'Closed']], [
            $this->amazon->requests[0]->payload['createdAfter'], $this->amazon->requests[0]->payload['createdBefore'], $this->amazon->requests[0]->payload['states'],
        ]);
        $this->assertSame(2, DB::table('amazon_po_lines')->count(), 'Snapshots are appended.');
        $latest = DB::table('amazon_po_lines_latest')->sole();
        $this->assertSame(['Acknowledged', 36, '2026-11-25', '2026-12-02'], [$latest->status, (int) $latest->requested_quantity, substr((string) $latest->window_start, 0, 10), substr((string) $latest->window_end, 0, 10)]);
        $this->assertNull($latest->accepted_quantity, 'B.2: unknown is not zero.');
        $this->assertNull($latest->received_quantity);
    }

    public function test_a_source_whose_role_is_missing_is_not_requested(): void
    {
        DB::table('amazon_capabilities')->insert(['key' => 'report.inventory_manufacturing', 'label' => 'Inventory report', 'family' => 'report', 'account' => 'vendor', 'marketplace_id' => 'A2EUQ1WTGCTBG2', 'status' => 'role_missing', 'probed_at' => now()]);

        $this->artisan('amazon:ingest', ['source' => 'vendor-inventory-daily'])->assertFailed();

        $this->assertSame([], $this->amazon->requests);
        $this->assertSame('role_missing', DB::table('amazon_report_requests')->value('error_code'));
        $this->assertSame(7, DB::table('amazon_ingestion_coverage')->where('status', 'missing')->count());
    }

    public function test_backfill_asks_only_for_days_without_usable_coverage(): void
    {
        $this->amazon->push(FetchResult::ok(FakeFetcher::sales($this->salesDays('2026-11-05', '2026-11-17'))));
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily'])->assertSuccessful();

        $kiosk = fn (string $day) => json_encode(['startDate' => $day, 'endDate' => $day, 'metrics' => [['groupByKey' => ['asin' => self::A], 'metrics' => [
            'orders' => ['orderedUnitsWithRevenue' => ['units' => 4, 'value' => ['amount' => 40, 'currencyCode' => 'CAD']]],
            'shippedOrders' => ['shippedUnitsWithRevenue' => ['units' => 3, 'value' => ['amount' => 30, 'currencyCode' => 'CAD']]],
        ]]]]);
        $this->amazon->push(FetchResult::ok(implode("\n", array_map(fn ($d) => $kiosk($d[0]), Window::of('2026-10-20', '2026-11-04')->days()))));

        $this->artisan('amazon:backfill-daily', ['--from' => '2026-10-20', '--to' => '2026-11-17'])->assertSuccessful();

        $query = $this->amazon->requests[1]->payload['query'];
        $this->assertSame(['DAY', '2026-10-20', '2026-11-04'], [$query->aggregateBy, $query->startDate, $query->endDate], 'Covered days are not asked for again.');
        $this->assertSame(4, (int) $this->fact(self::A, '2026-10-25')->ordered_units);
        $this->assertSame([], Coverage::blocking('sales_daily', 'DAY', CarbonImmutable::parse('2026-10-20'), CarbonImmutable::parse('2026-11-17')));

        $windows = AmazonBackfillDailyCommand::gapWindows(['2026-01-01', '2026-01-02', '2026-01-04', '2026-01-05', '2026-01-06'], 2);
        $this->assertSame([['2026-01-01', '2026-01-02'], ['2026-01-04', '2026-01-05'], ['2026-01-06', '2026-01-06']], array_map(fn (Window $w) => [$w->from(), $w->to()], $windows));
    }

    public function test_a_data_kiosk_block_sent_empty_is_zero_and_saved_documents_can_be_read_again(): void
    {
        // Verified live 2026-11-29: Data Kiosk sends shippedOrders as null on a day nothing shipped,
        // where the old weekly report says 0. The first parser stored "unknown".
        $day = fn (string $d) => json_encode(['startDate' => $d, 'endDate' => $d, 'metrics' => [['groupByKey' => ['asin' => self::A], 'metrics' => [
            'orders' => ['orderedUnitsWithRevenue' => ['units' => 4, 'value' => ['amount' => 40, 'currencyCode' => 'CAD']]],
            'shippedOrders' => null, 'costs' => ['shippedCogs' => null], 'customerSatisfaction' => null,
        ]]]]);
        // The other forms seen for "nothing shipped": no block at all, or units sent as null.
        $other = fn (string $d, array $shipped) => json_encode(['startDate' => $d, 'endDate' => $d, 'metrics' => [['groupByKey' => ['asin' => self::B], 'metrics' => [
            'orders' => ['orderedUnitsWithRevenue' => ['units' => 2, 'value' => ['amount' => 20, 'currencyCode' => 'CAD']]],
        ] + $shipped]]]);
        $this->amazon->push(FetchResult::ok($day('2026-10-05')."\n".$day('2026-10-06')."\n"
            .$other('2026-10-05', [])."\n".$other('2026-10-06', ['shippedOrders' => ['shippedUnitsWithRevenue' => ['units' => null, 'value' => null]]])."\n"));
        $this->artisan('amazon:backfill-daily', ['--from' => '2026-10-05', '--to' => '2026-10-06'])->assertSuccessful();

        $fact = $this->fact(self::A, '2026-10-05');
        $this->assertSame([4, 0, 0, 0], [(int) $fact->ordered_units, $fact->shipped_units, (int) $fact->shipped_cogs, $fact->customer_returns]);
        $this->assertEquals(0.0, (float) $fact->shipped_revenue);
        foreach (['2026-10-05', '2026-10-06'] as $d) {
            $this->assertSame([2, 0], [(int) $this->fact(self::B, $d)->ordered_units, $this->fact(self::B, $d)->shipped_units], $d);
            $this->assertNotNull($this->fact(self::B, $d)->shipped_revenue, $d);
        }

        // Facts stored by the first parser are put right from the saved document, with no Amazon call.
        DB::table('amazon_asin_daily_facts')->update(['shipped_units' => null, 'shipped_revenue' => null, 'shipped_cogs' => null]);
        $this->artisan('amazon:reprocess', ['source' => 'data-kiosk-daily'])->expectsOutputToContain('1 saved document(s)')->assertSuccessful();

        $this->assertSame(1, count($this->amazon->requests), 'Nothing fetched.');
        $this->assertSame(0, $this->fact(self::A, '2026-10-06')->shipped_units);
        $this->assertSame(1, DB::table('amazon_report_requests')->where('source_system', 'reprocess')->count());
        $this->assertSame(0, DB::table('amazon_fact_revisions')->count(), 'Unknown to zero is not a restatement.');
        $this->assertSame([], Coverage::blocking('sales_daily', 'DAY', CarbonImmutable::parse('2026-10-05'), CarbonImmutable::parse('2026-10-06')));
    }

    public function test_the_history_grab_loads_through_the_ledger_once(): void
    {
        Storage::disk('local')->put('amazon/history-2024/manifest.json', json_encode(['queries' => [
            'daily.sales' => ['status' => 'saved', 'start' => '2024-11-28', 'end' => '2024-11-30'],
            'weekly.traffic' => ['status' => 'saved', 'start' => '2024-12-01', 'end' => '2024-12-07'],
        ]]));
        $daily = fn (string $d) => json_encode(['startDate' => $d, 'endDate' => $d, 'metrics' => [['groupByKey' => ['asin' => self::A], 'metrics' => [
            'shippedOrders' => ['shippedUnitsWithRevenue' => ['units' => 7, 'value' => ['amount' => 70, 'currencyCode' => 'CAD']], 'averageSellingPrice' => ['amount' => 10, 'currencyCode' => 'CAD']],
            'orders' => ['orderedUnitsWithRevenue' => ['units' => 8, 'value' => ['amount' => 80, 'currencyCode' => 'CAD']]],
        ]]]]);
        Storage::disk('local')->put('amazon/history-2024/daily.sales.jsonl.gz', gzencode($daily('2024-11-28')."\n".$daily('2024-11-29')."\n".$daily('2024-11-30')."\n"));
        Storage::disk('local')->put('amazon/history-2024/weekly.traffic.jsonl.gz', gzencode(json_encode(['startDate' => '2024-12-01', 'endDate' => '2024-12-07', 'metrics' => [['groupByKey' => ['asin' => self::A], 'metrics' => ['traffic' => ['glanceViews' => 300, 'lostFeaturedOffer' => 0.02]]]]])));

        $this->artisan('amazon:load-history-grab')->assertSuccessful();
        $this->artisan('amazon:load-history-grab')->assertSuccessful();

        $this->assertSame([], $this->amazon->requests, 'Nothing is fetched.');
        $this->assertSame(2, DB::table('amazon_report_requests')->where('source_system', 'history_grab')->count(), 'Loaded once.');
        $this->assertSame([8, 7, null], [(int) $this->fact(self::A, '2024-11-29')->ordered_units, (int) $this->fact(self::A, '2024-11-29')->shipped_units, $this->fact(self::A, '2024-11-29')->shipped_cogs]);
        $week = DB::table('amazon_asin_weekly_metrics')->sole();
        $this->assertEquals([300, 2.0], [(int) $week->glance_views, (float) $week->lost_featured_offer_pct]);
        $this->assertNull($week->sourceable_roos_pct, 'The grab had no availability: left unknown.');
    }

    public function test_the_fetcher_binding_is_read_only_by_default(): void
    {
        $this->app->forgetInstance(Fetcher::class);
        $this->assertInstanceOf(AmazonFetcher::class, app(Fetcher::class));
        $this->assertSame('weekly_costs', app(WeeklyCosts::class)->family());
        $this->assertSame('SNAPSHOT', app(AmazonForecast::class)->grain());
        $this->assertSame('SNAPSHOT', app(PurchaseOrders::class)->grain());
        $this->assertSame(7, app(VendorInventoryDaily::class)->maxWindowDays());
        $this->assertSame(13, app(VendorSalesDaily::class)->maxWindowDays());
        $this->assertSame('weekly_traffic', app(WeeklyTraffic::class)->family());
        $this->assertInstanceOf(IngestionPipeline::class, app(IngestionPipeline::class));
    }
}
