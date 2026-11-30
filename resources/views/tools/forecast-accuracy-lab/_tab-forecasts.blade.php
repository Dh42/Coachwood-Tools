{{--
    Forecasts: each model's latest run for one ASIN, week by week, with the
    live model's range and Amazon's percentiles; then each run's status counts.
--}}
@php
    use App\Forecast\Engine\DemandEngine;
    use Illuminate\Support\Carbon;

    $num = fn ($v) => $v === null ? '—' : number_format((float) $v, 1);
    $statusLabels = ['ok' => __('OK'), 'low_confidence' => __('Low confidence'), 'insufficient_history' => __('Under 12 weeks of history'), 'ramp' => __('New-product ramp'), 'no_amazon_forecast' => __('No Amazon forecast')];
    $live = $params->live_model_key;
    $liveRunId = $runIds[$live] ?? null;
@endphp

<x-card id="lab-runs" :title="__('Latest runs')">
    @if ($latestRuns->isEmpty())
        <x-empty-state :title="__('No forecast run yet')" icon="bars">{{ __('forecast:run runs every Monday at 11:20 UTC.') }}</x-empty-state>
    @else
        <x-data-table caption="Latest run per model">
            <thead><tr><x-th>{{ __('Model') }}</x-th><x-th>{{ __('Run') }}</x-th><x-th>{{ __('Sales to') }}</x-th><x-th>{{ __('Status') }}</x-th><x-th>{{ __('ASINs') }}</x-th></tr></thead>
            <tbody>
                @foreach (DemandEngine::MODELS as $m)
                    @php $run = $latestRuns[$m] ?? null; @endphp
                    @continue($run === null)
                    <tr>
                        <td>{{ DemandEngine::LABELS[$m] }}@if ($run->is_live) <x-status-badge tone="good">{{ __('live') }}</x-status-badge>@endif</td>
                        <td class="mono">#{{ $run->id }}</td>
                        <td>{{ $run->origin_date->format('M j, Y') }}</td>
                        <td>
                            @if ($run->status === 'ok')<x-status-badge tone="good">{{ __('OK') }}</x-status-badge>
                            @else <x-status-badge tone="bad">{{ __('Data incomplete') }}</x-status-badge> <span class="muted text-sm">{{ $run->message }}</span>
                            @endif
                        </td>
                        <td class="text-sm">
                            {{ collect($statusCounts[$run->id] ?? [])->map(fn ($c) => ($statusLabels[$c->status] ?? $c->status).' '.$c->n)->implode(' · ') ?: '—' }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>

@if ($asin && $runIds->isNotEmpty())
    <x-card id="lab-asin" :title="__('Weekly forecast')">
        <x-slot:actions>
            <form method="get" class="flex items-center gap-2">
                <input type="hidden" name="tab" value="forecasts">
                <label class="label" for="lab-asin-select">{{ __('Product') }}</label>
                <select class="select" id="lab-asin-select" name="asin" onchange="this.form.requestSubmit()">
                    @foreach ($asins as $p)
                        <option value="{{ $p->asin }}" @selected($p->asin === $asin)>{{ $p->asin }} · {{ $p->sku }}</option>
                    @endforeach
                </select>
                <noscript><button class="btn btn-sm" type="submit">{{ __('Show') }}</button></noscript>
            </form>
        </x-slot:actions>
        <p class="muted text-sm">
            {{ __('Units ordered per week, Sunday to Saturday. The range is the live model\'s, from its backtest errors for this family and horizon. A week with a planned event shows its factor; one marked "unconfirmed" is a large event nobody has confirmed.') }}
            @foreach (DemandEngine::MODELS as $m)
                @php $st = isset($runIds[$m]) ? ($asinStatuses[$runIds[$m]]->status ?? null) : null; @endphp
                @if ($st && $st !== 'ok') <br>{{ DemandEngine::LABELS[$m] }}: {{ $statusLabels[$st] ?? $st }}. @endif
            @endforeach
        </p>
        @if ($weeks->isEmpty())
            <x-empty-state :title="__('No weekly numbers for this product')" icon="bars">{{ __('Every model marked it as shown above.') }}</x-empty-state>
        @else
        <x-data-table caption="Weekly forecast by model" csv="forecast-weeks.csv">
            <thead>
                <tr>
                    <x-th>{{ __('Week of') }}</x-th>
                    @foreach (DemandEngine::MODELS as $m)
                        <x-th class="num">{{ DemandEngine::LABELS[$m] }}</x-th>
                    @endforeach
                    <x-th class="num">{{ __('Live range') }}</x-th>
                    <x-th class="num">{{ __('Amazon P70 / P80 / P90') }}</x-th>
                    <x-th>{{ __('Event') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($weeks as $weekStart => $rows)
                    @php $byRun = $rows->keyBy('run_id'); $liveRow = $liveRunId ? ($byRun[$liveRunId] ?? null) : null; $any = $rows->first(); @endphp
                    <tr>
                        <td>{{ Carbon::parse($weekStart)->format('M j, Y') }}</td>
                        @foreach (DemandEngine::MODELS as $m)
                            <td class="num">{{ isset($runIds[$m]) ? $num($byRun[$runIds[$m]]->mean_units ?? null) : '—' }}</td>
                        @endforeach
                        <td class="num">{{ $liveRow && $liveRow->low_units !== null ? $num($liveRow->low_units).' – '.$num($liveRow->high_units) : '—' }}</td>
                        <td class="num">{{ $any->amazon_p70 !== null ? $num($any->amazon_p70).' / '.$num($any->amazon_p80).' / '.$num($any->amazon_p90) : '—' }}</td>
                        <td>
                            @php $ev = $rows->first(fn ($r) => $r->event_factor !== null); @endphp
                            @if ($ev) ×{{ number_format((float) $ev->event_factor, 2) }}@if ($ev->event_unconfirmed) <x-status-badge tone="warn">{{ __('unconfirmed') }}</x-status-badge>@endif @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
        @endif
    </x-card>
@endif
