{{--
    Dimension breakdown (SalesAggregationService::dimensionTrend and
    dimensionBreakdown): every group in one dimension over the latest 12
    periods, stacked or indexed to 100, then the mix share table. The chart
    shows the six largest groups in the latest period (one per series
    colour) and folds the rest into Other; the table lists every group.
--}}
@php
    $breakdownQuery = fn (array $over) => route('tools.amazon-sales-tracking.index', $over + [
        'tab' => 'dimension-breakdown', 'metric' => $metric, 'period' => $periodType,
        'dimension' => $breakdownDimension?->slug, 'indexed' => $indexed ? 1 : 0,
    ]);
@endphp

<div class="flex flex-wrap items-center gap-3" id="ast-dimension-picker">
    @if ($dimensions->isNotEmpty())
        <nav class="segmented segmented-wrap" aria-label="{{ __('Dimension') }}">
            @foreach ($dimensions as $dimension)
                <a href="{{ $breakdownQuery(['dimension' => $dimension->slug]) }}" @if ($breakdownDimension?->slug === $dimension->slug) aria-current="true" @endif>{{ $dimension->name }}</a>
            @endforeach
        </nav>
    @endif
    @if ($breakdownDimension)
        <nav class="segmented segmented-wrap" aria-label="{{ __('Chart style') }}">
            <a href="{{ $breakdownQuery(['indexed' => 0]) }}" @if (! $indexed) aria-current="true" @endif>{{ __('Stacked') }}</a>
            <a href="{{ $breakdownQuery(['indexed' => 1]) }}" @if ($indexed) aria-current="true" @endif>{{ __('Indexed to 100') }}</a>
        </nav>
    @endif
</div>

@if ($breakdownDimension === null)
    <x-card>
        <x-empty-state :title="__('No dimensions yet')" icon="layers">
            <a href="{{ route('tools.amazon-sales-tracking.groups.index') }}">{{ __('Add one under Groups.') }}</a>
        </x-empty-state>
    </x-card>
@else
    @php
        // Each group's values lined up with the periods (null where it had no sales).
        $breakdownChart = [
            'indexed' => (bool) $indexed,
            'labels' => array_map($periodTick, $breakdownTrend['periods']),
            'series' => collect($breakdownTrend['series'])
                ->map(fn ($values, $name) => ['name' => $name, 'values' => array_map(fn ($p) => $values[$p] ?? null, $breakdownTrend['periods'])])
                ->values()->all(),
        ];
    @endphp

    <x-card id="ast-dimension-chart" :title="__(':dimension: :metric, :grain', ['dimension' => $breakdownDimension->name, 'metric' => $metricLabel, 'grain' => mb_strtolower($periodLabels[$periodType])])">
        @if (empty($breakdownTrend['periods']))
            <x-empty-state :title="__('No sales for this dimension yet')" icon="bars">
                {{ __('None of its groups has a product with a complete week or month of sales yet.') }}
            </x-empty-state>
        @else
            <p class="muted text-sm">
                {{ $indexed
                    ? __('Each group\'s own series divided by its first period with sales, × 100: compares shape regardless of size.')
                    : __('Groups stacked to show the mix over time. The six largest in the latest period are shown; the rest are added together as Other.') }}
            </p>
            <div class="chart-box chart-box-lg">
                <canvas id="ast-dimension-canvas" role="img" aria-label="{{ __(':dimension breakdown over time', ['dimension' => $breakdownDimension->name]) }}" data-chart="{{ json_encode($breakdownChart) }}"></canvas>
            </div>
        @endif
    </x-card>

    <x-card id="ast-dimension-table" :title="__('Mix share: latest period against the one before')">
        @if ($comparison)
            <x-slot:actions><span class="label">{{ $comparison }}</span></x-slot:actions>
        @endif

        @if (empty($breakdown))
            <x-empty-state :title="__('No groups in this dimension yet')" icon="layers">
                <a href="{{ route('tools.amazon-sales-tracking.groups.index') }}">{{ __('Add groups under Groups.') }}</a>
            </x-empty-state>
        @else
            <x-data-table :caption="__('Mix share')" csv="sales-trends-mix-share.csv">
                <thead>
                    <tr>
                        <x-th sort>{{ __('Group') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Latest') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Share') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Share before') }}</x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($breakdown as $row)
                        <tr>
                            <td>
                                <a href="{{ route('tools.amazon-sales-tracking.index', ['tab' => 'trend', 'metric' => $metric, 'period' => $periodType, 'group' => $row['group']->id]) }}">{{ $row['group']->name }}</a>
                            </td>
                            <td class="num" data-value="{{ $row['current'] }}">{{ $fmt($row['current']) }}</td>
                            <td class="num" data-value="{{ $row['current_share'] }}">{{ $row['current_share'] }}%</td>
                            <td class="num" data-value="{{ $row['prior_share'] ?? '' }}">{{ $row['prior_share'] === null ? '—' : $row['prior_share'].'%' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>
@endif
