{{--
    Cost watchlist (App\Services\Ppm\CostWatchlist, shared with Net Realized
    Price and the Net PPM watchlist): below cost on Pricing Intelligence's
    latest scan, against the cost changes logged here. Overlap rows first.
--}}
@php
    $money = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 2);
@endphp

<x-card id="mkt-watchlist-legend" :title="__('How to read this')">
    <x-slot:actions>
        <x-freshness-badge :updated-at="$latestScan?->completed_at ?? $latestScan?->started_at" :stale-after-hours="36" :source="__('Pricing Intelligence scan')" />
    </x-slot:actions>
    <p class="muted text-sm m-0">{{ __('"We just raised our cost" and "already selling below cost" together is concentrated PO-cessation risk: Amazon may flag the product unprofitable and stop ordering outright, a step change rather than a trim. Below cost is from Pricing Intelligence\'s latest scan; cost changes are logged here by hand (only a few are ever in flight, so there is no elasticity model).') }}</p>
</x-card>

@if ($overlapCount > 0)
    <x-notice tone="bad" :title="trans_choice('Below cost with a cost increase logged: :count product.|Below cost with a cost increase logged: :count products.', $overlapCount, ['count' => $overlapCount])">
        {{ __('The highest PO-cessation risk. Listed first, with a red stripe.') }}
    </x-notice>
@endif

<x-card id="mkt-watchlist-form" :title="__('Log a cost change')">
    <form method="post" action="{{ route('tools.marketplace-forecast.cost-changes.add') }}" class="filter-bar">
        @csrf
        <x-form-field name="asin" :label="__('ASIN')" :value="old('asin')" required maxlength="20" class="mono" id="mkt-cc-asin" />
        <x-form-field name="old_cost" type="number" step="0.01" :label="__('Old cost')" :value="old('old_cost')" id="mkt-cc-old" />
        <x-form-field name="new_cost" type="number" step="0.01" :label="__('New cost')" :value="old('new_cost')" required id="mkt-cc-new" />
        <x-form-field name="effective_date" type="date" :label="__('Effective date')" :value="old('effective_date')" required id="mkt-cc-date" />
        <div class="grow">
            <x-form-field name="expected_demand_impact" :label="__('Expected demand impact (note)')" :value="old('expected_demand_impact')" maxlength="255" :placeholder="__('Free text, not an elasticity model')" id="mkt-cc-impact" />
        </div>
        <button type="submit" class="btn btn-primary">{{ __('Log') }}</button>
    </form>
</x-card>

<x-card id="mkt-watchlist-table" :title="__('Watchlist')">
    @if (empty($rows))
        <x-empty-state :title="__('Nothing on the watchlist')" icon="check">
            {{ __('Nothing is below cost on the latest scan and no cost changes are logged.') }}
        </x-empty-state>
    @else
        <x-data-table caption="Cost watchlist" csv="marketplace-forecast-cost-watchlist.csv" copy="asin" class="pm-table">
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('SKU / ASIN') }}</x-th>
                    <x-th sort>{{ __('Title') }}</x-th>
                    <x-th sort>{{ __('Below cost') }}</x-th>
                    <x-th sort>{{ __('Cost change') }}</x-th>
                    <x-th sort>{{ __('Effective') }}</x-th>
                    <x-th sort>{{ __('Impact note') }}</x-th>
                    <x-th><span class="sr-only">{{ __('Remove') }}</span></x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $r)
                    <tr @class(['pm-row' => $r['overlap']]) @if ($r['overlap']) style="--tone: var(--bad)" @endif>
                        <td data-value="{{ $r['asin'] }}">
                            {{ $r['sku'] ?? $r['asin'] }}
                            <div class="muted text-xs mono">{{ $r['asin'] }}</div>
                        </td>
                        <td class="truncate-cell-sm text-sm" title="{{ $r['title'] }}">{{ $r['title'] ?? '—' }}</td>
                        <td>@if ($r['is_below_cost'])<x-status-badge tone="bad">{{ __('Below cost') }}</x-status-badge>@else — @endif</td>
                        <td class="text-sm">{{ $r['has_cost_increase'] ? $money($r['old_cost']).' → '.$money($r['new_cost']) : '—' }}</td>
                        <td class="text-sm" data-value="{{ $r['effective_date']?->toDateString() }}">{{ $r['effective_date']?->format('M j, Y') ?? '—' }}</td>
                        <td class="text-sm whitespace-normal">{{ $r['expected_demand_impact'] ?? '—' }}</td>
                        <td>
                            @if ($r['cost_change_id'])
                                <form method="post" action="{{ route('tools.marketplace-forecast.cost-changes.deactivate', $r['cost_change_id']) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-danger">{{ __('Remove') }}</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
