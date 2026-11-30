{{--
    Parameters: the versioned thresholds (ppm_params) every other tab reads,
    and the watchlist settings that are new here (ppm_watchlist_params, spec
    12.5). Saving either adds a new version with a reason; history is never
    edited in place.
--}}
@php
    $num = fn ($v, int $d = 1) => $v === null ? '—' : number_format((float) $v, $d);
@endphp

<div class="grid gap-4 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
    <x-card id="ppm-params-form" :title="__('Current thresholds')">
        <x-slot:actions>
            @if ($params->effective_from)
                <span class="label">{{ __('Version :v, effective :d', ['v' => $params->id, 'd' => $params->effective_from->format('M j, Y')]) }}</span>
            @endif
        </x-slot:actions>
        <form method="post" action="{{ route('tools.ppm-monitor.params.update') }}" class="form-stack">
            @csrf
            <div class="grid gap-3 sm:grid-cols-2">
                <x-form-field name="ppm_warning_threshold_pct" type="number" step="0.1" :label="__('Warning threshold (net PPM %)')" :value="old('ppm_warning_threshold_pct', $params->ppm_warning_threshold_pct)" required />
                <x-form-field name="ppm_critical_threshold_pct" type="number" step="0.1" :label="__('Critical threshold (net PPM %)')" :value="old('ppm_critical_threshold_pct', $params->ppm_critical_threshold_pct)" required />
                <x-form-field name="decline_rate_threshold_pct" type="number" step="0.1" :label="__('Decline alert threshold (%)')" :value="old('decline_rate_threshold_pct', $params->decline_rate_threshold_pct)" required
                              :hint="__('An alert fires when net PPM falls by this much or more against the previous window.')" />
                <x-form-field name="min_shipped_units_window" type="number" step="1" min="0" :label="__('Volume floor (min shipped units)')" :value="old('min_shipped_units_window', $params->min_shipped_units_window)" required
                              :hint="__('Below this many units in the window, a product shows no percentages and raises no alerts.')" />
            </div>
            <label class="check">
                <input type="checkbox" name="unsupported_ppm_critical" value="1" @checked(old('unsupported_ppm_critical', $params->unsupported_ppm_critical))>
                <span>{{ __('Count a product as critical when its unsupported PPM is negative') }}</span>
            </label>
            <x-form-field name="reason" :label="__('Reason for this change')" :value="old('reason')" :placeholder="__('Required, for the history')" maxlength="255" required />
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">{{ __('Save thresholds') }}</button>
            </div>
        </form>
    </x-card>

    <x-card id="ppm-watchlist-params-form" :title="__('Watchlist settings')">
        <x-slot:actions>
            @if ($watchlistParams->exists && $watchlistParams->effective_from)
                <span class="label">{{ __('Effective :d', ['d' => $watchlistParams->effective_from->format('M j, Y')]) }}</span>
            @else
                <span class="label">{{ __('Default, never changed') }}</span>
            @endif
        </x-slot:actions>
        <p class="muted text-sm">{{ __('A product goes on the CRaP watchlist as heavy for its price when its ship weight per dollar of Amazon\'s average selling price reaches this many grams. Heavy ready-to-drink cases cost Amazon more to ship than stick packs at the same price.') }}</p>
        <form method="post" action="{{ route('tools.ppm-monitor.watchlist-params.update') }}" class="form-stack">
            @csrf
            <x-form-field name="heavy_grams_per_dollar" type="number" step="any" min="0" :label="__('Heavy for its price (grams per $)')" :value="old('heavy_grams_per_dollar', $watchlistParams->heavy_grams_per_dollar)" required
                          :hint="__('Must be above zero.')" />
            <x-form-field name="watchlist_reason" :label="__('Reason for this change')" :value="old('watchlist_reason')" :placeholder="__('Required, for the history')" maxlength="255" required />
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">{{ __('Save watchlist settings') }}</button>
            </div>
        </form>
    </x-card>
</div>

<x-card id="ppm-params-history" :title="__('Threshold history')">
    @if ($history->isEmpty())
        <p class="muted text-sm m-0">{{ __('No versions yet.') }}</p>
    @else
        <x-data-table caption="Net PPM threshold history" :filter="false">
            <thead>
                <tr>
                    <x-th>{{ __('Effective from') }}</x-th>
                    <x-th class="num">{{ __('Warning') }}</x-th>
                    <x-th class="num">{{ __('Critical') }}</x-th>
                    <x-th>{{ __('Negative unsupported is critical') }}</x-th>
                    <x-th class="num">{{ __('Decline threshold') }}</x-th>
                    <x-th class="num">{{ __('Volume floor') }}</x-th>
                    <x-th>{{ __('Reason') }}</x-th>
                    <x-th>{{ __('Changed by') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($history as $h)
                    <tr>
                        <td title="{{ $h->effective_from?->format('Y-m-d H:i T') }}">{{ $h->effective_from?->format('M j, Y H:i') ?? '—' }}</td>
                        <td class="num">{{ $num($h->ppm_warning_threshold_pct) }}%</td>
                        <td class="num">{{ $num($h->ppm_critical_threshold_pct) }}%</td>
                        <td>{{ $h->unsupported_ppm_critical ? __('Yes') : __('No') }}</td>
                        <td class="num">{{ $num($h->decline_rate_threshold_pct) }}%</td>
                        <td class="num">{{ number_format((int) $h->min_shipped_units_window) }}</td>
                        <td class="whitespace-normal">{{ $h->reason ?? '—' }}</td>
                        <td>{{ $h->changedByUser?->name ?? __('Imported from the old app') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>

<x-card id="ppm-watchlist-params-history" :title="__('Watchlist settings history')">
    @if ($watchlistHistory->isEmpty())
        <p class="muted text-sm m-0">{{ __('Never changed: the watchlist uses the default of :n g per $.', ['n' => $num($watchlistParams->heavy_grams_per_dollar, 0)]) }}</p>
    @else
        <x-data-table caption="Watchlist settings history" :filter="false">
            <thead>
                <tr>
                    <x-th>{{ __('Effective from') }}</x-th>
                    <x-th class="num">{{ __('Heavy for its price (g per $)') }}</x-th>
                    <x-th>{{ __('Reason') }}</x-th>
                    <x-th>{{ __('Changed by') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($watchlistHistory as $h)
                    <tr>
                        <td title="{{ $h->effective_from?->format('Y-m-d H:i T') }}">{{ $h->effective_from?->format('M j, Y H:i') ?? '—' }}</td>
                        <td class="num">{{ $num($h->heavy_grams_per_dollar) }}</td>
                        <td class="whitespace-normal">{{ $h->reason ?? '—' }}</td>
                        <td>{{ $h->changedByUser?->name ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
