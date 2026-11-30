{{--
    Sales-Out (MarketplaceForecastService::salesOutComparison): our trailing
    velocity against Amazon's near-term mean forecast, the catalog
    reconciliation, and Geo Sales Intelligence's seasonality for this month.
    Amazon's forecast is the latest revision of each week of its latest
    generation (amazon_forecast_vintages). P70 to P90 are shown, never compared.
--}}
@php
    use Illuminate\Support\Carbon;

    $vel = fn ($v) => $v === null ? '—' : number_format($v, 1);
    $generation = $comparison['generation_date'];
@endphp

<x-card id="mkt-salesout-legend" :title="__('How to read this')">
    <x-slot:actions>
        <x-freshness-badge :updated-at="$comparison['pulled_at']" :stale-after-hours="36" :source="$generation ? __('Amazon forecast of :d', ['d' => Carbon::parse($generation)->format('M j, Y')]) : __('Amazon forecast')" />
        <x-freshness-badge :updated-at="$comparison['po_forecast_run_at']" :stale-after-hours="36" :source="__('PO Forecasting run')" />
    </x-slot:actions>
    <dl class="scope-list scope-list-flush">
        <dt>{{ __('Our number') }}</dt>
        <dd>{{ __('PO Forecasting\'s trailing weekly sales velocity, from its latest run (not fetched again here).') }}</dd>
        <dt>{{ __('Amazon\'s number') }}</dt>
        <dd>{{ __('The mean of Amazon\'s next 4 forecast weeks, from the latest revision of its latest forecast. Amazon\'s P70, P80 and P90 are shown beside it for reference but never compared: they are supply-planning percentiles Amazon biases high on purpose.') }}</dd>
    </dl>
</x-card>

<x-stat-row id="mkt-salesout-kpis">
    <x-stat-tile :label="__('ASINs compared')" :value="number_format(count($comparison['rows']))" />
    <x-stat-tile :label="__('Large divergence (over 30%)')" :value="number_format($flaggedCount)" />
    <x-stat-tile :label="__('Tracked, not forecast')" :value="number_format(count($reconciliation['active_not_forecast']))" />
    <x-stat-tile :label="__('Forecast, not tracked')" :value="number_format(count($reconciliation['forecast_not_tracked']))" />
</x-stat-row>

@if (count($reconciliation['active_not_forecast']))
    <x-card :title="__('Tracked, but not in Amazon\'s forecast')">
        <p class="muted text-sm">{{ __('Amazon isn\'t planning to replenish these active products: a suppression signal, not a data fault.') }}</p>
        <x-data-table caption="Tracked, not forecast" csv="tracked-not-forecast.csv" copy="asin">
            <thead><tr><x-th sort column="asin">{{ __('ASIN') }}</x-th><x-th sort>{{ __('SKU') }}</x-th><x-th sort>{{ __('Title') }}</x-th></tr></thead>
            <tbody>
                @foreach ($reconciliation['active_not_forecast'] as $p)
                    <tr><td class="mono">{{ $p->asin }}</td><td>{{ $p->sku }}</td><td class="text-sm">{{ $p->title }}</td></tr>
                @endforeach
            </tbody>
        </x-data-table>
    </x-card>
@endif

@if (count($reconciliation['forecast_not_tracked']))
    <x-card :title="__('In Amazon\'s forecast, not in our product list')">
        <p class="text-sm mono m-0">{{ implode(', ', $reconciliation['forecast_not_tracked']) }}</p>
    </x-card>
@endif

@if (! empty($seasonalityThisMonth))
    <x-card id="mkt-seasonality" :title="__('Regional seasonality cross-check — :month', ['month' => now()->format('F')])">
        <p class="muted text-sm">{{ __('From Geo Sales Intelligence: each province\'s own seasonal index for this month (100 is an average month for that province, not a national baseline). A province well above 100 alongside a large national miss may be regional seasonality the national figures don\'t see. Informational only; it doesn\'t feed the forecast.') }}</p>
        <div class="table-wrap">
            <table class="table">
                <caption class="sr-only">{{ __('Seasonal index by province') }}</caption>
                <thead><tr><th scope="col">{{ __('Province') }}</th><th scope="col" class="num">{{ __('Seasonal index') }}</th><th scope="col" class="num">{{ __('Based on') }}</th></tr></thead>
                <tbody>
                    @foreach ($seasonalityThisMonth as $s)
                        <tr>
                            <td>{{ $s->province_code }}</td>
                            <td class="num">{{ number_format((float) $s->seasonal_index, 0) }}</td>
                            <td class="num">{{ trans_choice(':count year|:count years', (int) $s->based_on_months, ['count' => $s->based_on_months]) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>
@endif

<x-card id="mkt-salesout-table" :title="__('Our velocity against Amazon\'s')">
    @if (empty($comparison['rows']))
        <x-empty-state :title="__('Nothing to compare yet')" icon="trend-up">
            {{ __('This needs a PO Forecasting run or Amazon\'s forecast (amazon:ingest amazon-forecast, daily).') }}
        </x-empty-state>
    @else
        <x-data-table caption="Sales-Out comparison" csv="marketplace-forecast-sales-out.csv" copy="asin">
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('ASIN') }}</x-th>
                    <x-th sort>{{ __('SKU') }}</x-th>
                    <x-th sort>{{ __('Title') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Our units/wk') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Amazon mean/wk') }}</x-th>
                    <x-th class="num" title="{{ __('Amazon\'s P70 / P80 / P90 over the same weeks: shown, never compared') }}">{{ __('Amazon P70 / P80 / P90') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Divergence') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($comparison['rows'] as $r)
                    <tr>
                        <td class="mono">{{ $r['asin'] }}</td>
                        <td>{{ $r['sku'] ?? '—' }}</td>
                        <td class="truncate-cell-sm text-sm" title="{{ $r['title'] }}">{{ $r['title'] ?? '—' }}</td>
                        <td class="num" data-value="{{ $r['our_velocity'] ?? '' }}">{{ $vel($r['our_velocity']) }}</td>
                        <td class="num" data-value="{{ $r['amazon_velocity'] ?? '' }}">{{ $vel($r['amazon_velocity']) }}</td>
                        <td class="num muted text-sm">{{ $r['amazon_p70'] === null && $r['amazon_p90'] === null ? '—' : $vel($r['amazon_p70']).' / '.$vel($r['amazon_p80']).' / '.$vel($r['amazon_p90']) }}</td>
                        <td class="num" data-value="{{ $r['divergence_pct'] ?? -1 }}">
                            @if ($r['divergence_pct'] === null)
                                —
                            @elseif ($r['flagged'])
                                <x-status-badge tone="warn">{{ number_format($r['divergence_pct'], 0) }}%</x-status-badge>
                            @else
                                {{ number_format($r['divergence_pct'], 0) }}%
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
