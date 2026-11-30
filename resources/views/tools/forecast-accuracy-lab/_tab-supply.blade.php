{{--
    Supply export (spec 9.5; decision D2: Amazon only; decision 2026-11-30:
    download only). From the latest live PO forecast run.
--}}
@php $preview = $export ? array_slice($export['rows'], 0, 15) : []; @endphp

<x-card id="lab-supply" :title="__('Amazon supply export')">
    <x-slot:actions>
        @if ($export)
            <a class="btn btn-sm" href="{{ route('tools.forecast-accuracy-lab.supply', 'csv') }}"><x-icon name="download" size="sm" />{{ __('Download (.csv)') }}</a>
            <a class="btn btn-sm" href="{{ route('tools.forecast-accuracy-lab.supply', 'xlsx') }}"><x-icon name="download" size="sm" />{{ __('Download (.xlsx)') }}</a>
        @endif
    </x-slot:actions>
    @if (! $export)
        <x-empty-state :title="__('No live PO forecast run yet')" icon="download">{{ __('The export is built from PO Forecasting\'s latest live run.') }}</x-empty-state>
    @else
        <p class="muted text-sm">{{ __('Expected Amazon wholesale units per product per month: the predicted algorithmic reorders plus the active bulk-buy scenarios, for at least 26 weeks. Low and high apply the run\'s range to the reorders; bulk buys are the same in all three. The first row of the file says which model and run it came from. It is decision support: nothing is ordered from it.') }}</p>
        <x-notice tone="info">{{ $export['statement'] }}</x-notice>
        <x-data-table caption="Supply export preview">
            <thead>
                <tr>
                    <x-th>{{ __('ASIN') }}</x-th><x-th>{{ __('SKU') }}</x-th>
                    @foreach ($export['months'] as $m)<x-th class="num">{{ \Illuminate\Support\Carbon::parse($m.'-01')->format('M Y') }}</x-th>@endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($preview as $r)
                    <tr>
                        <td class="mono">{{ $r['asin'] }}</td><td>{{ $r['sku'] ?? '—' }}</td>
                        @foreach ($export['months'] as $m)
                            @php [$mean, $low, $high] = $r['months'][$m]; @endphp
                            <td class="num">{{ number_format($mean) }}@if ($mean > 0)<br><span class="muted text-sm">{{ number_format($low) }}–{{ number_format($high) }}</span>@endif</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
        @if (count($export['rows']) > count($preview))
            <p class="muted text-sm">{{ __('Showing :n of :t products; the download has them all.', ['n' => count($preview), 't' => count($export['rows'])]) }}</p>
        @endif
    @endif
</x-card>
