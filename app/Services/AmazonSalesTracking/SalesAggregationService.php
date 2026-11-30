<?php

namespace App\Services\AmazonSalesTracking;

use App\Models\ProductGroup;
use App\Models\ProductGroupDimension;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3, batch 3: reads `amazon_sales_rollups` (weekly and monthly totals
 * built from Phase 1's daily facts by `amazon:rollup-sales`) in place of the
 * old app's `amazon_vendor_sales`, with the same column names. The queries
 * are otherwise the old app's.
 *
 * Shared query layer behind every reporting screen (group trend, dimension
 * breakdown, movers, cross-tab) — all of it is `amazon_sales_rollups`
 * summed through the `product_group_members` pivot, grouped by
 * `period_start`. One place for the metric-column mapping and the
 * period-shifting math (prior period / prior year) so each screen's
 * controller stays a thin read of this service's output.
 *
 * Metric toggle is exactly the three the brief's own "Decided constraints"
 * table names — units (`shipped_units`), shipped COGS (`shipped_cogs`),
 * ordered revenue (`ordered_revenue`) — not the `orderedUnits` alternative
 * the Data Source section separately footnotes as "available"; that's a
 * data-capture nuance (both are stored), not a fourth UI toggle the
 * brief's own constraints table asks for.
 *
 * "Prior year" is exactly N periods earlier in the same series (52 for
 * week, 12 for month) — not a calendar-aligned "same ISO week last year"
 * lookup, which week-boundary drift makes meaningfully harder to get
 * right and the brief doesn't ask for that precision.
 *
 * The three "latest two distinct period_start values" queries below
 * (dimensionBreakdown, movers, crossTab) deliberately pass the raw
 * plucked value straight into a later `where('period_start', ...)`
 * rather than reformatting it through `Carbon::parse()->toDateString()`
 * first — the same root cause as a real bug already caught once in
 * VendorSalesSyncService's own upsert: a `date`-cast column doesn't
 * reliably read back as a bare `Y-m-d` string on every driver (SQLite
 * under this app's own test suite returns a full datetime string), so
 * reformatting before re-querying silently never matches and returns an
 * empty result — caught here by a test asserting real ranking output, not
 * by inspection.
 */
class SalesAggregationService
{
    private const METRIC_COLUMNS = [
        'units' => 'shipped_units',
        'shipped_cogs' => 'shipped_cogs',
        'ordered_revenue' => 'ordered_revenue',
    ];

    public static function metricColumn(string $metric): string
    {
        return self::METRIC_COLUMNS[$metric] ?? self::METRIC_COLUMNS['units'];
    }

    public static function metricLabel(string $metric): string
    {
        return match ($metric) {
            'shipped_cogs' => 'Shipped COGS',
            'ordered_revenue' => 'Ordered Revenue',
            default => 'Units',
        };
    }

    /**
     * @return array<string, float> period_start (Y-m-d) => summed metric, only periods with at least one row
     */
    public function groupSeries(int $groupId, string $metric, string $periodType, ?Carbon $since = null): array
    {
        $column = self::metricColumn($metric);

        $query = DB::table('amazon_sales_rollups')
            ->join('product_group_members', 'product_group_members.asin', '=', 'amazon_sales_rollups.asin')
            ->where('product_group_members.group_id', $groupId)
            ->where('amazon_sales_rollups.period_type', $periodType)
            ->groupBy('amazon_sales_rollups.period_start')
            ->orderBy('amazon_sales_rollups.period_start')
            // A period with an unknown value (COGS before 2025-01-05 with no
            // weekly figure from Amazon) is a gap in the chart, not a short total.
            ->select('amazon_sales_rollups.period_start', DB::raw("CASE WHEN COUNT({$column}) = COUNT(*) THEN SUM({$column}) END as total"));

        if ($since !== null) {
            $query->where('amazon_sales_rollups.period_start', '>=', $since->toDateString());
        }

        return $query->get()->whereNotNull('total')->mapWithKeys(fn ($row) => [
            Carbon::parse($row->period_start)->toDateString() => (float) $row->total,
        ])->all();
    }

    /**
     * The trend chart's three lines: current trailing window, the same
     * window shifted back one window-length ("prior period"), and shifted
     * back 52/12 periods ("prior year") — each queried independently so a
     * gap in one doesn't distort another.
     *
     * @return array{current: array<string,float>, prior_period: array<string,float>, prior_year: array<string,float>, periods: list<string>}
     */
    public function groupTrend(ProductGroup $group, string $metric, string $periodType, int $periods = 12): array
    {
        $step = $periodType === 'week' ? 'subWeeks' : 'subMonthsNoOverflow';
        $yearOffset = $periodType === 'week' ? 52 : 12;

        $allCurrent = $this->groupSeries($group->id, $metric, $periodType);
        $orderedDates = array_keys($allCurrent);
        sort($orderedDates);
        $recentDates = array_slice($orderedDates, -$periods);

        $current = array_intersect_key($allCurrent, array_flip($recentDates));

        $priorPeriod = [];
        $priorYear = [];
        foreach ($recentDates as $date) {
            $carbon = Carbon::parse($date);
            $priorPeriodDate = $carbon->copy()->{$step}($periods)->toDateString();
            $priorYearDate = $carbon->copy()->{$step}($yearOffset)->toDateString();
            $priorPeriod[$date] = $allCurrent[$priorPeriodDate] ?? null;
            $priorYear[$date] = $allCurrent[$priorYearDate] ?? null;
        }

        return ['current' => $current, 'prior_period' => $priorPeriod, 'prior_year' => $priorYear, 'periods' => $recentDates];
    }

    /**
     * Per-member-ASIN breakdown beneath the trend chart — each row's own
     * trailing series (for a sparkline) and the latest-vs-prior delta.
     *
     * @return list<array{asin: string, title: string, series: array<string,float>, latest: float, prior: ?float, delta_pct: ?float}>
     */
    public function groupMemberBreakdown(ProductGroup $group, string $metric, string $periodType, int $periods = 8): array
    {
        $column = self::metricColumn($metric);

        $rows = DB::table('amazon_sales_rollups')
            ->join('product_group_members', 'product_group_members.asin', '=', 'amazon_sales_rollups.asin')
            ->join('products', 'products.asin', '=', 'amazon_sales_rollups.asin')
            ->where('product_group_members.group_id', $group->id)
            ->where('amazon_sales_rollups.period_type', $periodType)
            ->orderBy('amazon_sales_rollups.period_start')
            ->select('amazon_sales_rollups.asin', 'products.title', 'amazon_sales_rollups.period_start', DB::raw("{$column} as value"))
            ->get()
            ->groupBy('asin');

        $members = [];
        foreach ($rows as $asin => $asinRows) {
            $series = $asinRows->mapWithKeys(fn ($r) => [Carbon::parse($r->period_start)->toDateString() => (float) $r->value])->all();
            $dates = array_keys($series);
            sort($dates);
            $recent = array_slice($dates, -$periods);
            $trimmedSeries = array_intersect_key($series, array_flip($recent));

            $latest = $recent === [] ? 0.0 : $trimmedSeries[end($recent)];
            $prior = count($recent) >= 2 ? $trimmedSeries[$recent[count($recent) - 2]] : null;
            $deltaPct = ($prior !== null && $prior != 0.0) ? round((($latest - $prior) / abs($prior)) * 100, 1) : null;

            $members[] = [
                'asin' => $asin,
                'title' => $asinRows->first()->title,
                'series' => $trimmedSeries,
                'latest' => $latest,
                'prior' => $prior,
                'delta_pct' => $deltaPct,
            ];
        }

        usort($members, fn ($a, $b) => $b['latest'] <=> $a['latest']);

        return $members;
    }

    /**
     * Multi-period series per group in a dimension — the "stacked
     * absolute, or indexed-to-100" chart. Indexing (each group's own
     * series divided by its own first-available value in the window,
     * times 100) is done client-side from these same absolute numbers,
     * not computed twice server-side.
     *
     * @return array{periods: list<string>, series: array<string, array<string,float>>}
     */
    public function dimensionTrend(ProductGroupDimension $dimension, string $metric, string $periodType, int $periods = 12): array
    {
        $groups = $dimension->groups()->orderBy('sort_order')->orderBy('name')->get();

        $allDates = [];
        $seriesByGroup = [];
        foreach ($groups as $group) {
            $series = $this->groupSeries($group->id, $metric, $periodType);
            if ($series === []) {
                continue;
            }
            $seriesByGroup[$group->name] = $series;
            $allDates = array_merge($allDates, array_keys($series));
        }

        $allDates = array_values(array_unique($allDates));
        sort($allDates);
        $recentDates = array_slice($allDates, -$periods);

        $trimmed = [];
        foreach ($seriesByGroup as $name => $series) {
            $trimmed[$name] = array_intersect_key($series, array_flip($recentDates));
        }

        return ['periods' => $recentDates, 'series' => $trimmed];
    }

    /**
     * Dimension breakdown: every group in a dimension, two comparable
     * periods (the latest available and the one immediately before it),
     * plus each group's share of the dimension's own total for both —
     * the "mix share" the brief calls out as the answer that actually
     * matters, sitting alongside the absolute numbers.
     *
     * @return list<array{group: ProductGroup, current: float, prior: ?float, current_share: float, prior_share: ?float}>
     */
    public function dimensionBreakdown(ProductGroupDimension $dimension, string $metric, string $periodType): array
    {
        $column = self::metricColumn($metric);

        $periodDates = DB::table('amazon_sales_rollups')
            ->where('period_type', $periodType)
            ->distinct()
            ->orderByDesc('period_start')
            ->limit(2)
            ->pluck('period_start')
            ->all();

        [$currentDate, $priorDate] = [$periodDates[0] ?? null, $periodDates[1] ?? null];

        $totalsByGroup = fn (?string $date) => $date === null ? [] : DB::table('amazon_sales_rollups')
            ->join('product_group_members', 'product_group_members.asin', '=', 'amazon_sales_rollups.asin')
            ->join('product_groups', 'product_groups.id', '=', 'product_group_members.group_id')
            ->where('product_groups.dimension_id', $dimension->id)
            ->where('amazon_sales_rollups.period_type', $periodType)
            ->where('amazon_sales_rollups.period_start', $date)
            ->groupBy('product_group_members.group_id')
            ->select('product_group_members.group_id', DB::raw("SUM({$column}) as total"))
            ->pluck('total', 'group_id')
            ->map(fn ($v) => (float) $v)
            ->all();

        $currentTotals = $totalsByGroup($currentDate);
        $priorTotals = $totalsByGroup($priorDate);
        $currentDimTotal = array_sum($currentTotals) ?: null;
        $priorDimTotal = array_sum($priorTotals) ?: null;

        $groups = $dimension->groups()->orderBy('sort_order')->orderBy('name')->get();
        $rows = [];
        foreach ($groups as $group) {
            $current = $currentTotals[$group->id] ?? 0.0;
            $prior = array_key_exists($group->id, $priorTotals) ? $priorTotals[$group->id] : null;

            $rows[] = [
                'group' => $group,
                'current' => $current,
                'prior' => $prior,
                'current_share' => $currentDimTotal ? round($current / $currentDimTotal * 100, 1) : 0.0,
                'prior_share' => ($prior !== null && $priorDimTotal) ? round($prior / $priorDimTotal * 100, 1) : null,
            ];
        }

        return $rows;
    }

    /**
     * Every group's period-over-period delta, sorted by contribution to
     * change (absolute dollar/unit delta) rather than percent change, per
     * the brief's explicit instruction — a 300% jump on a 4-unit SKU must
     * never outrank a real, large mover just because its percentage looks
     * dramatic. `MIN_BASE_FOR_PERCENT` suppresses the percent column
     * (rendered as a dash) below a minimum base volume, for the same
     * "don't let a tiny denominator lie" reason.
     *
     * @return list<array{group: ProductGroup, current: float, prior: float, delta: float, delta_pct: ?float}>
     */
    public function movers(string $metric, string $periodType, ?ProductGroupDimension $dimension = null): array
    {
        $column = self::metricColumn($metric);
        $minBaseForPercent = 10.0;

        $periodDates = DB::table('amazon_sales_rollups')
            ->where('period_type', $periodType)
            ->distinct()
            ->orderByDesc('period_start')
            ->limit(2)
            ->pluck('period_start')
            ->all();
        [$currentDate, $priorDate] = [$periodDates[0] ?? null, $periodDates[1] ?? null];
        if ($currentDate === null) {
            return [];
        }

        $totalsByGroup = function (?string $date) use ($column, $periodType, $dimension) {
            if ($date === null) {
                return [];
            }
            $query = DB::table('amazon_sales_rollups')
                ->join('product_group_members', 'product_group_members.asin', '=', 'amazon_sales_rollups.asin')
                ->join('product_groups', 'product_groups.id', '=', 'product_group_members.group_id')
                ->where('amazon_sales_rollups.period_type', $periodType)
                ->where('amazon_sales_rollups.period_start', $date)
                ->groupBy('product_group_members.group_id')
                ->select('product_group_members.group_id', DB::raw("SUM({$column}) as total"));

            if ($dimension !== null) {
                $query->where('product_groups.dimension_id', $dimension->id);
            }

            return $query->pluck('total', 'group_id')->map(fn ($v) => (float) $v)->all();
        };

        $currentTotals = $totalsByGroup($currentDate);
        $priorTotals = $totalsByGroup($priorDate);

        $groupIds = array_unique(array_merge(array_keys($currentTotals), array_keys($priorTotals)));
        $groups = ProductGroup::whereIn('id', $groupIds)->get()->keyBy('id');

        $rows = [];
        foreach ($groupIds as $groupId) {
            if (! $groups->has($groupId)) {
                continue;
            }
            $current = $currentTotals[$groupId] ?? 0.0;
            $prior = $priorTotals[$groupId] ?? 0.0;
            $delta = $current - $prior;
            $deltaPct = abs($prior) >= $minBaseForPercent ? round(($delta / abs($prior)) * 100, 1) : null;

            $rows[] = ['group' => $groups[$groupId], 'current' => $current, 'prior' => $prior, 'delta' => $delta, 'delta_pct' => $deltaPct];
        }

        usort($rows, fn ($a, $b) => abs($b['delta']) <=> abs($a['delta']));

        return $rows;
    }

    /**
     * Flavour x format grid (or any two dimensions) — one metric, current
     * period + delta per cell. Only ASINs carrying a membership in BOTH
     * dimensions populate a cell; an ASIN with only one of the two simply
     * never contributes to this grid, which is correct (nothing to
     * cross-tabulate it against).
     *
     * @return array{row_groups: list<ProductGroup>, col_groups: list<ProductGroup>, cells: array<int, array<int, array{current: float, delta: float}>>}
     */
    public function crossTab(ProductGroupDimension $rowDimension, ProductGroupDimension $colDimension, string $metric, string $periodType): array
    {
        $column = self::metricColumn($metric);

        $periodDates = DB::table('amazon_sales_rollups')
            ->where('period_type', $periodType)
            ->distinct()
            ->orderByDesc('period_start')
            ->limit(2)
            ->pluck('period_start')
            ->all();
        [$currentDate, $priorDate] = [$periodDates[0] ?? null, $periodDates[1] ?? null];

        $rowGroups = $rowDimension->groups()->orderBy('sort_order')->orderBy('name')->get();
        $colGroups = $colDimension->groups()->orderBy('sort_order')->orderBy('name')->get();

        $cellTotals = function (?string $date) use ($column, $periodType, $rowDimension, $colDimension) {
            if ($date === null) {
                return collect();
            }

            return DB::table('amazon_sales_rollups')
                ->join('product_group_members as row_pgm', 'row_pgm.asin', '=', 'amazon_sales_rollups.asin')
                ->join('product_groups as row_pg', 'row_pg.id', '=', 'row_pgm.group_id')
                ->join('product_group_members as col_pgm', 'col_pgm.asin', '=', 'amazon_sales_rollups.asin')
                ->join('product_groups as col_pg', 'col_pg.id', '=', 'col_pgm.group_id')
                ->where('row_pg.dimension_id', $rowDimension->id)
                ->where('col_pg.dimension_id', $colDimension->id)
                ->where('amazon_sales_rollups.period_type', $periodType)
                ->where('amazon_sales_rollups.period_start', $date)
                ->groupBy('row_pg.id', 'col_pg.id')
                ->select('row_pg.id as row_id', 'col_pg.id as col_id', DB::raw("SUM({$column}) as total"))
                ->get();
        };

        $currentRows = $cellTotals($currentDate);
        $priorRows = $cellTotals($priorDate)->keyBy(fn ($r) => "{$r->row_id}:{$r->col_id}");

        $cells = [];
        foreach ($currentRows as $row) {
            $current = (float) $row->total;
            $priorRow = $priorRows->get("{$row->row_id}:{$row->col_id}");
            $prior = $priorRow !== null ? (float) $priorRow->total : 0.0;

            $cells[$row->row_id][$row->col_id] = ['current' => $current, 'delta' => $current - $prior];
        }

        return ['row_groups' => $rowGroups->all(), 'col_groups' => $colGroups->all(), 'cells' => $cells];
    }
}
