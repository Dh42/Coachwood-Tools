{{--
    Marketplace Forecast ("Doug's Forecast"), ported from the old app onto
    the new design (Phase 3, batch 4). A separate forecast beside PO
    Forecasting: it wraps PO Forecasting's latest live run and adds Amazon's
    own forecast, an adjustment layer, bulk-buy decision support, a cost
    watchlist and an end-of-life review queue.

    Tabs are links (?tab=), so each one is a full page load; only the open
    tab's partial is rendered, and the tour skips steps whose element isn't
    on the page. The Sales-In tab's expanding rows and forms are in
    resources/js/tools/marketplace-forecast.js; the old page's inline scripts
    are gone.

    Changed here (B.1; decision 2026-11-29, "Fixed, with the split shown"):
    - Sales-In shows each month's algorithmic, bulk and total units, and a
      month with only a bulk buy has a cell; the export has the three
      columns per month
    - Amazon's forecast is Phase 1's daily pull, the latest revision of each
      week; Sales-Out shows its P70 to P90 beside the mean
    - viewing the page no longer saves the Sales-In run: the PO forecast
      command does, once a day
--}}
@php
    $tabs = [
        'sales_in' => __('Sales-In'),
        'sales_out' => __('Sales-Out'),
        'bulk_buy' => __('Bulk-buy'),
        'watchlist' => __('Cost watchlist'),
        'eol' => __('EOL review'),
    ];

    $tourSteps = [
        ['element' => '#mkt-tabs', 'intro' => __('Sales-In: PO Forecasting\'s predicted algorithmic orders, with new-product ramps, adjustments and known bulk buys on top. Sales-Out: our trailing sales velocity against Amazon\'s own near-term forecast. Bulk-buy: ranked candidates for when a discount offer opens. Cost watchlist: products below cost with a cost increase logged. EOL review: end-of-life candidates to confirm or dismiss.')],

        ['element' => '#mkt-salesin-legend', 'intro' => __('Algorithmic is read from PO Forecasting\'s latest run, not recomputed, so its horizon and its flat, no-seasonality assumption carry over. A ramp replaces it for a new product inside the ramp window. Adjustments are for a named event (a promo, Prime Day, BFCM); for general seasonality use a Velocity Modifier in PO Forecasting, which flows through here.')],
        ['element' => '#mkt-salesin-freshness', 'intro' => __('When the PO Forecasting run this tab wraps was made.')],
        ['element' => '#mkt-salesin-table', 'intro' => __('One row per ASIN, one column per month. The big number is the total: approved algorithmic units plus booked bulk buys. Underneath, the split, and whether an adjustment or a ramp applies (hover for the reason). A month with only a bulk buy still has its cell. Click the arrow to open a row.')],
        ['element' => '#mkt-salesin-export', 'intro' => __('The CSV keeps the price and cost columns and gives three columns per month: algorithmic, bulk and total. For a row PO Forecasting suppressed or couldn\'t forecast, algorithmic is blank and the total is the bulk alone.')],
        ['element' => '#mkt-detail-content', 'intro' => __('The month-by-month split for this ASIN, its adjustments (a dated, reason-coded percent or unit change; add as many as needed) and its new-product ramp curve, optionally shaped on a Born to Run analog from the Bulk-buy tab.')],

        ['element' => '#mkt-salesout-legend', 'intro' => __('Our number is PO Forecasting\'s trailing weekly velocity from its latest run. Amazon\'s is the mean of its next four forecast weeks, from the latest revision of its latest forecast. P70 to P90 are shown for reference only: Amazon biases them high on purpose, so they are never compared.')],
        ['element' => '#mkt-salesout-kpis', 'intro' => __('Large divergence: our number and Amazon\'s differ by more than 30%. Tracked, not forecast: Amazon isn\'t planning to replenish an active product, a suppression signal. Forecast, not tracked: the reverse, something in Amazon\'s forecast that isn\'t in our product list.')],
        ['element' => '#mkt-seasonality', 'intro' => __('From Geo Sales Intelligence: each province\'s seasonal index for this month (100 is an average month for that province). Informational only; it doesn\'t feed the forecast.')],
        ['element' => '#mkt-salesout-table', 'intro' => __('Every ASIN on either side, largest divergence first.')],

        ['element' => '#mkt-bulkbuy-legend', 'intro' => __('Which products go into a bulk buy depends on our stock and cash, which Amazon\'s data can\'t predict, so this doesn\'t try. It ranks candidates for when an offer window opens.')],
        ['element' => '#mkt-bulkbuy-form', 'intro' => __('Re-rank the candidates against a discount percentage.')],
        ['element' => '#mkt-bulkbuy-table', 'intro' => __('Aged risk: already above the overstock threshold, so a bulk buy makes it worse. Pull-forward comes from the product\'s own bulk-buy history where there is enough of it, else a pooled average (marked *). Opt in records a real commitment in the table PO Forecasting and Sales-In both read.')],
        ['element' => '#mkt-btr-card', 'intro' => __('Ramp shapes from real Born to Run launches\' PO quantities. Use a profiled ASIN as the analog when setting a new product\'s ramp on Sales-In.')],

        ['element' => '#mkt-watchlist-legend', 'intro' => __('Below cost and a cost increase together is concentrated PO-cessation risk: Amazon may flag the product unprofitable and stop ordering outright. Below cost is from Pricing Intelligence\'s latest scan; cost changes are logged here by hand.')],
        ['element' => '#mkt-watchlist-form', 'intro' => __('Log a real cost change to track it against below-cost status.')],
        ['element' => '#mkt-watchlist-table', 'intro' => __('Products in both sets come first, with a red stripe.')],

        ['element' => '#mkt-eol-legend', 'intro' => __('Candidates come from four signals: no recent POs, absent from Amazon\'s forecast, a similar-titled successor still being ordered, or a third-party seller on the latest price scan. Nothing is applied automatically.')],
        ['element' => '#mkt-eol-run-btn', 'intro' => __('Runs detection against current data. Already-reviewed products are left alone.')],
        ['element' => '#mkt-eol-table', 'intro' => __('Confirm EOL can record a successor ASIN and an end date; Dismiss clears it from the queue. Either way the decision moves to Recently reviewed.')],
        ['element' => '#mkt-eol-reviewed', 'intro' => __('Past decisions: signal, outcome, who and when, and the successor and end date if set.')],
    ];
@endphp
<x-layouts.app title="Marketplace Forecast" breadcrumb="Amazon · Forecast">
    <x-slot:subtitle>{{ __('A separate forecast beside PO Forecasting: its algorithmic orders with adjustments, ramps and bulk buys, Amazon\'s own forecast, bulk-buy candidates, a cost watchlist and an end-of-life queue.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="mkt-tour-btn" :steps="$tourSteps" />
        @if (Route::has('tools.po-forecasting.index'))
            @can('tool.po-forecasting')<a class="btn btn-sm" href="{{ route('tools.po-forecasting.index') }}">{{ __('PO Forecasting') }}</a>@endcan
        @endif
    </x-slot:actions>

    <x-tabs id="mkt-tabs" :tabs="$tabs" :active="$tab" :label="__('Marketplace Forecast sections')" />

    @include('tools.marketplace-forecast._tab-'.str_replace('_', '-', $tab))

    @if ($tab === 'sales_in')
        @vite('resources/js/tools/marketplace-forecast.js')
    @endif
</x-layouts.app>
