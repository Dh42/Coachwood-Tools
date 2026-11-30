{{--
    Net Realized Price, ported from the old app's page onto the new design.
    What Amazon actually pays us per unit: PO cost concessions (exact, from
    our own PO data) and contra-COGS deductions (from Amazon's own weekly
    cost figures). The figures come from Phase 1's weekly costs, read through
    the `amazon_weekly_costs` view; the old nrp:snapshot is gone.

    Tabs are full page loads (?tab=overview|buy_type|bulk_calc). The date
    presets are plain links; the inline "Our COGS" editor and the bulk
    calculator's product picker are in resources/js/tools/net-realized-price.js,
    with page text in #nrp-config.
--}}
@php
    use Illuminate\Support\Carbon;

    $fmtDate = fn (?string $d) => $d ? Carbon::parse($d)->format('M j, Y') : null;
    $canSeeReliability = auth()->user()?->can('tool.data-reliability');

    // Amazon's weeks run Sunday to Saturday and arrive about a week late;
    // amazon:ingest weekly-costs picks them up on Mondays. So the latest week
    // is normally 9 to 16 days old, and older than 17 days means a Monday's
    // run didn't bring a new one in.
    $latestWeekEnd = $dataRange?->mx ? Carbon::parse($dataRange->mx) : null;
    $weeksStale = $latestWeekEnd && $latestWeekEnd->lt(now()->subDays(17)->startOfDay());

    $today = now()->toDateString();
    $presets = [
        ['label' => __('4 weeks'), 'start' => now()->subWeeks(4)->toDateString(), 'end' => $today],
        ['label' => __('13 weeks'), 'start' => now()->subWeeks(13)->toDateString(), 'end' => $today],
        ['label' => __('26 weeks'), 'start' => now()->subWeeks(26)->toDateString(), 'end' => $today],
        ['label' => __('52 weeks'), 'start' => now()->subWeeks(52)->toDateString(), 'end' => $today],
        ['label' => __('This year'), 'start' => now()->startOfYear()->toDateString(), 'end' => $today],
        ['label' => __('Last year'), 'start' => now()->subYear()->startOfYear()->toDateString(), 'end' => now()->subYear()->endOfYear()->toDateString()],
    ];
    if ($dataRange?->mn) {
        $presets[] = ['label' => __('All data'), 'start' => Carbon::parse($dataRange->mn)->toDateString(), 'end' => $today];
    }

    $tabs = ['overview' => __('Overview'), 'buy_type' => __('Buy-type split'), 'bulk_calc' => __('Bulk buy calculator')];

    // Steps for elements not on the page (the empty state, another tab, the
    // calculator before it has run) are skipped by the tour.
    $tourSteps = [
        ['element' => '#nrp-empty-state', 'intro' => __('No weekly cost data has come in yet. The figures come from the daily Amazon data pipeline\'s weekly costs (amazon:ingest weekly-costs, on Mondays); the Data Reliability page shows whether it ran.')],
        ['element' => '#nrp-freshness', 'intro' => __('The weeks on file and the end of the latest one. Amazon reports whole weeks about a week late, and new weeks come in on Mondays, so the latest week is normally one to two weeks old.')],
        ['element' => '#nrp-tabs', 'intro' => __('Overview: per-ASIN net price after Amazon\'s actual reported deductions (the rate boxes only drive the Modeled/Residual self-check), plus the editable deduction-rate boxes. Buy-type split: the same numbers broken down by bulk buy / born-to-run / algorithmic PO. Bulk buy calculator: a forward-looking, nothing-saved model of what a proposed bulk purchase would net.')],
        ['element' => '#nrp-range-selector', 'intro' => __('How far back the numbers on this tab are computed over. Switching it reloads the page with that window. Each table\'s Export CSV button downloads it for this same range.')],
        ['element' => '#nrp-overview-legend', 'intro' => __('Actual is Amazon\'s own reported contra-COGS; Modeled is what the rate boxes predict; Residual = actual − modeled, a self-check that should sit near zero outside promotional events like PBDD/BFCM.')],
        ['element' => '#nrp-rate-boxes', 'intro' => __('Five editable deduction categories (freight, damage, marketing, co-op, early pay), each either "% of gross" (computed against shipped COGS directly) or "% of remainder" (computed against what\'s left after every prior rate in this order). Saving creates a new version, never edits history in place.')],
        ['element' => '#nrp-totals', 'intro' => __('Shipped units/COGS and actual vs. modeled contra-COGS, totaled across every ASIN in the current window, plus the same residual self-check as a dollar total.')],
        ['element' => '#nrp-asin-table', 'intro' => __('Per-ASIN detail. ⚠ marks an ASIN below its own COGS this period by this tool\'s own calculation; 💲 marks one also currently flagged below cost by Pricing Intelligence\'s latest scan. Agreement between the two (a period average and a live snapshot) is the strongest signal something is genuinely wrong, not just a short promo. The pencil enters or changes our COGS right here.')],
        ['element' => '#nrp-params-card', 'intro' => __('Unit basis (which PO quantity field counts as "shipped"), the variance-alert threshold, and whether below-COGS alerts are enabled, versioned the same way the rate boxes are.')],
        ['element' => '#nrp-buytype-summary', 'intro' => __('The same net-price numbers as Overview, rolled up by buy type instead of by ASIN. PO cost is exact (our own negotiated cost); contra-COGS is allocated pro-rata by unit share, since Amazon only reports it at ASIN grain, never per PO. The two are labeled separately, never blended.')],
        ['element' => '#nrp-buytype-detail', 'intro' => __('The same split at per-ASIN grain: which buy type(s) each ASIN\'s units came from and what share of its contra-COGS was allocated to each.')],
        ['element' => '#nrp-bulkcalc-legend', 'intro' => __('Pure forward math against the current rate boxes. Nothing here is saved or pulled from live data. Models three real costs of a bulk buy: the headline discount, the extra co-op liability from concentrating volume into one purchase, and pull-forward (how much normal-cadence ordering this buy displaces).')],
        ['element' => '#nrp-bulkcalc-form', 'intro' => __('Pick a product to prefill its cost, or enter your own. Cost, bulk discount %, bulk quantity and normal monthly velocity all feed the calculation below.')],
        ['element' => '#nrp-bulkcalc-result', 'intro' => __('Net price per unit regular vs. bulk, and the three-cost breakdown: discount total, co-op liability delta (a concentration effect, not a permanent increase), and how many months of normal demand this buy covers.')],
    ];

    $pageConfig = [
        't' => [
            'cogsLabel' => __('Our COGS for :asin'),
            'saveFailed' => __('Couldn\'t save. Try again.'),
        ],
    ];
@endphp
<x-layouts.app title="Net Realized Price" breadcrumb="Amazon · Margin">
    <x-slot:subtitle>{{ __('What Amazon actually pays us per unit: PO cost concessions and contra-COGS deductions, decomposed from Amazon\'s own reported figures. No internal funding data used.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="nrp-tour-btn" :steps="$tourSteps" />
        @if (Route::has('tools.marketplace-forecast.index'))
            @can('tool.marketplace-forecast')<a class="btn btn-sm" href="{{ route('tools.marketplace-forecast.index') }}">{{ __('Marketplace Forecast') }}</a>@endcan
        @endif
        @if ($latestWeekEnd)
            <span class="inline-flex flex-wrap items-center gap-2" id="nrp-freshness" data-freshness>
                <span class="label">{{ __('Weeks on file: :from – :to', ['from' => $fmtDate($dataRange->mn), 'to' => $fmtDate($dataRange->mx)]) }}</span>
                <x-status-badge :tone="$weeksStale ? 'warn' : 'good'" :icon="$weeksStale ? 'alert' : 'clock'">
                    <time datetime="{{ $latestWeekEnd->toDateString() }}" title="{{ __('amazon:ingest weekly-costs brings in new weeks on Mondays') }}">{{ $weeksStale ? __('Stale · ') : '' }}{{ __('Latest week ends :date', ['date' => $latestWeekEnd->format('M j, Y')]) }}</time>
                </x-status-badge>
            </span>
        @endif
    </x-slot:actions>

    @if (! $hasAnyData)
        <x-card>
            <x-empty-state id="nrp-empty-state" :title="__('No cost data yet')" icon="receipt">
                {{ __('The figures come from the daily Amazon data pipeline\'s weekly costs (amazon:ingest weekly-costs, on Mondays). This page fills in once a week has been brought in.') }}
                @if ($canSeeReliability)
                    <x-slot:actions>
                        <a class="btn btn-sm" href="{{ route('tools.data-reliability.index') }}">{{ __('Data Reliability') }}</a>
                    </x-slot:actions>
                @endif
            </x-empty-state>
        </x-card>
    @else
        <div class="flex flex-col gap-4">
            <x-tabs id="nrp-tabs" :tabs="$tabs" :active="$tab" :label="__('Net Realized Price sections')" />

            @if ($tab !== 'bulk_calc')
                <x-card id="nrp-range-selector">
                    <x-filter-bar :action="route('tools.net-realized-price.index')" :submit="__('Apply')">
                        <input type="hidden" name="tab" value="{{ $tab }}">
                        <label class="field">
                            <span>{{ __('From') }}</span>
                            <input type="date" name="start" id="nrp-start" value="{{ $start }}" class="input" required>
                        </label>
                        <label class="field">
                            <span>{{ __('To') }}</span>
                            <input type="date" name="end" id="nrp-end" value="{{ $end }}" class="input" required>
                        </label>
                        <x-slot:actions>
                            <nav class="flex flex-wrap gap-1 ml-auto" aria-label="{{ __('Quick ranges') }}">
                                @foreach ($presets as $preset)
                                    @php $isOn = $start === $preset['start'] && $end === $preset['end']; @endphp
                                    <a class="btn btn-sm {{ $isOn ? 'btn-primary' : '' }}" @if ($isOn) aria-current="true" @endif
                                       href="{{ route('tools.net-realized-price.index', ['tab' => $tab, 'start' => $preset['start'], 'end' => $preset['end']]) }}">{{ $preset['label'] }}</a>
                                @endforeach
                            </nav>
                        </x-slot:actions>
                    </x-filter-bar>
                    <p class="muted text-sm mt-3 mb-0">
                        {{ __('Showing :start to :end. Amazon reports whole weeks (Sun–Sat); a week is included when it starts in this range. Weeks on file: :mn through :mx. Amazon runs about a week behind.', ['start' => $fmtDate($start), 'end' => $fmtDate($end), 'mn' => $fmtDate($dataRange->mn), 'mx' => $fmtDate($dataRange->mx)]) }}
                        {{ __('The figures come from the daily Amazon data pipeline\'s weekly costs (amazon:ingest weekly-costs, on Mondays).') }}
                        @if ($canSeeReliability)
                            <a href="{{ route('tools.data-reliability.index') }}">{{ __('See Data Reliability') }}</a>
                        @endif
                    </p>
                </x-card>
            @endif
        </div>

        @if ($tab === 'overview')
            @include('tools.nrp._tab-overview')
        @elseif ($tab === 'buy_type')
            @include('tools.nrp._tab-buy-type')
        @else
            @include('tools.nrp._tab-bulk-calc')
        @endif

        <script type="application/json" id="nrp-config">@json($pageConfig)</script>
        @vite('resources/js/tools/net-realized-price.js')
    @endif
</x-layouts.app>
