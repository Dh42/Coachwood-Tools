{{--
    Stock Forecast, ported from the old app onto the new design. Same
    content: the latest run's rows (written daily by stock-forecast:run),
    risk tiles that filter the table, how the numbers are calculated, the
    live Cin7 eligible-stock query and its expiry threshold. Behaviour is in
    resources/js/tools/stock-forecast.js; page data is in #stock-forecast-config.

    New here: the data-freshness line (when the run was written and the days
    of sales it averaged), since a run now refuses to write when an input is
    missing (B.1) and the page then shows the previous run's rows.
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
        ['element' => '#sf-freshness', 'intro' => __('When the latest run was written and the 30 days of Amazon sales it averaged. Amazon\'s reports run about 3 days behind, so the window ends 3 days before the run. A run refuses to write anything when a day of sales is missing or the open purchase orders weren\'t pulled; this page then keeps showing the previous run, marked stale.')],
        ['element' => '#sf-cin7-query', 'intro' => __('Real, live Cin7 batch stock: the same eligibility logic PO Checker uses, excluding anything expiring within the threshold set here. Deliberately never saved: click "Query Inventory" to pull it fresh; reload the page and it\'s gone until you click again, since inventory moves too fast for a stored number to stay trustworthy.')],
        ['element' => '#sf-tally-tiles', 'intro' => __('Click a tile to filter the table below to just that risk status.')],
        ['element' => '#sf-legend', 'intro' => __('Worth reading once: Avg Daily Sales is ordered units, not shipped. On Hand is Amazon\'s own count, always about 3 days stale. Eligible Stock is the separate live Cin7 number from the query above. Days of Stock is a simple snapshot (On Hand ÷ sales pace), not the actual risk call. Status and Projected Stockout come from a day-by-day simulation crediting every known incoming PO together, not just checking whether the next one arrives in time.')],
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
    <x-slot:subtitle>{{ __('30-day average sales against current inventory and known incoming purchase orders: flags products likely to run out before the next shipment arrives.') }}</x-slot:subtitle>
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
                <dt>{{ __('Avg Daily Sales') }}</dt>
                <dd>{{ __('Total units ordered on Amazon.ca over the 30 days ending 3 days before the run, divided by 30. Ordered units, not shipped units: once a customer orders it, that unit is committed regardless of when Amazon actually ships it.') }}</dd>

                <dt>{{ __('On Hand / Inventory As Of') }}</dt>
                <dd>{{ __('Amazon\'s own count of sellable on-hand inventory. "As of" is the most recent date Amazon has published: their reporting always runs about 3 days behind real time, so this is never quite "right now."') }}</dd>

                <dt>{{ __('Eligible Stock') }}</dt>
                <dd>{{ __('A different number from On Hand above: this is Cin7\'s real batch stock, on demand via the "Query Inventory" button, excluding any batch expiring within the threshold set above. Blank means it hasn\'t been queried yet.') }}</dd>

                <dt>{{ __('Days of Stock') }}</dt>
                <dd>{{ __('On Hand ÷ Avg Daily Sales: how many days the current stock lasts at the recent sales pace, on its own, ignoring anything already on order. A simple snapshot, not the risk calculation itself; see Status below.') }}</dd>

                <dt>{{ __('Projected Stockout') }}</dt>
                <dd>{{ __('The date this product is projected to run out, simulated day by day against every known incoming PO together, not just checking whether the very next one arrives in time. Blank means it isn\'t projected to run out within the 90-day window at all, given everything currently on order.') }}</dd>

                <dt>{{ __('Next PO Arrival / Units') }}</dt>
                <dd>{{ __('The soonest still-future open purchase order for this product, from Amazon\'s own purchase order records. Arrival is estimated as that PO\'s ship window end date plus 35 days. Shown for context only: Status and Projected Stockout already account for every incoming PO, not just this one.') }}</dd>

                <dt>{{ __('Status') }}</dt>
                <dd>{{ __('At risk means the day-by-day simulation projects running out within the next 90 days even after crediting every known incoming shipment. OK means either enough is already on order to cover it, or the projected stockout is far enough out that it isn\'t a near-term concern yet.') }}</dd>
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
                        <x-th sort type="number" class="num">{{ __('Avg Daily Sales') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('On Hand') }}</x-th>
                        <x-th sort>{{ __('Inventory As Of') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Eligible Stock') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Days of Stock') }}</x-th>
                        <x-th sort>{{ __('Projected Stockout') }}</x-th>
                        <x-th sort>{{ __('Next PO Arrival') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Next PO Units') }}</x-th>
                        <x-th sort>{{ __('Status') }}</x-th>
                    </tr>
                </thead>
                <tbody id="stock-forecast-rows">
                    @foreach ($rows as $r)
                        @php $status = $statuses[$r->risk_status] ?? ['label' => $r->risk_status, 'tone' => 'mute']; @endphp
                        <tr @class(['pm-row' => $r->risk_status === 'at_risk'])
                            @if ($r->risk_status === 'at_risk') style="--tone: var(--bad)" @endif
                            data-risk="{{ $r->risk_status }}" data-product-id="{{ $r->product_id }}">
                            <td class="mono">{{ $r->asin }}</td>
                            <td class="mono">{{ $r->sku }}</td>
                            <td class="num" data-value="{{ $r->avg_daily_sales }}">{{ number_format($r->avg_daily_sales, 2) }}</td>
                            <td class="num" data-value="{{ $r->current_inventory_units }}">{{ number_format($r->current_inventory_units) }}</td>
                            <td class="mono">{{ $r->inventory_as_of_date?->toDateString() ?? '—' }}</td>
                            <td class="num" id="elig-{{ $r->product_id }}" data-value=""><span class="faint">—</span></td>
                            <td class="num" data-value="{{ $r->simple_days_of_stock ?? '' }}">{{ $r->simple_days_of_stock !== null ? number_format($r->simple_days_of_stock, 1) : '—' }}</td>
                            <td class="mono">{{ $r->projected_stockout_date?->toDateString() ?? '—' }}</td>
                            <td class="mono">{{ $r->next_po_arrival_date?->toDateString() ?? '—' }}</td>
                            <td class="num" data-value="{{ $r->next_po_incoming_units ?? '' }}">{{ $r->next_po_incoming_units !== null ? number_format($r->next_po_incoming_units) : '—' }}</td>
                            <td data-value="{{ $status['label'] }}"><x-status-badge :tone="$status['tone']">{{ $status['label'] }}</x-status-badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        </x-card>

        @vite('resources/js/tools/stock-forecast.js')
    @endif
</x-layouts.app>
