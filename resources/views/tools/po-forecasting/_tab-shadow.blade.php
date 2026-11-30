{{--
    Shadow: the latest live run beside the latest shadow run (the other
    simulator, on the same data), per ASIN and in total, and the form that
    switches which simulator is live (PoForecastController::shadowComparison
    and setSimulator). Decision 2026-11-29: the corrected simulator (spec 9.3
    changes 1, 2, 3 and 9) runs in shadow until Lesley switches it on.
--}}
@php
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $simLabels = ['current' => __('Current'), 'corrected' => __('Corrected')];
    $date = fn ($d) => $d ? Carbon::parse($d)->format('M j, Y') : '—';
    $num = fn ($v) => $v === null ? '—' : number_format($v);
    $signed = fn ($v) => $v === null ? '—' : ($v > 0 ? '+' : '').number_format($v);
    $liveSimulator = $params?->simulator ?? 'current';
    $otherSimulator = $liveSimulator === 'corrected' ? 'current' : 'corrected';
    $differentDays = $run && $shadowRun && $run->run_at->toDateString() !== $shadowRun->run_at->toDateString();
@endphp

<x-card id="fc-shadow-explainer" :title="__('What the corrected simulator changes')">
    <p class="muted text-sm">{{ __('Both simulators read the same sales, inventory and PO history, use the same coverage targets, velocity modifiers and bulk buys, and only predict a reorder on the weekly replenishment day. The corrected one fixes four things the current one gets wrong:') }}</p>
    <dl class="scope-list scope-list-flush">
        <dt>{{ __('Stock on order counts') }}</dt>
        <dd>{{ __('The current simulator only looks at what Amazon has on hand, so it predicts a reorder for stock that is already on its way. The corrected one adds Amazon\'s open purchase orders, each arriving :n days after its ship window closes.', ['n' => $params?->open_po_arrival_days ?? 35]) }}</dd>
        <dt>{{ __('Orders take time to arrive') }}</dt>
        <dd>{{ __('A predicted order counts as on order straight away, so the next week doesn\'t order the same units again, but only reaches Amazon\'s shelves after the lead time: Amazon\'s own reported vendor lead time for the ASIN, or :n days when Amazon reports none. Sales can\'t use stock that hasn\'t arrived.', ['n' => $params?->default_lead_time_days ?? 21]) }}</dd>
        <dt>{{ __('Overstock is checked every week') }}</dt>
        <dd>{{ __('The current simulator checks for overstock once, at the start: an ASIN that starts overstocked gets no orders for the whole horizon, even after its stock runs down. The corrected one checks on every replenishment day.') }}</dd>
        <dt>{{ __('Unreported days are left out of velocity') }}</dt>
        <dd>{{ __('Amazon reports sales about :n days late. The current simulator counts those days as zero sales and understates velocity by a few percent; the corrected one stops the window before them and divides by the days actually in it.', ['n' => $params?->reporting_lag_days ?? 3]) }}</dd>
    </dl>
</x-card>

@if (! $run || ! $shadowRun)
    <x-card>
        <x-empty-state :title="__('Nothing to compare yet')" icon="calendar">
            {{ __('The comparison needs a live run and a shadow run. po:forecast-run makes both, the live simulator first and then the other one in shadow.') }}
        </x-empty-state>
    </x-card>
@else
    @if ($differentDays)
        <x-notice tone="warn" :title="__('Different days:')">
            {{ __('the live run is from :live and the shadow run from :shadow, so their inputs differ. Compare runs made on the same day.', ['live' => $date($run->run_at), 'shadow' => $date($shadowRun->run_at)]) }}
        </x-notice>
    @endif

    <x-stat-row id="fc-shadow-totals">
        <x-stat-tile :label="__('Live · :s', ['s' => $simLabels[$run->simulator] ?? $run->simulator])" :value="number_format($totals['live_mid'])" :sub="__('units, run #:id, :d', ['id' => $run->id, 'd' => $date($run->run_at)])" />
        <x-stat-tile :label="__('Shadow · :s', ['s' => $simLabels[$shadowRun->simulator] ?? $shadowRun->simulator])" :value="number_format($totals['shadow_mid'])" :sub="__('units, run #:id, :d', ['id' => $shadowRun->id, 'd' => $date($shadowRun->run_at)])" />
        <x-stat-tile :label="__('Difference')" :value="$signed($totals['difference'])"
                     :sub="$totals['difference_pct'] === null ? __('shadow minus live') : __(':p% of live', ['p' => ($totals['difference_pct'] > 0 ? '+' : '').number_format($totals['difference_pct'], 1)])" />
        <x-stat-tile :label="__('ASINs that change')" :value="number_format($totals['changed'])" :sub="__('of :n both forecast; :d with a different first order date', ['n' => number_format($totals['asins']), 'd' => number_format($totals['first_date_changed'])])" />
        <x-stat-tile :label="__('Open PO units counted')" :value="number_format($totals['open_po_units'])" :sub="__('by the corrected simulator')" />
    </x-stat-row>

    <x-card id="fc-shadow-table" :title="__('By ASIN')">
        <x-slot:actions>
            <span class="label">{{ __('Totals over the horizon; largest differences first') }}</span>
        </x-slot:actions>
        @if (empty($comparison))
            <x-empty-state :title="__('No ASINs in these runs')" icon="calendar" />
        @else
            <x-data-table caption="Live and shadow PO forecast per ASIN" csv="po-forecast-shadow.csv" copy="asin">
                <thead>
                    <tr>
                        <x-th sort column="asin">{{ __('ASIN') }}</x-th>
                        <x-th sort>{{ __('SKU') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Live total') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Shadow total') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Difference') }}</x-th>
                        <x-th sort>{{ __('Live first order') }}</x-th>
                        <x-th sort>{{ __('Shadow first order') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Open PO units') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Lead time (days)') }}</x-th>
                        <x-th>{{ __('Note') }}</x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($comparison as $r)
                        <tr>
                            <td class="mono" data-value="{{ $r['asin'] }}">{{ $r['asin'] }}</td>
                            <td>{{ $r['sku'] ?? '—' }}</td>
                            <td class="num" data-value="{{ $r['live_mid'] ?? -1 }}">{{ $num($r['live_mid']) }}</td>
                            <td class="num" data-value="{{ $r['shadow_mid'] ?? -1 }}">{{ $num($r['shadow_mid']) }}</td>
                            <td class="num" data-value="{{ $r['difference'] ?? 0 }}">{{ $signed($r['difference']) }}</td>
                            <td data-value="{{ $r['live_first'] }}">{{ $date($r['live_first']) }}</td>
                            <td data-value="{{ $r['shadow_first'] }}">{{ $date($r['shadow_first']) }}</td>
                            <td class="num" data-value="{{ $r['open_po_units'] ?? -1 }}">{{ $num($r['open_po_units']) }}</td>
                            <td class="num" data-value="{{ $r['lead_time_days'] ?? -1 }}">{{ $num($r['lead_time_days']) }}</td>
                            <td class="muted text-sm">{{ $r['note'] ? Str::ucfirst($r['note']) : '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>
@endif

<x-card id="fc-simulator-form" :title="__('Live simulator')">
    <x-slot:actions>
        @if ($params)
            <span class="label">{{ __('Version :v, effective :d', ['v' => $params->id, 'd' => $date($params->effective_from)]) }}</span>
        @endif
    </x-slot:actions>
    @if (! $params)
        <p class="muted text-sm m-0">{{ __('No forecast parameters yet. They are copied from the old app by legacy:import-forecast.') }}</p>
    @else
        <p class="muted text-sm">{{ __('The :live simulator is live: the Forecast tab and its export show it. The :other one runs beside it in shadow. Switching takes effect from the next forecast run and saves a new parameter version with your reason; nothing else changes.', ['live' => Str::lower($simLabels[$liveSimulator]), 'other' => Str::lower($simLabels[$otherSimulator])]) }}</p>
        <form method="post" action="{{ route('tools.po-forecasting.simulator') }}" class="form-stack">
            @csrf
            <input type="hidden" name="simulator" value="{{ $otherSimulator }}">
            <x-form-field name="reason" :label="__('Reason for switching')" :value="old('reason')" :placeholder="__('Required, for the history')" maxlength="255" required />
            @error('simulator')<p class="field-error"><x-icon name="alert" size="sm" />{{ $message }}</p>@enderror
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">{{ __('Make the :s simulator live', ['s' => Str::lower($simLabels[$otherSimulator])]) }}</button>
            </div>
        </form>
    @endif
</x-card>
