{{--
    Bulk-buy (MarketplaceForecastService::bulkBuyCandidates): candidates
    ranked by estimated pull-forward, with an opt-in that writes the shared
    po_bulk_buy_scenarios table, and the Born to Run ramp analogs.
--}}
@php
    use Illuminate\Support\Carbon;
@endphp

<x-card id="mkt-bulkbuy-legend" :title="__('How to read this')">
    <x-slot:actions>
        <x-freshness-badge :updated-at="$poForecastRunAt" :stale-after-hours="36" :source="__('PO Forecasting run')" />
    </x-slot:actions>
    <p class="muted text-sm m-0">{{ __('Which products go into a bulk buy depends on our own stock and cash, which Amazon\'s data can\'t predict, so this doesn\'t try. It ranks candidates for when an offer window opens.') }}</p>
</x-card>

<x-card id="mkt-bulkbuy-table" :title="__('Candidates')">
    <form method="get" action="{{ route('tools.marketplace-forecast.index') }}" class="filter-bar" id="mkt-bulkbuy-form">
        <input type="hidden" name="tab" value="bulk_buy">
        <div class="field">
            <label for="mkt-discount">{{ __('Offered discount %') }}</label>
            <input class="input" type="number" step="0.1" id="mkt-discount" name="discount" value="{{ $offeredDiscount }}">
        </div>
        <button type="submit" class="btn">{{ __('Re-rank') }}</button>
    </form>

    @if (empty($candidates))
        <x-empty-state :title="__('Nothing to rank yet')" icon="layers">
            {{ __('Candidates come from PO Forecasting\'s latest run; there isn\'t one yet, or no product in it has sales.') }}
        </x-empty-state>
    @else
        <x-data-table caption="Bulk-buy candidates" csv="marketplace-forecast-bulk-buy.csv" copy="asin">
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('SKU / ASIN') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Coverage now (wks)') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Algo units, next 12 wks') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Est. pull-forward') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Margin at discount') }}</x-th>
                    <x-th>{{ __('Opt in') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($candidates as $c)
                    <tr>
                        <td data-value="{{ $c['asin'] }}">
                            {{ $c['sku'] ?? $c['asin'] }}
                            <div class="muted text-xs mono">{{ $c['asin'] }}</div>
                        </td>
                        <td class="num" data-value="{{ $c['current_coverage_weeks'] ?? '' }}">
                            {{ $c['current_coverage_weeks'] !== null ? number_format($c['current_coverage_weeks'], 1) : '—' }}
                            @if ($c['is_aged_risk'])
                                <div><x-status-badge tone="warn" title="{{ __('Already above the overstock threshold') }}">{{ __('Aged risk') }}</x-status-badge></div>
                            @endif
                        </td>
                        <td class="num" data-value="{{ $c['projected_algorithmic_units_12wk'] }}">{{ number_format($c['projected_algorithmic_units_12wk']) }}</td>
                        <td class="num" data-value="{{ $c['pull_forward_units_estimate'] }}" title="{{ $c['suppression_is_asin_specific'] ? __('From this ASIN\'s own bulk-buy history') : __('Pooled average: no bulk-buy history of its own') }}">
                            {{ number_format($c['pull_forward_units_estimate']) }}
                            <div class="muted text-xs">{{ $c['suppression_pct_used'] }}%{{ $c['suppression_is_asin_specific'] ? '' : '*' }}</div>
                        </td>
                        <td class="num" data-value="{{ $c['margin_impact_pct'] ?? '' }}">{{ $c['margin_impact_pct'] !== null ? number_format($c['margin_impact_pct'], 1).'%' : '—' }}</td>
                        <td>
                            <form method="post" action="{{ route('tools.marketplace-forecast.bulk-buy.opt-in') }}" class="flex flex-wrap items-center gap-2">
                                @csrf
                                <input type="hidden" name="asin" value="{{ $c['asin'] }}">
                                <label class="sr-only" for="mkt-optin-date-{{ $loop->index }}">{{ __('Expected date') }}</label>
                                <input class="input" type="date" id="mkt-optin-date-{{ $loop->index }}" name="expected_date" required>
                                <label class="sr-only" for="mkt-optin-units-{{ $loop->index }}">{{ __('Units') }}</label>
                                <input class="input w-24" type="number" min="1" id="mkt-optin-units-{{ $loop->index }}" name="expected_units" placeholder="{{ __('units') }}" required>
                                <button type="submit" class="btn btn-sm">{{ __('Opt in') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
        <p class="muted text-sm mt-3 mb-0">{{ __('* Pooled average across every product with its own bulk-buy history: this one doesn\'t have enough to estimate on its own.') }}</p>
    @endif
</x-card>

@if ($btrRows->isNotEmpty())
    <x-card id="mkt-btr-card" :title="__('Born to Run launches: ramp-curve analogs')">
        <x-slot:actions>
            <form method="post" action="{{ route('tools.marketplace-forecast.derive-ramp-profiles') }}">
                @csrf
                <button type="submit" class="btn btn-sm">{{ __('Derive or refresh all shapes') }}</button>
            </form>
        </x-slot:actions>
        <p class="muted text-sm">{{ __('Shapes from each launch\'s Born to Run PO quantities. Use a profiled ASIN as the analog when setting a new product\'s ramp on the Sales-In tab.') }}</p>
        <x-data-table caption="Born to Run launches" :filter="false" copy="asin">
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('ASIN') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('BTR POs') }}</x-th>
                    <x-th sort>{{ __('Launch order date') }}</x-th>
                    <x-th sort>{{ __('Profile') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($btrRows as $b)
                    <tr>
                        <td class="mono">{{ $b->asin }}</td>
                        <td class="num">{{ $b->po_count }}</td>
                        <td data-value="{{ $b->launch_date }}">{{ Carbon::parse($b->launch_date)->format('M j, Y') }}</td>
                        <td>
                            @if ($profileWeekCounts->has($b->asin))
                                <x-status-badge tone="good">{{ __('Profiled (:n weeks)', ['n' => $profileWeekCounts[$b->asin]]) }}</x-status-badge>
                            @else
                                <span class="muted text-sm">{{ __('Not enough distinct PO weeks') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    </x-card>
@endif
