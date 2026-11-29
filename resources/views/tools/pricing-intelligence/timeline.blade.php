{{-- Pricing Intelligence: one product's Amazon.ca price over time, with its price events (Phase 2 plan, steps 4 and 5). Read-only. --}}
@php
    $money = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 2);
    $when = fn ($v) => $v === null ? '—' : \Illuminate\Support\Carbon::parse($v)->format('M j, Y H:i');
    $tourSteps = [
        ['element' => '#pt-chart-card', 'intro' => __('Amazon.ca\'s own price for this product, one line per province, one point per day. Shaded spans are price events across all provinces.')],
        ['element' => '#pt-events', 'intro' => __('Every price event for this product, in all provinces and in each one, with what may explain it.')],
        ['element' => '#pt-sellers', 'intro' => __('Every offer on the listing from Amazon\'s offers API, by seller ID: who sells it, at what price, and who has the buy box.')],
    ];
@endphp
<x-layouts.app :title="$product->title" heading="Price timeline" breadcrumb="Amazon · Pricing Intelligence">
    <x-slot:subtitle>
        <a href="https://www.amazon.ca/dp/{{ $product->asin }}" target="_blank" rel="noopener">{{ $product->title }}</a>
        <span class="mono muted">· {{ $product->asin }}{{ $product->sku ? ' · '.$product->sku : '' }}</span>
    </x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="pt-tour-btn" :steps="$tourSteps" />
        <a class="btn btn-sm" href="{{ route('tools.pricing-intelligence.events.index') }}">{{ __('Price events') }}</a>
        <a class="btn btn-sm" href="{{ route('tools.pricing-intelligence.index') }}">{{ __('Dashboard') }}</a>
    </x-slot:actions>

    <x-card id="pt-chart-card" :title="__('Amazon.ca price')">
        <x-slot:actions>
            <nav class="segmented segmented-inline" aria-label="{{ __('Range') }}">
                @foreach ($ranges as $key => $label)
                    <a href="{{ route('tools.pricing-intelligence.timeline', ['product' => $product->id, 'range' => $key]) }}" @if ($key === $range) aria-current="true" @endif>{{ __($label) }}</a>
                @endforeach
            </nav>
        </x-slot:actions>
        @if ($days->isEmpty())
            <x-empty-state :title="__('No Amazon.ca prices in this range')" icon="tag">
                @if ($lastSeen)
                    {{ __('The latest check (:when) found :status.', ['when' => $when($lastSeen->observed_at), 'status' => $lastSeen->price !== null ? __('another seller at :price', ['price' => $money($lastSeen->price)]) : str_replace('_', ' ', $lastSeen->status)]) }}
                @else
                    {{ __('This product has not been checked yet.') }}
                @endif
            </x-empty-state>
        @else
            <div class="chart-box chart-box-lg"><canvas id="pt-chart" role="img" aria-label="{{ __('Amazon.ca price per province per day, with price events shaded') }}"></canvas></div>
        @endif
    </x-card>

    <x-card id="pt-events" class="mt-4" :title="__('Price events')">
        @if ($events->isEmpty())
            <p class="muted text-sm">{{ __('No price events in this range.') }}</p>
        @else
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Where') }}</th>
                            <th scope="col">{{ __('Last at old price') }}</th>
                            <th scope="col">{{ __('First at new price') }}</th>
                            <th scope="col" class="num">{{ __('Old') }}</th>
                            <th scope="col" class="num">{{ __('Lowest') }}</th>
                            <th scope="col" class="num">{{ __('Depth') }}</th>
                            <th scope="col" class="num">{{ __('vs median') }}</th>
                            <th scope="col">{{ __('Status') }}</th>
                            <th scope="col">{{ __('Consistent with') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($events as $e)
                            <tr>
                                <td>{{ $e->province_scope === 'ALL' ? __('All provinces') : $e->province_scope }}</td>
                                <td class="muted">{{ $when($e->last_old_observed_at) }}</td>
                                <td>{{ $when($e->first_new_observed_at) }}</td>
                                <td class="num">{{ $money($e->old_price) }}</td>
                                <td class="num">{{ $money($e->new_price) }}</td>
                                <td class="num">{{ (float) $e->depth_pct > 0 ? '−' : '' }}{{ number_format((float) $e->depth_pct, 1) }}%</td>
                                <td class="num">−{{ number_format((float) $e->vs_30d_median_pct, 1) }}%</td>
                                <td>
                                    @if ($e->status === 'open')
                                        <x-status-badge tone="bad">{{ __('Open') }}</x-status-badge>
                                    @else
                                        <x-status-badge tone="mute" :icon="false">{{ $e->close_reason === 'max_age' ? __('Closed (60 days)') : __('Back :date', ['date' => \Illuminate\Support\Carbon::parse($e->ended_at)->format('M j')]) }}</x-status-badge>
                                    @endif
                                    @if ($e->alert)<x-status-badge tone="warn">{{ __('Alert') }}</x-status-badge>@endif
                                </td>
                                <td class="pe-match" data-value="{{ $e->classification ?? 'unknown' }}">@include('tools.pricing-intelligence._match', ['event' => $e])</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>

    <x-card id="pt-sellers" class="mt-4" :title="__('Sellers on this listing')">
        @if ($latestOffersAt === null)
            <p class="muted text-sm">{{ __('No offers collected yet. They come from Amazon\'s offers API: the top products daily, the rest twice a week (pricing:offers-scan).') }}</p>
        @else
            <p class="muted text-sm">{{ __('Latest check :when. Sellers are shown by their Amazon seller ID.', ['when' => $when($latestOffersAt)]) }}</p>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Seller ID') }}</th>
                            <th scope="col" class="num">{{ __('Price') }}</th>
                            <th scope="col" class="num">{{ __('Shipping') }}</th>
                            <th scope="col">{{ __('Fulfilment') }}</th>
                            <th scope="col">{{ __('Buy box') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($latestOffers as $offer)
                            <tr>
                                <td class="mono">{{ $offer->is_amazon ? 'Amazon.ca' : $offer->seller_id }}</td>
                                <td class="num">{{ $money($offer->price) }}</td>
                                <td class="num">{{ $money($offer->shipping) }}</td>
                                <td>{{ $offer->fulfilment }}</td>
                                <td>@if ($offer->is_buy_box_winner)<x-status-badge tone="good">{{ __('Winner') }}</x-status-badge>@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="muted">{{ __('No buyable offers at the latest check.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($sellers->count() > 0)
                <h3 class="section-title mt-4">{{ __('Every seller in this range') }}</h3>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Seller ID') }}</th>
                                <th scope="col" class="num">{{ __('Times seen') }}</th>
                                <th scope="col" class="num">{{ __('Lowest price') }}</th>
                                <th scope="col" class="num">{{ __('Buy box wins') }}</th>
                                <th scope="col">{{ __('Last seen') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sellers as $seller)
                                <tr>
                                    <td class="mono">{{ $seller->is_amazon ? 'Amazon.ca' : $seller->seller_id }}</td>
                                    <td class="num">{{ $seller->times_seen }}</td>
                                    <td class="num">{{ $money($seller->lowest) }}</td>
                                    <td class="num">{{ (int) $seller->buy_box_wins }}</td>
                                    <td class="muted">{{ $when($seller->last_seen) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
    </x-card>

    @if ($days->isNotEmpty())
        <script type="application/json" id="pt-data">@json(['days' => $days, 'series' => $series, 'bands' => $bands])</script>
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const { days, series, bands } = JSON.parse(document.getElementById('pt-data').textContent);
                // Shades each price event's span behind the lines.
                const shade = {
                    id: 'eventBands',
                    beforeDatasetsDraw(chart) {
                        const { ctx, chartArea, scales: { x } } = chart;
                        const tone = getComputedStyle(document.documentElement).getPropertyValue('--bad').trim();
                        ctx.save();
                        ctx.fillStyle = tone;
                        ctx.globalAlpha = 0.12;
                        bands.forEach((band) => {
                            const from = days.findIndex((d) => d >= band.from);
                            let to = days.findLastIndex((d) => d <= band.to);
                            if (from < 0 || to < from) return;
                            const left = x.getPixelForValue(from) - (from > 0 ? (x.getPixelForValue(from) - x.getPixelForValue(from - 1)) / 2 : 0);
                            const right = x.getPixelForValue(to);
                            ctx.fillRect(left, chartArea.top, Math.max(right - left, 2), chartArea.bottom - chartArea.top);
                        });
                        ctx.restore();
                    },
                };
                window.themedChart(document.getElementById('pt-chart'), {
                    type: 'line',
                    data: {
                        labels: days,
                        datasets: Object.entries(series).sort(([a], [b]) => a.localeCompare(b)).map(([province, byDay]) => ({
                            label: province,
                            data: days.map((d) => byDay[d] ?? null),
                            spanGaps: true,
                            stepped: true,
                            borderWidth: 2,
                            pointRadius: 0,
                            pointHoverRadius: 4,
                        })),
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: { mode: 'index', intersect: false },
                        scales: { x: { grid: { display: false }, ticks: { maxTicksLimit: 10, maxRotation: 0 } }, y: { ticks: { callback: (v) => '$' + v } } },
                    },
                    plugins: [shade],
                });
            });
        </script>
    @endif
</x-layouts.app>
