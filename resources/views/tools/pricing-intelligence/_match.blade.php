{{-- What a price event may have matched (App\Pricing\Events\Attribution). "Consistent with", never "caused by". --}}
@php
    $candidates = collect(json_decode((string) ($event->candidates_json ?? '[]'), true) ?: [])->filter(fn ($c) => ($c['strength'] ?? null) !== null);
    $tones = ['strong' => 'good', 'moderate' => 'info', 'weak' => 'mute'];
    $timing = fn ($c) => match ($c['timing'] ?? null) { 'before' => __('seen before'), 'overlapping' => __('seen around the change'), default => null };
@endphp
@forelse ($candidates as $c)
    <div class="text-sm">
        <x-status-badge :tone="$tones[$c['strength']] ?? 'mute'" :icon="false">{{ ucfirst($c['strength']) }}</x-status-badge>
        @if ($c['type'] === 'promotion')
            {{ implode(', ', array_filter([$c['evidence']['deal_badge'] ?? null, $c['evidence']['coupon'] ?? null, $c['evidence']['promotion'] ?? null])) }} {{ __('on Amazon\'s page') }}
        @elseif ($c['type'] === 'funded_promotion')
            {{ $c['evidence']['name'] ?? __('A promotion') }}
            <span class="muted">({{ __('from Amazon\'s :source', ['source' => $c['evidence']['source'] ?? '']) }}@isset($c['evidence']['discount']), {{ $c['evidence']['discount'] }}@endisset, {{ $c['evidence']['from'] ?? '' }}@isset($c['evidence']['to']) – {{ $c['evidence']['to'] }}@endisset)</span>
        @elseif ($c['type'] === 'other_seller')
            {{ __('another seller') }} <span class="mono">{{ $c['evidence']['seller_id'] ?? $c['evidence']['seller'] ?? '' }}</span> {{ __('at') }} ${{ number_format((float) ($c['evidence']['price'] ?? 0), 2) }}
            <span class="muted">({{ $timing($c) }}, {{ $c['age_hours'] }}h)</span>
        @elseif ($c['type'] === 'retailer_price' || $c['type'] === 'retailer_pack')
            @if (! empty($c['evidence']['url']))<a href="{{ $c['evidence']['url'] }}" target="_blank" rel="noopener noreferrer">{{ $c['evidence']['retailer'] ?? __('A retailer') }}</a>@else{{ $c['evidence']['retailer'] ?? __('A retailer') }}@endif
            {{ __('at') }} ${{ number_format((float) ($c['evidence']['price'] ?? 0), 2) }}
            @if ($c['type'] === 'retailer_pack')
                <span class="muted">({{ __('$:p per Amazon pack, pack ratio :r', ['p' => number_format((float) ($c['evidence']['per_amazon_pack'] ?? 0), 2), 'r' => $c['evidence']['pack_ratio'] ?? '?']) }})</span>
            @endif
            <span class="muted">({{ $timing($c) }}{{ empty($c['changed']) ? ', '.__('no change seen') : '' }}, {{ $c['age_hours'] }}h)</span>
        @elseif ($c['type'] === 'aged_inventory')
            {{ __('aged stock at Amazon') }}
            <span class="muted">({{ __(':s% of :n on hand over 90 days, :d', ['s' => $c['evidence']['aged_share_pct'] ?? '?', 'n' => number_format((int) ($c['evidence']['sellable_on_hand_units'] ?? 0)), 'd' => $c['evidence']['date'] ?? '']) }})</span>
        @endif
    </div>
@empty
    <span class="muted text-sm">{{ __('Nothing found') }}</span>
@endforelse
