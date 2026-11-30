@php
    /** @var \Illuminate\Support\Collection $products */
    /** @var string $asin */
    /** @var string $unitCost */
    /** @var string $discountPct */
    /** @var string $bulkUnits */
    /** @var string $velocity */
    /** @var ?array $result */
    $money = fn ($v, int $decimals = 2) => $v === null ? '—' : ((float) $v < 0 ? '-' : '').'$'.number_format(abs((float) $v), $decimals);
@endphp

<x-notice tone="info" id="nrp-bulkcalc-legend" :title="__('Forward-modeling only.')">
    {{ __('Amazon\'s weekly costs only report what already happened, so this is pure math against the current rate boxes. It models three real costs of a bulk buy: (1) the headline discount in total dollars, (2) the extra co-op liability from concentrating volume into one purchase (a liability-concentration effect vs. a single normal-cadence PO\'s co-op bill, not a permanent increase), and (3) pull-forward: how many months of normal demand this buy covers and how many regular POs it displaces, shown as a timing disclosure, not a dollar figure. No data is written by this calculator.') }}
</x-notice>

<x-card id="nrp-bulkcalc-form" :title="__('Bulk buy')">
    {{-- One calc_asin field only: the old page also sent a hidden copy after the select, which won, so picking a product never took effect. --}}
    <form method="get" action="{{ route('tools.net-realized-price.index') }}" class="filter-bar" id="nrp-bulkcalc-fields">
        <input type="hidden" name="tab" value="bulk_calc">
        <div class="field grow">
            <label for="nrp-calc-asin">{{ __('Product') }}</label>
            <select name="calc_asin" id="nrp-calc-asin" class="select" data-nrp-autosubmit>
                <option value="">{{ __('— pick to prefill cost —') }}</option>
                @foreach ($products as $p)
                    <option value="{{ $p->asin }}" @selected($asin === $p->asin)>{{ $p->sku ?? $p->asin }} — {{ $p->title }}</option>
                @endforeach
            </select>
        </div>
        <x-form-field name="calc_unit_cost" id="nrp-calc-unit-cost" type="number" step="0.01" class="w-32" :label="__('Unit cost ($)')" :value="$unitCost" />
        <x-form-field name="calc_discount_pct" id="nrp-calc-discount" type="number" step="0.1" class="w-28" :label="__('Bulk discount %')" :value="$discountPct" />
        <x-form-field name="calc_bulk_units" id="nrp-calc-bulk-units" type="number" step="1" class="w-28" :label="__('Bulk buy units')" :value="$bulkUnits" />
        <x-form-field name="calc_velocity" id="nrp-calc-velocity" type="number" step="1" class="w-36" :label="__('Regular monthly velocity')" :value="$velocity" />
        <button type="submit" class="btn btn-primary">{{ __('Calculate') }}</button>
    </form>
</x-card>

@if ($result)
    <div class="flex flex-col gap-4" id="nrp-bulkcalc-result">
        <x-stat-row class="stat-row-tight">
            <x-stat-tile :label="__('Net/unit, regular')" :value="$money($result['net_regular_per_unit'])" />
            <x-stat-tile :label="__('Net/unit, bulk')" :value="$money($result['net_bulk_per_unit'])" />
            <x-stat-tile :label="__('Bulk cost/unit (post-discount)')" :value="$money($result['cost_bulk_per_unit'])" />
            <x-stat-tile :label="__('% below base cost')" :value="$result['pct_below_base_cost'] !== null ? number_format($result['pct_below_base_cost'], 1).'%' : '—'" />
        </x-stat-row>

        <x-card :title="__('Three costs of this bulk buy')">
            <dl class="scope-list scope-list-flush">
                <dt>{{ __('1. Discount total') }}</dt>
                <dd>{{ $money($result['cost_1_discount_total']) }} {{ __('— the headline savings, in total dollars across all bulk units.') }}</dd>

                <dt>{{ __('2. Co-op liability delta') }}</dt>
                <dd>
                    {{ $money($result['cost_2_coop_delta']) }}
                    {{ __('— co-op on this bulk PO ($:bulk) vs. a single regular-cadence PO ($:reg). A concentration effect, not a permanent cost increase.', ['bulk' => number_format($result['cost_2_coop_on_bulk_po'], 2), 'reg' => number_format($result['cost_2_coop_on_regular_po'], 2)]) }}
                </dd>

                <dt>{{ __('3. Pull-forward') }}</dt>
                <dd>
                    {{ $result['cost_3_months_covered'] !== null ? number_format($result['cost_3_months_covered'], 1).' '.__('months of demand covered') : __('— velocity not set') }}@if ($result['cost_3_regular_pos_displaced'] !== null), {{ number_format($result['cost_3_regular_pos_displaced'], 1) }} {{ __('regular PO(s) displaced afterward. Timing only, not a dollar figure.') }}@endif
                </dd>
            </dl>
        </x-card>
    </div>
@elseif ($asin !== '' || $unitCost !== '')
    <x-notice tone="warn">{{ __('Fill in unit cost, discount %, bulk units, and regular monthly velocity to calculate.') }}</x-notice>
@endif
