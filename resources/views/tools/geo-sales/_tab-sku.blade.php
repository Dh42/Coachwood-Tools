{{-- SKU regional preference: products that over- or under-index in one province against their national share, trailing 52 weeks at province level. --}}
@php
    /** @var \Illuminate\Support\Collection $provinceOptions */
    /** @var string $selectedProvince */
    /** @var array $skuRows */
    /** @var int $minUnitsFloor */
@endphp

<x-card id="geo-sku-legend" :title="__('How to read this')">
    <p class="muted text-sm m-0">{{ __('Which products over-index in a province against their national share: a regional assortment suggestion for Amazon, and evidence for a distributor pitch there. Always the trailing 52 weeks at province level, never weekly or by city, since it needs enough units per product to clear the :n-unit floor.', ['n' => number_format($minUnitsFloor)]) }}</p>
</x-card>

<x-card id="geo-sku-form">
    <x-filter-bar :action="route('tools.geo-sales.index')" :submit="__('Show')">
        <input type="hidden" name="tab" value="sku">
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

<x-card id="geo-sku-table" :title="__('Products in :province', ['province' => $selectedProvince ?: '—'])">
    @if (empty($skuRows))
        <x-empty-state :title="__('No product cleared the floor')" icon="box">
            {{ __('No product sold :n or more units in this province in the trailing 52 weeks.', ['n' => number_format($minUnitsFloor)]) }}
        </x-empty-state>
    @else
        <x-data-table caption="Products by index against national share in the chosen province" csv="geo-sales-sku-preference.csv" copy="asin">
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('SKU / ASIN') }}</x-th>
                    <x-th sort>{{ __('Title') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Units in province (52 wk)') }}</x-th>
                    <x-th sort type="number" class="num" title="{{ __('Product\'s share of this province\'s units ÷ its share of national units × 100. 100 is even.') }}">{{ __('Index vs. national share') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($skuRows as $r)
                    @php $idx = $r['index_vs_national']; @endphp
                    <tr>
                        <td data-value="{{ $r['asin'] }}">
                            {{ $r['sku'] ?? $r['asin'] }}
                            <div class="muted text-xs mono">{{ $r['asin'] }}</div>
                        </td>
                        <td class="truncate-cell text-sm" title="{{ $r['title'] }}">{{ $r['title'] ?? '—' }}</td>
                        <td class="num" data-value="{{ $r['units_in_province'] }}">{{ number_format($r['units_in_province']) }}</td>
                        <td class="num" data-value="{{ $idx ?? '' }}">
                            @if ($idx === null)
                                —
                            @else
                                <span @class(['font-semibold text-good' => $idx >= 130, 'font-semibold text-bad' => $idx <= 70])>{{ number_format($idx) }}</span>
                                @if ($idx >= 130)
                                    <div class="muted text-xs">{{ __('over-indexes') }}</div>
                                @elseif ($idx <= 70)
                                    <div class="muted text-xs">{{ __('under-indexes') }}</div>
                                @endif
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
        <x-slot:footer>
            <p class="muted text-sm m-0">{{ __('Highest index first. 130 or more: sells unusually well here. 70 or less: does worse here than nationally.') }}</p>
        </x-slot:footer>
    @endif
</x-card>
