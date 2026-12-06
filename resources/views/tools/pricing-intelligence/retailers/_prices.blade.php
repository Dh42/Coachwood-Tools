{{-- Every retailer listing with its latest price. --}}
@php
    $money = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 2);
    $statusTone = ['verified' => 'good', 'probable' => 'info', 'needs_review' => 'warn'];
@endphp
<x-card id="rp-filters">
    <x-filter-bar :action="route('tools.pricing-intelligence.retailers.index')">
        <input type="hidden" name="tab" value="prices">
        <label class="field">
            <span>{{ __('Retailer') }}</span>
            <select name="retailer" class="select">
                <option value="">{{ __('All') }}</option>
                @foreach ($retailers as $r)
                    <option value="{{ $r }}" @selected($filters['retailer'] === $r)>{{ $r }}</option>
                @endforeach
            </select>
        </label>
        <label class="check">
            <input type="checkbox" name="inactive" value="1" @checked($filters['inactive'])>
            <span>{{ __('Include listings no longer sold') }}</span>
        </label>
    </x-filter-bar>
</x-card>

<x-card id="rp-prices">
    @if ($listings->isEmpty())
        <x-empty-state :title="__('No retailer prices yet')" icon="tag">
            {{ __('BioSteel\'s Shopify prices arrive with the first pricing:retail-prices run (09:45 UTC). Costco is kept on the Costco tab, and any other retailer\'s price can be added under Add prices.') }}
        </x-empty-state>
    @else
        <x-data-table caption="Retailer prices" csv="retailer-prices.csv">
            <thead>
                <tr>
                    <x-th sort>{{ __('Retailer') }}</x-th>
                    <x-th sort>{{ __('Listing') }}</x-th>
                    <x-th sort type="number">{{ __('Regular') }}</x-th>
                    <x-th sort type="number">{{ __('Sale') }}</x-th>
                    <x-th sort>{{ __('Since') }}</x-th>
                    <x-th sort>{{ __('Last seen') }}</x-th>
                    <x-th>{{ __('Amazon match') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($listings as $l)
                    @php $o = $latest[$l->id] ?? null; @endphp
                    <tr>
                        <td data-value="{{ $l->retailer }}">
                            {{ $l->retailer }}
                            <div class="muted text-xs">{{ __(\App\Http\Controllers\Tools\PriceMonitor\RetailerPriceController::CHANNELS[$l->channel] ?? $l->channel) }}@if (! $l->active) · {{ __('no longer sold') }}@endif</div>
                        </td>
                        <td class="truncate-cell-sm" data-value="{{ $l->title }}">
                            @if ($l->url)<a href="{{ $l->url }}" target="_blank" rel="noopener noreferrer" title="{{ $l->title }}">{{ $l->title }}</a>@else<span title="{{ $l->title }}">{{ $l->title }}</span>@endif
                            <div class="muted text-xs mono">{{ implode(' · ', array_filter([$l->sku, $l->gtin, $l->units_per_pack ? trans_choice(':n unit|:n units', $l->units_per_pack, ['n' => $l->units_per_pack]) : null])) }}</div>
                        </td>
                        <td class="num" data-value="{{ $o?->regular_price }}">{{ $money($o?->regular_price) }}</td>
                        <td class="num" data-value="{{ $o?->promo_price }}">
                            {{ $money($o?->promo_price) }}
                            @if ($o?->promo_price !== null && ($o->promo_start || $o->promo_end))<div class="muted text-xs">{{ $o->promo_start ?? '…' }} – {{ $o->promo_end ?? '…' }}</div>@endif
                        </td>
                        <td data-value="{{ $o?->observed_at }}">{{ $o ? \Illuminate\Support\Carbon::parse($o->observed_at)->format('M j, Y') : '—' }}</td>
                        <td data-value="{{ $o?->last_seen_at }}">{{ $o ? \Illuminate\Support\Carbon::parse($o->last_seen_at)->format('M j, H:i') : '—' }}</td>
                        <td>
                            @forelse ($matchesByListing[$l->id] ?? [] as $m)
                                <div class="text-sm">
                                    <x-status-badge :tone="$statusTone[$m->match_status] ?? 'mute'" :icon="false">{{ $m->match_status === 'verified' ? __(\App\Http\Controllers\Tools\PriceMonitor\RetailerPriceController::EQUIVALENCE[$m->equivalence_type]) : __('To review') }}</x-status-badge>
                                    <a href="{{ route('tools.pricing-intelligence.timeline', ['product' => $m->product_id]) }}" class="mono">{{ $m->asin }}</a>
                                </div>
                            @empty
                                <span class="muted text-sm">{{ __('None') }}</span>
                            @endforelse
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
