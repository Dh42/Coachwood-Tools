{{-- Movers (SalesAggregationService::movers): every group's change between the two latest periods, biggest absolute change first. --}}
<nav class="segmented segmented-wrap" id="ast-movers-dimension-filter" aria-label="{{ __('Dimension') }}">
    <a href="{{ route('tools.amazon-sales-tracking.index', ['tab' => 'movers', 'metric' => $metric, 'period' => $periodType]) }}" @if ($moversDimension === null) aria-current="true" @endif>{{ __('All dimensions') }}</a>
    @foreach ($dimensions as $dimension)
        <a href="{{ route('tools.amazon-sales-tracking.index', ['tab' => 'movers', 'metric' => $metric, 'period' => $periodType, 'dimension' => $dimension->slug]) }}" @if ($moversDimension?->slug === $dimension->slug) aria-current="true" @endif>{{ $dimension->name }}</a>
    @endforeach
</nav>

<x-card id="ast-movers-table" :title="__('Movers: :metric, by contribution to change', ['metric' => $metricLabel])">
    @if ($comparison)
        <x-slot:actions><span class="label">{{ $comparison }}</span></x-slot:actions>
    @endif

    @if (empty($movers))
        <x-empty-state :title="__('Nothing to compare yet')" icon="bars">
            {{ $periodType === 'week'
                ? __('Movers needs two complete weeks with sales for products in a group.')
                : __('Movers needs two complete months with sales for products in a group.') }}
        </x-empty-state>
    @else
        <x-data-table :caption="__('Movers')" csv="sales-trends-movers.csv">
            <thead>
                <tr>
                    <x-th sort>{{ __('Group') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Latest') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Before') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Change') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Change %') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($movers as $row)
                    <tr>
                        <td>
                            <a href="{{ route('tools.amazon-sales-tracking.index', ['tab' => 'trend', 'metric' => $metric, 'period' => $periodType, 'group' => $row['group']->id]) }}">{{ $row['group']->name }}</a>
                        </td>
                        <td class="num" data-value="{{ $row['current'] }}">{{ $fmt($row['current']) }}</td>
                        <td class="num" data-value="{{ $row['prior'] }}">{{ $fmt($row['prior']) }}</td>
                        <td class="num {{ $deltaClass($row['delta']) }}" data-value="{{ $row['delta'] }}">{{ $fmtDelta($row['delta']) }}</td>
                        <td class="num" data-value="{{ $row['delta_pct'] ?? '' }}">
                            @if ($row['delta_pct'] === null)
                                <span class="muted" title="{{ __('Not shown: the earlier period is too small for a percentage to mean anything') }}">—</span>
                            @else
                                <span class="{{ $deltaClass($row['delta_pct']) }}">{{ $row['delta_pct'] >= 0 ? '+' : '' }}{{ $row['delta_pct'] }}%</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
