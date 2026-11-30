{{--
    Amazon Sales Trends, ported from the old app onto the new design.

    The figures are this app's own weekly (Sunday to Saturday) and monthly
    totals per ASIN, built from the daily Amazon sales data by
    amazon:rollup-sales (daily, 10:45 UTC) into amazon_sales_rollups. They
    replace the old app's weekly and monthly report pull. A week or month is
    built only once every day in it has been pulled, so the latest week can
    trail the daily data by a few days.

    Tabs are links (?tab=), so each one is a full page load and only the open
    tab's partial is rendered; the tour skips steps whose element isn't on
    the page. The charts, sparklines and the group picker's auto-submit are
    in resources/js/tools/amazon-sales-tracking.js; labels are in #ast-config.

    The controller passes no freshness value, so the latest complete week
    (and the two periods the movers and mix share compare) are read here.
--}}
@php
    use App\Services\AmazonSalesTracking\SalesAggregationService;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Facades\DB;

    $metricLabels = ['units' => __('Units'), 'shipped_cogs' => __('Shipped COGS'), 'ordered_revenue' => __('Ordered revenue')];
    $periodLabels = ['week' => __('Weekly'), 'month' => __('Monthly')];
    $metricLabel = SalesAggregationService::metricLabel($metric);
    $baseParams = array_filter([
        'tab' => $tab, 'group' => request('group'), 'dimension' => request('dimension'), 'indexed' => request('indexed'),
        'row_dimension' => request('row_dimension'), 'col_dimension' => request('col_dimension'),
    ], fn ($v) => $v !== null && $v !== '');

    // Number formatting for the chosen metric: units are whole numbers,
    // COGS and revenue are dollars (CAD).
    $isMoney = $metric !== 'units';
    $decimals = $isMoney ? 2 : 0;
    $fmt = fn ($v) => $v === null ? '—' : ($isMoney ? '$' : '').number_format((float) $v, $decimals);
    $fmtDelta = fn ($v) => ((float) $v >= 0 ? '+' : '-').$fmt(abs((float) $v));
    $deltaClass = fn ($v) => (float) $v > 0 ? 'delta-up' : ((float) $v < 0 ? 'delta-down' : 'muted');

    // Chart labels: a week by its Sunday, a month by its name.
    $periodTick = fn ($d) => $periodType === 'week' ? Carbon::parse($d)->format('M j, Y') : Carbon::parse($d)->format('M Y');

    // Freshness: the weeks on file and the end of the latest complete one.
    $weekRange = DB::table('amazon_sales_rollups')->where('period_type', 'week')
        ->selectRaw('MIN(period_start) as mn, MAX(period_end) as mx')->first();
    $hasData = DB::table('amazon_sales_rollups')->exists();
    $latestWeekEnd = $weekRange?->mx ? Carbon::parse($weekRange->mx) : null;
    $dataStale = $latestWeekEnd && $latestWeekEnd->lt(now()->subDays(10)->startOfDay());

    // The two latest periods of the chosen grain: what Movers and the mix
    // share compare (the service compares the same two).
    $comparedPeriods = DB::table('amazon_sales_rollups')->where('period_type', $periodType)
        ->distinct()->orderByDesc('period_start')->limit(2)->pluck('period_start')->all();
    $comparison = match (true) {
        count($comparedPeriods) < 2 => null,
        $periodType === 'week' => __('Week of :current against week of :prior', [
            'current' => Carbon::parse($comparedPeriods[0])->format('M j, Y'), 'prior' => Carbon::parse($comparedPeriods[1])->format('M j, Y'),
        ]),
        default => __(':current against :prior', [
            'current' => Carbon::parse($comparedPeriods[0])->format('F Y'), 'prior' => Carbon::parse($comparedPeriods[1])->format('F Y'),
        ]),
    };

    $tourSteps = [
        ['element' => '#ast-nav-tabs', 'intro' => __('Movers, Group trend, Dimension breakdown and Cross-tab are the four report views. Groups is where dimensions and groups (flavour, format, size, product line) are created and products assigned. Products lists every ASIN with its group memberships, and can show only those not yet in a group.')],
        ['element' => '#ast-empty-state', 'intro' => __('No weekly or monthly totals yet. They are built each morning from the daily Amazon sales data; Data Reliability shows whether the daily pull is running.')],
        ['element' => '#ast-freshness', 'intro' => __('The weeks on file and the end of the latest complete week. It turns to a warning when the latest week ended more than 10 days ago.')],
        ['element' => '#ast-data-source', 'intro' => __('Where the numbers come from: weekly (Sunday to Saturday) and monthly totals built from the daily Amazon sales data. A week or month only appears once every day in it has been pulled, so a week with a missing day stays off the page until the day arrives.')],
        ['element' => '#ast-metric-period-toggle', 'intro' => __('Switches every report between units, shipped COGS and ordered revenue, and between weekly and monthly totals. The choice carries across the report tabs.')],
        ['element' => '#ast-movers-dimension-filter', 'intro' => __('Restrict the movers list to one dimension, or leave it on All dimensions to see every group at once.')],
        ['element' => '#ast-movers-table', 'intro' => __('Sorted by contribution to change (the actual unit or dollar change), not percent: a 300% jump on a 4-unit group never outranks a real mover. Percent is a secondary column, shown as — when the earlier period is too small for a percentage to mean anything.')],
        ['element' => '#ast-trend-picker', 'intro' => __('Pick any group from any dimension to chart its trend.')],
        ['element' => '#ast-trend-chart', 'intro' => __('The latest 12 periods, the 12 periods before them, and the same point a year earlier, all in the metric and grain chosen above.')],
        ['element' => '#ast-trend-members', 'intro' => __('Every ASIN in this group, with its own recent sparkline and latest period-over-period change: shows whether the group\'s trend is broad or driven by one product.')],
        ['element' => '#ast-dimension-picker', 'intro' => __('Pick a dimension, and switch between stacked (composition over time) and indexed to 100 (shape regardless of size). The chart shows the six largest groups in the latest period and folds the rest into Other; the table below always lists every group.')],
        ['element' => '#ast-dimension-table', 'intro' => __('Mix share: each group\'s percent of the dimension\'s own total, this period against the one before. Often more useful than the absolute number: a group can be down while its share of the category holds steady, or the other way round.')],
        ['element' => '#ast-cross-tab-pickers', 'intro' => __('Pick any two dimensions for the rows and columns. Flavour × format is the default, but any pair works (product line × size, say).')],
        ['element' => '#ast-cross-tab-grid', 'intro' => __('Each cell is the metric for that row and column, with the change from the period before beneath it. A cell has a value only if at least one ASIN is in both the row group and the column group: this is where a flavour growing in one format but shrinking in another shows up.')],
    ];

    $pageConfig = [
        'money' => $isMoney,
        'decimals' => $decimals,
        't' => [
            'current' => __('Latest 12'),
            'priorPeriod' => __('12 periods earlier'),
            'priorYear' => __('A year earlier'),
            'other' => __('Other'),
        ],
    ];
@endphp
<x-layouts.app title="Amazon Sales Trends" breadcrumb="Amazon · Sales">
    <x-slot:subtitle>{{ __('Amazon Vendor Central sales trended by product group (flavour, format, size, product line) instead of one ASIN at a time.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="ast-tour-btn" :steps="$tourSteps" />
        <a class="btn btn-sm" href="{{ route('tools.amazon-sales-tracking.groups.index') }}">{{ __('Edit groups') }}</a>
    </x-slot:actions>

    <div class="flex flex-col gap-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            @include('tools.amazon-sales-tracking._nav')
            @if ($latestWeekEnd)
                <span class="inline-flex flex-wrap items-center gap-2" id="ast-freshness" data-freshness>
                    <span class="label">{{ __('Weeks on file: :from – :to', ['from' => Carbon::parse($weekRange->mn)->format('M j, Y'), 'to' => $latestWeekEnd->format('M j, Y')]) }}</span>
                    <x-status-badge :tone="$dataStale ? 'warn' : 'good'" :icon="$dataStale ? 'alert' : 'clock'">
                        <time datetime="{{ $latestWeekEnd->toDateString() }}">{{ $dataStale ? __('Stale · ') : '' }}{{ __('Latest week ends :date', ['date' => $latestWeekEnd->format('M j')]) }}</time>
                    </x-status-badge>
                </span>
            @endif
        </div>

        @if ($hasData)
            <div class="flex flex-wrap items-center gap-3" id="ast-metric-period-toggle">
                <nav class="segmented segmented-wrap" aria-label="{{ __('Metric') }}">
                    @foreach ($metricLabels as $value => $label)
                        <a href="{{ route('tools.amazon-sales-tracking.index', ['metric' => $value, 'period' => $periodType] + $baseParams) }}" @if ($metric === $value) aria-current="true" @endif>{{ $label }}</a>
                    @endforeach
                </nav>
                <nav class="segmented segmented-wrap" aria-label="{{ __('Grain') }}">
                    @foreach ($periodLabels as $value => $label)
                        <a href="{{ route('tools.amazon-sales-tracking.index', ['metric' => $metric, 'period' => $value] + $baseParams) }}" @if ($periodType === $value) aria-current="true" @endif>{{ $label }}</a>
                    @endforeach
                </nav>
            </div>

            <p class="muted text-sm" id="ast-data-source">
                {{ __('Weekly (Sunday to Saturday) and monthly totals, built each morning from the daily Amazon sales data. A week or month is shown only once every day in it has been pulled. History reaches back about two years, for weeks as well as months.') }}
                @can('tool.data-reliability')
                    <a href="{{ route('tools.data-reliability.index') }}">{{ __('Check Data Reliability') }}</a>
                @endcan
            </p>
        @endif
    </div>

    @unless ($hasData)
        <x-card id="ast-empty-state">
            <x-empty-state :title="__('No sales totals yet')" icon="trend-up">
                {{ __('The weekly (Sunday to Saturday) and monthly totals are built each morning from the daily Amazon sales data (amazon:rollup-sales, 10:45 UTC). A week or month appears once every day in it has been pulled. Product groups can be set up in the meantime.') }}
                @can('tool.data-reliability')
                    <a href="{{ route('tools.data-reliability.index') }}">{{ __('Check Data Reliability') }}</a>
                @endcan
            </x-empty-state>
        </x-card>
    @endunless

    @include('tools.amazon-sales-tracking._tab-'.$tab)

    <script type="application/json" id="ast-config">@json($pageConfig)</script>
    @vite('resources/js/tools/amazon-sales-tracking.js')
</x-layouts.app>
