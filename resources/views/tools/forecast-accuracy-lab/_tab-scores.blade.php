{{--
    Accuracy: the latest backtest (spec 9.6) by model and horizon for one
    scope, each beside flat90 over the same ASINs and origins; then the PO
    simulators; then the availability check (spec 9.1 step 2).
--}}
@php
    use App\Forecast\Engine\DemandEngine;

    $pct = fn ($v) => $v === null ? '—' : number_format($v * 100, 1).'%';
    $vs = function ($s) {
        if ($s === null || $s->wape === null || ! $s->benchmark_wape) {
            return null;
        }
        return 1 - $s->wape / $s->benchmark_wape;
    };
    $check = $backtest?->context_json['availability_check'] ?? null;
@endphp

@if (! $backtest)
    <x-card>
        <x-empty-state :title="__('No backtest yet')" icon="bars">
            {{ __('forecast:backtest runs every Monday at 11:10 UTC and fills this page. It needs 52 weeks of complete sales history before its first origin.') }}
        </x-empty-state>
    </x-card>
@else
    <x-card id="lab-scores" :title="__('Demand models')">
        <x-slot:actions>
            <form method="get" class="flex items-center gap-2">
                <input type="hidden" name="tab" value="scores">
                <label class="label" for="lab-scope">{{ __('Scope') }}</label>
                <select class="select" id="lab-scope" name="scope" onchange="this.form.requestSubmit()">
                    @foreach ($scopes as $key => $label)
                        <option value="{{ $key }}" @selected($key === $scope)>{{ $label }}</option>
                    @endforeach
                </select>
                <noscript><button class="btn btn-sm" type="submit">{{ __('Show') }}</button></noscript>
            </form>
        </x-slot:actions>
        <p class="muted text-sm">
            {{ __('Backtest #:id, a :label: every Sunday from :from to :to (:n origins), each model refitted on the weeks before it and scored on the units ordered in the weeks after. WAPE is the total error over total units; bias is over (+) or under (−); the last column is WAPE against the current method, flat90, on the same ASINs and weeks. Amazon\'s forecast is scored only from its first saved forecast. The 26-week horizon is shown, not gated.', [
                'id' => $backtest->id, 'label' => $backtest->label, 'from' => $backtest->origin_from?->format('M j, Y') ?? '—', 'to' => $backtest->origin_to?->format('M j, Y') ?? '—', 'n' => $backtest->origin_count,
            ]) }}
        </p>
        <x-data-table caption="Demand model accuracy by horizon" csv="forecast-accuracy.csv">
            <thead>
                <tr>
                    <x-th>{{ __('Model') }}</x-th>
                    <x-th class="num">{{ __('Weeks ahead') }}</x-th>
                    <x-th class="num">{{ __('Pairs') }}</x-th>
                    <x-th class="num">{{ __('WAPE') }}</x-th>
                    <x-th class="num">{{ __('Bias') }}</x-th>
                    <x-th class="num">{{ __('Under-forecast') }}</x-th>
                    <x-th class="num">{{ __('flat90 WAPE, same pairs') }}</x-th>
                    <x-th class="num">{{ __('vs flat90') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach (DemandEngine::MODELS as $model)
                    @foreach ($horizons as $H)
                        @php $s = $scores[$model][$H] ?? null; $gain = $vs($s); @endphp
                        <tr @class(['muted' => $H === 26])>
                            <td>@if ($H === $horizons[0]){{ DemandEngine::LABELS[$model] }}@if ($model === $params->live_model_key) <x-status-badge tone="good">{{ __('live') }}</x-status-badge>@endif @endif</td>
                            <td class="num">{{ $H }}</td>
                            <td class="num">{{ $s ? number_format($s->pairs) : '—' }}</td>
                            <td class="num">{{ $pct($s?->wape) }}</td>
                            <td class="num">{{ $s && $s->bias !== null ? ($s->bias > 0 ? '+' : '').$pct($s->bias) : '—' }}</td>
                            <td class="num">{{ $pct($s?->under_error) }}</td>
                            <td class="num">{{ $pct($s?->benchmark_wape) }}</td>
                            <td class="num">
                                @if ($model === 'flat90' || $gain === null) —
                                @else <x-status-badge :tone="$gain > 0 ? 'good' : 'bad'" :icon="false">{{ $gain > 0 ? __(':p lower', ['p' => $pct($gain)]) : __(':p higher', ['p' => $pct(-$gain)]) }}</x-status-badge>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </x-data-table>
    </x-card>

    <x-card id="lab-po-scores" :title="__('PO simulators')">
        <p class="muted text-sm">{{ __('Every saved PO forecast run, checked against the algorithmic reorders Amazon then placed, once the weeks have passed (and 14 days more, while PO lines can still change). "Same days" compares the two simulators only on the days both ran. The naive line orders every week the 13-week average before the run.') }}</p>
        @if ($poScores->isEmpty())
            <x-empty-state :title="__('No PO run is old enough to score yet')" icon="calendar" />
        @else
            @php $simLabels = ['current' => __('Current'), 'corrected' => __('Corrected'), 'current@paired' => __('Current, same days'), 'corrected@paired' => __('Corrected, same days'), 'naive' => __('Orders every week')]; @endphp
            <x-data-table caption="PO simulator accuracy by horizon">
                <thead>
                    <tr>
                        <x-th>{{ __('Simulator') }}</x-th>
                        <x-th class="num">{{ __('Weeks ahead') }}</x-th>
                        <x-th class="num">{{ __('Runs') }}</x-th>
                        <x-th class="num">{{ __('Unit WAPE') }}</x-th>
                        <x-th class="num">{{ __('Reorder count error') }}</x-th>
                        <x-th class="num">{{ __('Reorders predicted within 7 days') }}</x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($simLabels as $sim => $label)
                        @foreach ($poHorizons as $H)
                            @php $s = $poScores[$sim][$H] ?? null; @endphp
                            @continue($s === null)
                            <tr>
                                <td>{{ $label }}</td>
                                <td class="num">{{ $H }}</td>
                                <td class="num">{{ number_format($s->runs) }}</td>
                                <td class="num">{{ $pct($s->unit_wape) }}</td>
                                <td class="num">{{ $pct($s->count_error) }}</td>
                                <td class="num">{{ $pct($s->timing_hit_share) }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>

    <x-card id="lab-availability" :title="__('Availability check')">
        <p class="muted text-sm m-0">
            @if (! $check || $check['pairs'] === 0)
                {{ __('No week yet has both the price monitor\'s availability and Amazon\'s out-of-stock rate, so they can\'t be compared. Until they can, a week\'s availability comes from whichever exists, and the source is kept with each forecast.') }}
            @else
                {{ __('Over :n ASIN-weeks with both, the price monitor\'s share of checks that found an offer and 1 minus Amazon\'s out-of-stock rate differ by :d on average (correlation :c). The price monitor is used where it has at least 5 checks in a week; the spec says not to assume the two are the same.', ['n' => number_format($check['pairs']), 'd' => number_format($check['mean_abs_diff'] * 100, 1).' pts', 'c' => $check['correlation'] === null ? '—' : number_format($check['correlation'], 2)]) }}
            @endif
        </p>
    </x-card>
@endif
