{{--
    Geo Sales Intelligence, ported from the old app onto the new design.
    Regional Amazon.ca sell-through (shipped units and revenue) from
    geo_sales_current, read against Pricing Intelligence's latest scan.
    The data comes from geo:snapshot (Mondays) once the sales tools move;
    until then legacy:import-geo-sales copies it from the old app daily.

    Tabs are links (?tab=), so each one is a full page load; only the open
    tab's partial is rendered, and the tour skips steps whose element isn't
    on the page. The old page's only inline script was its tour, now
    <x-tour-button>; the province pickers' submit-on-change (inline
    onchange in the old page) is in resources/js/tools/geo-sales.js.

    Changed here:
    - Found issue 45: the old app's revenue was US dollars shown as a plain
      "$". Revenue is labelled with its currency, and hidden when a period
      mixes US- and Canadian-dollar weeks (_revenue-notice).
    - Appendix B.3: availability leaves out pages that were blocked or
      didn't load, instead of counting them as "no offer".
--}}
@php
    use Illuminate\Support\Carbon;

    $tabs = [
        'regional' => __('Regional performance'),
        'sku' => __('SKU regional preference'),
        'city' => __('City breakdown'),
    ];
    $ranges = [13 => __('13 weeks'), 26 => __('26 weeks'), 52 => __('52 weeks')];
    $fmtDate = fn ($d) => $d ? Carbon::parse($d)->format('M j, Y') : '—';

    // geo:snapshot brings in new weeks on Mondays; the latest week is stale
    // once it is more than two weekly runs behind.
    $latestWeekEnd = $dataRange?->mx ? Carbon::parse($dataRange->mx) : null;
    $dataStale = $latestWeekEnd && $latestWeekEnd->lt(now()->subDays(17)->startOfDay());
    $pulledAt = $dataRange?->pulled ? Carbon::parse($dataRange->pulled) : null;

    $tourSteps = [
        ['element' => '#geo-empty-state', 'intro' => __('No geo sales data yet. It comes from Amazon\'s regional sales reports: geo:snapshot pulls the latest weeks every Monday once the sales tools move here, and until then it is copied from the old app each day.')],
        ['element' => '#geo-freshness', 'intro' => __('The weeks of regional sales on file, the end of the latest one and when it was last pulled. It turns to a warning when the latest week ended more than 17 days ago, about two weekly runs behind.')],
        ['element' => '#geo-legend', 'intro' => __('Read this before any tab. This is what Amazon shipped, not real demand: a region where Amazon holds no stock looks weak whatever the demand. Rows are close to single orders, so low-volume percentages are hidden. Availability comes from Pricing Intelligence\'s latest scan, leaves out pages that were blocked or didn\'t load, and only goes back as far as its scans do.')],
        ['element' => '#geo-tabs', 'intro' => __('Regional performance: every province at once, indexed against population. SKU regional preference: which products over-index in one province against their national share. City breakdown: the top cities within one province, ranked by units.')],
        ['element' => '#geo-range-selector', 'intro' => __('How far back Regional performance is worked out. The other two tabs always cover the trailing 52 weeks, since they need enough volume per product or city to clear the volume floor.')],
        ['element' => '#geo-currency-notice', 'intro' => __('Which currency the revenue is in. The old app pulled revenue in US dollars (Amazon\'s default) and showed it as a plain "$". The history is being pulled again in Canadian dollars; where a period mixes the two, revenue is hidden rather than added together. Units are not affected.')],
        ['element' => '#geo-province-grid', 'intro' => __('Every province at a glance. Green means shipped units over-index against that province\'s share of the population, red means they under-index, and a blank cell means no sales. A stronger shade is further from even. Each cell shows its units; hover for the exact count and index.')],
        ['element' => '#geo-regional-table', 'intro' => __('The same provinces as a table: units, revenue, index against population, share of the national total, 13-week growth (shown as "low volume" instead of a misleading percentage below the floor), availability from Pricing Intelligence\'s latest scan, and a plain-words read combining sales and availability.')],
        ['element' => '#geo-sku-legend', 'intro' => __('Useful two ways: as a regional assortment suggestion for Amazon, and as evidence for a distributor pitch in that province. Always the trailing 52 weeks at province level, since it needs real volume per product to mean anything.')],
        ['element' => '#geo-sku-form', 'intro' => __('Pick a province to see which products over-index there.')],
        ['element' => '#geo-sku-table', 'intro' => __('Index against national share: 130 or more means the product sells unusually well in this province; 70 or less means it does worse here than it does nationally.')],
        ['element' => '#geo-city-legend', 'intro' => __('Ranked by share of the chosen province\'s own total, not an index against national: a city belongs to one province only, so there is no national baseline to index against.')],
        ['element' => '#geo-city-form', 'intro' => __('Pick a province to see its top cities.')],
        ['element' => '#geo-city-table', 'intro' => __('Top cities by trailing 52-week units, with revenue and share of the province\'s total.')],
    ];
@endphp
<x-layouts.app title="Geo Sales Intelligence" breadcrumb="Amazon · Sales">
    <x-slot:subtitle>{{ __('Regional Amazon.ca sell-through by province and city: shipped units and revenue, read against Pricing Intelligence\'s availability. Not a demand signal. Canada only.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="geo-tour-btn" :steps="$tourSteps" />
        @if (Route::has('tools.marketplace-forecast.index'))
            @can('tool.marketplace-forecast')<a class="btn btn-sm" href="{{ route('tools.marketplace-forecast.index') }}">{{ __('Marketplace Forecast') }}</a>@endcan
        @endif
        @if ($latestWeekEnd)
            <span class="inline-flex flex-wrap items-center gap-2" id="geo-freshness" data-freshness>
                <span class="label">{{ __('Weeks on file: :from – :to', ['from' => $fmtDate($dataRange->mn), 'to' => $fmtDate($dataRange->mx)]) }}</span>
                <x-status-badge :tone="$dataStale ? 'warn' : 'good'" :icon="$dataStale ? 'alert' : 'clock'">
                    <time datetime="{{ $latestWeekEnd->toDateString() }}" title="{{ $pulledAt ? __('Last pulled :date', ['date' => $pulledAt->format('M j, Y H:i')]) : '' }}">{{ $dataStale ? __('Stale · ') : '' }}{{ __('Latest week ends :date', ['date' => $latestWeekEnd->format('M j, Y')]) }}</time>
                </x-status-badge>
                @if ($pulledAt)
                    <span class="label">{{ __('Pulled :ago', ['ago' => $pulledAt->diffForHumans()]) }}</span>
                @endif
            </span>
        @endif
    </x-slot:actions>

    @if (! $hasAnyData)
        <x-card>
            <x-empty-state id="geo-empty-state" :title="__('No geo sales data yet')" icon="map">
                {{ __('Regional sales come from Amazon\'s Data Kiosk. Once the sales tools move here, :snapshot pulls the latest weeks every Monday; until then :import copies them from the old app each day. This page fills in once the first weeks have arrived.', ['snapshot' => 'geo:snapshot', 'import' => 'legacy:import-geo-sales']) }}
                @can('tool.data-reliability')
                    <x-slot:actions>
                        <a class="btn btn-sm" href="{{ route('tools.data-reliability.index') }}">{{ __('Data Reliability') }}</a>
                    </x-slot:actions>
                @endcan
            </x-empty-state>
        </x-card>
    @else
        <x-card id="geo-legend" :title="__('How to read this')">
            <dl class="scope-list scope-list-flush">
                <dt>{{ __('Shipped, not demand') }}</dt>
                <dd>{{ __('This is what Amazon shipped, shaped by where Amazon chooses to hold stock. If Amazon holds none for a region, sales there look weak whether or not demand is, so every province below shows its availability too.') }}</dd>
                <dt>{{ __('Sparsity') }}</dt>
                <dd>{{ __('Rows are close to single orders (1 or 2 units per product, city and week is typical). Below :n units in the period, percentages are hidden and only the units are shown.', ['n' => number_format($minUnitsFloor)]) }}</dd>
                <dt>{{ __('Postal prefix is the floor') }}</dt>
                <dd>{{ __('Amazon gives postal locations as a 3-character Forward Sortation Area (for example "N4S"), not a full postal code. That is Amazon\'s own privacy grouping, not a fault here.') }}</dd>
                <dt>{{ __('Availability') }}</dt>
                <dd>{{ __('From Pricing Intelligence\'s latest scan: the share of tracked products with a real offer in each province. Pages that were blocked or didn\'t load are left out rather than counted as "no offer", since they say nothing about stock. Its history only goes back as far as its scans, much less than the sales history, so older periods have no availability to read against.') }}</dd>
            </dl>
        </x-card>

        <div class="flex flex-col gap-3">
            <x-tabs id="geo-tabs" :tabs="$tabs" :active="$tab" :label="__('Geo Sales Intelligence sections')" />

            @if ($tab === 'regional')
                <div class="flex flex-wrap items-center gap-3">
                    <nav class="segmented segmented-inline" id="geo-range-selector" aria-label="{{ __('Weeks covered') }}">
                        @foreach ($ranges as $weeks => $label)
                            <a href="{{ route('tools.geo-sales.index', ['tab' => 'regional', 'weeks' => $weeks]) }}" @if ($rangeWeeks === $weeks) aria-current="true" @endif>{{ $label }}</a>
                        @endforeach
                    </nav>
                    <span class="muted text-sm">{{ __('Weeks starting :start – :end.', ['start' => $fmtDate(now()->subWeeks($rangeWeeks)), 'end' => $fmtDate(now())]) }}</span>
                </div>
            @endif
        </div>

        @include('tools.geo-sales._tab-'.$tab)

        @if ($tab !== 'regional')
            @vite('resources/js/tools/geo-sales.js')
        @endif
    @endif
</x-layouts.app>
