<?php

namespace App\Amazon\Rollups;

use App\Amazon\Ingestion\Coverage;
use App\Amazon\Ingestion\Source;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Weekly and monthly sales per ASIN, rolled up from Phase 1's daily facts
 * into `amazon_sales_rollups` (spec 7.2). Amazon Sales Trends reads it.
 *
 * - Weeks run Sunday to Saturday, as Amazon's weekly report; months are
 *   calendar months.
 * - A period is built only when every day in it is usable in the ledger
 *   (Coverage: complete, provisional or partial). A week with a missing,
 *   quarantined or never-pulled day is left out, never shown short.
 * - Each build replaces the period's rows, so a restated day changes its
 *   week and month on the next build, and an ASIN that no longer has a row
 *   drops out.
 * - Only RETAIL in the MANUFACTURING view, as the old app's sales report.
 * - A month before the daily history starts (Amazon's two-year limit) is
 *   taken from Amazon's own monthly report (`amazon_sales_period_reports`,
 *   copied from the old app), so Sales Trends keeps the months it had.
 * - A sum with an unknown day in it is unknown, never short. The December
 *   2024 history grab asked for sales but not costs (2024-11-28 to
 *   2025-01-04), so COGS is unknown on those days: such a week takes
 *   Amazon's weekly COGS (the costs family) where there is one, and such a
 *   month takes Amazon's monthly report whole.
 */
final class SalesRollups
{
    public const FAMILY = 'sales_daily';

    public const SUMS = ['ordered_units', 'ordered_revenue', 'shipped_units', 'shipped_revenue', 'shipped_cogs', 'customer_returns'];

    /** Sales Trends' three metrics: a month with one of them unknown is taken from Amazon's report when it has the month. */
    public const CHECKED = ['shipped_units', 'shipped_cogs', 'ordered_revenue'];

    /**
     * @param  ?CarbonImmutable  $from  the earliest day to rebuild from (its whole week and month); null = all history
     * @return array{weeks: int, months: int, skipped: int, rows: int}
     */
    public function build(?CarbonImmutable $from = null): array
    {
        $range = DB::table('amazon_asin_daily_facts')->whereNotNull('sales_observed_at')
            ->selectRaw('MIN(fact_date) AS mn, MAX(fact_date) AS mx')->first();
        $report = ['weeks' => 0, 'months' => 0, 'skipped' => 0, 'rows' => 0];
        if ($from === null) {
            $report['rows'] += $this->monthsFromAmazonReport($range?->mn !== null ? CarbonImmutable::parse($range->mn) : null, $report);
        }
        if ($range === null || $range->mn === null) {
            return $report;
        }
        $first = CarbonImmutable::parse($range->mn);
        $last = CarbonImmutable::parse($range->mx);
        if ($from !== null && $from->gt($first)) {
            $first = $from;
        }

        foreach ($this->periods($first, $last) as [$type, $start, $end]) {
            if (! Coverage::isAvailable(self::FAMILY, Source::DAY, $start, $end)) {
                $report['skipped']++;

                continue;
            }
            $report['rows'] += $this->buildPeriod($type, $start, $end);
            $report[$type === 'week' ? 'weeks' : 'months']++;
        }

        return $report;
    }

    /**
     * Every whole week and month that starts on or after the week/month
     * containing $first and ends on or before $last.
     *
     * @return list<array{0: string, 1: CarbonImmutable, 2: CarbonImmutable}>
     */
    public function periods(CarbonImmutable $first, CarbonImmutable $last): array
    {
        $out = [];
        for ($start = $first->startOfWeek(CarbonImmutable::SUNDAY); $start->addDays(6)->lte($last); $start = $start->addWeek()) {
            $out[] = ['week', $start, $start->addDays(6)];
        }
        for ($start = $first->startOfMonth(); $start->endOfMonth()->startOfDay()->lte($last); $start = $start->addMonthNoOverflow()) {
            $out[] = ['month', $start, $start->endOfMonth()->startOfDay()];
        }

        return $out;
    }

    /**
     * Months that end before the first whole month of daily facts, from
     * Amazon's monthly report.
     *
     * @param  array{weeks: int, months: int, skipped: int, rows: int}  $report
     */
    private function monthsFromAmazonReport(?CarbonImmutable $firstDay, array &$report): int
    {
        $firstDailyMonth = $firstDay === null ? null
            : ($firstDay->day === 1 ? $firstDay : $firstDay->addMonthNoOverflow()->startOfMonth());
        $starts = $this->reportMonths()
            ->when($firstDailyMonth !== null, fn ($q) => $q->where('period_start', '<', $firstDailyMonth->toDateString()))
            ->distinct()->pluck('period_start')->map(fn ($d) => substr((string) $d, 0, 10))->unique();

        $rows = 0;
        foreach ($starts as $start) {
            $rows += $this->replace('month', $start, $this->reportRows($start));
            $report['months']++;
        }

        return $rows;
    }

    private function reportMonths(): Builder
    {
        return DB::table('amazon_sales_period_reports')->where('period_type', 'month')
            ->where('selling_program', 'RETAIL')->where('distributor_view', 'MANUFACTURING');
    }

    /** @return list<array<string, mixed>> Amazon's monthly report for the month starting $start, as rollup rows */
    private function reportRows(string $start): array
    {
        $now = now();

        return $this->reportMonths()->whereDate('period_start', $start)
            ->get(array_merge(['asin', 'period_end'], self::SUMS))
            ->map(fn ($r) => [
                'asin' => $r->asin, 'period_type' => 'month', 'period_start' => $start, 'period_end' => substr((string) $r->period_end, 0, 10),
                'source' => 'amazon_report', 'built_at' => $now,
            ] + array_combine(self::SUMS, array_map(fn ($c) => $r->{$c}, self::SUMS)))->all();
    }

    private function buildPeriod(string $type, CarbonImmutable $start, CarbonImmutable $end): int
    {
        // A sum over days with an unknown day is unknown, not short.
        $sums = implode(', ', array_map(fn ($c) => "CASE WHEN COUNT({$c}) = COUNT(*) THEN SUM({$c}) END AS {$c}", self::SUMS));
        $rows = DB::table('amazon_asin_daily_facts')
            ->whereBetween('fact_date', [$start->toDateString(), $end->toDateString()])
            ->where('selling_program', 'RETAIL')->where('distributor_view', 'MANUFACTURING')
            ->whereNotNull('sales_observed_at')
            ->groupBy('asin')->selectRaw("asin, {$sums}")->get();

        $unknown = $rows->filter(fn ($r) => collect(self::CHECKED)->contains(fn ($c) => $r->{$c} === null));
        if ($type === 'month' && $unknown->isNotEmpty()) {
            $report = $this->reportRows($start->toDateString());
            if ($report !== []) {
                return $this->replace('month', $start->toDateString(), $report);
            }
        }
        $weeklyCogs = $type === 'week' && $unknown->isNotEmpty() ? $this->weeklyCogs($start, $rows->whereNull('shipped_cogs')->pluck('asin')->all()) : [];

        $now = now();
        $values = $rows->map(fn ($r) => [
            'asin' => $r->asin, 'period_type' => $type, 'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(),
            'source' => 'daily_facts', 'built_at' => $now,
        ] + array_combine(self::SUMS, array_map(fn ($c) => $c === 'shipped_cogs' ? ($r->{$c} ?? $weeklyCogs[$r->asin] ?? null) : $r->{$c}, self::SUMS)))->all();

        return $this->replace($type, $start->toDateString(), $values);
    }

    /**
     * Amazon's own shipped COGS for the week (the costs family), for ASINs
     * whose daily COGS is unknown on a day.
     *
     * @param  list<string>  $asins
     * @return array<string, mixed> asin => shipped COGS
     */
    private function weeklyCogs(CarbonImmutable $start, array $asins): array
    {
        return $asins === [] ? [] : DB::table('amazon_asin_weekly_metrics')
            ->where('vendor_code', 'ALL')->whereDate('week_start', $start->toDateString())
            ->whereNotNull('costs_observed_at')->whereNotNull('shipped_cogs')->whereIn('asin', $asins)
            ->pluck('shipped_cogs', 'asin')->all();
    }

    /** @param  list<array<string, mixed>>  $values  replaces every row of the period */
    private function replace(string $type, string $start, array $values): int
    {
        DB::transaction(function () use ($type, $start, $values) {
            DB::table('amazon_sales_rollups')->where('period_type', $type)->where('period_start', $start)->delete();
            foreach (array_chunk($values, 500) as $chunk) {
                DB::table('amazon_sales_rollups')->insert($chunk);
            }
        });

        return count($values);
    }
}
