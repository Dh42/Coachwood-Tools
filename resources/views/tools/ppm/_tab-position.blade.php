{{-- PPM position: one row per ASIN with weekly costs in the window (PpmService::getPositionByAsin). --}}
@php
    $reliableRows = array_filter($positionRows, fn ($r) => $r['reliable']);
    $avgNetPpm = null;
    if ($reliableRows) {
        $totalUnits = array_sum(array_column($reliableRows, 'units'));
        $weighted = 0.0;
        foreach ($reliableRows as $r) {
            $weighted += $r['net_ppm'] * $r['units'];
        }
        $avgNetPpm = $totalUnits > 0 ? $weighted / $totalUnits : null;
    }
    $criticalCount = count(array_filter($positionRows, fn ($r) => $r['risk_band'] === 'critical'));
    $warningCount = count(array_filter($positionRows, fn ($r) => $r['risk_band'] === 'warning'));
    $negFundedCount = count(array_filter($positionRows, fn ($r) => $r['unsupported_ppm'] !== null && $r['unsupported_ppm'] < 0));
    $bandLabel = ['ok' => __('OK'), 'warning' => __('Warning'), 'critical' => __('Critical'), 'insufficient_volume' => __('Low volume'), 'no_data' => __('No data')];
    $bandTone = ['ok' => 'good', 'warning' => 'warn', 'critical' => 'bad', 'insufficient_volume' => 'mute', 'no_data' => 'mute'];
    $pct = fn (?float $v, int $d = 1) => $v === null ? '—' : number_format($v * 100, $d).'%';
    $money = fn (?float $v) => $v === null ? '—' : '$'.number_format($v, 2);
@endphp

<x-card id="ppm-position-legend" :title="__('How to read this')">
    <dl class="scope-list scope-list-flush">
        <dt>{{ __('Net PPM (Amazon\'s)') }}</dt>
        <dd>{{ __('Amazon\'s reported margin on this product, including the effect of our contra-COGS funding: (ASP − ACU + contra-COGS per unit − average sales discount) ÷ ASP. ACU is Amazon\'s cost per unit, shipped COGS ÷ units.') }}</dd>
        <dt>{{ __('Unsupported PPM') }}</dt>
        <dd>{{ __('The same margin with our funding taken out: what Amazon\'s economics look like if the funding stops.') }}</dd>
        <dt>{{ __('Funding lift') }}</dt>
        <dd>{{ __('Net PPM − unsupported PPM. The size of the gap is our negotiating exposure on that product; a large lift means we are buying our own shelf space.') }}</dd>
    </dl>
</x-card>

<x-stat-row id="ppm-position-kpis">
    <div class="stat-tile">
        <div class="label">{{ __('Units-weighted avg net PPM') }}</div>
        @if ($avgNetPpm === null)
            <div class="stat-value faint">{{ __('No data') }}</div>
        @else
            <div @class(['stat-value', 'tone-text-bad' => $avgNetPpm < 0])>{{ $pct($avgNetPpm) }}</div>
        @endif
        <div class="stat-sub">{{ __('Products above the volume floor') }}</div>
    </div>
    <div class="stat-tile">
        <div class="label">{{ __('Critical band') }}</div>
        <div @class(['stat-value', 'tone-text-bad' => $criticalCount > 0])>{{ number_format($criticalCount) }}</div>
        <div class="stat-sub">{{ __('products') }}</div>
    </div>
    <x-stat-tile :label="__('Warning band')" :value="number_format($warningCount)" :sub="__('products')" />
    <div class="stat-tile">
        <div class="label">{{ __('Negative unsupported PPM') }}</div>
        <div @class(['stat-value', 'tone-text-bad' => $negFundedCount > 0])>{{ number_format($negFundedCount) }}</div>
        <div class="stat-sub">{{ __('Only profitable to Amazon because of our funding') }}</div>
    </div>
</x-stat-row>

<x-card id="ppm-position-table" :title="__('By product')">
    @if (empty($positionRows))
        <x-empty-state :title="__('No product data in this window')" icon="bars">
            {{ __('No weekly costs fall in these weeks. Try a longer range.') }}
        </x-empty-state>
    @else
        <x-data-table caption="Net PPM position by product" csv="ppm-position.csv" copy="asin">
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('SKU / ASIN') }}</x-th>
                    <x-th sort>{{ __('Title') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Units') }}</x-th>
                    <x-th sort type="number" class="num" title="{{ __('Amazon\'s average selling price') }}">{{ __('ASP') }}</x-th>
                    <x-th sort type="number" class="num" title="{{ __('Amazon\'s cost per unit: shipped COGS ÷ units') }}">{{ __('ACU') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Net PPM') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Unsupported') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Funding lift') }}</x-th>
                    <x-th sort type="number" class="num" title="{{ __('Change in net PPM against the previous window, in points') }}">{{ __('Trend') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Algo PO units') }}</x-th>
                    <x-th sort>{{ __('Risk') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($positionRows as $r)
                    <tr>
                        <td data-value="{{ $r['asin'] }}">
                            {{ $r['sku'] ?? $r['asin'] }}
                            <div class="muted text-xs mono">{{ $r['asin'] }}</div>
                        </td>
                        <td class="truncate-cell text-sm" title="{{ $r['title'] }}">{{ $r['title'] ?? '—' }}</td>
                        <td class="num" data-value="{{ $r['units'] }}">
                            {{ number_format($r['units']) }}
                            @unless ($r['reliable'])<div class="muted text-xs">{{ __('below floor') }}</div>@endunless
                        </td>
                        <td class="num" data-value="{{ $r['asp'] ?? '' }}">{{ $money($r['asp']) }}</td>
                        <td class="num" data-value="{{ $r['acu'] ?? '' }}">{{ $money($r['acu']) }}</td>
                        <td @class(['num', 'tone-text-bad' => $r['net_ppm'] !== null && $r['net_ppm'] < 0]) data-value="{{ $r['net_ppm'] ?? '' }}">{{ $pct($r['net_ppm']) }}</td>
                        <td @class(['num', 'tone-text-bad' => $r['unsupported_ppm'] !== null && $r['unsupported_ppm'] < 0]) data-value="{{ $r['unsupported_ppm'] ?? '' }}">{{ $pct($r['unsupported_ppm']) }}</td>
                        <td class="num" data-value="{{ $r['funding_lift'] ?? '' }}">{{ $pct($r['funding_lift']) }}</td>
                        <td class="num" data-value="{{ $r['net_ppm_change_pts'] ?? '' }}">
                            @if ($r['net_ppm_change_pts'] !== null)
                                <span class="{{ $r['net_ppm_change_pts'] >= 0 ? 'delta-up' : 'delta-down' }}">
                                    {{ $r['net_ppm_change_pts'] >= 0 ? '↑' : '↓' }} {{ __(':n pts', ['n' => number_format(abs($r['net_ppm_change_pts']), 1)]) }}
                                </span>
                                @if ($r['primary_driver_label'])<div class="muted text-xs">{{ $r['primary_driver_label'] }}</div>@endif
                            @else
                                —
                            @endif
                        </td>
                        <td class="num">{{ number_format($r['algorithmic_po_units']) }}</td>
                        <td data-value="{{ $bandLabel[$r['risk_band']] ?? $r['risk_band'] }}">
                            <x-status-badge :tone="$bandTone[$r['risk_band']] ?? 'mute'">{{ $bandLabel[$r['risk_band']] ?? $r['risk_band'] }}</x-status-badge>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
