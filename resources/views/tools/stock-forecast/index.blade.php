{{--
    Stock Forecast, ported from the old app onto the new design. Same
    content: the latest run's rows (written daily by stock-forecast:run),
    risk tiles that filter the table, how the numbers are calculated, the
    live Cin7 eligible-stock query and its expiry threshold. Behaviour is in
    resources/js/tools/stock-forecast.js; page data is in #stock-forecast-config.

    New here: the data-freshness line (when the run was written and the days
    of sales it averaged), since a run now refuses to write when an input is
    missing (B.1) and the page then shows the previous run's rows.

    Decision 2026-12-10: a row's status, stock-out date, days of stock and
    next PO come from the forecast engine's walk (StockRisk). The #sf-basis
    line names the forecast run, and a row the 30-day average still decides
    says so under its status.
--}}
@php
    use Illuminate\Support\Carbon;

    $threshold = (int) ($cin7Params?->min_days_to_expiry ?? 120);
    $fmtDate = fn ($d) => $d ? Carbon::parse($d)->format('M j, Y') : '—';

    $statuses = [
        'at_risk' => ['label' => __('At risk'), 'tone' => 'bad'],
        'no_inventory_data' => ['label' => __('No inventory data'), 'tone' => 'mute'],
        'no_sales_data' => ['label' => __('No sales data'), 'tone' => 'mute'],
        'ok' => ['label' => __('OK'), 'tone' => 'good'],
    ];

    $tourSteps = [
        ['element' => '#sf-empty-state', 'intro' => __('No forecast has run yet: this tool has nothing to show until stock-forecast:run has run at least once.')],
        ['element' => '#sf-basis', 'intro' => __('What decided the statuses below: the live demand forecast, or the 30-day average for a product the forecast doesn\'t cover.')],
        ['element' => '#sf-freshness', 'intro' => __('When the latest run was written and the 30 days of Amazon sales it averaged. Amazon\'s reports run about 3 days behind, so the window ends 3 days before the run. A run refuses to write anything when a day of sales is missing or the open purchase orders weren\'t pulled; this page then keeps showing the previous run, marked stale.')],
        ['element' => '#sf-cin7-query', 'intro' => __('Real, live Cin7 batch stock: the same eligibility logic PO Checker uses, excluding anything expiring within the threshold set here. Deliberately never saved: click "Query Inventory" to pull it fresh; reload the page and it\'s gone until you click again, since inventory moves too fast for a stored number to stay trustworthy.')],
        ['element' => '#sf-tally-tiles', 'intro' => __('Click a tile to filter the table below to just that risk status.')],
        ['element' => '#sf-legend', 'intro' => __('Worth reading once: Forecast / Day is the live demand forecast, and Avg Daily Sales is the last 30 days of ordered units. On Hand is Amazon\'s own count, always about 3 days stale. Eligible Stock is the separate live Cin7 number from the query above. Days of Stock is a simple snapshot (On Hand ÷ Forecast / Day), not the actual risk call. Status and Projected Stockout come from a day-by-day walk on the forecast, crediting every confirmed incoming PO.')],
        ['element' => '#stock-forecast-table', 'intro' => __('One row per active product. At-risk rows have a red stripe. Eligible Stock stays blank until you click "Query Inventory" above; nothing here triggers that automatically.')],
    ];

    $pageConfig = [
        'queryUrl' => route('tools.stock-forecast.query-inventory-batch'),
        'threshold' => $threshold,
        't' => [
            'expiring' => __('+:n expiring within :days days'),
            'error' => __('error'),
            'progress' => __(':done / :total checked'),
            'failedCount' => __(' (:n failed)'),
            'done' => __('Done: :checked checked, :failed failed.'),
            'stopped' => __('The query stopped: :message Click Query Inventory to run it again.'),
            'httpError' => __('The server returned HTTP :status.'),
            'shown' => __(':shown of :total products'),
        ],
    ];
@endphp
<x-layouts.app title="Stock Forecast" breadcrumb="Amazon · Forecast">
    <x-slot:subtitle>{{ __('The demand forecast against Amazon\'s on-hand stock and confirmed incoming purchase orders: flags products likely to run out before the next shipment arrives.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="sf-tour-btn" :steps="$tourSteps" />
    </x-slot:actions>

    @if (! $lastRunDate)
        <x-card id="sf-empty-state">
            <x-empty-state :title="__('No forecast has run yet')" icon="box">
                {{ __('This is filled in by :cmd, which runs daily. Until the forecast tools move, the old app runs it and its rows are copied here.', ['cmd' => 'stock-forecast:run']) }}
            </x-empty-state>
        </x-card>
    @else
        <script type="application/json" id="stock-forecast-config">@json($pageConfig)</script>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="muted text-sm">
                {{ trans_choice('Last run :date: :count active product checked, from sales on the days shown.|Last run :date: :count active products checked, from sales on the days shown.', $rows->count(), ['date' => $fmtDate($lastRunDate), 'count' => number_format($rows->count())]) }}
            </p>
            <x-freshness-badge id="sf-freshness" :updated-at="$lastRunAt" :from="$salesWindow[0]" :to="$salesWindow[1]" :stale-after-hours="30" />
        </div>

        <p class="muted text-sm" id="sf-basis">
            @if ($forecastRun)
                {{ __('Statuses use the demand forecast: :m, weeks from :o. Only purchase orders Amazon has acknowledged count as arriving.', ['m' => \App\Forecast\Engine\DemandEngine::LABELS[$forecastRun->model_key] ?? $forecastRun->model_key, 'o' => $fmtDate(Carbon::parse($forecastRun->origin_date)->addDay())]) }}
                @if ($onAverage > 0){{ trans_choice(':n product has no forecast and uses the 30-day average.|:n products have no forecast and use the 30-day average.', $onAverage, ['n' => number_format($onAverage)]) }}@endif
            @else
                {{ __('This run used the 30-day average for every product: it had no recent demand forecast to use.') }}
            @endif
        </p>

        <x-card id="sf-cin7-query" :title="__('Cin7 eligible stock')">
            <x-slot:actions>
                <button type="button" class="btn btn-sm btn-primary" id="query-inventory-btn"><x-icon name="search" size="sm" />{{ __('Query Inventory') }}</button>
            </x-slot:actions>
            <p class="muted text-sm">
                {{ __('Real Cin7 batch stock, excluding anything expiring within the threshold below: the same logic PO Checker uses to decide what can fill a PO. Always a live pull, never saved: inventory moves too fast for a stored number to stay trustworthy. Reloading this page without clicking the button again shows nothing.') }}
            </p>

            <div class="listing-progress-group" aria-live="polite">
                <div class="listing-progress" id="query-progress" hidden>
                    <div class="flex justify-between text-sm"><span>{{ __('Querying Cin7…') }}</span><span id="query-progress-text"></span></div>
                    <progress id="query-progress-bar" max="100" value="0" aria-label="{{ __('Cin7 query progress') }}"></progress>
                </div>
            </div>
            <x-notice tone="warn" id="query-result-notice" hidden><span id="query-result-text"></span></x-notice>

            <form method="post" action="{{ route('tools.stock-forecast.cin7-params.update') }}" class="form-stack" id="sf-cin7-params-form">
                @csrf
                <div class="grid gap-3 sm:grid-cols-[12rem_minmax(0,1fr)]">
                    <x-form-field name="min_days_to_expiry" type="number" min="1" step="1" :label="__('Expiry threshold (days)')" :value="old('min_days_to_expiry', $threshold)" required />
                    <x-form-field name="reason" :label="__('Reason for this change')" :value="old('reason')" :placeholder="__('Required, for the history')" maxlength="255" required />
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn">{{ __('Save threshold') }}</button>
                </div>
            </form>
        </x-card>

        <div class="pm-tally" id="sf-tally-tiles" role="group" aria-label="{{ __('Show products by status') }}">
            <button type="button" class="pm-tally-tile" data-risk-filter="all" aria-pressed="true">
                <span class="stat-value">{{ number_format($rows->count()) }}</span>
                <span class="label">{{ __('All products') }}</span>
            </button>
            @foreach (['at_risk', 'ok', 'no_sales_data', 'no_inventory_data'] as $key)
                <button type="button" class="pm-tally-tile tone-{{ $statuses[$key]['tone'] }}" data-risk-filter="{{ $key }}" aria-pressed="false">
                    <span class="stat-value">{{ number_format($counts[$key]) }}</span>
                    <span class="label">{{ $statuses[$key]['label'] }}</span>
                </button>
            @endforeach
        </div>

        <x-card id="sf-legend" :title="__('How these numbers are calculated')">
            <dl class="scope-list scope-list-flush">
                <dt>{{ __('Forecast / Day') }}</dt>
                <dd>{{ __('The live demand model\'s forecast for the next 4 weeks, per day. This is the pace the status uses. Blank means the model has no forecast for the product, and the 30-day average is used instead.') }}</dd>

                <dt>{{ __('Avg Daily Sales') }}</dt>
                <dd>{{ __('Total units ordered on Amazon.ca over the 30 days ending 3 days before the run, divided by 30. Ordered units, not shipped units. Shown for comparison; it decides the status only where there is no forecast.') }}</dd>

                <dt>{{ __('On Hand') }}</dt>
                <dd>{{ __('Amazon\'s own count of sellable on-hand inventory. "As of" is the most recent date Amazon has published: their reporting always runs about 3 days behind real time, so this is never quite "right now."') }}</dd>

                <dt>{{ __('Eligible Stock') }}</dt>
                <dd>{{ __('A different number from On Hand above: this is Cin7\'s real batch stock, on demand via the "Query Inventory" button, excluding any batch expiring within the threshold set above. Blank means it hasn\'t been queried yet.') }}</dd>

                <dt>{{ __('Days of Stock') }}</dt>
                <dd>{{ __('On Hand ÷ Forecast / Day: how many days the current stock lasts at the forecast pace, on its own, ignoring anything already on order. A simple snapshot, not the risk calculation itself; see Status below.') }}</dd>

                <dt>{{ __('Projected Stockout') }}</dt>
                <dd>{{ __('The date this product is projected to run out: On Hand walked forward a day at a time from the inventory date, taking away each week\'s forecast and adding every confirmed incoming PO on its arrival date. Blank means it isn\'t projected to run out within the window the forecast covers, up to 90 days.') }}</dd>

                <dt>{{ __('Next PO') }}</dt>
                <dd>{{ __('The soonest still-future purchase order Amazon has acknowledged, from Amazon\'s own purchase order records. Arrival is estimated as that PO\'s ship window end date plus 35 days. "Not confirmed" units are on POs Amazon hasn\'t acknowledged yet: they are shown, but not counted as arriving.') }}</dd>

                <dt>{{ __('Status') }}</dt>
                <dd>{{ __('At risk means the walk projects running out within the window even after crediting every confirmed incoming shipment. OK means enough is on hand or on order to cover the forecast. No sales data means the forecast (or the 30-day average) has nothing selling. "30-day average" under a status means the old calculation decided that row: average sales, and every open PO counted.') }}</dd>
            </dl>
        </x-card>

        <x-card id="stock-forecast-table" :title="__('Products')">
            <x-data-table caption="Stock forecast" csv="stock-forecast.csv" copy="asin" :filter="false" class="pm-table" id="stock-forecast-data-table">
                <x-slot:tools>
                    <label class="sr-only" for="sf-search">{{ __('Filter rows') }}</label>
                    <input id="sf-search" class="input" type="search" placeholder="{{ __('Filter rows') }}">
                    <span class="label" data-rows-status aria-live="polite"></span>
                </x-slot:tools>
                <thead>
                    <tr>
                        <x-th sort column="asin">{{ __('ASIN') }}</x-th>
                        <x-th sort>{{ __('SKU') }}</x-th>
                        <x-th sort>{{ __('Status') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Forecast / Day') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Avg Daily Sales') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('On Hand') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Eligible Stock') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Days of Stock') }}</x-th>
                        <x-th sort>{{ __('Projected Stockout') }}</x-th>
                        <x-th sort>{{ __('Next PO') }}</x-th>
                    </tr>
                </thead>
                <tbody id="stock-forecast-rows">
                    @foreach ($rows as $r)
                        @php $status = $statuses[$r->risk_status] ?? ['label' => $r->risk_status, 'tone' => 'mute']; @endphp
                        <tr @class(['pm-row' => $r->risk_status === 'at_risk'])
                            @if ($r->risk_status === 'at_risk') style="--tone: var(--bad)" @endif
                            data-risk="{{ $r->risk_status }}" data-basis="{{ $r->basis }}" data-product-id="{{ $r->product_id }}">
                            <td class="mono">{{ $r->asin }}</td>
                            <td class="mono">{{ $r->sku }}</td>
                            <td data-value="{{ $status['label'] }}"><x-status-badge :tone="$status['tone']">{{ $status['label'] }}</x-status-badge>@if ($forecastRun && $r->basis !== 'forecast' && $r->risk_status !== 'no_inventory_data')<div class="muted text-xs">{{ __('30-day average') }}</div>@endif</td>
                            <td class="num" data-value="{{ $r->forecast_daily_units ?? '' }}">{{ $r->forecast_daily_units !== null ? number_format($r->forecast_daily_units, 2) : '—' }}</td>
                            <td class="num" data-value="{{ $r->avg_daily_sales }}">{{ number_format($r->avg_daily_sales, 2) }}</td>
                            <td class="num" data-value="{{ $r->current_inventory_units }}">{{ number_format($r->current_inventory_units) }}@if ($r->inventory_as_of_date)<div class="muted text-xs">{{ __('as of :d', ['d' => $r->inventory_as_of_date->format('M j')]) }}</div>@endif</td>
                            <td class="num" id="elig-{{ $r->product_id }}" data-value=""><span class="faint">—</span></td>
                            <td class="num" data-value="{{ $r->simple_days_of_stock ?? '' }}">{{ $r->simple_days_of_stock !== null ? number_format($r->simple_days_of_stock, 1) : '—' }}</td>
                            <td class="mono">{{ $r->projected_stockout_date?->toDateString() ?? '—' }}</td>
                            <td data-value="{{ $r->next_po_arrival_date?->toDateString() ?? '' }}">
                                @if ($r->next_po_arrival_date)<span class="mono">{{ $r->next_po_arrival_date->toDateString() }}</span>@if ($r->next_po_incoming_units !== null)<div class="muted text-xs">{{ trans_choice(':n unit|:n units', $r->next_po_incoming_units, ['n' => number_format($r->next_po_incoming_units)]) }}</div>@endif @else<span class="faint">—</span>@endif
                                @if ($r->unconfirmed_po_units > 0)<div class="muted text-xs">{{ __(':n not confirmed', ['n' => number_format($r->unconfirmed_po_units)]) }}</div>@endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        </x-card>

        @vite('resources/js/tools/stock-forecast.js')
    @endif
</x-layouts.app>
