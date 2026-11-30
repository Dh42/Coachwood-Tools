{{--
    CRaP watchlist (PpmService::getCrapWatchlist): every product with at
    least one risk signal, most signals first. open_price_event and
    heavy_for_price are new here (spec 12.5) and put a product on the list
    like the others. The signal tiles filter the table
    (resources/js/tools/ppm-monitor.js).
--}}
@php
    use Illuminate\Support\Carbon;

    $overlapRows = array_filter($watchRows, fn ($r) => $r['below_cost_and_cost_increase_overlap']);
    $heavyThreshold = (float) $watchlistParams->heavy_grams_per_dollar;
    $grams = fn (?float $v) => $v === null ? '—' : number_format($v, $v < 10 ? 1 : 0);
    $flagLabels = [
        'low_net_ppm' => __('Net PPM in the warning or critical band'),
        'unsupported_negative' => __('Only profitable to Amazon because we fund it'),
        'declining_trend' => __('Net PPM down 20% or more over the window'),
        'below_cost' => __('Selling below cost now'),
        'cost_increase_in_flight' => __('Cost increase in flight'),
        'zero_algorithmic_pos' => __('No algorithmic POs this window'),
        'open_price_event' => __('Amazon.ca price drop still open'),
        'heavy_for_price' => __('Heavy for its price'),
    ];
    $flagHints = [
        'low_net_ppm' => __('Net PPM is at or below the warning threshold on the Parameters tab.'),
        'unsupported_negative' => __('Unsupported PPM (our funding taken out) is below zero.'),
        'declining_trend' => __('Net PPM fell by 20% or more against the previous window.'),
        'below_cost' => __('Pricing Intelligence\'s latest scan found Amazon selling it below cost.'),
        'cost_increase_in_flight' => __('A cost increase is logged and active for this product.'),
        'zero_algorithmic_pos' => __('Amazon\'s ordering algorithm placed no POs for it in these weeks.'),
        'open_price_event' => __('Amazon.ca dropped the price in every province and the drop has not ended.'),
        'heavy_for_price' => __('Ship weight per dollar of Amazon\'s price is :n g or more: costly for Amazon to ship for what it sells for.', ['n' => $grams($heavyThreshold)]),
    ];
    $flagTones = [
        'low_net_ppm' => 'warn', 'unsupported_negative' => 'bad', 'declining_trend' => 'warn', 'below_cost' => 'bad',
        'cost_increase_in_flight' => 'info', 'zero_algorithmic_pos' => 'mute', 'open_price_event' => 'near', 'heavy_for_price' => 'gap',
    ];
    $flagCounts = array_fill_keys(array_keys($flagLabels), 0);
    foreach ($watchRows as $r) {
        foreach ($r['flags'] as $f) {
            $flagCounts[$f] = ($flagCounts[$f] ?? 0) + 1;
        }
    }
    $pct = fn (?float $v, int $d = 1) => $v === null ? '—' : number_format($v * 100, $d).'%';
    $money = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 2);
@endphp

<x-card id="ppm-watchlist-legend" :title="__('How to read this')">
    <p class="muted text-sm">{{ __('Ranked by how many risk signals fire at once, not by any single figure. A product that is below cost with a cost increase in flight is the most concentrated risk: Amazon may flag it unprofitable and stop ordering outright, a step change rather than a trim.') }}</p>
    <dl class="scope-list scope-list-flush">
        <dt>{{ $flagLabels['open_price_event'] }}</dt>
        <dd>{{ __('Pricing Intelligence has an Amazon.ca price drop across all provinces that has not ended. A lower price squeezes Amazon\'s margin until it recovers. The row shows the old and new price, how deep the drop is and when it started.') }}</dd>
        <dt>{{ $flagLabels['heavy_for_price'] }}</dt>
        <dd>{{ __('The product\'s ship weight (from Catalog Reconciliation\'s unit specs) per dollar of Amazon\'s average selling price is :n g or more. Heavy ready-to-drink cases cost Amazon more to ship than stick packs at the same price. The threshold is set on the Parameters tab.', ['n' => $grams($heavyThreshold)]) }}</dd>
    </dl>
</x-card>

@if (count($overlapRows))
    <x-notice tone="bad" :title="trans_choice('Below cost with a cost increase in flight: :count product.|Below cost with a cost increase in flight: :count products.', count($overlapRows), ['count' => count($overlapRows)])">
        {{ __('Already selling below our cost, with a cost increase on the way. Listed first, with a red stripe.') }}
    </x-notice>
@endif

<x-card id="ppm-watchlist-table" :title="__('Products with a risk signal')">
    @if (empty($watchRows))
        <x-empty-state :title="__('No product has a risk signal')" icon="check">
            {{ __('No product currently flags any CRaP risk signal in this window.') }}
        </x-empty-state>
    @else
        <div class="pm-tally" id="ppm-watchlist-tallies" role="group" aria-label="{{ __('Show products by signal') }}">
            <button type="button" class="pm-tally-tile" data-flag-filter="all" aria-pressed="true">
                <span class="stat-value">{{ number_format(count($watchRows)) }}</span>
                <span class="label">{{ __('All flagged') }}</span>
            </button>
            @foreach ($flagLabels as $flag => $label)
                @if ($flagCounts[$flag] > 0)
                    <button type="button" class="pm-tally-tile tone-{{ $flagTones[$flag] }}" data-flag-filter="{{ $flag }}" aria-pressed="false" title="{{ $flagHints[$flag] }}">
                        <span class="stat-value">{{ number_format($flagCounts[$flag]) }}</span>
                        <span class="label">{{ $label }}</span>
                    </button>
                @endif
            @endforeach
        </div>

        <x-data-table caption="CRaP watchlist" csv="ppm-crap-watchlist.csv" copy="asin" :filter="false" class="pm-table" id="ppm-watchlist-data-table">
            <x-slot:tools>
                <label class="sr-only" for="ppm-watchlist-search">{{ __('Filter rows') }}</label>
                <input id="ppm-watchlist-search" class="input" type="search" placeholder="{{ __('Filter rows') }}">
                <span class="label" data-rows-status aria-live="polite"></span>
            </x-slot:tools>
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('SKU / ASIN') }}</x-th>
                    <x-th sort>{{ __('Title') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Net PPM') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Unsupported') }}</x-th>
                    <x-th sort type="number" class="num" title="{{ __('Change in net PPM against the previous window') }}">{{ __('Trend') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Algo PO units') }}</x-th>
                    <x-th sort type="number" class="num" title="{{ __('Grams of ship weight per dollar of Amazon\'s average selling price') }}">{{ __('g per $') }}</x-th>
                    <x-th sort type="number">{{ __('Signals') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($watchRows as $r)
                    @php $event = $r['price_event']; @endphp
                    <tr @class(['pm-row' => $r['below_cost_and_cost_increase_overlap']])
                        @if ($r['below_cost_and_cost_increase_overlap']) style="--tone: var(--bad)" @endif
                        data-flags="{{ implode(' ', $r['flags']) }}">
                        <td data-value="{{ $r['asin'] }}">
                            {{ $r['sku'] ?? $r['asin'] }}
                            <div class="muted text-xs mono">{{ $r['asin'] }}</div>
                        </td>
                        <td class="truncate-cell-sm text-sm" title="{{ $r['title'] }}">{{ $r['title'] ?? '—' }}</td>
                        <td @class(['num', 'tone-text-bad' => $r['net_ppm'] !== null && $r['net_ppm'] < 0]) data-value="{{ $r['net_ppm'] ?? '' }}">{{ $pct($r['net_ppm']) }}</td>
                        <td @class(['num', 'tone-text-bad' => $r['unsupported_ppm'] !== null && $r['unsupported_ppm'] < 0]) data-value="{{ $r['unsupported_ppm'] ?? '' }}">{{ $pct($r['unsupported_ppm']) }}</td>
                        <td class="num" data-value="{{ $r['decline_rate_pct'] ?? '' }}">{{ $r['decline_rate_pct'] !== null ? number_format($r['decline_rate_pct'], 1).'%' : '—' }}</td>
                        <td class="num">{{ number_format($r['algorithmic_po_units']) }}</td>
                        <td class="num" data-value="{{ $r['grams_per_dollar'] ?? '' }}">
                            {{ $grams($r['grams_per_dollar']) }}
                            @if ($r['ship_weight_g'] !== null)<div class="muted text-xs">{{ __(':g g ship weight', ['g' => number_format($r['ship_weight_g'])]) }}</div>@endif
                        </td>
                        <td class="whitespace-normal ppm-signals" style="min-width: 15rem" data-value="{{ count($r['flags']) }}">
                            <div class="flex flex-wrap gap-1">
                                @if ($r['below_cost_and_cost_increase_overlap'])
                                    <x-status-badge tone="bad">{{ __('Below cost with a cost increase in flight') }}</x-status-badge>
                                @endif
                                @foreach ($r['flags'] as $f)
                                    <x-status-badge :tone="$flagTones[$f] ?? 'mute'" :icon="false" title="{{ $flagHints[$f] ?? '' }}">{{ $flagLabels[$f] ?? $f }}</x-status-badge>
                                @endforeach
                            </div>
                            @if ($r['cost_change'])
                                <div class="muted text-xs mt-1">{{ __('Cost :old → :new from :date', ['old' => $money($r['cost_change']['old_cost']), 'new' => $money($r['cost_change']['new_cost']), 'date' => $r['cost_change']['effective_date'] ? Carbon::parse($r['cost_change']['effective_date'])->format('M j, Y') : '—']) }}</div>
                            @endif
                            @if ($event)
                                <div class="muted text-xs mt-1">
                                    {{ __('Price drop :old → :new (:depth) since :date; now :current', [
                                        'old' => $money($event->old_price),
                                        'new' => $money($event->new_price),
                                        'depth' => ((float) $event->depth_pct > 0 ? '−' : '').number_format((float) $event->depth_pct, 1).'%',
                                        'date' => $event->first_new_observed_at ? Carbon::parse($event->first_new_observed_at)->format('M j') : '—',
                                        'current' => $money($event->current_price),
                                    ]) }}
                                </div>
                            @endif
                            @if (in_array('heavy_for_price', $r['flags'], true))
                                <div class="muted text-xs mt-1">{{ __(':gpd g per $ of Amazon\'s price (flagged at :n)', ['gpd' => $grams($r['grams_per_dollar']), 'n' => $grams($heavyThreshold)]) }}</div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
