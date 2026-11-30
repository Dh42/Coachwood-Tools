{{-- City breakdown: top cities within one province by trailing 52-week units, with share of that province's own total. --}}
@php
    /** @var \Illuminate\Support\Collection $provinceOptions */
    /** @var string $selectedProvince */
    /** @var array $cityRows */
    /** @var int $minUnitsFloor */
    /** @var int $provinceTotal */
    /** @var ?string $revenueCurrency */
    $currencySymbol = match ($revenueCurrency) { 'CAD' => 'CA$', 'USD' => 'US$', default => null };
    $revenueHeader = $currencySymbol ? __('Revenue (52 wk, :cur)', ['cur' => $currencySymbol]) : __('Revenue (52 wk)');
    $money = fn (?float $v) => $v === null ? '—' : ($currencySymbol ?? '').number_format($v);
@endphp

<x-card id="geo-city-legend" :title="__('How to read this')">
    <p class="muted text-sm m-0">{{ __('The top cities within a province, ranked by shipped units over the trailing 52 weeks. Share of the province, not an index against national share: a city belongs to one province only, so there is no national baseline to index against the way there is for a product.') }}</p>
</x-card>

<x-card id="geo-city-form">
    <x-filter-bar :action="route('tools.geo-sales.index')" :submit="__('Show')">
        <input type="hidden" name="tab" value="city">
        <label class="field">
            <span>{{ __('Province') }}</span>
            <select name="province" class="select" data-geo-autosubmit>
                @foreach ($provinceOptions as $code)
                    <option value="{{ $code }}" @selected($code === $selectedProvince)>{{ $code }}</option>
                @endforeach
            </select>
        </label>
    </x-filter-bar>
</x-card>

@include('tools.geo-sales._revenue-notice')

<x-card id="geo-city-table" :title="__('Cities in :province', ['province' => $selectedProvince ?: '—'])">
    @if (empty($cityRows))
        <x-empty-state :title="__('No city cleared the floor')" icon="map">
            {{ __('No city in this province had :n or more units in the trailing 52 weeks.', ['n' => number_format($minUnitsFloor)]) }}
        </x-empty-state>
    @else
        <x-data-table caption="Top cities in the chosen province by shipped units" csv="geo-sales-cities.csv">
            <thead>
                <tr>
                    <x-th sort>{{ __('City') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Units (52 wk)') }}</x-th>
                    <x-th sort type="number" class="num">{{ $revenueHeader }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Share of province') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($cityRows as $r)
                    <tr>
                        <td>{{ $r['city'] }}</td>
                        <td class="num" data-value="{{ $r['units'] }}">{{ number_format($r['units']) }}</td>
                        <td class="num" data-value="{{ $r['revenue'] ?? '' }}">{{ $money($r['revenue']) }}</td>
                        <td class="num" data-value="{{ $r['share_of_province'] ?? '' }}">{{ $r['share_of_province'] !== null ? number_format($r['share_of_province'], 1).'%' : '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
        <x-slot:footer>
            <p class="muted text-sm m-0">{{ __('Most units first. Share is of the province\'s whole total, :n units, which includes the cities below the :floor-unit floor that aren\'t listed.', ['n' => number_format($provinceTotal), 'floor' => number_format($minUnitsFloor)]) }}</p>
        </x-slot:footer>
    @endif
</x-card>
