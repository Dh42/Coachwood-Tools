{{--
    Net PPM Monitor, ported from the old app onto the new design. Every
    figure is Amazon's own margin on our products (net PPM), never ours:
    ours is Net Realized Price. The data is Phase 1's weekly costs, read
    through the `amazon_weekly_costs` view (amazon:ingest weekly-costs).

    Tabs are links (?tab=), so each one is a full page load; only the open
    tab's partial is rendered, and the tour skips steps whose element isn't
    on the page. The old page's only inline script was this tour; the
    watchlist's signal filter is in resources/js/tools/ppm-monitor.js.

    New here (spec 12.5): the watchlist's open-price-event and
    heavy-for-its-price signals, and the watchlist settings on Parameters.
--}}
@php
    use Illuminate\Support\Carbon;

    $tabs = [
        'position' => __('PPM position'),
        'watchlist' => __('CRaP watchlist'),
        'correlation' => __('PPM vs PO volume'),
        'readiness' => __('Cost increase readiness'),
        'quadrant' => __('Our margin vs theirs'),
        'alerts' => __('Alerts'),
        'params' => __('Parameters'),
    ];
    $ranges = [4 => __('4 weeks'), 13 => __('13 weeks'), 26 => __('26 weeks'), 52 => __('52 weeks')];
    $fmtDate = fn ($d) => $d ? Carbon::parse($d)->format('M j, Y') : '—';

    // Weekly costs arrive on Mondays; the latest week is stale once it is
    // more than two weekly runs behind.
    $latestWeekEnd = $dataRange?->mx ? Carbon::parse($dataRange->mx) : null;
    $dataStale = $latestWeekEnd && $latestWeekEnd->lt(now()->subDays(17)->startOfDay());

    $tourSteps = [
        ['element' => '#ppm-whose-margin', 'intro' => __('Read this every time: everything on this page is Amazon\'s own reported margin on our products, not our profit. Ours is the Net Realized Price tool. Low or falling PPM is what makes Amazon cut orders, reject cost increases, push back on deals or move a product toward CRaP.')],
        ['element' => '#ppm-empty-state', 'intro' => __('Nothing to show yet. The figures come from the Amazon data pipeline\'s weekly costs (amazon:ingest weekly-costs, every Monday); Data Reliability shows whether that has run.')],
        ['element' => '#ppm-freshness', 'intro' => __('The weeks of Amazon cost data on file, and the end of the latest one. It turns to a warning when the latest week is more than about two weekly runs old.')],
        ['element' => '#ppm-tabs', 'intro' => __('PPM position: net PPM per product, unsupported PPM and the funding gap between them. CRaP watchlist: products ranked by how many risk signals fire at once. PPM vs PO volume: whether falling PPM is followed by fewer algorithmic POs. Cost increase readiness: what a proposed cost increase does to PPM. Our margin vs theirs: this tool joined against Net Realized Price. Alerts: worked out live. Parameters: the versioned thresholds every other tab reads.')],
        ['element' => '#ppm-range-selector', 'intro' => __('How many weeks the current tab covers, compared against the same number of weeks before it.')],

        ['element' => '#ppm-position-legend', 'intro' => __('Net PPM is Amazon\'s reported margin including our contra-COGS funding. Unsupported PPM takes that funding back out: what Amazon\'s economics look like if it stopped. Funding lift is the gap between the two; a large lift means we are effectively buying our own shelf space.')],
        ['element' => '#ppm-position-kpis', 'intro' => __('A units-weighted average across every product above the volume floor, the counts in the warning and critical bands, and how many products have negative unsupported PPM: profitable to Amazon only because of our funding.')],
        ['element' => '#ppm-position-table', 'intro' => __('Trend is the change in points against the previous window, with its main cause. Risk compares net PPM with the thresholds on the Parameters tab. Below the volume floor a product still shows its units, but no percentages.')],

        ['element' => '#ppm-watchlist-legend', 'intro' => __('Ranked by how many risk signals fire at once, not by any single figure. Two signals are new: an Amazon.ca price drop that is still open (from Pricing Intelligence), and a product that is heavy for its price, since heavy ready-to-drink cases cost Amazon more to ship than stick packs at the same price.')],
        ['element' => '#ppm-watchlist-tallies', 'intro' => __('How many products each signal flags. Click one to list only those products; All shows every product again.')],
        ['element' => '#ppm-watchlist-table', 'intro' => __('A red stripe marks a product that is below cost with a cost increase in flight: the highest-risk case. Under the signals: the cost change, the price drop\'s old and new price, and the ship weight per dollar of Amazon\'s price.')],

        ['element' => '#ppm-corr-legend', 'intro' => __('Tested on algorithmic POs only: bulk buys, born to run and manual orders are left out, since they are not Amazon\'s ordering algorithm. Product-weeks are pooled across the catalog, because no single product has enough history.')],
        ['element' => '#ppm-corr-finding', 'intro' => __('The plain-words verdict at the strongest lag tested, with r and n. Correlation, not cause: a real relationship is a reason to try PPM as a signal in the forecast, not proof that PPM drives ordering.')],

        ['element' => '#ppm-readiness-legend', 'intro' => __('Models a proposed cost increase holding Amazon\'s price, our funding and the promo discount constant. It answers whether a product has room to absorb the increase, not what Amazon will do. Always the last 13 weeks, whatever the range.')],
        ['element' => '#ppm-readiness-check', 'intro' => __('A what-if: pick a product and a proposed cost. Nothing is saved.')],
        ['element' => '#ppm-readiness-save', 'intro' => __('Saves a proposal that is really in flight. It is listed below until removed; saving another for the same ASIN replaces it.')],
        ['element' => '#ppm-readiness-table', 'intro' => __('Every saved proposal, modelled the same way as the quick check. The verdict uses the warning and critical thresholds from the Parameters tab.')],

        ['element' => '#ppm-quadrant-legend', 'intro' => __('Joins Net Realized Price (our side) with net PPM (Amazon\'s side); neither tool shows this alone. "Ours healthy" means our net per unit is still positive after Amazon\'s deductions.')],
        ['element' => '#ppm-quadrant-cards', 'intro' => __('Leave alone: both healthy. Ordering risk: ours healthy, theirs weak, so fund or resize before Amazon cuts orders. Cost increase candidate: theirs healthy, ours weak, so we have the argument. Rationalization candidate: both weak.')],

        ['element' => '#ppm-alerts-legend', 'intro' => __('Worked out live from the current position on every page load; the weekly costs are already kept, so there is no separate alert history. The volume floor applies first, so a thin-volume product never raises a false alarm.')],
        ['element' => '#ppm-alerts-table', 'intro' => __('Every alert currently firing, grouped by product, with what set it off.')],

        ['element' => '#ppm-params-form', 'intro' => __('The warning and critical PPM thresholds, the decline alert threshold and the volume floor every other tab reads. Saving adds a new version with your reason; history is never edited.')],
        ['element' => '#ppm-params-history', 'intro' => __('Every past version of the thresholds: when, who and why.')],
        ['element' => '#ppm-watchlist-params-form', 'intro' => __('The watchlist\'s heavy-for-its-price threshold: grams of ship weight per dollar of Amazon\'s price at which a product is flagged. Versioned the same way, with a reason.')],
        ['element' => '#ppm-watchlist-params-history', 'intro' => __('Every past version of the watchlist setting.')],
    ];
@endphp
<x-layouts.app title="Net PPM Monitor" breadcrumb="Amazon · Margin">
    <x-slot:subtitle>{{ __('Amazon\'s own margin on our products, not our profitability. Our margin is the Net Realized Price tool.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="ppm-tour-btn" :steps="$tourSteps" />
        <a class="btn btn-sm" href="{{ route('tools.net-realized-price.index') }}">{{ __('Net Realized Price') }}</a>
    </x-slot:actions>

    <x-notice tone="warn" id="ppm-whose-margin" :title="__('Whose margin this is:')">
        {{ __('every number on this page is Amazon\'s margin on our products (net PPM), as Amazon reports it. It is not our profit; see') }}
        <a href="{{ route('tools.net-realized-price.index') }}">{{ __('Net Realized Price') }}</a>
        {{ __('for that. We track it because low or falling PPM is what makes Amazon cut orders, reject cost increases, push back on deals or move a product toward CRaP.') }}
    </x-notice>

    @if (! $hasAnyData)
        <x-card id="ppm-empty-state">
            <x-empty-state :title="__('No PPM data yet')" icon="trend-down">
                {{ __('Net PPM comes from the Amazon data pipeline\'s weekly costs (amazon:ingest weekly-costs, every Monday). This page fills in once the first weeks have arrived.') }}
                @can('tool.data-reliability')
                    <a href="{{ route('tools.data-reliability.index') }}">{{ __('Check Data Reliability') }}</a>
                @endcan
            </x-empty-state>
        </x-card>
    @else
        <div class="flex flex-col gap-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <x-tabs id="ppm-tabs" :tabs="$tabs" :active="$tab" :label="__('Net PPM Monitor sections')" />
                <span class="inline-flex flex-wrap items-center gap-2" id="ppm-freshness" data-freshness>
                    <span class="label">{{ __('Weeks on file: :from – :to', ['from' => $fmtDate($dataRange->mn), 'to' => $fmtDate($dataRange->mx)]) }}</span>
                    <x-status-badge :tone="$dataStale ? 'warn' : 'good'" :icon="$dataStale ? 'alert' : 'clock'">
                        <time datetime="{{ $latestWeekEnd->toDateString() }}">{{ $dataStale ? __('Stale · ') : '' }}{{ __('Latest week ends :date', ['date' => $latestWeekEnd->format('M j')]) }}</time>
                    </x-status-badge>
                </span>
            </div>

            @if ($showRangePills)
                <div class="flex flex-wrap items-center gap-3">
                    <nav class="segmented segmented-inline" id="ppm-range-selector" aria-label="{{ __('Weeks covered') }}">
                        @foreach ($ranges as $weeks => $label)
                            <a href="{{ route('tools.ppm-monitor.index', ['tab' => $tab, 'weeks' => $weeks]) }}" @if ($rangeWeeks === $weeks) aria-current="true" @endif>{{ $label }}</a>
                        @endforeach
                    </nav>
                    <span class="muted text-sm">{{ __(':start – :end, against the :n weeks before.', ['start' => $fmtDate($periodStart), 'end' => $fmtDate($periodEnd), 'n' => $rangeWeeks]) }}</span>
                </div>
            @endif
        </div>

        @include('tools.ppm._tab-'.$tab)

        @if ($tab === 'watchlist')
            @vite('resources/js/tools/ppm-monitor.js')
        @endif
    @endif
</x-layouts.app>
