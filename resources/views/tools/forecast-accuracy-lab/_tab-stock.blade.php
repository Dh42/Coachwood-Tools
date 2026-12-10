{{--
    Stock risk (spec 9.4): the walk-forward on the live demand model, beside
    the 30-day average's verdict. StockRisk builds it on each view. Since the
    decision of 2026-12-10 this walk is Stock Forecast's verdict, saved daily
    by stock-forecast:run with the 30-day average's verdict beside it.
--}}
@php
    $r = $risk;
    $p = $r['params'];
    $labels = ['at_risk' => __('At risk'), 'ok' => __('OK'), 'no_inventory_data' => __('No inventory'), 'no_forecast' => __('No forecast'), 'no_demand' => __('No demand forecast'), 'no_sales_data' => __('No sales')];
    $tones = ['at_risk' => 'bad', 'ok' => 'good'];
    $rows = collect($r['rows'])->sortBy(fn ($x) => [$x->risk === 'at_risk' ? 0 : ($x->differs ? 1 : 2), $x->stockout_date ?? '9999', $x->asin])->values();
    $atRisk = $rows->where('risk', 'at_risk')->count();
    $oldAtRisk = $rows->where('old_risk', 'at_risk')->count();
    $differ = $rows->where('differs', true)->count();
@endphp

<x-card id="lab-stock" :title="__('Stock risk on the live model')">
    @if ($r['run'] === null)
        <x-empty-state :title="__('No forecast run yet')" icon="clock">{{ __('Stock risk walks Amazon\'s on-hand stock forward on the live model\'s latest forecast. It appears after forecast:run has saved one.') }}</x-empty-state>
    @else
        <p class="muted text-sm">{{ __('Stock Forecast uses this for its statuses, and keeps the old 30-day average\'s verdict for comparison here. This walks each product\'s Amazon on-hand units forward a day at a time on the live model\'s forecast, adds confirmed purchase orders on their expected arrival, and finds the first day it runs out, up to :d days ahead.', ['d' => $p->stock_horizon_days]) }}</p>
        <p class="muted text-sm" id="lab-stock-sources">
            {{ __('Forecast: :m, weeks from :o.', ['m' => \App\Forecast\Engine\DemandEngine::LABELS[$r['run']->model_key] ?? $r['run']->model_key, 'o' => $date(\Illuminate\Support\Carbon::parse($r['run']->origin_date)->addDay())]) }}
            {{ __('Open POs pulled :t; a PO arrives :n days after its ship window ends, and only Acknowledged POs count.', ['t' => $r['open_pos_pulled_at'] ? \Illuminate\Support\Carbon::parse($r['open_pos_pulled_at'])->format('M j, H:i') : __('never'), 'n' => $p->po_arrival_days]) }}
            @if ($r['stale_pos'] > 0){{ trans_choice(':n PO line was dropped because its expected arrival has passed.|:n PO lines were dropped because their expected arrival has passed.', $r['stale_pos'], ['n' => $r['stale_pos']]) }}@endif
            {{ $r['old_run_date'] ? __('The 30-day average\'s verdict is from Stock Forecast\'s :d run.', ['d' => $date($r['old_run_date'])]) : __('Stock Forecast hasn\'t run yet.') }}
        </p>

        <x-stat-row class="stat-row-tight" id="lab-stock-counts">
            <x-stat-tile :label="__('At risk here')" :value="$atRisk" />
            <x-stat-tile :label="__('At risk on the 30-day average')" :value="$r['old_run_date'] ? $oldAtRisk : null" />
            <x-stat-tile :label="__('Verdicts differ')" :value="$r['old_run_date'] ? $differ : null" />
        </x-stat-row>

        <x-data-table caption="Stock risk by product" csv="stock-risk.csv" copy="asin">
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('ASIN') }}</x-th>
                    <x-th sort>{{ __('Here') }}</x-th>
                    <x-th sort>{{ __('30-day average') }}</x-th>
                    <x-th sort type="number">{{ __('On hand') }}</x-th>
                    <x-th sort type="number">{{ __('Forecast per day') }}</x-th>
                    <x-th sort type="number">{{ __('30-day average') }}</x-th>
                    <x-th sort>{{ __('Confirmed POs') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $x)
                    <tr>
                        <td data-value="{{ $x->asin }}"><span class="mono">{{ $x->asin }}</span><div class="muted text-xs">{{ $x->sku }}</div></td>
                        <td data-value="{{ $x->risk }} {{ $x->stockout_date }}">
                            <x-status-badge :tone="$tones[$x->risk] ?? 'mute'">{{ $labels[$x->risk] ?? $x->risk }}</x-status-badge>
                            @if ($x->stockout_date)<div class="text-sm">{{ __('Runs out :d', ['d' => $date($x->stockout_date)]) }}</div>@endif
                            @if ($x->risk === 'no_forecast' && $x->forecast_status)<div class="muted text-xs">{{ str_replace('_', ' ', $x->forecast_status) }}</div>@endif
                            @if ($x->differs)<div class="text-xs"><x-status-badge tone="warn" :icon="false">{{ __('differs') }}</x-status-badge></div>@endif
                        </td>
                        <td data-value="{{ $x->old_risk }} {{ $x->old_stockout_date }}">
                            @if ($x->old_risk)
                                <x-status-badge :tone="$tones[$x->old_risk] ?? 'mute'" :icon="false">{{ $labels[$x->old_risk] ?? str_replace('_', ' ', $x->old_risk) }}</x-status-badge>
                                @if ($x->old_stockout_date)<div class="text-sm">{{ __('Runs out :d', ['d' => $date($x->old_stockout_date)]) }}</div>@endif
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                        <td class="num" data-value="{{ $x->on_hand ?? '' }}">{{ $x->on_hand === null ? '—' : number_format($x->on_hand) }}@if ($x->as_of)<div class="muted text-xs">{{ __('as of :d', ['d' => \Illuminate\Support\Carbon::parse($x->as_of)->format('M j')]) }}</div>@endif</td>
                        <td class="num">{{ $x->daily_rate === null ? '—' : number_format($x->daily_rate, 1) }}</td>
                        <td class="num">{{ $x->old_daily_rate === null ? '—' : number_format($x->old_daily_rate, 1) }}</td>
                        <td data-value="{{ $x->next_arrival }}">
                            @if ($x->confirmed_units > 0){{ number_format($x->confirmed_units) }}<div class="muted text-xs">{{ __('next :d', ['d' => $date($x->next_arrival)]) }}</div>@else<span class="muted">—</span>@endif
                            @if ($x->unconfirmed_units > 0)<div class="text-xs">{{ __(':n not confirmed', ['n' => number_format($x->unconfirmed_units)]) }}</div>@endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
        <p class="muted text-sm">{{ __('"Not confirmed" units are on POs still in Amazon\'s New state, not yet acknowledged: they aren\'t counted as arriving. Days between the inventory date and the forecast\'s first week use that week\'s rate.') }}</p>
    @endif
</x-card>
