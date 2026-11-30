{{-- PPM vs PO volume (PpmService::testPoVolumeCorrelation): does a week's net PPM predict algorithmic PO units some weeks later? --}}
@php
    $verdicts = [
        'notable_positive' => ['tone' => 'good', 'label' => __('Some real evidence'), 'text' => __('Weeks with lower net PPM tend to be followed by lower algorithmic PO volume at this lag. Worth trying in the forecast as a suppression signal alongside overstock.')],
        'notable_negative' => ['tone' => 'warn', 'label' => __('Unexpected direction'), 'text' => __('A negative relationship showed up at the strongest lag, the opposite of what was expected. Worth a closer look before drawing any conclusion.')],
        'weak_or_none' => ['tone' => 'mute', 'label' => __('Nothing to act on'), 'text' => __('No relationship strong enough to act on at any lag tested. PPM does not look like a useful leading indicator of algorithmic PO volume in this data.')],
        'no_relationship' => ['tone' => 'mute', 'label' => __('Not enough data'), 'text' => __('Not enough paired weeks to test this reliably yet.')],
    ];
    $verdict = $verdicts[$correlation['verdict']] ?? $verdicts['no_relationship'];
@endphp

<x-card id="ppm-corr-legend" :title="__('How to read this')">
    <p class="muted text-sm">{{ __('Tested on algorithmic POs only. Bulk buys, born to run and manual overrides are left out: they are not driven by Amazon\'s ordering algorithm, so they cannot show whether it responds to PPM. Product-weeks are pooled across the whole catalog, because no single product has enough history to be conclusive.') }}</p>
    <p class="muted text-sm m-0">{{ __('r is the Pearson correlation between a week\'s net PPM and the algorithmic PO units ordered that many weeks later; n is how many paired weeks that lag had to work with.') }}</p>
</x-card>

<x-card id="ppm-corr-finding" :title="__('Finding')">
    <x-slot:actions>
        <x-status-badge :tone="$verdict['tone']">{{ $verdict['label'] }}</x-status-badge>
    </x-slot:actions>
    <p class="text-sm">{{ $verdict['text'] }}</p>
    @if ($correlation['best'])
        <p class="muted text-sm m-0">{{ __('Strongest lag: :lag week(s), r = :r, n = :n.', ['lag' => $correlation['best']['lag_weeks'], 'r' => number_format($correlation['best']['r'], 3), 'n' => number_format($correlation['best']['n'])]) }}</p>
    @endif
</x-card>

<x-card :title="__('By lag')">
    <x-data-table caption="Correlation of net PPM with later algorithmic PO units, by lag" :filter="false">
        <thead>
            <tr>
                <x-th class="num">{{ __('Lag (weeks)') }}</x-th>
                <x-th class="num">{{ __('r') }}</x-th>
                <x-th class="num">{{ __('n (paired weeks)') }}</x-th>
            </tr>
        </thead>
        <tbody>
            @foreach ($correlation['by_lag'] as $row)
                <tr>
                    <td class="num">{{ $row['lag_weeks'] }}</td>
                    <td class="num">{{ $row['r'] !== null ? number_format($row['r'], 3) : __('— (no variance or too few pairs)') }}</td>
                    <td class="num">{{ number_format($row['n']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </x-data-table>
    <x-slot:footer>
        <p class="muted text-sm m-0">{{ __('Correlation, not cause: a real relationship is a reason to try PPM as a suppression signal in the forecast, not proof that PPM alone drives ordering. A lag counts as notable at |r| ≥ 0.3 with n ≥ 30.') }}</p>
    </x-slot:footer>
</x-card>
