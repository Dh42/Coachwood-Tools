{{--
    PO Forecasting, ported from the old app onto the new design. po:forecast-run
    computes the forecast daily from this app's sales, inventory and PO
    history; this page reads the live run only and edits what the next run
    reads (coverage and overstock overrides, velocity modifiers, bulk buys)
    plus display-only month overrides.

    Two tabs (?tab=): the forecast, and Shadow, which compares the live run
    with the shadow run of the other simulator and switches which one is live
    (decision 2026-11-29: the corrected simulator runs in shadow first).

    Behaviour is in resources/js/tools/po-forecasting.js; page data is in
    #po-forecasting-config. Expanding a row loads _asin-detail (?ajax=1).
--}}
@php
    $tabs = ['forecast' => __('Forecast'), 'shadow' => __('Shadow')];
    $horizonMonths = round(($run?->parameterVersion?->horizon_days ?? $params?->horizon_days ?? 270) / 30);

    $tourSteps = [
        ['element' => '#fc-empty-state', 'intro' => __('No forecast run yet: this tool has nothing to show until po:forecast-run has run at least once.')],
        ['element' => '#fc-tabs', 'intro' => __('Forecast is what the team plans from. Shadow compares it with the other simulator, run beside it on the same data, and is where the live one is switched.')],
        ['element' => '#fc-freshness', 'intro' => __('When the live forecast last ran. It runs daily; the badge turns to a warning when the run is more than a day old.')],
        ['element' => '#fc-explainer', 'intro' => __('Worth opening once: real trailing sales velocity, a coverage target inferred from your own reorder history (or a global default), walked forward day by day and checked only on the weekly replenishment day. Bulk buys are never predicted, only entered. The horizon runs :months months out, but velocity stays flat the whole way, so use a velocity modifier on an ASIN for known seasonal swings.', ['months' => $horizonMonths])],
        ['element' => '#fc-rollup', 'intro' => __('Every ASIN\'s predicted reorders combined into one monthly total: the algorithmic range, its midpoint, known bulk-buy units entered by hand, and the two combined.')],
        ['element' => '#fc-tallies', 'intro' => __('Forecasted is a real prediction. Overstock suppressed means the ASIN already holds more supply than the overstock threshold, so no reorder is predicted. No data means the ASIN had no sales in the velocity window or no inventory. Click one to list only those ASINs.')],
        ['element' => '#fc-matrix', 'intro' => __('One row per ASIN: velocity, inventory, the coverage used and where it came from, and predicted units per month. A + after a number means a bulk-buy scenario falls in that month. Click the ASIN or the arrow to open everything behind its prediction; the address updates so it can be shared.')],
        ['element' => '#fc-detail-content', 'intro' => __('The coverage target and an override, an overstock-threshold override, velocity modifiers (a dated percent adjustment to this ASIN\'s rate; the next run uses it), predicted reorders by month with an optional display-only override, the raw predicted events, and bulk-buy scenarios.')],
        ['element' => '#fc-shadow-explainer', 'intro' => __('What the corrected simulator does differently, in plain words.')],
        ['element' => '#fc-shadow-totals', 'intro' => __('The two runs\' totals over the ASINs both could forecast, and how many ASINs change.')],
        ['element' => '#fc-shadow-table', 'intro' => __('Per ASIN: each run\'s total, its first predicted order date, the open PO units and lead time the corrected simulator used, and the difference (shadow minus live). Largest differences first.')],
        ['element' => '#fc-simulator-form', 'intro' => __('Switches which simulator is live from the next run. It saves a new parameter version with your reason; the other simulator keeps running in shadow.')],
    ];
@endphp
<x-layouts.app title="PO Forecasting" breadcrumb="Amazon · Forecast">
    <x-slot:subtitle>{{ __('Predicted algorithmic Amazon reorders per ASIN, computed daily from our sales, inventory and PO history.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="fc-tour-btn" :steps="$tourSteps" />
        @if ($run && $tab === 'forecast')
            <a class="btn btn-sm" href="{{ route('tools.po-forecasting.export') }}"><x-icon name="download" size="sm" />{{ __('Download matrix (.csv)') }}</a>
        @endif
    </x-slot:actions>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <x-tabs id="fc-tabs" :tabs="$tabs" :active="$tab" :label="__('PO Forecasting sections')" />
        @if ($run)
            <x-freshness-badge id="fc-freshness" :updated-at="$run->run_at" :stale-after-hours="30"
                               :source="__(':s simulator', ['s' => \Illuminate\Support\Str::ucfirst($run->simulator)])" />
        @endif
    </div>

    @include('tools.po-forecasting._tab-'.$tab)
</x-layouts.app>
