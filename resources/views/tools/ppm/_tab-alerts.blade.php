{{-- Alerts (PpmService::getAlerts): worked out live from the position rows on each page load; there is no alert history table. --}}
@php
    $typeLabels = [
        'ppm_critical' => __('Net PPM critical'),
        'ppm_warning' => __('Net PPM warning'),
        'unsupported_negative' => __('Unsupported PPM negative'),
        'declining_trend' => __('Declining trend'),
    ];
    $typeTones = [
        'ppm_critical' => 'bad',
        'ppm_warning' => 'warn',
        'unsupported_negative' => 'bad',
        'declining_trend' => 'warn',
    ];
@endphp

<x-card id="ppm-alerts-legend" :title="__('How to read this')">
    <p class="muted text-sm m-0">{{ __('Worked out live from the current position on every page load. The weekly costs behind it are already kept by the Amazon data pipeline (amazon:ingest weekly-costs, Mondays), so there is no separate alert history here. The volume floor applies before any alert can fire: a thin-volume product never raises a false alarm from noise.') }}</p>
</x-card>

<x-card id="ppm-alerts-table" :title="__('Alerts firing')">
    @if (! $alerts)
        <x-empty-state :title="__('No alerts firing')" icon="check">
            {{ __('No product above the volume floor meets an alert condition in this window.') }}
        </x-empty-state>
    @else
        <x-data-table caption="Net PPM alerts by product" csv="ppm-alerts.csv" copy="asin">
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('SKU / ASIN') }}</x-th>
                    <x-th sort>{{ __('Title') }}</x-th>
                    <x-th>{{ __('Alerts') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($alerts as $a)
                    <tr>
                        <td data-value="{{ $a['asin'] }}">{{ $a['sku'] ?? $a['asin'] }}<div class="muted text-xs mono">{{ $a['asin'] }}</div></td>
                        <td class="truncate-cell text-sm" title="{{ $a['title'] }}">{{ $a['title'] ?? '—' }}</td>
                        <td class="whitespace-normal">
                            <ul class="m-0 p-0 list-none flex flex-col gap-1">
                                @foreach ($a['fired'] as $f)
                                    <li class="flex flex-wrap items-center gap-2">
                                        <x-status-badge :tone="$typeTones[$f['type']] ?? 'mute'">{{ $typeLabels[$f['type']] ?? $f['type'] }}</x-status-badge>
                                        <span class="muted text-sm">{{ $f['detail'] }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
