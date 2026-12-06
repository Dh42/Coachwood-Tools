{{--
    The Costco table (spec 10.4): kept by an admin. Warehouse and Costco.ca
    prices are separate listings. No value check (D3) and no matches: the
    products are exclusive to Costco.
--}}
@php
    $money = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 2);
    $e = $editing;
@endphp
<x-card id="rp-costco">
    @if ($items->isEmpty())
        <x-empty-state :title="__('No Costco items yet')" icon="box">{{ __('An admin adds each item below, or imports the table as a CSV.') }}</x-empty-state>
    @else
        <x-data-table caption="Costco items" csv="costco-items.csv">
            <thead>
                <tr>
                    <x-th sort>{{ __('Item') }}</x-th>
                    <x-th sort type="number">{{ __('Pack') }}</x-th>
                    <x-th sort type="number">{{ __('Warehouse regular') }}</x-th>
                    <x-th sort type="number">{{ __('Warehouse sale') }}</x-th>
                    <x-th sort type="number">{{ __('Costco.ca') }}</x-th>
                    <x-th sort>{{ __('Updated') }}</x-th>
                    @if ($isAdmin)<x-th><span class="sr-only">{{ __('Edit') }}</span></x-th>@endif
                </tr>
            </thead>
            <tbody>
                @foreach ($items as $item)
                    @php $updated = collect([$item->warehouse?->observed_at, $item->online?->observed_at])->filter()->max(); @endphp
                    <tr>
                        <td class="truncate-cell-sm" data-value="{{ $item->title }}">
                            @if ($item->url)<a href="{{ $item->url }}" target="_blank" rel="noopener noreferrer" title="{{ $item->title }}">{{ $item->title }}</a>@else<span title="{{ $item->title }}">{{ $item->title }}</span>@endif
                            <div class="muted text-xs mono">#{{ $item->item_number }}</div>
                        </td>
                        <td class="num" data-value="{{ $item->units_per_pack }}">{{ $item->units_per_pack ?? '—' }}</td>
                        <td class="num" data-value="{{ $item->warehouse?->regular_price }}">{{ $money($item->warehouse?->regular_price) }}</td>
                        <td class="num" data-value="{{ $item->warehouse?->promo_price }}">
                            {{ $money($item->warehouse?->promo_price) }}
                            @if ($item->warehouse?->promo_price !== null)<div class="muted text-xs">{{ $item->warehouse->promo_start ?? '…' }} – {{ $item->warehouse->promo_end ?? '…' }}</div>@endif
                        </td>
                        <td class="num" data-value="{{ $item->online?->regular_price }}">{{ $money($item->online?->regular_price) }}</td>
                        <td data-value="{{ $updated }}">{{ $updated ? \Illuminate\Support\Carbon::parse($updated)->format('M j, Y') : '—' }}</td>
                        @if ($isAdmin)<td><a class="btn btn-sm" href="{{ request()->fullUrlWithQuery(['tab' => 'costco', 'item' => $item->item_number]) }}#rp-costco-edit">{{ __('Edit') }}</a></td>@endif
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>

@if ($isAdmin)
    <x-card id="rp-costco-edit" :title="$e ? __('Update item #:n', ['n' => $e->item_number]) : __('Add or update an item')">
        <p class="muted text-sm mt-0">{{ __('Each save records the prices as seen today. Leave the Costco.ca price empty if the item isn\'t sold online.') }}</p>
        <form method="post" action="{{ route('tools.pricing-intelligence.retailers.costco.save') }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <div class="field"><label for="rp-c-item">{{ __('Item number') }}</label><input class="input w-32" id="rp-c-item" name="item_number" maxlength="80" value="{{ old('item_number', $e?->item_number) }}" required></div>
            <div class="field"><label for="rp-c-title">{{ __('Title') }}</label><input class="input" id="rp-c-title" name="title" maxlength="255" value="{{ old('title', $e?->title) }}" required></div>
            <div class="field"><label for="rp-c-pack">{{ __('Units per pack') }}</label><input class="input w-24" type="number" min="1" id="rp-c-pack" name="units_per_pack" value="{{ old('units_per_pack', $e?->units_per_pack) }}"></div>
            <div class="field"><label for="rp-c-reg">{{ __('Warehouse regular') }}</label><input class="input w-24" type="number" step="0.01" min="0.01" id="rp-c-reg" name="warehouse_regular" value="{{ old('warehouse_regular', $e?->warehouse?->regular_price) }}"></div>
            <div class="field"><label for="rp-c-promo">{{ __('Warehouse sale') }}</label><input class="input w-24" type="number" step="0.01" min="0.01" id="rp-c-promo" name="warehouse_promo" value="{{ old('warehouse_promo', $e?->warehouse?->promo_price) }}"></div>
            <div class="field"><label for="rp-c-from">{{ __('Sale from') }}</label><input class="input" type="date" id="rp-c-from" name="promo_start" value="{{ old('promo_start', $e?->warehouse?->promo_start) }}"></div>
            <div class="field"><label for="rp-c-to">{{ __('Sale to') }}</label><input class="input" type="date" id="rp-c-to" name="promo_end" value="{{ old('promo_end', $e?->warehouse?->promo_end) }}"></div>
            <div class="field"><label for="rp-c-online">{{ __('Costco.ca price') }}</label><input class="input w-24" type="number" step="0.01" min="0.01" id="rp-c-online" name="costco_ca_price" value="{{ old('costco_ca_price', $e?->online?->regular_price) }}"></div>
            <div class="field"><label for="rp-c-url">{{ __('Costco.ca page') }}</label><input class="input" type="url" id="rp-c-url" name="url" maxlength="500" value="{{ old('url', $e?->url) }}"></div>
            <button class="btn btn-primary" type="submit">{{ __('Save') }}</button>
        </form>
    </x-card>

    <x-card id="rp-costco-import" :title="__('Import the Costco table')">
        <p class="muted text-sm mt-0">{{ __('CSV or Excel with a header row: item_number, title, warehouse_regular, and optionally units_per_pack, warehouse_promo, promo_start, promo_end, costco_ca_price, url. A file with any unreadable row is refused whole, with the reasons.') }}</p>
        <form method="post" action="{{ route('tools.pricing-intelligence.retailers.costco.import') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">
            @csrf
            <div class="field"><label for="rp-c-file">{{ __('File') }}</label><input class="input" type="file" id="rp-c-file" name="file" accept=".csv,.txt,.xlsx,.xls" required></div>
            <button class="btn btn-primary" type="submit">{{ __('Import') }}</button>
        </form>
    </x-card>
@else
    <p class="muted text-sm">{{ __('An admin keeps the Costco table.') }}</p>
@endif
