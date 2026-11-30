{{--
    Sales-In (MarketplaceForecastService::computeSalesIn): one row per ASIN in
    PO Forecasting's latest live run, one column per month. Each cell shows
    the total (approved algorithmic + bulk) with the split under it. Rows
    are _sales-in-row; a row opens _sales-in-detail under it
    (resources/js/tools/marketplace-forecast.js).
--}}
@php
    use Illuminate\Support\Carbon;

    $horizonMonths = round(($salesIn['horizon_days'] ?? 270) / 30);
    $pageConfig = [
        'indexUrl' => route('tools.marketplace-forecast.index'),
        'adjustmentUrl' => route('tools.marketplace-forecast.adjustments.add'),
        'rampUrl' => route('tools.marketplace-forecast.ramps.set'),
        'monthKeys' => $salesIn['all_month_keys'],
        't' => [
            'loading' => __('Loading…'),
            'loadFailed' => __('Couldn\'t load this ASIN. Try again in a minute.'),
            'saveFailed' => __('Couldn\'t save that. Try again in a minute.'),
            'rowsShown' => __(':shown of :total ASINs'),
            'monthsChanged' => __('The months changed; reloading the page.'),
        ],
    ];
@endphp

<x-card id="mkt-salesin-legend" :title="__('How to read this')">
    <dl class="scope-list scope-list-flush">
        <dt>{{ __('Algorithmic') }}</dt>
        <dd>{{ __('Read from PO Forecasting\'s latest run: its predicted algorithmic orders per month. The simulation isn\'t recomputed here.') }}</dd>
        <dt>{{ __('New-product ramp') }}</dt>
        <dd>{{ __('For an ASIN with a ramp curve, its months inside the ramp window use the ramp instead of the (usually near-zero) algorithmic number.') }}</dd>
        <dt>{{ __('Adjustments') }}</dt>
        <dd>{{ __('A reason-coded change per ASIN and month, applied on top of the algorithmic units; the system value is never overwritten. For a named event (Prime Day, BFCM, a promo, a cost increase), not general seasonality.') }}</dd>
        <dt>{{ __('Bulk') }}</dt>
        <dd>{{ __('Known bulk buys, from the same table PO Forecasting reads: a real commitment is a shared fact, not a modelling difference.') }}</dd>
        <dt>{{ __('Total') }}</dt>
        <dd>{{ __('Approved algorithmic units plus bulk. A month with only a bulk buy has a cell too. Where PO Forecasting suppressed a product (overstocked) or couldn\'t forecast it, the algorithmic part is left out and the total is the bulk alone.') }}</dd>
        <dt>{{ __('Horizon') }}</dt>
        <dd>{{ __('The months go as far as PO Forecasting\'s own horizon (about :months months). Its simulation holds velocity flat with no seasonality: for a known shift, add a Velocity Modifier on PO Forecasting\'s ASIN panel and it flows through here.', ['months' => $horizonMonths]) }}</dd>
    </dl>
</x-card>

<x-card id="mkt-salesin-table" :title="__('Sales-In by month')">
    <x-slot:actions>
        <x-freshness-badge id="mkt-salesin-freshness" :updated-at="$salesIn['po_forecast_run_at']" :stale-after-hours="36" :source="__('PO Forecasting run')" />
        @if (! empty($salesIn['rows']))
            <a class="btn btn-sm" id="mkt-salesin-export" href="{{ route('tools.marketplace-forecast.export') }}"><x-icon name="download" size="sm" />{{ __('Export CSV') }}</a>
        @endif
    </x-slot:actions>

    @if (empty($salesIn['rows']))
        <x-empty-state :title="__('No PO Forecasting run yet')" icon="calendar">
            {{ __('Sales-In wraps PO Forecasting\'s latest run. It fills in once po:forecast-run has run (until the forecast tools move, runs are copied from the old app each day).') }}
        </x-empty-state>
    @else
        <p class="muted text-sm">{{ __('BS SKU and AMZ SKU are the same identifier here. Retail is Amazon.ca\'s price on Pricing Intelligence\'s latest scan. Net cost (what Amazon pays us) and COGS (what it costs us to make) are separate.') }}</p>

        <x-data-table caption="Sales-In by month" :filter="false" id="mkt-salesin-data-table">
            <x-slot:tools>
                <label class="sr-only" for="mkt-salesin-search">{{ __('Search ASINs') }}</label>
                <input id="mkt-salesin-search" class="input" type="search" placeholder="{{ __('Search SKU, ASIN or title') }}">
                <span class="label" data-rows-status aria-live="polite"></span>
            </x-slot:tools>
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('SKU / ASIN') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Retail') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Net cost') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('COGS') }}</x-th>
                    @foreach ($salesIn['all_month_keys'] as $m)
                        <x-th sort type="number" class="num">{{ Carbon::parse($m.'-01')->format('M Y') }}</x-th>
                    @endforeach
                    <x-th><span class="sr-only">{{ __('Details') }}</span></x-th>
                </tr>
            </thead>
            <tbody id="mkt-asin-rows">
                @foreach ($salesIn['rows'] as $row)
                    @include('tools.marketplace-forecast._sales-in-row', [
                        'row' => $row,
                        'monthKeys' => $salesIn['all_month_keys'],
                        'product' => $products->get($row['asin']),
                        'priceInfo' => $latestPrices[$row['asin']] ?? null,
                        'expanded' => false,
                    ])
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>

<script type="application/json" id="marketplace-forecast-config">@json($pageConfig)</script>
