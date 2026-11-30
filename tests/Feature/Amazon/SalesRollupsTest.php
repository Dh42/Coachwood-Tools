<?php

namespace Tests\Feature\Amazon;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** `amazon:rollup-sales` (Phase 3, batch 3): weekly and monthly totals from the daily facts. Every value is invented. */
class SalesRollupsTest extends TestCase
{
    use RefreshDatabase;

    private int $requestId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-10 12:00:00');
        $this->requestId = DB::table('amazon_report_requests')->insertGetId([
            'source_key' => 'vendor-sales-daily', 'source_system' => 'reports_api', 'requested_grain' => 'DAY', 'status' => 'done',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** One ASIN's sales for each day in [from, to], each day's coverage marked with $status. */
    private function days(string $from, string $to, string $asin = 'B0MADEUP01', int $units = 2, string $status = 'complete'): void
    {
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            DB::table('amazon_asin_daily_facts')->updateOrInsert(
                ['marketplace_id' => 'A2EUQ1WTGCTBG2', 'vendor_code' => 'ALL', 'asin' => $asin, 'fact_date' => $d->toDateString(), 'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING'],
                ['ordered_units' => $units, 'ordered_revenue' => $units * 10, 'shipped_units' => $units, 'shipped_revenue' => $units * 9, 'shipped_cogs' => $units * 4,
                    'customer_returns' => 0, 'sales_request_id' => $this->requestId, 'sales_quality' => $status, 'sales_observed_at' => now()],
            );
            DB::table('amazon_ingestion_coverage')->insert([
                'request_id' => $this->requestId, 'metric_family' => 'sales_daily', 'period_start' => $d->toDateString(), 'period_end' => $d->toDateString(),
                'expected_grain' => 'DAY', 'status' => $status, 'published_at' => $status === 'missing' ? null : now(),
            ]);
        }
    }

    private function rollup(string $type, string $start, string $asin = 'B0MADEUP01'): ?object
    {
        return DB::table('amazon_sales_rollups')->where('period_type', $type)->where('period_start', $start)->where('asin', $asin)->first();
    }

    public function test_whole_weeks_and_months_are_summed_from_the_days(): void
    {
        // Thursday 2026-01-29 to Saturday 2026-03-07: weeks from Sunday 02-01, and February whole.
        $this->days('2026-01-29', '2026-03-07');
        $this->days('2026-02-08', '2026-02-14', 'B0MADEUP02', 5);

        $this->artisan('amazon:rollup-sales', ['--all' => true])->expectsOutputToContain('Built 5 week(s) and 1 month(s)')->assertSuccessful();

        $week = $this->rollup('week', '2026-02-08');
        $this->assertSame(['2026-02-14', 14, 56.0, 140.0], [substr((string) $week->period_end, 0, 10), (int) $week->shipped_units, (float) $week->shipped_cogs, (float) $week->ordered_revenue]);
        $this->assertSame(35, (int) $this->rollup('week', '2026-02-08', 'B0MADEUP02')->shipped_units);
        $this->assertSame(56, (int) $this->rollup('month', '2026-02-01')->shipped_units);
        $this->assertNull($this->rollup('week', '2026-01-25'), 'the week starting before the first day is not whole');
        $this->assertNull($this->rollup('month', '2026-03-01'), 'March is not over');
    }

    public function test_a_week_with_a_missing_or_quarantined_day_is_left_out(): void
    {
        $this->days('2026-02-01', '2026-02-21');
        DB::table('amazon_ingestion_coverage')->where('period_start', '2026-02-10')->update(['status' => 'quarantined', 'published_at' => null]);
        DB::table('amazon_ingestion_coverage')->where('period_start', '2026-02-18')->delete();

        $this->artisan('amazon:rollup-sales', ['--all' => true])->expectsOutputToContain('2 period(s) skipped')->assertSuccessful();

        $this->assertNotNull($this->rollup('week', '2026-02-01'));
        $this->assertNull($this->rollup('week', '2026-02-08'));
        $this->assertNull($this->rollup('week', '2026-02-15'));
    }

    public function test_a_rebuild_takes_restated_days_and_drops_asins_with_no_rows(): void
    {
        $this->days('2026-02-01', '2026-02-07');
        $this->days('2026-02-01', '2026-02-07', 'B0MADEUP02');
        $this->artisan('amazon:rollup-sales', ['--all' => true])->assertSuccessful();

        DB::table('amazon_asin_daily_facts')->where('asin', 'B0MADEUP01')->where('fact_date', '2026-02-03')->update(['shipped_units' => 9]);
        DB::table('amazon_asin_daily_facts')->where('asin', 'B0MADEUP02')->delete();
        $this->artisan('amazon:rollup-sales')->assertSuccessful();

        $this->assertSame(21, (int) $this->rollup('week', '2026-02-01')->shipped_units);
        $this->assertNull($this->rollup('week', '2026-02-01', 'B0MADEUP02'));
    }

    public function test_it_runs_after_the_daily_sales_pull(): void
    {
        $this->assertSame('45 10 * * *', DB::table('scheduled_tasks')->where('command', 'amazon:rollup-sales')->value('cron_expression'));
    }

    public function test_unknown_cogs_on_a_day_is_never_summed_as_none(): void
    {
        // The December 2024 history grab asked for sales but not costs, so
        // COGS is unknown on those days. Summing them as nothing made the
        // month empty or short (compare:sales-views, 2026-11-29).
        $this->days('2026-01-01', '2026-02-28');
        $this->days('2026-02-08', '2026-02-14', 'B0MADEUP02');
        DB::table('amazon_asin_daily_facts')->whereIn('fact_date', ['2026-01-06', '2026-02-03', '2026-02-10'])->update(['shipped_cogs' => null]);

        // Amazon's own weekly figure for one ASIN's week, and its monthly report for February only.
        DB::table('amazon_asin_weekly_metrics')->insert(['marketplace_id' => 'A2EUQ1WTGCTBG2', 'asin' => 'B0MADEUP01', 'week_start' => '2026-02-01',
            'week_end' => '2026-02-07', 'shipped_cogs' => 55, 'costs_observed_at' => now()]);
        DB::table('amazon_sales_period_reports')->insert(['marketplace_id' => 'A2EUQ1WTGCTBG2', 'asin' => 'B0MADEUP01', 'period_type' => 'month',
            'period_start' => '2026-02-01', 'period_end' => '2026-02-28', 'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING',
            'shipped_units' => 56, 'shipped_cogs' => 230, 'ordered_revenue' => 560, 'observed_at' => now()]);

        $this->artisan('amazon:rollup-sales', ['--all' => true])->assertSuccessful();

        $this->assertSame(55.0, (float) $this->rollup('week', '2026-02-01')->shipped_cogs, 'Amazon\'s weekly figure fills the week');
        $this->assertNull($this->rollup('week', '2026-02-08', 'B0MADEUP02')->shipped_cogs, 'no weekly figure: unknown, not short');
        $this->assertSame(14, (int) $this->rollup('week', '2026-02-08', 'B0MADEUP02')->shipped_units, 'the known sums stay');
        $this->assertSame(56.0, (float) $this->rollup('week', '2026-02-15')->shipped_cogs);

        $february = $this->rollup('month', '2026-02-01');
        $this->assertSame([230.0, 'amazon_report'], [(float) $february->shipped_cogs, $february->source]);
        $this->assertNull($this->rollup('month', '2026-02-01', 'B0MADEUP02'), 'the month is Amazon\'s report, whole');
        $january = $this->rollup('month', '2026-01-01');
        $this->assertSame([null, 'daily_facts', 62], [$january->shipped_cogs, $january->source, (int) $january->shipped_units]);
    }

    public function test_months_before_the_daily_history_come_from_amazons_monthly_report(): void
    {
        // Daily history starts mid-January: December and January (not whole in
        // the daily facts) come from Amazon's monthly report, February from the days.
        $this->days('2026-01-15', '2026-02-28');
        foreach (['2025-12-01' => '2025-12-31', '2026-01-01' => '2026-01-31'] as $start => $end) {
            DB::table('amazon_sales_period_reports')->insert(['marketplace_id' => 'A2EUQ1WTGCTBG2', 'asin' => 'B0MADEUP01', 'period_type' => 'month',
                'period_start' => $start, 'period_end' => $end, 'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING',
                'shipped_units' => 70, 'shipped_cogs' => 280, 'ordered_revenue' => 700, 'observed_at' => now()]);
        }

        $this->artisan('amazon:rollup-sales', ['--all' => true])->assertSuccessful();

        $december = $this->rollup('month', '2025-12-01');
        $this->assertSame([70, 'amazon_report'], [(int) $december->shipped_units, $december->source]);
        $this->assertSame('amazon_report', $this->rollup('month', '2026-01-01')->source);
        $this->assertSame('daily_facts', $this->rollup('month', '2026-02-01')->source);
    }
}
