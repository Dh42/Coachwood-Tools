{{--
    Group trend (SalesAggregationService::groupTrend and groupMemberBreakdown):
    one group's latest 12 periods against the 12 before them and the same
    point a year earlier, then each member ASIN with a sparkline. The chart
    data is on the canvas; the script draws it.
--}}
<x-card id="ast-trend-picker">
    <form method="get" action="{{ route('tools.amazon-sales-tracking.index') }}" class="filter-bar">
        <input type="hidden" name="tab" value="trend">
        <input type="hidden" name="metric" value="{{ $metric }}">
        <input type="hidden" name="period" value="{{ $periodType }}">
        <label class="field">
            <span>{{ __('Group') }}</span>
            <select name="group" class="input" data-autosubmit>
                <option value="">{{ __('Pick a group…') }}</option>
                @foreach ($allGroups as $g)
                    <option value="{{ $g->id }}" @selected($trendGroup?->id === $g->id)>{{ $g->dimension->name ?? '' }} — {{ $g->name }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit" class="btn">{{ __('Show') }}</button>
    </form>
</x-card>

@if ($trendGroup === null)
    <x-card>
        <x-empty-state :title="__('Pick a group to see its trend')" icon="trend-up">
            @if ($allGroups->isEmpty())
                {{ __('There are no groups yet.') }}
                <a href="{{ route('tools.amazon-sales-tracking.groups.index') }}">{{ __('Set them up under Groups.') }}</a>
            @else
                {{ __('Pick a group above, or click a group name on Movers or Dimension breakdown.') }}
            @endif
        </x-empty-state>
    </x-card>
@else
    @php
        $trendChart = [
            'labels' => array_map($periodTick, $trend['periods']),
            'current' => array_map(fn ($p) => $trend['current'][$p] ?? null, $trend['periods']),
            'priorPeriod' => array_map(fn ($p) => $trend['prior_period'][$p] ?? null, $trend['periods']),
            'priorYear' => array_map(fn ($p) => $trend['prior_year'][$p] ?? null, $trend['periods']),
        ];
    @endphp

    <x-card id="ast-trend-chart" :title="__(':group: :metric, :grain', ['group' => $trendGroup->name, 'metric' => $metricLabel, 'grain' => mb_strtolower($periodLabels[$periodType])])">
        @if (empty($trend['periods']))
            <x-empty-state :title="__('No sales for this group yet')" icon="bars">
                {{ __('None of its products has a complete :grain with sales yet.', ['grain' => $periodType === 'week' ? __('week') : __('month')]) }}
            </x-empty-state>
        @else
            <p class="muted text-sm">
                {{ $periodType === 'week'
                    ? __('The latest 12 weeks, the 12 weeks before them (dashed) and the same weeks a year earlier (dotted). Gaps are periods with no sales for this group.')
                    : __('The latest 12 months, the 12 months before them (dashed) and the same months a year earlier (dotted). Gaps are periods with no sales for this group.') }}
            </p>
            <div class="chart-box chart-box-lg">
                <canvas id="ast-trend-canvas" role="img" aria-label="{{ __(':group trend', ['group' => $trendGroup->name]) }}" data-chart="{{ json_encode($trendChart) }}"></canvas>
            </div>
        @endif
    </x-card>

    <x-card id="ast-trend-members" :title="__('Member ASINs')">
        @if (empty($trendMembers))
            <x-empty-state :title="__('No sales for this group yet')" icon="box">
                {{ __('No product in this group has a complete week or month with sales yet.') }}
            </x-empty-state>
        @else
            <x-data-table :caption="__('Member ASINs')" csv="sales-trends-members.csv" copy="asin">
                <thead>
                    <tr>
                        <x-th sort column="asin">{{ __('Product') }}</x-th>
                        <th scope="col">{{ __('Recent') }}</th>
                        <x-th sort type="number" class="num">{{ __('Latest') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Change %') }}</x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($trendMembers as $member)
                        <tr>
                            <td data-value="{{ $member['asin'] }}">
                                <div class="truncate-cell" title="{{ $member['title'] }}">{{ $member['title'] }}</div>
                                <div class="muted text-xs mono">{{ $member['asin'] }}</div>
                            </td>
                            <td>
                                <div class="relative h-8 w-32">
                                    <canvas class="ast-sparkline" role="img" aria-label="{{ __('Recent trend for :asin', ['asin' => $member['asin']]) }}" data-values="{{ json_encode(array_values($member['series'])) }}"></canvas>
                                </div>
                            </td>
                            <td class="num" data-value="{{ $member['latest'] }}">{{ $fmt($member['latest']) }}</td>
                            <td class="num" data-value="{{ $member['delta_pct'] ?? '' }}">
                                @if ($member['delta_pct'] === null)
                                    <span class="muted">—</span>
                                @else
                                    <span class="{{ $deltaClass($member['delta_pct']) }}">{{ $member['delta_pct'] >= 0 ? '+' : '' }}{{ $member['delta_pct'] }}%</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>
@endif
