@php
    /** @var array<string, \App\Models\NrpDeductionRate> $rates */
    /** @var ?\App\Models\NrpParams $params */
    /** @var array $asinRows */
    /** @var array $totals */
    /** @var float $totalResidual */
    /** @var ?float $totalResidualPct */
    /** @var array $nrpBelowCogsAsins */
    /** @var array $priceMonitorBelowCost */
    /** @var int $overlapCount */
    /** @var array $actualRates  DeductionStats::actualNrpRates() */
    $labels = ['freight' => __('Freight'), 'damage' => __('Damage'), 'marketing' => __('Marketing'), 'coop' => __('Co-op'), 'early_pay' => __('Early pay')];
    $money = fn ($v, int $decimals = 2) => $v === null ? '—' : ((float) $v < 0 ? '-' : '').'$'.number_format(abs((float) $v), $decimals);
@endphp

<x-card id="nrp-overview-legend" :title="__('How to read this')">
    <dl class="scope-list scope-list-flush">
        <dt>{{ __('Control total') }}</dt>
        <dd>{{ __("Actual contra-COGS below is Amazon's own reported figure (contraCogsPerUnit × units; the lump-sum field is confirmed always null in this account's data, so the per-unit figure is exact, not an estimate).") }}</dd>
        <dt>{{ __('Modeled fixed') }}</dt>
        <dd>{{ __('What the five rate boxes below predict, applied to shipped COGS per your chosen base/sequencing per rate.') }}</dd>
        <dt>{{ __('Residual') }}</dt>
        <dd>{{ __('= actual − modeled. Self-validating: if this sits near zero outside PBDD/BFCM and spikes during those events, the rates are right. A persistent non-zero residual in an ordinary month means a deduction category isn\'t accounted for yet.') }}</dd>
        <dt>{{ __('Net per unit') }}</dt>
        <dd>{{ __('(Shipped COGS − actual contra-COGS) ÷ units. "Shipped COGS" is Amazon\'s figure: what Amazon pays us. "Amazon cost" is our list cost to Amazon per unit (the product\'s cost, the same figure Deal Funding uses); net/unit below it is what the deductions took. "Our COGS" is what the product costs us to make (the product\'s COGS, from the MRP workbook or the Products page); ⚠ means net/unit is below it.') }}</dd>
    </dl>
</x-card>

<x-card id="nrp-rate-boxes" :title="__('Deduction rate boxes')">
    <form method="post" action="{{ route('tools.net-realized-price.rates.update') }}" class="form-stack">
        @csrf
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            @foreach ($labels as $key => $label)
                @php $rate = $rates[$key] ?? null; @endphp
                <fieldset class="field">
                    <legend class="sr-only">{{ $label }}</legend>
                    <label for="nrp-rate-{{ $key }}">{{ $label }} (%)</label>
                    <input type="number" step="0.001" name="rate_{{ $key }}" id="nrp-rate-{{ $key }}" value="{{ old('rate_'.$key, $rate->rate_pct ?? 0) }}" class="input" @error('rate_'.$key) aria-invalid="true" @enderror>
                    <select name="base_{{ $key }}" class="select" aria-label="{{ __(':rate base', ['rate' => $label]) }}">
                        <option value="gross" @selected(old('base_'.$key, $rate->base_type ?? 'gross') === 'gross')>{{ __('% of gross') }}</option>
                        <option value="running_remainder" @selected(old('base_'.$key, $rate->base_type ?? 'gross') === 'running_remainder')>{{ __('% of remainder') }}</option>
                    </select>
                    @error('rate_'.$key)<p class="field-error"><x-icon name="alert" size="sm" />{{ $message }}</p>@enderror
                    @if ($actualRates['invoiced'] > 0)
                        @php $actual = $actualRates['rates'][$key] ?? null; @endphp
                        <p class="muted text-sm m-0" data-actual-rate="{{ $key }}">{{ __('Actual: :pct', ['pct' => $actual === null ? '—' : number_format($actual, 2).'%']) }}</p>
                    @endif
                </fieldset>
            @endforeach
        </div>
        @if ($actualRates['invoiced'] > 0)
            <p class="muted text-sm m-0" id="nrp-actual-rates">{{ __('Actual is what Amazon deducted in its payments from :from to :to, as a share of the invoices it paid in them (Deductions Tracker). Deductions no rate box covers (shortages, chargebacks, returns, uncategorised): :other%.', ['from' => \Illuminate\Support\Carbon::parse($actualRates['from'])->format('M Y'), 'to' => \Illuminate\Support\Carbon::parse($actualRates['to'])->format('M Y'), 'other' => number_format($actualRates['unassigned'], 2)]) }}
                @can('tool.deductions-tracker')<a href="{{ route('tools.deductions-tracker.index') }}">{{ __('Open the Deductions Tracker') }}</a>@endcan</p>
        @else
            <p class="muted text-sm m-0" id="nrp-actual-rates">{{ __('Actual rates appear here once the Deductions Tracker has Amazon\'s payments for a complete month.') }}</p>
        @endif
        <p class="muted text-sm m-0">{{ __('"% of gross" = computed against shipped COGS directly (parallel). "% of remainder" = computed against what\'s left after every prior rate in this order: freight, damage, marketing, co-op, early pay. Mixing the two is allowed; each rate keeps its own choice.') }}</p>
        <div class="flex flex-wrap items-end gap-2">
            <div class="grow max-w-md">
                <x-form-field name="reason" id="nrp-rates-reason" :label="__('Reason for this change')" :value="old('reason')" required />
            </div>
            <button type="submit" class="btn btn-primary">{{ __('Save rates') }}</button>
        </div>
    </form>
</x-card>

<x-stat-row id="nrp-totals" class="stat-row-tight">
    <x-stat-tile :label="__('Shipped units')" :value="number_format($totals['units'])" />
    <x-stat-tile :label="__('Shipped COGS')" :value="$money($totals['cogs'], 0)" />
    <x-stat-tile :label="__('Actual contra-COGS')" :value="$money($totals['actual'], 0)" />
    <x-stat-tile :label="__('Modeled fixed')" :value="$money($totals['modeled'], 0)" />
    <div class="stat-tile">
        <div class="label">{{ __('Residual') }}</div>
        <div class="stat-value {{ $totalResidual >= 0 ? 'text-warn' : 'text-good' }}">{{ $money($totalResidual, 0) }}</div>
        <div class="stat-sub">{{ $totalResidualPct !== null ? __(':pct% of COGS', ['pct' => number_format($totalResidualPct, 1)]) : __('actual − modeled') }}</div>
    </div>
</x-stat-row>

@if (! empty($nrpBelowCogsAsins) || ! empty($priceMonitorBelowCost))
    <x-notice tone="bad" id="nrp-below-cogs">
        <strong>{{ count($nrpBelowCogsAsins) }}</strong> {{ __('ASIN(s) below their own COGS this period by NRP\'s calc.') }}
        <strong>{{ $overlapCount }}</strong> {{ __('of those are also flagged below cost in Pricing Intelligence\'s latest scan (⚠ + 💲 below): the strongest signal, agreeing on both a period-average and a live-price basis.') }}
        {{ count($priceMonitorBelowCost) }} {{ __('total ASIN(s) currently flagged by Pricing Intelligence overall; a mismatch with NRP\'s list is expected: Pricing Intelligence is a live-price snapshot, NRP is a period average, and a short promo can trip one without the other.') }}
    </x-notice>
@endif

<x-card id="nrp-asin-table" :title="__('By ASIN')">
    <x-slot:actions>
        <a class="btn btn-sm" id="nrp-export-asins" href="{{ route('tools.net-realized-price.export-csv', ['table' => 'asins', 'start' => $start, 'end' => $end]) }}"><x-icon name="csv" size="sm" />{{ __('Export CSV') }}</a>
    </x-slot:actions>
    @if (empty($asinRows))
        <x-empty-state :title="__('No data in this window')" icon="receipt">
            {{ __('No ASIN has a week starting in this range. Try a wider range, or All data.') }}
        </x-empty-state>
    @else
        <x-data-table caption="Net realized price by ASIN" copy="asin">
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('SKU / ASIN') }}</x-th>
                    <x-th sort>{{ __('Title') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Units') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Shipped COGS') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Actual contra-COGS') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Modeled fixed') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Residual') }}</x-th>
                    <x-th sort type="number" class="num" title="{{ __('Our list cost to Amazon per unit, from the product') }}">{{ __('Amazon cost') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Net/unit') }}</x-th>
                    <x-th sort type="number" class="num" title="{{ __('What the product costs us to make, from the product') }}">{{ __('Our COGS') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($asinRows as $r)
                    @php
                        $belowCogs = isset($nrpBelowCogsAsins[$r['asin']]);
                        $belowCostLive = isset($priceMonitorBelowCost[$r['asin']]);
                    @endphp
                    <tr>
                        <td data-value="{{ $r['asin'] }}">
                            {{ $r['sku'] ?? $r['asin'] }}
                            <div class="muted text-xs mono">{{ $r['asin'] }}</div>
                        </td>
                        <td class="truncate-cell text-sm" title="{{ $r['title'] }}">{{ $r['title'] ?? '—' }}</td>
                        <td class="num">{{ number_format($r['units']) }}</td>
                        <td class="num" data-value="{{ $r['shipped_cogs'] }}">{{ $money($r['shipped_cogs']) }}</td>
                        <td class="num" data-value="{{ $r['actual_contra_cogs'] }}">{{ $money($r['actual_contra_cogs']) }}</td>
                        <td class="num" data-value="{{ $r['modeled_fixed'] }}">{{ $money($r['modeled_fixed']) }}</td>
                        <td class="num {{ $r['residual'] >= 0 ? 'text-warn' : 'text-good' }}" data-value="{{ $r['residual'] }}">{{ $money($r['residual']) }}</td>
                        <td class="num" data-value="{{ $r['cogs'] ?? -1 }}">{{ $money($r['cogs']) }}</td>
                        <td class="num {{ $belowCogs ? 'tone-text-bad font-semibold' : '' }}" data-value="{{ $r['net_per_unit'] ?? -1 }}">{{ $money($r['net_per_unit']) }}{{ $belowCogs ? ' ⚠' : '' }}{{ $belowCostLive ? ' 💲' : '' }}@if ($belowCogs)<span class="sr-only"> {{ __('below our COGS') }}</span>@endif @if ($belowCostLive)<span class="sr-only"> {{ __('below cost in Pricing Intelligence\'s latest scan') }}</span>@endif</td>
                        <td class="num whitespace-nowrap nrp-cogs-cell" data-value="{{ $r['our_cogs'] ?? -1 }}"
                            data-url="{{ route('tools.net-realized-price.cogs.update', $r['asin']) }}" data-cogs="{{ $r['our_cogs'] }}" data-asin="{{ $r['asin'] }}">
                            <span class="nrp-cogs-view inline-flex items-center justify-end gap-1">
                                {{ $money($r['our_cogs']) }}
                                <button type="button" class="icon-btn icon-btn-sm nrp-cogs-edit {{ $r['our_cogs'] === null ? 'text-accent' : '' }}"
                                        title="{{ $r['our_cogs'] === null ? __('Enter our COGS') : __('Edit our COGS') }}"
                                        aria-label="{{ __('Edit our COGS for :asin', ['asin' => $r['asin']]) }}"><x-icon name="edit" size="sm" /></button>
                            </span>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
    <x-slot:footer>
        <p class="muted text-sm m-0">{{ __('⚠ = below our COGS this period by NRP\'s own calc. 💲 = also currently flagged below cost by Pricing Intelligence\'s latest scan. The pencil enters or changes our COGS (CAD per unit) right here; it is saved to the product, the same value as the Products page.') }}</p>
    </x-slot:footer>
</x-card>

{{-- The inline "Our COGS" editor, cloned into a cell by net-realized-price.js. --}}
<template id="nrp-cogs-editor">
    <form class="inline-flex items-center justify-end gap-1">
        <input type="number" step="0.01" min="0" placeholder="0.00" class="input num w-24">
        <button type="submit" class="icon-btn icon-btn-sm" title="{{ __('Save') }}" aria-label="{{ __('Save') }}"><x-icon name="check" size="sm" /></button>
        <button type="button" class="icon-btn icon-btn-sm" title="{{ __('Cancel') }}" aria-label="{{ __('Cancel') }}" data-cancel><x-icon name="x" size="sm" /></button>
    </form>
</template>

<x-card id="nrp-params-card" :title="__('Parameters')">
    <form method="post" action="{{ route('tools.net-realized-price.params.update') }}" class="flex flex-wrap items-end gap-3">
        @csrf
        <div class="field">
            <label for="nrp-unit-basis">{{ __('Unit basis') }}</label>
            <select name="unit_basis" id="nrp-unit-basis" class="select">
                @foreach (['requested' => __('Requested'), 'accepted' => __('Accepted'), 'received' => __('Received')] as $ub => $ubLabel)
                    <option value="{{ $ub }}" @selected(old('unit_basis', $params->unit_basis ?? 'received') === $ub)>{{ $ubLabel }}</option>
                @endforeach
            </select>
        </div>
        <x-form-field name="variance_threshold_pct" id="nrp-variance-threshold" type="number" step="0.1" class="w-28" :label="__('Variance alert threshold %')" :value="old('variance_threshold_pct', $params->variance_threshold_pct ?? 15)" />
        <label class="check">
            <input type="checkbox" name="below_cogs_alert_enabled" value="1" id="nrp-below-cogs-enabled" @checked($params->below_cogs_alert_enabled ?? true)>
            <span>{{ __('Below-COGS alerts enabled') }}</span>
        </label>
        <div class="grow max-w-sm">
            <x-form-field name="params_reason" id="nrp-params-reason" :label="__('Reason for this change')" :value="old('params_reason')" required />
        </div>
        <button type="submit" class="btn">{{ __('Save parameters') }}</button>
    </form>
</x-card>
