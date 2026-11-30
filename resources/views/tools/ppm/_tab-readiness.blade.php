{{--
    Cost increase readiness: a quick what-if (GET, nothing saved) and saved
    proposals (ppm_cost_scenarios), modelled by PpmService::buildReadinessRow
    on the trailing 13 weeks, whatever the page's range.
--}}
@php
    $pct = fn (?float $v, int $d = 1) => $v === null ? '—' : number_format($v * 100, $d).'%';
    $money = fn (?float $v) => $v === null ? '—' : '$'.number_format($v, 2);
    $pts = fn (?float $v) => $v === null ? '—' : ($v >= 0 ? '+' : '').number_format($v, 1);
    $verdict = function (?float $modeledPpm) use ($readiness) {
        if ($modeledPpm === null) {
            return ['label' => __('Unknown'), 'tone' => 'mute'];
        }
        if ($modeledPpm * 100 <= $readiness['critical_threshold_pct']) {
            return ['label' => __('Likely rejected, or funding asked for'), 'tone' => 'bad'];
        }
        if ($modeledPpm * 100 <= $readiness['warning_threshold_pct']) {
            return ['label' => __('Tight: expect pushback'), 'tone' => 'warn'];
        }

        return ['label' => __('Has headroom'), 'tone' => 'good'];
    };
@endphp

<x-card id="ppm-readiness-legend" :title="__('How to read this')">
    <p class="muted text-sm m-0">{{ __('Models a proposed cost increase\'s effect on net PPM holding Amazon\'s retail price, our current funding and the current promo discount constant: that is the honest limit of what this can model. It answers "does this product have room to absorb our cost going up", not "what will Amazon do" (Amazon may also move the price or ask for funding). Always the last 13 weeks, whatever range the other tabs use.') }}</p>
</x-card>

<div class="grid gap-4 lg:grid-cols-2">
    <x-card id="ppm-readiness-check" :title="__('Quick check (not saved)')">
        <form method="get" action="{{ route('tools.ppm-monitor.index') }}" class="filter-bar">
            <input type="hidden" name="tab" value="readiness">
            <div class="field grow">
                <label for="ppm-check-asin">{{ __('Product') }}</label>
                <select class="select" id="ppm-check-asin" name="check_asin">
                    <option value="">{{ __('Choose a product') }}</option>
                    @foreach ($readinessPositionRows as $r)
                        <option value="{{ $r['asin'] }}" @selected($checkAsin === $r['asin'])>{{ $r['sku'] ?? $r['asin'] }} — {{ $r['title'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="ppm-check-cost">{{ __('Proposed cost per unit') }}</label>
                <input class="input" type="number" step="0.01" min="0" id="ppm-check-cost" name="check_cost" value="{{ $checkCost }}">
            </div>
            <button type="submit" class="btn">{{ __('Check') }}</button>
        </form>

        @if ($adhocResult && ! isset($adhocResult['error']))
            @php $v = $verdict($adhocResult['modeled_ppm']); @endphp
            <p class="text-sm mt-3 mb-0">
                {{ __('Net PPM :cur now → modelled', ['cur' => $pct($adhocResult['current_ppm'])]) }}
                <strong>{{ $pct($adhocResult['modeled_ppm']) }}</strong>
                ({{ __(':n pts', ['n' => $pts($adhocResult['modeled_ppm_change_pts'])]) }})
                {{ __('at a cost of :new per unit (now :old).', ['new' => $money($adhocResult['proposed_acu']), 'old' => $money($adhocResult['current_acu'])]) }}
                <x-status-badge :tone="$v['tone']">{{ $v['label'] }}</x-status-badge>
            </p>
        @elseif ($checkAsin !== '' && $checkCost !== '')
            <x-notice tone="warn" class="mt-3">{{ __('Not enough position data for that product to model.') }}</x-notice>
        @endif
    </x-card>

    <x-card id="ppm-readiness-save" :title="__('Save a proposal')">
        <form method="post" action="{{ route('tools.ppm-monitor.cost-scenarios.store') }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <x-form-field name="asin" :label="__('ASIN')" :value="old('asin', $adhocResult && ! isset($adhocResult['error']) ? $checkAsin : null)" placeholder="B0…" required class="mono" />
            <x-form-field name="proposed_new_cost" type="number" step="0.01" min="0" :label="__('Proposed cost per unit')" :value="old('proposed_new_cost', $adhocResult && ! isset($adhocResult['error']) ? $checkCost : null)" required />
            <div class="grow">
                <x-form-field name="scenario_reason" :label="__('Reason (optional)')" :value="old('scenario_reason')" maxlength="255" />
            </div>
            <button type="submit" class="btn btn-primary">{{ __('Save proposal') }}</button>
        </form>
        <p class="muted text-sm mt-3 mb-0">{{ __('A saved proposal stays in the table below until removed. Saving another for the same ASIN replaces it.') }}</p>
    </x-card>
</div>

<x-card id="ppm-readiness-table" :title="__('Saved proposals')">
    @if (empty($readiness['rows']))
        <x-empty-state :title="__('No saved proposals')" icon="sliders">
            {{ __('Use the quick check, or save a proposal that is in flight.') }}
        </x-empty-state>
    @else
        <x-data-table caption="Saved cost increase proposals" csv="ppm-cost-proposals.csv">
            <thead>
                <tr>
                    <x-th sort>{{ __('SKU / ASIN') }}</x-th>
                    <x-th sort>{{ __('Title') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Current ACU') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Proposed ACU') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Change per unit') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Current PPM') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Modelled PPM') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Change (pts)') }}</x-th>
                    <x-th sort>{{ __('Verdict') }}</x-th>
                    <x-th><span class="sr-only">{{ __('Actions') }}</span></x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($readiness['rows'] as $r)
                    @if (isset($r['error']))
                        <tr>
                            <td>{{ $r['sku'] ?? $r['asin'] }}<div class="muted text-xs mono">{{ $r['asin'] }}</div></td>
                            <td class="truncate-cell text-sm" title="{{ $r['title'] }}">{{ $r['title'] ?? '—' }}</td>
                            <td colspan="8" class="muted text-sm">{{ __('Not enough data in the last 13 weeks to model this product.') }}</td>
                        </tr>
                        @continue
                    @endif
                    @php $v = $verdict($r['modeled_ppm']); @endphp
                    <tr>
                        <td data-value="{{ $r['asin'] }}">{{ $r['sku'] ?? $r['asin'] }}<div class="muted text-xs mono">{{ $r['asin'] }}</div></td>
                        <td class="truncate-cell text-sm" title="{{ $r['title'] }}">{{ $r['title'] ?? '—' }}</td>
                        <td class="num" data-value="{{ $r['current_acu'] }}">{{ $money($r['current_acu']) }}</td>
                        <td class="num" data-value="{{ $r['proposed_acu'] }}">{{ $money($r['proposed_acu']) }}</td>
                        <td class="num" data-value="{{ $r['cost_delta_per_unit'] }}">{{ $r['cost_delta_per_unit'] >= 0 ? '+' : '' }}{{ $money($r['cost_delta_per_unit']) }}</td>
                        <td class="num" data-value="{{ $r['current_ppm'] }}">{{ $pct($r['current_ppm']) }}</td>
                        <td @class(['num', 'tone-text-bad' => $r['modeled_ppm'] !== null && $r['modeled_ppm'] < 0]) data-value="{{ $r['modeled_ppm'] ?? '' }}">{{ $pct($r['modeled_ppm']) }}</td>
                        <td class="num" data-value="{{ $r['modeled_ppm_change_pts'] ?? '' }}">{{ $pts($r['modeled_ppm_change_pts']) }}</td>
                        <td data-value="{{ $v['label'] }}"><x-status-badge :tone="$v['tone']">{{ $v['label'] }}</x-status-badge></td>
                        <td>
                            <form method="post" action="{{ route('tools.ppm-monitor.cost-scenarios.destroy', $r['scenario']->id) }}">
                                @csrf
                                <button type="submit" class="btn btn-sm" aria-label="{{ __('Remove the proposal for :asin', ['asin' => $r['asin']]) }}">{{ __('Remove') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
