{{--
    One card per active product (spec 11.5), ported from the old VC Birdseye:
    every number comes from the tool that owns it. Tiles filter by flag; a
    card with an open incident links to it.
--}}
@php
    use App\Support\CardFormatter as F;
    use Illuminate\Support\Carbon;

    $tiles = [
        'all' => [__('All products'), count($cards), null],
        'at_risk' => [__('At risk (stock)'), $flagCounts['at_risk'], 'text-bad'],
        'below_cogs' => [__('Below COGS'), $flagCounts['below_cogs'], 'text-bad'],
        'negative_sentiment' => [__('Negative sentiment'), $flagCounts['negative_sentiment'], 'text-warn'],
        'overstock' => [__('Overstock suppressed'), $flagCounts['overstock'], null],
        'not_audited' => [__('Never audited'), $flagCounts['not_audited'], null],
        'poor_cdq_score' => [__('Poor CDQ score'), $flagCounts['poor_cdq_score'], 'text-bad'],
    ];
    $row = fn ($label, $value, $class = '') => '<div class="flex justify-between gap-2 text-sm"><span>'.e($label).'</span><span class="num '.$class.'">'.$value.'</span></div>';
    $month = fn ($m) => Carbon::parse($m.'-01')->format('M Y');
@endphp

<div class="flex flex-wrap gap-2" id="cc-tiles" role="group" aria-label="{{ __('Filter by flag') }}">
    @foreach ($tiles as $key => [$label, $value, $class])
        <button type="button" class="btn btn-sm cc-tile" data-filter="{{ $key }}" aria-pressed="{{ $key === 'all' ? 'true' : 'false' }}">
            <span class="font-bold {{ $class }}">{{ $value }}</span> {{ $label }}
        </button>
    @endforeach
</div>
<div class="field max-w-sm">
    <label class="sr-only" for="cc-search">{{ __('Search') }}</label>
    <input type="search" id="cc-search" class="input" placeholder="{{ __('Search by title, SKU or ASIN') }}">
</div>

<div id="cc-cards" class="flex flex-col gap-3">
    @forelse ($cards as $c)
        @php
            $p = $c['product']; $sr = $c['stock_risk']; $price = $c['price']; $sent = $c['sentiment']; $fc = $c['forecasts'];
            $rp = $c['realized_price']; $traffic = $c['traffic']; $la = $c['listing_audit']; $rep = $c['replenishment']; $cdq = $c['cdq'];
            $belowCogs = in_array('below_cogs', $c['flags'], true);
            $risk = match ($sr?->risk_status) {
                'at_risk' => ['bad', __('At risk')], 'ok' => ['good', __('OK')],
                'no_sales_data' => ['mute', __('No sales data')], 'no_inventory_data' => ['mute', __('No inventory data')], default => null,
            };
            $incidents = $incidentsByAsin[$p->asin] ?? collect();
        @endphp
        <article @class(['card cc-card', 'card-tone-bad' => $c['flags'] !== []]) data-flags="{{ implode(' ', $c['flags']) }}" data-search="{{ strtolower($p->title.' '.$p->sku.' '.$p->asin) }}">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <div>
                    <h3 class="font-semibold m-0">{{ $p->title }}</h3>
                    <span class="muted text-xs">{{ __('ASIN :a · SKU :s', ['a' => $p->asin, 's' => $p->sku]) }}</span>
                </div>
                <div class="flex flex-wrap gap-2">
                    @foreach ($incidents as $inc)
                        <a href="{{ route('tools.control-centre.show', $inc->id) }}"><x-status-badge tone="bad">{{ $labels[$inc->primary_type] ?? $inc->primary_type }}</x-status-badge></a>
                    @endforeach
                    @if ($risk)<x-status-badge :tone="$risk[0]">{{ $risk[1] }}</x-status-badge>@endif
                </div>
            </div>

            <div class="mt-3 cc-sections">
                <section class="cc-section">
                    <h4 class="label">{{ __('Stock and price') }}</h4>
                    {!! $row(__('On hand'), $sr ? number_format($sr->current_inventory_units) : '—') !!}
                    {!! $row(__('Days of stock'), $sr && $sr->simple_days_of_stock !== null ? number_format($sr->simple_days_of_stock, 1) : '—') !!}
                    {!! $row(__('Amazon.ca price'), $price ? F::money($price['avg_price'], 2) : '—') !!}
                    @if ($price && $price['has_spread'])<div class="text-right muted text-xs">({{ F::money($price['min_price'], 2) }}–{{ F::money($price['max_price'], 2) }})</div>@endif
                    {!! $row(__('Open PO units'), number_format($c['open_po_units'])) !!}
                </section>

                <section class="cc-section">
                    <h4 class="label">{{ __('Last 3 POs') }} @if ($c['last_po_dates'] !== [])<span class="faint">{{ __('ordered → confirmed') }}</span>@endif</h4>
                    @forelse ($c['last_po_dates'] as $po)
                        <div class="flex justify-between gap-2 text-sm">
                            <span>{{ $po['order_date']->format('M j, Y') }}</span>
                            <span class="num">{{ number_format($po['units']) }} <span class="faint">→</span>
                                @if ($po['any_confirmed']){{ number_format($po['confirmed_units']) }}@else<span class="faint" title="{{ __('Not yet confirmed by Amazon') }}">—</span>@endif
                            </span>
                        </div>
                    @empty
                        <p class="muted text-sm m-0">{{ __('No PO history.') }}</p>
                    @endforelse
                </section>

                <section class="cc-section">
                    <h4 class="label">{{ __('Revenue and realized price') }}</h4>
                    {!! $row(__('Last 30d revenue'), F::money($c['revenue_30d'])) !!}
                    {!! $row(__('Net realized/unit'), $rp && $rp['net_per_unit'] !== null ? F::money((float) $rp['net_per_unit'], 2) : '—', $belowCogs ? 'text-bad font-semibold' : '') !!}
                    @if ($rp)<div class="text-right">{!! F::changeIndicator($rp['net_per_unit_change_pct'] ?? null) !!}</div>@endif
                    {!! $row(__('COGS'), $p->cogs !== null ? F::money((float) $p->cogs, 2) : '—') !!}
                    {!! $row(__('Residual (13wk)'), $rp ? F::money((float) $rp['residual']) : '—') !!}
                    {!! $row(__('Revenue (13wk)'), $rp ? F::money((float) $rp['revenue']) : '—') !!}
                    @if ($rp)<div class="text-right">{!! F::changeIndicator($rp['revenue_change_pct'] ?? null) !!}</div>@endif
                </section>

                <section class="cc-section">
                    <h4 class="label">{{ __('Amazon engagement') }} <span class="faint">{{ __('30d') }}</span></h4>
                    {!! $row(__('Glance views'), $traffic ? number_format($traffic['glance_views']) : '—') !!}
                    {!! $row(__('Lost Buy Box'), $traffic ? F::pct($traffic['avg_lost_featured_offer_pct']) : '—') !!}
                    {!! $row(__('SoROOS'), $traffic ? F::pct($traffic['avg_sourceable_roos_pct']) : '—') !!}
                    {!! $row(__('Sell-through'), $traffic ? F::pct($traffic['avg_sell_through_rate_pct']) : '—') !!}
                </section>

                <section class="cc-section">
                    <h4 class="label">{{ __('Listing quality') }}</h4>
                    @if (! $la)
                        <p class="muted text-sm m-0">{{ __('Never audited.') }}</p>
                    @else
                        {!! $row(__('A+ content'), $la->aplus_status ? e(ucfirst($la->aplus_status)) : '—') !!}
                        {!! $row(__('Images'), e($la->image_count ?? '—')) !!}
                        {!! $row(__('Bullet points'), (int) $la->bullet_point_count.'/5') !!}
                    @endif
                </section>

                <section class="cc-section">
                    <h4 class="label">{{ __('CDQ score') }}</h4>
                    @if (! $cdq)
                        <p class="muted text-sm m-0">{{ __('Not scored yet.') }}</p>
                    @else
                        <div class="flex justify-between gap-2 text-sm"><span>{{ __('Grade') }}</span>
                            <x-status-badge :tone="match ($cdq['grade']) { 'A', 'B' => 'good', 'C' => 'warn', 'D' => 'bad', default => 'mute' }" :icon="false">{{ $cdq['grade'] }}</x-status-badge></div>
                        {!! $row(__('Score'), $cdq['total_score'] !== null ? number_format($cdq['total_score'], 1) : '—') !!}
                        <div class="text-right text-sm"><a href="{{ route('tools.cdq-report.show', $p->asin) }}">{{ __('Details →') }}</a></div>
                    @endif
                </section>

                <section class="cc-section">
                    <h4 class="label">{{ __('Subscribe & Save') }}</h4>
                    @if (! $rep)
                        <p class="muted text-sm m-0">{{ __('No Subscribe & Save data yet.') }}</p>
                    @else
                        {!! $row(__('Active subscriptions'), $rep['active_subscriptions'] !== null ? number_format($rep['active_subscriptions']) : '—') !!}
                        @if ($rep['active_subscriptions_change_pct'] !== null)<div class="text-right">{!! F::changeIndicator($rep['active_subscriptions_change_pct']) !!}</div>@endif
                        {!! $row(__('S&S revenue (30d)'), F::money((float) $rep['total_subscriptions_revenue_30d'])) !!}
                        {!! $row(__('S&S penetration'), F::pct($rep['revenue_penetration_pct'])) !!}
                        {!! $row(__('Lost to OOS (30d)'), F::money((float) $rep['lost_revenue_due_to_oos_30d'])) !!}
                    @endif
                </section>

                <section class="cc-section">
                    <h4 class="label">{{ __('Sales by province') }} <span class="faint">{{ __('13wk') }}</span></h4>
                    @forelse ($c['province_sales'] as $ps)
                        <div class="flex justify-between gap-2 text-sm"><span>{{ $ps['province_code'] }}</span><span><span class="num">{{ number_format($ps['units']) }}</span> {!! F::changeIndicatorCompact($ps['change_pct']) !!}</span></div>
                    @empty
                        <p class="muted text-sm m-0">{{ __('No geo sales data.') }}</p>
                    @endforelse
                </section>

                <section class="cc-section">
                    <h4 class="label">{{ __('Sentiment') }}</h4>
                    @if (! $sent)
                        <p class="muted text-sm m-0">{{ __('No US review-topic data (CA-only listing, or not enough US reviews yet).') }}</p>
                    @else
                        @foreach (['top_positive_topic' => [__('Top positive:'), ''], 'top_negative_topic' => [__('Top negative:'), 'text-bad']] as $k => [$heading, $cls])
                            @if ($sent[$k])
                                <div class="text-sm"><strong class="{{ $cls }}">{{ $heading }}</strong> {{ $sent[$k]['topic'] }} ({{ F::pct($sent[$k]['occurrence_percentage']) }})</div>
                                @foreach ($sent[$k]['snippets'] as $snippet)<div class="muted text-xs italic border-l pl-2 my-1">"{{ $snippet }}"</div>@endforeach
                            @endif
                        @endforeach
                        @if (! $sent['top_positive_topic'] && ! $sent['top_negative_topic'])<p class="muted text-sm m-0">{{ __('No topics met Amazon\'s threshold this snapshot.') }}</p>@endif
                    @endif
                </section>

                <section class="cc-section">
                    <h4 class="label">{{ __('PO forecast') }} <span class="faint">{{ __('our engine') }}</span></h4>
                    @forelse ($fc['po_forecast']['monthly'] ?? [] as $m => $units)
                        {!! $row($month($m), number_format((int) $units)) !!}
                    @empty
                        <p class="muted text-sm m-0">{{ __('No forecast data.') }}</p>
                    @endforelse
                    @if ($fc['po_forecast']['is_overstock_suppressed'] ?? false)<p class="muted text-xs m-0">{{ __('Overstock-suppressed.') }}</p>@endif
                </section>

                <section class="cc-section">
                    <h4 class="label">{{ __('Amazon\'s forecast') }}</h4>
                    @forelse ($fc['marketplace_forecast']['monthly'] ?? [] as $m => $units)
                        {!! $row($month($m), number_format((int) round($units))) !!}
                    @empty
                        <p class="muted text-sm m-0">{{ __('No Amazon forecast data.') }}</p>
                    @endforelse
                </section>
            </div>

            <section class="cc-section cc-summary mt-2">
                <h4 class="label">{{ __('AI summary') }}</h4>
                @if ($c['ai_summary'])
                    <p class="text-sm m-0">{{ $c['ai_summary'] }}</p>
                @else
                    <p class="muted text-sm m-0">{{ __('No summary yet — generated nightly.') }}</p>
                @endif
            </section>

            <nav class="flex flex-wrap gap-3 mt-2 pt-2 border-t text-sm" aria-label="{{ __('Open in the tool that owns the figure') }}">
                <a href="{{ route('tools.stock-forecast.index') }}">{{ __('Stock →') }}</a>
                <a href="{{ route('tools.pricing-intelligence.index') }}">{{ __('Pricing →') }}</a>
                <a href="{{ route('tools.net-realized-price.index') }}">{{ __('Realized price →') }}</a>
                <a href="{{ route('tools.us-product-reviews.index', ['asin' => $p->asin]) }}">{{ __('Reviews →') }}</a>
                <a href="{{ route('tools.geo-sales.index') }}">{{ __('Geo sales →') }}</a>
                <a href="{{ route('tools.po-forecasting.index') }}">{{ __('PO forecast →') }}</a>
                <a href="{{ route('tools.marketplace-forecast.index') }}">{{ __('Marketplace forecast →') }}</a>
                <a href="{{ route('tools.vc-listings.index') }}">{{ __('Listing →') }}</a>
            </nav>
        </article>
    @empty
        <x-empty-state :title="__('No active products yet.')" icon="inbox">{{ __('The cards gather every other tool\'s figures, so there\'s nothing to show until products exist.') }}</x-empty-state>
    @endforelse
</div>

<script>
    (function () {
        const tiles = document.querySelectorAll('.cc-tile');
        const cards = document.querySelectorAll('#cc-cards .cc-card');
        const search = document.getElementById('cc-search');
        let active = 'all';
        const apply = () => {
            const term = search.value.trim().toLowerCase();
            cards.forEach((card) => {
                const flags = (card.dataset.flags || '').split(' ');
                card.hidden = !((active === 'all' || flags.includes(active)) && (!term || card.dataset.search.includes(term)));
            });
        };
        tiles.forEach((tile) => tile.addEventListener('click', () => {
            tiles.forEach((t) => t.setAttribute('aria-pressed', 'false'));
            tile.setAttribute('aria-pressed', 'true');
            active = tile.dataset.filter;
            apply();
        }));
        search.addEventListener('input', apply);
    })();
</script>
