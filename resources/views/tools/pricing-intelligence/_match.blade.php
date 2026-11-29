{{-- What a price event may have matched (Phase 2 step 7, App\Pricing\Events\Attribution). "Consistent with", never "caused by". --}}
@php
    $candidates = collect(json_decode((string) ($event->candidates_json ?? '[]'), true) ?: [])->filter(fn ($c) => ($c['strength'] ?? null) !== null);
    $tones = ['strong' => 'good', 'moderate' => 'info', 'weak' => 'mute'];
@endphp
@forelse ($candidates as $c)
    <div class="text-sm">
        <x-status-badge :tone="$tones[$c['strength']] ?? 'mute'" :icon="false">{{ ucfirst($c['strength']) }}</x-status-badge>
        @if ($c['type'] === 'promotion')
            {{ implode(', ', array_filter([$c['evidence']['deal_badge'] ?? null, $c['evidence']['coupon'] ?? null, $c['evidence']['promotion'] ?? null])) }} {{ __('on Amazon\'s page') }}
        @elseif ($c['type'] === 'other_seller')
            {{ __('another seller') }} <span class="mono">{{ $c['evidence']['seller_id'] ?? $c['evidence']['seller'] ?? '' }}</span> {{ __('at') }} ${{ number_format((float) ($c['evidence']['price'] ?? 0), 2) }}
            <span class="muted">({{ $c['timing'] === 'before' ? __('seen before') : __('seen around the change') }}, {{ $c['age_hours'] }}h)</span>
        @endif
    </div>
@empty
    <span class="muted text-sm">{{ __('Nothing found') }}</span>
@endforelse
