<?php

namespace Tests\Feature\Legacy;

use App\Amazon\Ingestion\Coverage;
use App\Amazon\Ingestion\Fetcher;
use App\Amazon\Ingestion\FetchResult;
use App\Legacy\AmazonDataComparison;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeFetcher;
use Tests\TestCase;

/**
 * `legacy:import-amazon-data` and `compare:amazon-data` (Phase 1 plan)
 * against a made-up old database. Every value is invented.
 */
class ImportAmazonDataTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'B0MADEUP01';

    private const B = 'B0MADEUP02';

    private const OLD = ['amazon_vendor_sales', 'nrp_cost_current', 'vc_traffic_current', 'vc_replenishment_current', 'mkt_amazon_forecast_snapshots', 'vc_po_lines'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 12:00:00');
        Storage::fake('local');

        $schema = Schema::connection('legacy');
        foreach (self::OLD as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('amazon_vendor_sales', function (Blueprint $t) {
            $t->id();
            $t->string('asin');
            $t->string('marketplace_id');
            $t->string('selling_program');
            $t->string('distributor_view');
            $t->string('period_type');
            $t->date('period_start');
            $t->date('period_end');
            $t->integer('ordered_units')->default(0);
            $t->decimal('ordered_revenue', 12, 2)->default(0);
            $t->integer('shipped_units')->default(0);
            $t->decimal('shipped_cogs', 12, 2)->default(0);
            $t->decimal('shipped_revenue', 12, 2)->default(0);
            $t->integer('customer_returns')->default(0);
            $t->string('currency');
            $t->timestamp('pulled_at');
        });
        $schema->create('nrp_cost_current', function (Blueprint $t) {
            $t->id();
            $t->string('dedup_key');
            $t->string('asin');
            $t->date('period_start');
            $t->date('period_end');
            $t->integer('shipped_units')->default(0);
            foreach (['shipped_revenue', 'shipped_cogs', 'contra_cogs_raw', 'contra_cogs_per_unit', 'effective_contra_cogs', 'average_selling_price', 'net_ppm', 'sales_discount_raw', 'average_sales_discount', 'effective_sales_discount'] as $c) {
                $t->decimal($c, 12, 6)->nullable();
            }
            $t->string('currency')->nullable();
            $t->dateTime('pulled_at');
        });
        $schema->create('vc_traffic_current', function (Blueprint $t) {
            $t->id();
            $t->string('dedup_key');
            $t->string('asin');
            $t->date('period_start');
            $t->date('period_end');
            $t->unsignedInteger('glance_views')->nullable();
            $t->decimal('lost_featured_offer_pct', 7, 4)->nullable();
            $t->decimal('sourceable_roos_pct', 7, 4)->nullable();
            $t->decimal('sell_through_rate_pct', 7, 4)->nullable();
            $t->dateTime('pulled_at');
        });
        $schema->create('vc_replenishment_current', function (Blueprint $t) {
            $t->id();
            $t->string('dedup_key');
            $t->string('asin');
            $t->date('period_start');
            $t->date('period_end');
            $t->unsignedInteger('active_subscriptions')->nullable();
            $t->unsignedInteger('shipped_subscription_units')->nullable();
            $t->decimal('total_subscriptions_revenue', 12, 2)->nullable();
            $t->decimal('revenue_penetration_pct', 7, 4)->nullable();
            $t->decimal('not_delivered_due_to_oos_pct', 7, 4)->nullable();
            $t->decimal('lost_revenue_due_to_oos', 12, 2)->nullable();
            $t->string('currency_code')->nullable();
            $t->dateTime('pulled_at');
        });
        $schema->create('mkt_amazon_forecast_snapshots', function (Blueprint $t) {
            $t->id();
            $t->date('generation_date');
            $t->string('asin');
            $t->date('period_start');
            $t->date('period_end');
            foreach (['mean_forecast_units', 'p70_forecast_units', 'p80_forecast_units', 'p90_forecast_units'] as $c) {
                $t->decimal($c, 10, 2);
            }
            $t->string('selling_program')->default('RETAIL');
            $t->dateTime('pulled_at');
        });
        $schema->create('vc_po_lines', function (Blueprint $t) {
            $t->id();
            $t->string('source');
            $t->string('po_number');
            $t->string('asin');
            $t->string('sku')->nullable();
            $t->string('product_name')->nullable();
            $t->string('status')->nullable();
            $t->date('order_date')->nullable();
            $t->date('window_start')->nullable();
            $t->date('window_end')->nullable();
            $t->string('ship_to_location')->nullable();
            foreach (['requested_quantity', 'accepted_quantity', 'asn_quantity', 'received_quantity', 'cancelled_quantity', 'remaining_quantity'] as $c) {
                $t->integer($c)->default(0);
            }
            $t->decimal('cost', 10, 2)->nullable();
            $t->string('currency')->nullable();
            $t->date('expected_date')->nullable();
            $t->date('cancellation_deadline')->nullable();
            $t->dateTime('pulled_at');
            $t->timestamp('created_at')->nullable();
        });

        $old = DB::connection('legacy');
        $sale = fn (string $asin, string $type, string $start, string $end, int $units) => [
            'asin' => $asin, 'marketplace_id' => 'A2EUQ1WTGCTBG2', 'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING',
            'period_type' => $type, 'period_start' => $start, 'period_end' => $end, 'ordered_units' => $units, 'ordered_revenue' => $units * 10,
            'shipped_units' => $units, 'shipped_cogs' => $units * 6, 'shipped_revenue' => $units * 10, 'customer_returns' => 0, 'currency' => 'CAD', 'pulled_at' => '2026-11-15 04:00:00',
        ];
        $old->table('amazon_vendor_sales')->insert([
            $sale(self::A, 'week', '2026-11-01', '2026-11-07', 70),
            $sale(self::B, 'week', '2026-11-01', '2026-11-07', 70),
            $sale(self::A, 'month', '2026-10-01', '2026-10-31', 300),
        ]);
        $old->table('nrp_cost_current')->insert([
            ['dedup_key' => 'x1', 'asin' => self::A, 'period_start' => '2026-11-01', 'period_end' => '2026-11-07', 'shipped_units' => 20, 'shipped_revenue' => 400, 'shipped_cogs' => 240,
                'contra_cogs_per_unit' => 1.5, 'effective_contra_cogs' => 30, 'average_selling_price' => 20, 'net_ppm' => 0.31, 'average_sales_discount' => 0.25, 'effective_sales_discount' => 5, 'currency' => 'CAD', 'pulled_at' => '2026-11-15 01:00:00'],
        ]);
        $old->table('vc_traffic_current')->insert([
            ['dedup_key' => 'x2', 'asin' => self::A, 'period_start' => '2026-11-01', 'period_end' => '2026-11-07', 'glance_views' => 900, 'lost_featured_offer_pct' => 5, 'sourceable_roos_pct' => 10, 'sell_through_rate_pct' => 40, 'pulled_at' => '2026-11-15 03:00:00'],
        ]);
        $old->table('vc_replenishment_current')->insert([
            ['dedup_key' => 'x3', 'asin' => self::A, 'period_start' => '2026-11-01', 'period_end' => '2026-11-07', 'active_subscriptions' => 12, 'shipped_subscription_units' => 6, 'total_subscriptions_revenue' => 60, 'currency_code' => 'CAD', 'pulled_at' => '2026-11-15 04:00:00'],
        ]);
        $old->table('mkt_amazon_forecast_snapshots')->insert([
            ['generation_date' => '2026-11-08', 'asin' => self::A, 'period_start' => '2026-11-15', 'period_end' => '2026-11-21', 'mean_forecast_units' => 10, 'p70_forecast_units' => 12, 'p80_forecast_units' => 14, 'p90_forecast_units' => 18, 'pulled_at' => '2026-11-08 00:00:00'],
            ['generation_date' => '2026-11-15', 'asin' => self::A, 'period_start' => '2026-11-22', 'period_end' => '2026-11-28', 'mean_forecast_units' => 11, 'p70_forecast_units' => 12, 'p80_forecast_units' => 14, 'p90_forecast_units' => 18, 'pulled_at' => '2026-11-15 00:00:00'],
        ]);
        $old->table('vc_po_lines')->insert(['id' => 501, 'source' => 'api', 'po_number' => 'PO-MADEUP-1', 'asin' => self::A, 'status' => 'New', 'order_date' => '2026-11-10', 'requested_quantity' => 36, 'cost' => 15.5, 'currency' => 'CAD', 'pulled_at' => '2026-11-10 06:00:00', 'created_at' => '2026-11-10 06:00:00']);
        $old->table('vc_po_lines')->insert([
            ['id' => 502, 'source' => 'seed_csv', 'po_number' => 'PO-MADEUP-0', 'asin' => self::A, 'status' => 'Closed', 'order_date' => '2026-08-01', 'requested_quantity' => 24, 'accepted_quantity' => 20, 'received_quantity' => 20, 'cost' => 15.5, 'currency' => 'CAD', 'pulled_at' => '2026-08-18 22:31:25', 'created_at' => '2026-08-18 22:31:25'],
        ]);
    }

    public function test_it_copies_the_old_amazon_data_with_coverage(): void
    {
        $this->artisan('legacy:import-amazon-data')->assertSuccessful();

        $this->assertSame(3, DB::table('amazon_sales_period_reports')->count());
        $this->assertSame(['week', 'month'], DB::table('amazon_sales_period_reports')->where('asin', self::A)->orderByDesc('period_start')->pluck('period_type')->all());

        $week = DB::table('amazon_asin_weekly_metrics')->sole();
        $this->assertEquals([20, 30.0, 0.31, 900, 10.0, 12, 6], [(int) $week->shipped_units, (float) $week->contra_cogs, (float) $week->net_ppm, (int) $week->glance_views, (float) $week->sourceable_roos_pct, (int) $week->active_subscriptions, (int) $week->subscription_units]);
        $this->assertSame('2026-11-07', substr((string) $week->week_end, 0, 10));

        $this->assertSame(2, DB::table('amazon_forecast_vintages')->count());
        $this->assertSame(1, (int) DB::table('amazon_forecast_vintages')->max('revision_number'));

        $api = DB::table('amazon_po_lines')->where('legacy_id', 501)->sole();
        $this->assertNull($api->accepted_quantity, 'B.2: the old app wrote 0 for a quantity the API never returns.');
        $seed = DB::table('amazon_po_lines')->where('legacy_id', 502)->sole();
        $this->assertSame([20, 20], [(int) $seed->accepted_quantity, (int) $seed->received_quantity], 'The CSV seed had real values.');

        foreach (['weekly_costs', 'weekly_traffic', 'weekly_subscriptions', 'sales_weekly_report'] as $family) {
            $this->assertTrue(Coverage::isAvailable($family, 'WEEK', CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-07')), $family);
        }
        $this->assertSame(6, DB::table('amazon_report_requests')->where('source_system', 'legacy_import')->count());
    }

    public function test_a_rerun_changes_nothing_and_an_old_restatement_is_a_revision(): void
    {
        $this->artisan('legacy:import-amazon-data')->assertSuccessful();
        $this->artisan('legacy:import-amazon-data')->assertSuccessful();
        $this->assertSame(0, DB::table('amazon_fact_revisions')->count());
        $this->assertSame(2, DB::table('amazon_po_lines')->count());
        $this->assertSame(2, DB::table('amazon_forecast_vintages')->count());
        $this->assertSame(6, DB::table('amazon_report_requests')->count(), 'One ledger request per old table, reused.');
        $this->assertSame(1, DB::table('amazon_ingestion_coverage')->where('metric_family', 'weekly_costs')->count());

        DB::connection('legacy')->table('vc_traffic_current')->update(['glance_views' => 950]);
        $this->artisan('legacy:import-amazon-data')->assertSuccessful();
        $this->assertSame(['glance_views', '900', '950'], [DB::table('amazon_fact_revisions')->value('field_name'), DB::table('amazon_fact_revisions')->value('old_value'), DB::table('amazon_fact_revisions')->value('new_value')]);
    }

    public function test_only_whole_weeks_are_copied_from_the_old_subscribe_and_save_table(): void
    {
        // Found issue 39: the old table also holds the current week so far, ending on a weekday.
        DB::connection('legacy')->table('vc_replenishment_current')->insert([
            ['dedup_key' => 'x4', 'asin' => self::A, 'period_start' => '2026-11-15', 'period_end' => '2026-11-19', 'active_subscriptions' => 12, 'shipped_subscription_units' => 2, 'pulled_at' => '2026-11-19 04:00:00'],
            ['dedup_key' => 'x5', 'asin' => self::B, 'period_start' => '2026-11-15', 'period_end' => '2026-11-20', 'active_subscriptions' => 3, 'shipped_subscription_units' => 1, 'pulled_at' => '2026-11-20 04:00:00'],
        ]);

        $this->artisan('legacy:import-amazon-data')->assertSuccessful();
        $this->artisan('legacy:import-amazon-data')->assertSuccessful();

        $this->assertSame(0, DB::table('amazon_asin_weekly_metrics')->where('week_start', '2026-11-15')->count());
        $this->assertSame(['2026-11-07'], DB::table('amazon_asin_weekly_metrics')->pluck('week_end')->map(fn ($d) => substr((string) $d, 0, 10))->unique()->values()->all());
        $this->assertSame(0, DB::table('amazon_fact_revisions')->count(), 'A re-run with unchanged data changes nothing.');
        $this->assertSame(0, DB::table('amazon_ingestion_coverage')->where('metric_family', 'weekly_subscriptions')->where('period_start', '2026-11-15')->count());
    }

    public function test_a_dry_run_saves_nothing(): void
    {
        $this->artisan('legacy:import-amazon-data', ['--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, DB::table('amazon_asin_weekly_metrics')->count());
        $this->assertSame(0, DB::table('amazon_report_requests')->count());
    }

    public function test_weeks_this_app_pulled_itself_are_not_overwritten_and_the_gate_compares_them(): void
    {
        $amazon = new FakeFetcher;
        $this->app->instance(Fetcher::class, $amazon);
        // This app's own daily pull for the week of 2026-11-01: A matches the old weekly report (70), B is 10% off (63).
        $rows = [];
        foreach (range(1, 7) as $d) {
            $day = sprintf('2026-11-%02d', $d);
            $rows[] = ['date' => $day, 'asin' => self::A, 'units' => 10];
            $rows[] = ['date' => $day, 'asin' => self::B, 'units' => $d === 7 ? 3 : 10];
        }
        $amazon->push(FetchResult::ok(FakeFetcher::sales($rows)));
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily', '--from' => '2026-11-01', '--to' => '2026-11-07'])->assertSuccessful();

        // And its own weekly costs, matching the old app's except net PPM off by 0.1%.
        $amazon->push(FetchResult::ok(json_encode(['startDate' => '2026-11-01', 'endDate' => '2026-11-07', 'metrics' => [['groupByKey' => ['asin' => self::A], 'metrics' => [
            'shippedOrders' => ['shippedUnitsWithRevenue' => ['units' => 20, 'value' => ['amount' => 400, 'currencyCode' => 'CAD']], 'averageSellingPrice' => ['amount' => 20, 'currencyCode' => 'CAD']],
            'costs' => ['shippedCogs' => ['amount' => 240, 'currencyCode' => 'CAD'], 'contraCogsPerUnit' => ['amount' => 1.5, 'currencyCode' => 'CAD'], 'netPPM' => 0.31031, 'averageSalesDiscount' => ['amount' => 0.25, 'currencyCode' => 'CAD']],
        ]]]])."\n"));
        $this->artisan('amazon:ingest', ['source' => 'weekly-costs', '--from' => '2026-11-01', '--to' => '2026-11-07'])->assertSuccessful();

        $this->artisan('legacy:import-amazon-data')->assertSuccessful();
        $this->assertEquals(0.31031, (float) DB::table('amazon_asin_weekly_metrics')->value('net_ppm'), 'The import left this app\'s own week alone.');
        $this->assertNotNull(DB::table('amazon_asin_weekly_metrics')->value('glance_views'), 'Other families of that week still came across.');

        $results = (new AmazonDataComparison)->run();
        $this->assertSame(['matched' => 2, 'within' => 1, 'outside' => 1, 'status' => 'fail'], array_intersect_key($results['sales_weekly'], array_flip(['matched', 'within', 'outside', 'status'])));
        $this->assertEqualsWithDelta(10.0, $results['sales_weekly']['max_diff_pct'], 0.01);
        $this->assertSame(['matched' => 1, 'within' => 1, 'outside' => 0, 'status' => 'pass'], array_intersect_key($results['weekly_costs'], array_flip(['matched', 'within', 'outside', 'status'])));
        $this->assertSame('no_data', $results['weekly_traffic']['status'], 'Copied rows are never compared with themselves.');

        $this->artisan('compare:amazon-data', ['--record' => true])->expectsOutputToContain('Recorded')->assertSuccessful();
        $this->assertSame(['sales_weekly' => 0, 'weekly_costs' => 1], array_intersect_key(AmazonDataComparison::streaks(), array_flip(['sales_weekly', 'weekly_costs'])));

        Carbon::setTestNow('2026-11-21 12:00:00');
        $this->artisan('compare:amazon-data', ['--record' => true])->assertSuccessful();
        $this->assertSame(2, AmazonDataComparison::streaks()['weekly_costs']);
    }

    public function test_a_forecast_pull_that_matches_the_old_copy_is_compared_and_differences_say_which_side(): void
    {
        $this->artisan('legacy:import-amazon-data')->assertSuccessful();
        $amazon = new FakeFetcher;
        $this->app->instance(Fetcher::class, $amazon);
        // This app's own pull returns the 2026-11-15 generation exactly as the old app captured it.
        $amazon->push(FetchResult::ok(json_encode(['forecastByAsin' => [
            ['forecastGenerationDate' => '2026-11-15', 'asin' => self::A, 'startDate' => '2026-11-22', 'endDate' => '2026-11-28', 'meanForecastUnits' => 11, 'p70ForecastUnits' => 12, 'p80ForecastUnits' => 14, 'p90ForecastUnits' => 18],
        ]])));
        $this->artisan('amazon:ingest', ['source' => 'amazon-forecast'])->assertSuccessful();

        $this->assertSame(2, DB::table('amazon_forecast_vintages')->count(), 'Unchanged: no new revision.');
        $results = (new AmazonDataComparison)->run();
        $this->assertSame(['matched' => 1, 'within' => 1, 'status' => 'pass'], array_intersect_key($results['forecast'], array_flip(['matched', 'within', 'status'])));

        $this->assertSame('zero here', AmazonDataComparison::side(0, 5));
        $this->assertSame('zero in old app', AmazonDataComparison::side(5, 0));
        $this->assertSame('none here', AmazonDataComparison::side(null, 5));
        $this->assertSame('higher here', AmazonDataComparison::side(6, 5));
    }

    public function test_the_compare_command_reports_differences_by_period_and_side(): void
    {
        $amazon = new FakeFetcher;
        $this->app->instance(Fetcher::class, $amazon);
        $rows = [];
        foreach (range(1, 7) as $d) {
            $rows[] = ['date' => sprintf('2026-11-%02d', $d), 'asin' => self::A, 'units' => 10];
            $rows[] = ['date' => sprintf('2026-11-%02d', $d), 'asin' => self::B, 'units' => 10, 'shipped' => 0];
        }
        $amazon->push(FetchResult::ok(FakeFetcher::sales($rows)));
        $this->artisan('amazon:ingest', ['source' => 'vendor-sales-daily', '--from' => '2026-11-01', '--to' => '2026-11-07'])->assertSuccessful();
        DB::connection('legacy')->table('amazon_vendor_sales')->insert(['asin' => 'B0MADEUP09', 'marketplace_id' => 'A2EUQ1WTGCTBG2', 'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING',
            'period_type' => 'week', 'period_start' => '2026-11-01', 'period_end' => '2026-11-07', 'currency' => 'CAD', 'pulled_at' => '2026-11-15 04:00:00']);

        $this->artisan('compare:amazon-data')
            ->expectsOutputToContain('by period: 2026-11-01 1')
            ->expectsOutputToContain('which side: zero here 3')
            ->expectsOutputToContain('1 row(s) only in the old app, 1 of them all zeros.')
            ->assertSuccessful();
    }

    public function test_diff_pct_treats_unknown_and_zero_carefully(): void
    {
        $this->assertSame(0.0, AmazonDataComparison::diffPct(null, null));
        $this->assertSame(100.0, AmazonDataComparison::diffPct(null, 5));
        $this->assertSame(0.0, AmazonDataComparison::diffPct('0.00', 0));
        $this->assertSame(100.0, AmazonDataComparison::diffPct(1, 0));
        $this->assertEqualsWithDelta(0.5, AmazonDataComparison::diffPct(201, 200), 0.0001);
    }
}
