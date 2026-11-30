{{--
    Cross-tab (SalesAggregationService::crossTab): one dimension's groups as
    rows, another's as columns. A cell has a value only where an ASIN is in
    both groups; beneath it, the change from the period before.
--}}
<div class="flex flex-wrap items-end gap-4" id="ast-cross-tab-pickers">
    @if ($dimensions->isNotEmpty())
        <div class="field">
            <span>{{ __('Rows') }}</span>
            <nav class="segmented segmented-wrap" aria-label="{{ __('Row dimension') }}">
                @foreach ($dimensions as $dimension)
                    <a href="{{ route('tools.amazon-sales-tracking.index', ['tab' => 'cross-tab', 'metric' => $metric, 'period' => $periodType, 'row_dimension' => $dimension->slug, 'col_dimension' => $crossTabColDimension?->slug]) }}" @if ($crossTabRowDimension?->slug === $dimension->slug) aria-current="true" @endif>{{ $dimension->name }}</a>
                @endforeach
            </nav>
        </div>
        <div class="field">
            <span>{{ __('Columns') }}</span>
            <nav class="segmented segmented-wrap" aria-label="{{ __('Column dimension') }}">
                @foreach ($dimensions as $dimension)
                    <a href="{{ route('tools.amazon-sales-tracking.index', ['tab' => 'cross-tab', 'metric' => $metric, 'period' => $periodType, 'row_dimension' => $crossTabRowDimension?->slug, 'col_dimension' => $dimension->slug]) }}" @if ($crossTabColDimension?->slug === $dimension->slug) aria-current="true" @endif>{{ $dimension->name }}</a>
                @endforeach
            </nav>
        </div>
    @endif
</div>

@if ($dimensions->isEmpty())
    <x-card>
        <x-empty-state :title="__('No dimensions yet')" icon="layers">
            <a href="{{ route('tools.amazon-sales-tracking.groups.index') }}">{{ __('Add them under Groups.') }}</a>
        </x-empty-state>
    </x-card>
@elseif ($crossTab === null)
    <x-card>
        <x-empty-state :title="__('Pick a row and a column dimension')" icon="layers">
            {{ __('Choose one dimension for the rows and one for the columns above.') }}
        </x-empty-state>
    </x-card>
@elseif (empty($crossTab['row_groups']) || empty($crossTab['col_groups']))
    <x-card>
        <x-empty-state :title="__('One of these dimensions has no groups yet')" icon="layers">
            <a href="{{ route('tools.amazon-sales-tracking.groups.index') }}">{{ __('Add groups under Groups.') }}</a>
        </x-empty-state>
    </x-card>
@else
    <x-card id="ast-cross-tab-grid" :title="__(':rows × :cols: :metric', ['rows' => $crossTabRowDimension->name, 'cols' => $crossTabColDimension->name, 'metric' => $metricLabel])">
        <x-slot:actions>
            <span class="label">{{ $comparison ?? __('Change from the period before beneath each value') }}</span>
        </x-slot:actions>
        <div class="table-wrap">
            <table class="table">
                <caption class="sr-only">{{ __(':rows by :cols', ['rows' => $crossTabRowDimension->name, 'cols' => $crossTabColDimension->name]) }}</caption>
                <thead>
                    <tr>
                        <th scope="col"><span class="sr-only">{{ $crossTabRowDimension->name }}</span></th>
                        @foreach ($crossTab['col_groups'] as $colGroup)
                            <th scope="col" class="num">{{ $colGroup->name }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($crossTab['row_groups'] as $rowGroup)
                        <tr>
                            <th scope="row">{{ $rowGroup->name }}</th>
                            @foreach ($crossTab['col_groups'] as $colGroup)
                                @php $cell = $crossTab['cells'][$rowGroup->id][$colGroup->id] ?? null; @endphp
                                <td class="num">
                                    @if ($cell === null)
                                        <span class="faint">—</span>
                                    @else
                                        <div>{{ $fmt($cell['current']) }}</div>
                                        <div class="text-xs {{ $deltaClass($cell['delta']) }}">{{ $fmtDelta($cell['delta']) }}</div>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>
@endif
