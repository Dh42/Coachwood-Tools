{{-- Regional performance: every province over the chosen weeks (GeoSalesService::getProvincePerformance), with growth, availability and a read. --}}
@php
    /** @var array $cells */
    /** @var array $rows */
    /** @var ?string $revenueCurrency */
    /** @var int $minUnitsFloor */
    /** @var int $growthWindowWeeks */
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Number;

    $currencySymbol = match ($revenueCurrency) { 'CAD' => 'CA$', 'USD' => 'US$', default => null };
    $revenueHeader = $currencySymbol ? __('Revenue (:cur)', ['cur' => $currencySymbol]) : __('Revenue');
    $money = fn (?float $v) => $v === null ? '—' : ($currencySymbol ?? '').number_format($v);
    $readTone = ['strong' => 'good', 'supply_constrained' => 'warn', 'weak' => 'bad', 'mixed' => 'mute', 'unknown' => 'mute'];
@endphp

@include('tools.geo-sales._revenue-notice')

<x-card id="geo-province-grid" :title="__('Index against population share')">
    {{-- Every cell names its province and shows its units as text; the shade repeats the index, which is in the title and the table below. --}}
    <div class="grid grid-cols-8 gap-1" role="list" aria-label="{{ __('Shipped units by province, shaded by index against population share') }}">
        @foreach ($cells as $cell)
            @php
                $hasUnits = $cell['units'] > 0;
                $shade = $hasUnits ? round($cell['intensity'] * 45) : 0;
                $toneVar = $cell['color'] === 'danger' ? 'var(--bad)' : 'var(--good)';
                $cellTitle = $cell['name'].': '.trans_choice(':count unit|:count units', $cell['units'], ['count' => number_format($cell['units'])])
                    .($cell['index'] !== null ? ' · '.__('index :n', ['n' => number_format($cell['index'])]) : '');
            @endphp
            <div role="listitem" class="rounded-md px-0.5 py-1.5 text-center text-xs border border-border"
                 style="grid-column: {{ $cell['col'] + 1 }}; grid-row: {{ $cell['row'] + 1 }}; background: color-mix(in srgb, {{ $toneVar }} {{ $shade }}%, transparent);"
                 title="{{ $cellTitle }}">
                <div class="font-semibold">{{ $cell['code'] }}</div>
                {{-- Compact (e.g. 12.3k) so large totals fit the tile; the exact number is in the title. --}}
                <div class="num text-xs {{ $hasUnits ? '' : 'muted' }}">{{ Number::abbreviate($cell['units'], maxPrecision: 1) }}</div>
                <span class="sr-only">{{ $cellTitle }}</span>
            </div>
        @endforeach
    </div>
    <x-slot:footer>
        <p class="muted text-xs m-0">{{ __('Green: over-indexes against its share of Canada\'s population. Red: under-indexes. Blank: no sales. A stronger shade is further from even (index 100). Relative grid position, not real geography.') }}</p>
    </x-slot:footer>
</x-card>

<x-card id="geo-regional-table" :title="__('By province')">
    @if (empty($rows))
        <x-empty-state :title="__('No sales in these weeks')" icon="map">
            {{ __('No province has shipped units in this window. Try a longer range.') }}
        </x-empty-state>
    @else
        <x-data-table caption="Shipped units, revenue and availability by province" csv="geo-sales-provinces.csv">
            <thead>
                <tr>
                    <x-th sort>{{ __('Province') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Units') }}</x-th>
                    <x-th sort type="number" class="num">{{ $revenueHeader }}</x-th>
                    <x-th sort type="number" class="num" title="{{ __('Share of shipped units ÷ share of population × 100. 100 is even.') }}">{{ __('Index vs. pop.') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Share of national') }}</x-th>
                    <x-th sort type="number" class="num" title="{{ __('The last :n weeks against the :n weeks before, whatever the range above', ['n' => $growthWindowWeeks]) }}">{{ __(':nwk growth', ['n' => $growthWindowWeeks]) }}</x-th>
                    <x-th sort type="number" class="num" title="{{ __('Pricing Intelligence\'s latest scan: share of tracked products with a real offer in this province. Blocked or failed pages are left out.') }}">{{ __('Availability') }}</x-th>
                    <x-th sort>{{ __('Read') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $r)
                    @php
                        $growth = $r['growth'];
                        $availability = $r['availability'];
                        $read = $r['classification'];
                    @endphp
                    <tr>
                        <td>{{ $r['name'] }}</td>
                        <td class="num" data-value="{{ $r['units'] }}">{{ number_format($r['units']) }}</td>
                        <td class="num" data-value="{{ $r['revenue'] ?? '' }}">{{ $money($r['revenue']) }}</td>
                        <td class="num" data-value="{{ $r['index_vs_population'] ?? '' }}">{{ $r['index_vs_population'] !== null ? number_format($r['index_vs_population']) : '—' }}</td>
                        <td class="num" data-value="{{ $r['share_of_national_pct'] ?? '' }}">{{ $r['share_of_national_pct'] !== null ? $r['share_of_national_pct'].'%' : '—' }}</td>
                        <td class="num" data-value="{{ $growth['below_volume_floor'] ? '' : ($growth['growth_pct'] ?? '') }}">
                            @if ($growth['below_volume_floor'])
                                <span class="muted italic" title="{{ __('Below the :n-unit floor, so the percentage is hidden', ['n' => number_format($minUnitsFloor)]) }}">{{ __('low volume') }}</span>
                            @elseif ($growth['growth_pct'] !== null)
                                <span class="{{ $growth['growth_pct'] >= 0 ? 'delta-up' : 'delta-down' }}">{{ ($growth['growth_pct'] >= 0 ? '+' : '').$growth['growth_pct'].'%' }}</span>
                            @else
                                —
                            @endif
                            <div class="muted text-xs">{{ trans_choice(':count unit|:count units', $growth['current_units'], ['count' => number_format($growth['current_units'])]) }}</div>
                        </td>
                        <td class="num" data-value="{{ $availability['availability_pct'] ?? '' }}">
                            @if ($availability)
                                {{ $availability['availability_pct'] }}%
                                <div class="muted text-xs">{{ __(':n pages · :date', ['n' => number_format($availability['total_tracked']), 'date' => Carbon::parse($availability['as_of'])->format('M j')]) }}</div>
                            @else
                                <span class="muted">{{ __('No scan') }}</span>
                            @endif
                        </td>
                        <td class="wrap-badges" data-value="{{ $read['label'] }}">
                            <x-status-badge :tone="$readTone[$read['state']] ?? 'mute'" title="{{ $read['action'] }}">{{ $read['label'] }}</x-status-badge>
                            <div class="muted text-xs">{{ $read['action'] }}</div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
        <x-slot:footer>
            <p class="muted text-sm m-0">{{ __('Highest index first. The read combines the two signals: strong sales with good availability is real regional strength; weak sales with poor availability (under 50%) is a supply problem to raise with Amazon, not weak demand; weak sales with good availability (70% or more) is a real weakness.') }}</p>
        </x-slot:footer>
    @endif
</x-card>
