{{--
    The forecast: the latest live run's monthly rollup and per-ASIN matrix
    (PoForecastController::buildRollup/buildMatrix). Rows open in place.
--}}
@php
    use Illuminate\Support\Str;

    $statusLabels = [
        'forecasted' => __('Forecasted'),
        'overstock_suppressed' => __('Overstock suppressed'),
        'no_data' => __('No data'),
    ];
    $statusTones = ['forecasted' => 'good', 'overstock_suppressed' => 'info', 'no_data' => 'warn'];
    $sourceLabels = ['override' => __('override'), 'inferred' => __('inferred'), 'default' => __('default')];
@endphp

@if (! $run)
    <x-card id="fc-empty-state">
        <x-empty-state :title="__('No forecast run yet')" icon="calendar">
            {{ __('No forecast run yet. Use "Run Now" on the po:forecast-run task on the Scheduler admin page to populate this.') }}
        </x-empty-state>
    </x-card>
@else
    @php
        $pv = $run->parameterVersion;
        $monthLabel = fn (string $mk) => \Illuminate\Support\Carbon::createFromFormat('!Y-m', $mk)->format('M Y');
        $pageConfig = [
            'indexUrl' => route('tools.po-forecasting.index'),
            'forms' => [
                'coverage-override' => route('tools.po-forecasting.coverage-override'),
                'overstock-override' => route('tools.po-forecasting.overstock-override'),
                'velocity-modifier' => route('tools.po-forecasting.velocity-modifiers.add'),
                'month-override' => route('tools.po-forecasting.month-overrides.add'),
                'bulk-scenario' => route('tools.po-forecasting.bulk-buy-scenarios.add'),
            ],
            't' => [
                'loading' => __('Loading the ASIN…'),
                'loadFailed' => __('Couldn\'t load this ASIN. Try again in a minute.'),
                'saved' => __('Saved for :asin. The next forecast run uses it.'),
                'saveFailed' => __('Couldn\'t save. Try again in a minute.'),
                'rowsShown' => __(':shown of :total ASINs'),
            ],
        ];
    @endphp

    <details class="card scope-card" id="fc-explainer">
        <summary class="card-body font-semibold">{{ __('How this forecast is built') }}</summary>
        <dl class="scope-list">
            <dt>{{ __('Horizon') }}</dt>
            <dd>{{ __(':days days (about :months months) ahead. Velocity is held flat across the whole horizon, with no seasonality or trend, so accuracy falls the further out you look, especially past 3–4 months. If an ASIN\'s demand shifts for a known reason (holiday surge, a promo), add a velocity modifier for that date range on the ASIN\'s own row.', ['days' => $pv->horizon_days, 'months' => round($pv->horizon_days / 30)]) }}</dd>
            <dt>{{ __('Baseline velocity') }}</dt>
            <dd>{{ __('Weekly ordered units from Amazon\'s daily sales report, averaged over the last :n days. The run refuses to start if any reported day in that window is missing.', ['n' => $pv->velocity_window_days]) }}</dd>
            <dt>{{ __('Coverage target') }}</dt>
            <dd>{{ __('How many weeks of sales one typical top-up order represents: inferred from our own reorder history where there are at least :n reorders, else :w weeks. Can be overridden per ASIN.', ['n' => $pv->min_events_for_inference, 'w' => rtrim(rtrim(number_format((float) $pv->default_coverage_weeks, 2), '0'), '.')]) }}</dd>
            <dt>{{ __('Simulation') }}</dt>
            <dd>{{ __('Walks forward day by day, using up inventory at the (possibly modified) weekly rate, and decides whether to predict a reorder only on the weekly replenishment day, not every day.') }}</dd>
            <dt>{{ __('Bulk buys') }}</dt>
            <dd>{{ __('Never predicted: negotiated events entered by hand, added on top.') }}</dd>
            <dt>{{ __('Overstock suppression') }}</dt>
            <dd>{{ __('If an ASIN already has more than :d days of supply on hand, no reorders are predicted, whatever the arithmetic says.', ['d' => $pv->overstock_suppression_days]) }}</dd>
            <dt>{{ __('Ranges') }}</dt>
            <dd>{{ __('Every number is "most likely" plus or minus :p%: arithmetic, not statistics.', ['p' => rtrim(rtrim(number_format((float) $pv->range_width_pct, 2), '0'), '.')]) }}</dd>
        </dl>
    </details>

    <x-card id="fc-rollup" :title="__('Company-wide monthly rollup')">
        <x-slot:actions>
            <span class="label">{{ __('Run #:id, :n ASINs forecasted', ['id' => $run->id, 'n' => number_format($run->asin_count)]) }}</span>
        </x-slot:actions>
        <x-data-table caption="Company-wide monthly rollup" csv="po-forecast-rollup.csv" :filter="false">
            <thead>
                <tr>
                    <x-th>{{ __('Month') }}</x-th>
                    <x-th class="num">{{ __('Algorithmic (range)') }}</x-th>
                    <x-th class="num">{{ __('Most likely') }}</x-th>
                    <x-th class="num">{{ __('Known bulk buy') }}</x-th>
                    <x-th class="num">{{ __('Combined') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rollup as $r)
                    <tr>
                        <td data-value="{{ $r['month'] }}">{{ $monthLabel($r['month']) }}</td>
                        <td class="num muted">{{ number_format($r['algo_low']) }}–{{ number_format($r['algo_high']) }}</td>
                        <td class="num">{{ number_format($r['algo_mid']) }}</td>
                        <td class="num">{{ number_format($r['bulk']) }}</td>
                        <td class="num font-semibold">{{ number_format($r['combined']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    </x-card>

    <x-card id="fc-matrix" :title="__('By ASIN')">
        <div class="pm-tally" id="fc-tallies" role="group" aria-label="{{ __('Show ASINs by status') }}">
            <button type="button" class="pm-tally-tile" data-filter="all" aria-pressed="true">
                <span class="stat-value">{{ number_format($statusCounts['all']) }}</span>
                <span class="label">{{ __('All') }}</span>
            </button>
            @foreach ($statusLabels as $key => $label)
                <button type="button" class="pm-tally-tile tone-{{ $statusTones[$key] }}" data-filter="{{ $key }}" aria-pressed="false">
                    <span class="stat-value">{{ number_format($statusCounts[$key]) }}</span>
                    <span class="label">{{ $label }}</span>
                </button>
            @endforeach
        </div>

        @if (empty($matrix))
            <x-empty-state :title="__('No ASINs in this run')" icon="calendar" />
        @else
            <x-data-table caption="Predicted reorders per ASIN and month" csv="po-forecast-matrix.csv" copy="asin" :filter="false" id="fc-data-table">
                <x-slot:tools>
                    <label class="sr-only" for="fc-search">{{ __('Search ASINs') }}</label>
                    <input id="fc-search" class="input" type="search" placeholder="{{ __('Search by ASIN or SKU') }}">
                    <span class="label" data-rows-status aria-live="polite"></span>
                </x-slot:tools>
                <thead>
                    <tr>
                        <x-th sort column="asin">{{ __('ASIN') }}</x-th>
                        <x-th sort>{{ __('SKU') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Velocity/wk') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Inventory') }}</x-th>
                        <x-th sort type="number">{{ __('Coverage') }}</x-th>
                        @foreach ($monthKeys as $mk)
                            <x-th sort type="number" class="num">{{ $monthLabel($mk) }}</x-th>
                        @endforeach
                        <x-th><span class="sr-only">{{ __('Details') }}</span></x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($matrix as $row)
                        @php $rowUrl = route('tools.po-forecasting.index', ['asin' => $row['asin']]); @endphp
                        <tr id="row-{{ Str::slug($row['asin']) }}" class="[&.is-selected>td]:bg-surface-2"
                            data-asin="{{ $row['asin'] }}" data-sku="{{ $row['sku'] }}" data-status="{{ $row['status'] }}">
                            <td class="mono" data-value="{{ $row['asin'] }}"><a href="{{ $rowUrl }}" class="fc-row-link font-semibold">{{ $row['asin'] }}</a></td>
                            <td>{{ $row['sku'] ?? '—' }}</td>
                            <td class="num" data-value="{{ $row['velocity'] }}">{{ number_format($row['velocity'], 1) }}</td>
                            <td class="num" data-value="{{ $row['inventory'] ?? -1 }}">{{ $row['inventory'] === null ? '—' : number_format($row['inventory']) }}</td>
                            <td data-value="{{ $row['coverage_weeks'] ?? 0 }}">
                                {{ number_format((float) $row['coverage_weeks'], 1) }} {{ __('wks') }}
                                <span class="muted text-xs">({{ $sourceLabels[$row['coverage_source']] ?? $row['coverage_source'] }})</span>
                            </td>
                            @if ($row['status'] !== 'forecasted')
                                <td colspan="{{ count($monthKeys) }}">
                                    <x-status-badge :tone="$statusTones[$row['status']]">{{ $row['status'] === 'no_data' ? Str::ucfirst($row['fetch_error'] ?? __('No data')) : __('Suppressed: overstocked') }}</x-status-badge>
                                </td>
                            @else
                                @foreach ($monthKeys as $mk)
                                    @php $cell = $row['months'][$mk]; @endphp
                                    <td class="num" data-value="{{ $cell['mid'] }}" title="{{ __('Range :low–:high', ['low' => $cell['low'], 'high' => $cell['high']]) }}{{ $cell['is_overridden'] ? ' · '.__('month override') : '' }}">
                                        {{ number_format($cell['mid']) }}{{ $cell['is_overridden'] ? ' *' : '' }}{{ $cell['has_bulk'] ? ' +' : '' }}
                                    </td>
                                @endforeach
                            @endif
                            <td>
                                <a href="{{ $rowUrl }}" class="fc-row-link icon-btn icon-btn-sm group" aria-expanded="false" aria-label="{{ __('Show ASIN :asin', ['asin' => $row['asin']]) }}">
                                    <x-icon name="chevron-down" size="sm" class="transition-transform group-aria-expanded:rotate-180" />
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
            <p class="muted text-xs m-0">{{ __('+ a bulk-buy scenario falls in that month (not included in the number). * a month override replaces the simulated number, for display only.') }}</p>
        @endif
    </x-card>

    <script type="application/json" id="po-forecasting-config">@json($pageConfig)</script>
    @vite('resources/js/tools/po-forecasting.js')
@endif
