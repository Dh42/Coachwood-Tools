{{-- Prices from any retailer, entered by hand or as a CSV (spec 10.4). Each needs evidence: a URL or a screenshot. --}}
@php
    use App\Http\Controllers\Tools\PriceMonitor\RetailerPriceController as C;
    $money = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 2);
@endphp
<x-card id="rp-entry" :title="__('Add a price')">
    <p class="muted text-sm mt-0">{{ __('Pick a listing entered before, or describe a new one. Add the page\'s URL or a screenshot as evidence. A price only counts as evidence for an Amazon drop once the listing is matched to the product on the Matches tab.') }}</p>
    <form method="post" action="{{ route('tools.pricing-intelligence.retailers.prices.store') }}" enctype="multipart/form-data" class="grid gap-3">
        @csrf
        <div class="flex flex-wrap items-end gap-3">
            <div class="field"><label for="rp-e-listing">{{ __('Listing') }}</label>
                <select class="select" id="rp-e-listing" name="listing_id">
                    <option value="">{{ __('A new listing (below)') }}</option>
                    @foreach ($manualListings as $l)<option value="{{ $l->id }}" @selected(old('listing_id') == $l->id)>{{ $l->retailer }} · {{ \Illuminate\Support\Str::limit($l->title, 60) }}</option>@endforeach
                </select></div>
            <div class="field"><label for="rp-e-retailer">{{ __('Retailer') }}</label><input class="input" id="rp-e-retailer" name="retailer" maxlength="60" value="{{ old('retailer') }}" placeholder="{{ __('e.g. Well.ca') }}"></div>
            <div class="field"><label for="rp-e-channel">{{ __('Channel') }}</label>
                <select class="select" id="rp-e-channel" name="channel">@foreach (C::CHANNELS as $k => $v)<option value="{{ $k }}" @selected(old('channel', 'online') === $k)>{{ __($v) }}</option>@endforeach</select></div>
            <div class="field"><label for="rp-e-title">{{ __('Product as listed') }}</label><input class="input" id="rp-e-title" name="title" maxlength="255" value="{{ old('title') }}"></div>
            <div class="field"><label for="rp-e-url">{{ __('Product page') }}</label><input class="input" type="url" id="rp-e-url" name="url" maxlength="500" value="{{ old('url') }}"></div>
            <div class="field"><label for="rp-e-units">{{ __('Units per pack') }}</label><input class="input w-24" type="number" min="1" id="rp-e-units" name="units_per_pack" value="{{ old('units_per_pack') }}"></div>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <div class="field"><label for="rp-e-regular">{{ __('Regular price') }}</label><input class="input w-24" type="number" step="0.01" min="0.01" id="rp-e-regular" name="regular_price" value="{{ old('regular_price') }}" required></div>
            <div class="field"><label for="rp-e-promo">{{ __('Sale price') }}</label><input class="input w-24" type="number" step="0.01" min="0.01" id="rp-e-promo" name="promo_price" value="{{ old('promo_price') }}"></div>
            <div class="field"><label for="rp-e-from">{{ __('Sale from') }}</label><input class="input" type="date" id="rp-e-from" name="promo_start" value="{{ old('promo_start') }}"></div>
            <div class="field"><label for="rp-e-to">{{ __('Sale to') }}</label><input class="input" type="date" id="rp-e-to" name="promo_end" value="{{ old('promo_end') }}"></div>
            <div class="field"><label for="rp-e-seen">{{ __('Seen on') }}</label><input class="input" type="date" id="rp-e-seen" name="observed_on" max="{{ today()->toDateString() }}" value="{{ old('observed_on', today()->toDateString()) }}" required></div>
            <div class="field"><label for="rp-e-region">{{ __('Province') }}</label>
                <select class="select" id="rp-e-region" name="region"><option value="">{{ __('National') }}</option>@foreach (C::PROVINCES as $p)<option value="{{ $p }}" @selected(old('region') === $p)>{{ $p }}</option>@endforeach</select></div>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <div class="field"><label for="rp-e-evidence">{{ __('Evidence URL') }}</label><input class="input" type="url" id="rp-e-evidence" name="evidence_url" maxlength="500" value="{{ old('evidence_url') }}" placeholder="{{ __('if not the product page') }}"></div>
            <div class="field"><label for="rp-e-shot">{{ __('or a screenshot') }}</label><input class="input" type="file" id="rp-e-shot" name="screenshot" accept=".jpg,.jpeg,.png,.webp,.pdf"></div>
            <div class="field"><label for="rp-e-note">{{ __('Note') }}</label><input class="input" id="rp-e-note" name="note" maxlength="255" value="{{ old('note') }}"></div>
            <button class="btn btn-primary" type="submit">{{ __('Save price') }}</button>
        </div>
    </form>
</x-card>

<x-card id="rp-import" :title="__('Import prices')">
    <p class="muted text-sm mt-0">{{ __('CSV or Excel with a header row: retailer, title, regular_price and url (the evidence), and optionally channel, retailer_product_id, units_per_pack, promo_price, promo_start, promo_end, observed_at, region, sku, gtin. A file with any unreadable row is refused whole, with the reasons.') }}</p>
    <form method="post" action="{{ route('tools.pricing-intelligence.retailers.prices.import') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">
        @csrf
        <div class="field"><label for="rp-i-file">{{ __('File') }}</label><input class="input" type="file" id="rp-i-file" name="file" accept=".csv,.txt,.xlsx,.xls" required></div>
        <button class="btn btn-primary" type="submit">{{ __('Import') }}</button>
    </form>
</x-card>

<x-card id="rp-recent" :title="__('Recently entered')">
    @if ($recent->isEmpty())
        <x-empty-state :title="__('Nothing entered yet')" icon="edit">{{ __('Prices added here or imported appear in this list.') }}</x-empty-state>
    @else
        <x-data-table caption="Recently entered prices" :filter="false">
            <thead><tr><x-th>{{ __('Seen') }}</x-th><x-th>{{ __('Retailer') }}</x-th><x-th>{{ __('Listing') }}</x-th><x-th class="num">{{ __('Regular') }}</x-th><x-th class="num">{{ __('Sale') }}</x-th><x-th>{{ __('Evidence') }}</x-th><x-th>{{ __('By') }}</x-th></tr></thead>
            <tbody>
                @foreach ($recent as $r)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($r->observed_at)->format('M j, Y') }}</td>
                        <td>{{ $r->retailer }}@if ($r->region) <span class="muted text-xs">{{ $r->region }}</span>@endif</td>
                        <td class="truncate-cell-sm"><span title="{{ $r->title }}">{{ $r->title }}</span></td>
                        <td class="num">{{ $money($r->regular_price) }}</td>
                        <td class="num">{{ $money($r->promo_price) }}</td>
                        <td class="text-sm">
                            @if ($r->evidence_url)<a href="{{ $r->evidence_url }}" target="_blank" rel="noopener noreferrer">{{ __('Page') }}</a>@endif
                            @if ($r->evidence_path)<a href="{{ route('tools.pricing-intelligence.retailers.prices.evidence', ['observation' => $r->id]) }}" target="_blank" rel="noopener">{{ __('Screenshot') }}</a>@endif
                        </td>
                        <td class="text-sm">{{ $r->entered_by_name ?? '—' }}{{ $r->evidence_type === 'import' ? ' · '.__('import') : '' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
