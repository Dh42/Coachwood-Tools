{{--
    Match review (spec 10.5). Suggestions from SKUs and barcodes wait here for a
    person: exact (same product, flavour, format and size), equivalent pack
    (same product and format, another pack size: per-unit comparison only),
    related (context only, never evidence), or not a match.
--}}
@php
    use App\Http\Controllers\Tools\PriceMonitor\RetailerPriceController as C;
    $by = ['sku' => __('same SKU'), 'gtin' => __('same barcode'), 'costco' => __('same Costco item number')];
@endphp
<x-card id="rp-queue" :title="__('To review')">
    <p class="muted text-sm mt-0">{{ __('Exact: the same product, flavour, format and size. Equivalent pack: the same product and format in another pack size; give the pack ratio (the retailer\'s units ÷ Amazon\'s, so 0.5 for a 12-pack against a 24). Related: a different format or assortment, shown for context and never used as evidence.') }}</p>
    @if ($queue->isEmpty())
        <x-empty-state :title="__('Nothing to review')" icon="check">{{ __('New suggestions appear after each Shopify read, when a variant\'s SKU or barcode matches a product.') }}</x-empty-state>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th scope="col">{{ __('Amazon product') }}</th><th scope="col">{{ __('Retailer listing') }}</th><th scope="col">{{ __('Why suggested') }}</th><th scope="col">{{ __('Decision') }}</th></tr></thead>
                <tbody>
                    @foreach ($queue as $m)
                        <tr>
                            <td class="truncate-cell-sm"><span title="{{ $m->product_title }}">{{ $m->product_title }}</span><div class="muted text-xs mono">{{ $m->asin }}{{ $m->product_sku ? ' · '.$m->product_sku : '' }}</div></td>
                            <td class="truncate-cell-sm">
                                @if ($m->url)<a href="{{ $m->url }}" target="_blank" rel="noopener noreferrer" title="{{ $m->listing_title }}">{{ $m->listing_title }}</a>@else<span title="{{ $m->listing_title }}">{{ $m->listing_title }}</span>@endif
                                <div class="muted text-xs">{{ $m->retailer }}<span class="mono">{{ $m->listing_sku ? ' · '.$m->listing_sku : '' }}{{ $m->gtin ? ' · '.$m->gtin : '' }}</span></div>
                            </td>
                            <td class="text-sm">{{ $by[$m->suggested_by] ?? __('added by hand') }}@if ($m->default_type === 'equivalent_pack')<div class="muted text-xs">{{ __('pack sizes differ: :r', ['r' => $m->suggested_ratio]) }}</div>@endif</td>
                            <td>
                                <form method="post" action="{{ route('tools.pricing-intelligence.retailers.matches.verify', ['match' => $m->id]) }}" class="flex flex-wrap items-end gap-2">
                                    @csrf
                                    <div class="field"><label for="rp-m{{ $m->id }}-type">{{ __('Match') }}</label>
                                        <select class="select select-sm" id="rp-m{{ $m->id }}-type" name="equivalence_type">@foreach (C::EQUIVALENCE as $k => $v)<option value="{{ $k }}" @selected($m->default_type === $k)>{{ __($v) }}</option>@endforeach</select></div>
                                    <div class="field"><label for="rp-m{{ $m->id }}-ratio">{{ __('Pack ratio') }}</label>
                                        <input class="input w-24" type="number" step="0.0001" min="0.0001" id="rp-m{{ $m->id }}-ratio" name="pack_ratio" value="{{ $m->suggested_ratio }}" placeholder="{{ __('if a pack') }}"></div>
                                    <button class="btn btn-sm btn-primary" type="submit">{{ __('Verify') }}</button>
                                </form>
                                <form method="post" action="{{ route('tools.pricing-intelligence.retailers.matches.reject', ['match' => $m->id]) }}" class="mt-1">
                                    @csrf
                                    <button class="btn btn-sm" type="submit">{{ __('Not a match') }}</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-card>

<x-card id="rp-verified" :title="__('Verified matches')">
    @if ($verified->isEmpty())
        <x-empty-state :title="__('No verified matches')" icon="layers">{{ __('Verify a suggestion above, or add a match below.') }}</x-empty-state>
    @else
        <x-data-table caption="Verified matches" csv="retailer-matches.csv" copy="asin" copy-label="Copy ASINs">
            <thead><tr><x-th sort column="asin">{{ __('Amazon product') }}</x-th><x-th sort>{{ __('Retailer listing') }}</x-th><x-th sort>{{ __('Match') }}</x-th><x-th sort>{{ __('Verified') }}</x-th><x-th>{{ __('Status') }}</x-th></tr></thead>
            <tbody>
                @foreach ($verified as $m)
                    <tr>
                        <td class="truncate-cell-sm" data-value="{{ $m->asin }}"><a href="{{ route('tools.pricing-intelligence.timeline', ['product' => $m->product_id]) }}" title="{{ $m->product_title }}">{{ $m->product_title }}</a><div class="muted text-xs mono">{{ $m->asin }}</div></td>
                        <td class="truncate-cell-sm" data-value="{{ $m->retailer }} {{ $m->listing_title }}"><span title="{{ $m->listing_title }}">{{ $m->listing_title }}</span><div class="muted text-xs">{{ $m->retailer }} · {{ __(C::CHANNELS[$m->channel] ?? $m->channel) }}</div></td>
                        <td data-value="{{ $m->equivalence_type }}">{{ __(C::EQUIVALENCE[$m->equivalence_type] ?? $m->equivalence_type) }}@if ($m->pack_ratio !== null)<div class="muted text-xs">{{ __('ratio :r', ['r' => rtrim(rtrim((string) $m->pack_ratio, '0'), '.')]) }}</div>@endif</td>
                        <td data-value="{{ $m->verified_at }}">{{ $m->verified_at ? \Illuminate\Support\Carbon::parse($m->verified_at)->format('M j, Y') : '—' }}<div class="muted text-xs">{{ $m->verifier }}</div></td>
                        <td>
                            @if ($m->valid_to)
                                <x-status-badge tone="mute" :icon="false">{{ __('Ended :d', ['d' => $m->valid_to]) }}</x-status-badge>
                            @else
                                <form method="post" action="{{ route('tools.pricing-intelligence.retailers.matches.end', ['match' => $m->id]) }}">
                                    @csrf
                                    <button class="btn btn-sm" type="submit" title="{{ __('The listing changed or stopped matching. Earlier events keep it.') }}">{{ __('End') }}</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>

@if ($unmatched->isNotEmpty())
    <x-card id="rp-unmatched" :title="__('Found on retailer sites, not matched yet (:n)', ['n' => $unmatched->count()])">
        <p class="muted text-sm mt-0">{{ __('The daily read of retailer sites found these listings. Their prices are kept, but count for nothing until matched to an Amazon product below. A listing that matches nothing can be left here.') }}</p>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th scope="col">{{ __('Retailer') }}</th><th scope="col">{{ __('Listing') }}</th><th scope="col">{{ __('First seen') }}</th></tr></thead>
                <tbody>
                    @foreach ($unmatched as $l)
                        <tr>
                            <td>{{ $l->retailer }}</td>
                            <td class="wrap-cell">@if ($l->url)<a href="{{ $l->url }}" target="_blank" rel="noopener noreferrer">{{ $l->title }}</a>@else{{ $l->title }}@endif</td>
                            <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($l->created_at)->format('M j, Y') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>
@endif

<x-card id="rp-add-match" :title="__('Add a match by hand')">
    @if ($allListings->isEmpty())
        <p class="muted text-sm m-0">{{ __('There are no retailer listings yet.') }}</p>
    @else
        <form method="post" action="{{ route('tools.pricing-intelligence.retailers.matches.store') }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <div class="field"><label for="rp-new-product">{{ __('Amazon product') }}</label>
                <select class="select" id="rp-new-product" name="product_id" required>@foreach ($products as $p)<option value="{{ $p->id }}" @selected(old('product_id') == $p->id)>{{ $p->asin }} · {{ \Illuminate\Support\Str::limit($p->title, 60) }}</option>@endforeach</select></div>
            <div class="field"><label for="rp-new-listing">{{ __('Retailer listing') }}</label>
                <select class="select" id="rp-new-listing" name="retailer_listing_id" required>@foreach ($allListings as $l)<option value="{{ $l->id }}" @selected(old('retailer_listing_id') == $l->id)>{{ $l->retailer }} · {{ \Illuminate\Support\Str::limit($l->title, 60) }}</option>@endforeach</select></div>
            <div class="field"><label for="rp-new-type">{{ __('Match') }}</label>
                <select class="select" id="rp-new-type" name="equivalence_type">@foreach (C::EQUIVALENCE as $k => $v)<option value="{{ $k }}" @selected(old('equivalence_type') === $k)>{{ __($v) }}</option>@endforeach</select></div>
            <div class="field"><label for="rp-new-ratio">{{ __('Pack ratio') }}</label><input class="input w-24" type="number" step="0.0001" min="0.0001" id="rp-new-ratio" name="pack_ratio" value="{{ old('pack_ratio') }}" placeholder="{{ __('if a pack') }}"></div>
            <div class="field"><label for="rp-new-note">{{ __('Note') }}</label><input class="input" id="rp-new-note" name="note" maxlength="255" value="{{ old('note') }}"></div>
            <button class="btn btn-primary" type="submit">{{ __('Add verified match') }}</button>
        </form>
    @endif
</x-card>
