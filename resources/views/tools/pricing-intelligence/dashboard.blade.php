{{-- Pricing Intelligence dashboard: the Amazon.ca Price Monitor's page, ported onto the new design (Phase 2 plan, step 3). Read-only. --}}
@php
    use App\Services\PriceMonitor\Categorizer;

    $tiles = [
        ['key' => 'gap', 'label' => __('Regional gaps'), 'tone' => 'gap', 'value' => $tally['gap']],
        ['key' => 'belowcost', 'label' => __('Below cost (any)'), 'tone' => 'bad', 'value' => $tally['belowcost']],
        ['key' => 'nearcost', 'label' => __('Near cost (any)'), 'tone' => 'near', 'value' => $tally['nearcost']],
        ['key' => 'discounted', 'label' => __('10%+ off (any)'), 'tone' => 'warn', 'value' => $tally['discounted']],
        ['key' => 'slow', 'label' => __('Slow shipping (any)'), 'tone' => 'info', 'value' => $tally['slow']],
        ['key' => 'thirdparty', 'label' => __('Not sold by Amazon.ca'), 'tone' => 'good', 'value' => $tally['thirdParty']],
        ['key' => 'ok', 'label' => __('Acceptable range'), 'tone' => 'mute', 'value' => $tally['ok']],
        ['key' => 'none', 'label' => __('Fully unavailable'), 'tone' => 'mute', 'value' => $tally['none']],
        ['key' => 'blocked', 'label' => __('Bot-checked (any)'), 'tone' => 'mute', 'value' => $tally['blocked']],
    ];
    $tourSteps = [
        ['element' => '#pm-summary-line', 'intro' => __("This dashboard shows the day's Amazon.ca pricing and delivery estimates for every actively tracked ASIN, across every province checked. The colours named here match the stripe on the left of each row.")],
        ['element' => '#pm-run-notice', 'intro' => __('Which scan this page shows, and whether it finished. A paused or unfinished scan is said here: the table may be partial.')],
        ['element' => '#pm-tally-tiles', 'intro' => __("Each tile counts products in that category and is also a filter: click one to narrow the table to it. Regional gaps: missing or much slower delivery in some provinces. Below cost / Near cost: selling below, or within 10% of, cost. 10%+ off: discounted 10% or more off list. Slow shipping: delivery more than 3 days out. Not sold by Amazon.ca: another seller has the buy box. The last three aren't concerning on their own.")],
        ['element' => '#pm-status-toggle', 'intro' => __('Flagged shows only products in at least one concerning category; All shows every tracked product.')],
        ['element' => '#pm-export-buttons', 'intro' => __('Export the flagged or all rows as a CSV, or copy the ASINs of the rows showing now.')],
        ['element' => '#pm-date-nav', 'intro' => __('Step back through past scan days with the arrows, or pick a date.')],
        ['element' => '#pm-table', 'intro' => __('List and Cost are the product list\'s reference prices. Each province column is the live price, marked when below cost, discounted or near cost. "+Nd" means delivery more than 3 days out; "3P" means another seller, not Amazon.ca, has the buy box.')],
    ];
    $cellTone = fn (array $c) => match (true) {
        $c['status'] === 'belowcost' => 'bad',
        $c['status'] === 'discounted' => 'warn',
        Categorizer::isNearCost($c['over_cost_pct']) => 'near',
        default => null,
    };
    $rowTone = fn (array $f) => match (true) {
        $f['anyBelowCost'] => 'bad',
        $f['anyDiscounted'] => 'warn',
        $f['gap'] => 'gap',
        $f['anyNearCost'] => 'near',
        default => null,
    };
@endphp
<x-layouts.app title="Pricing Intelligence" breadcrumb="Amazon · Pricing">
    <x-slot:subtitle>
        <span id="pm-summary-line">{{ __('Vendor code Z3091 · :count ASINs · checked across :provinces provinces · orange at 10%+ off list, red below cost, rust near cost (0–10% margin), purple a regional gap.', ['count' => count($rows), 'provinces' => $provinces->count()]) }}</span>
    </x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="pm-tour-btn" :steps="$tourSteps" />
        <a class="btn btn-sm" href="{{ route('tools.pricing-intelligence.events.index') }}">{{ __('Price events') }}</a>
        <a class="btn btn-sm" href="{{ route('tools.pricing-intelligence.trends.index') }}">{{ __('Trends') }}</a>
        <a class="btn btn-sm" href="{{ route('tools.pricing-intelligence.retailers.index') }}">{{ __('Retailer prices') }}</a>
        <a class="btn btn-sm" href="{{ route('tools.pricing-intelligence.alert-settings.index') }}">{{ __('Alert settings') }}</a>
        @if (\App\Cutover\Cutover::hasMoved('products'))
            <a class="btn btn-sm" href="{{ route('tools.products.index') }}">{{ __('Manage products') }}</a>
        @else
            <a class="btn btn-sm" href="{{ config('pricing.old_products_url') }}" target="_blank" rel="noopener" title="{{ __('Products are edited in the old app until the products group moves') }}">{{ __('Manage products (old app)') }}</a>
        @endif
    </x-slot:actions>

    <div id="pm-run-notice" class="mb-4">
        @if (! $run)
            <x-notice tone="warn" :title="$isLatestView ? __('No scan yet') : __('No scan that day')">
                @if ($isLatestView)
                    {{ __('No scan has run yet. Once a scan runs, prices will appear here.') }}
                @else
                    {{ __('No scan data for :date.', ['date' => $viewDate]) }}
                @endif
            </x-notice>
        @elseif ($run->status === 'complete')
            <x-notice tone="info" :title="__('Scan of :date', ['date' => $run->run_date->toDateString()])">
                {{ __('All :total checks finished at :time.', ['total' => $run->total_items, 'time' => $run->completed_at?->format('M j, Y g:i A') ?? '—']) }}
                @if ($run->source === 'old_app') <span class="muted">{{ __('Scanned by the old app and copied here.') }}</span> @endif
            </x-notice>
        @elseif ($run->status === 'throttled')
            <x-notice tone="warn" :title="__('Scan paused')">
                {{ __('Amazon may be rate-limiting the scan (:note). :done of :total checked so far for :date; it resumes on the next scheduled run. The table is partial.', ['note' => $run->note ?? 'throttled', 'done' => $run->done_items, 'total' => $run->total_items, 'date' => $run->run_date->toDateString()]) }}
            </x-notice>
        @else
            <x-notice tone="warn" :title="__('Scan in progress')">
                {{ __('Scan in progress for :date: :done of :total checked so far. The table may be partial.', ['date' => $run->run_date->toDateString(), 'done' => $run->done_items, 'total' => $run->total_items]) }}
            </x-notice>
        @endif
    </div>

    <x-card>
        <div class="flex flex-wrap items-center gap-2 mb-4" id="pm-toolbar">
            <div id="pm-export-buttons" class="flex flex-wrap gap-2">
                <a class="btn btn-sm" @if ($flaggedCount === 0) aria-disabled="true" @endif
                   href="{{ route('tools.pricing-intelligence.export', ['export' => 'flagged'] + ($run ? ['date' => $viewDate] : [])) }}"><x-icon name="csv" size="sm" />{{ __('Export flagged') }}</a>
                <a class="btn btn-sm" @if (empty($rows)) aria-disabled="true" @endif
                   href="{{ route('tools.pricing-intelligence.export', ['export' => 'all'] + ($run ? ['date' => $viewDate] : [])) }}"><x-icon name="csv" size="sm" />{{ __('Export all') }}</a>
                <button type="button" class="btn btn-sm" id="pm-copy-asins" @disabled(empty($rows))><x-icon name="copy" size="sm" />{{ __('Copy ASINs') }}</button>
            </div>

            <nav id="pm-date-nav" class="flex items-center gap-2" aria-label="{{ __('Scan date') }}">
                <a class="btn btn-sm" @unless ($prevDate) aria-disabled="true" @endunless href="{{ $prevDate ? route('tools.pricing-intelligence.index', ['date' => $prevDate]) : '#' }}" aria-label="{{ __('Previous scan') }}">&larr;</a>
                <select class="select" aria-label="{{ __('Scan date') }}" onchange="window.location = this.value">
                    @foreach (array_reverse($availableDates) as $date)
                        <option value="{{ route('tools.pricing-intelligence.index', ['date' => $date]) }}" @selected($date === $viewDate)>
                            {{ \Illuminate\Support\Carbon::parse($date)->format('M j, Y') }}{{ $date === $viewDate && $isLatestView ? ' ('.__('latest').')' : '' }}
                        </option>
                    @endforeach
                </select>
                <a class="btn btn-sm" @unless ($nextDate) aria-disabled="true" @endunless href="{{ $nextDate ? route('tools.pricing-intelligence.index', ['date' => $nextDate]) : '#' }}" aria-label="{{ __('Next scan') }}">&rarr;</a>
            </nav>

            <div class="segmented segmented-inline ml-auto" role="group" id="pm-status-toggle" aria-label="{{ __('Rows') }}">
                <button type="button" data-filter="flagged" aria-pressed="true">{{ __('Flagged') }}</button>
                <button type="button" data-filter="all" aria-pressed="false">{{ __('All') }}</button>
            </div>
        </div>

        <div class="pm-tally mb-4" id="pm-tally-tiles">
            @foreach ($tiles as $tile)
                <button type="button" class="pm-tally-tile tone-{{ $tile['tone'] }}" data-tally-filter="{{ $tile['key'] }}" aria-pressed="false">
                    <span class="stat-value">{{ $tile['value'] }}</span>
                    <span class="label">{{ $tile['label'] }}</span>
                </button>
            @endforeach
        </div>

        <div class="table-wrap">
            <table class="table pm-table" id="pm-table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Product') }}</th>
                        <th scope="col" class="num">{{ __('List') }}</th>
                        <th scope="col" class="num">{{ __('Cost') }}</th>
                        @foreach ($provinces as $pr)
                            <th scope="col" class="num" title="{{ $pr->name }}">{{ $pr->code }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as ['p' => $p, 'flags' => $flags, 'cats' => $cats])
                        @php $flagged = Categorizer::isFlagged($flags); $tone = $rowTone($flags); @endphp
                        <tr class="pm-row {{ $tone ? 'tone-'.$tone : '' }}" data-flagged="{{ $flagged ? 1 : 0 }}" data-cats="{{ implode(' ', $cats) }}" data-asin="{{ $p['asin'] }}" @unless ($flagged) hidden @endunless>
                            <td class="pm-product">
                                <a href="https://www.amazon.ca/dp/{{ $p['asin'] }}" target="_blank" rel="noopener" title="{{ $p['title'] }}">{{ $p['title'] }}</a>
                                <div class="muted text-xs mono">{{ $p['asin'] }}{{ $p['sku'] ? ' · '.$p['sku'] : '' }} · <a href="{{ route('tools.pricing-intelligence.timeline', ['product' => $p['id']]) }}">{{ __('timeline') }}</a></div>
                            </td>
                            <td class="num muted">{{ $p['list'] === null ? '—' : '$'.number_format($p['list'], 2) }}</td>
                            <td class="num muted">{{ $p['cost'] === null ? '—' : '$'.number_format($p['cost'], 2) }}</td>
                            @foreach ($provinceCodes as $code)
                                @php $c = $p['cells'][$code] ?? null; @endphp
                                @if (! $c)
                                    <td class="num muted" title="{{ __('Not checked yet') }}">…</td>
                                @elseif ($c['status'] === 'blocked')
                                    <td class="num muted" title="{{ __('Amazon returned a bot check for this request') }}">?</td>
                                @elseif ($c['price'] === null)
                                    <td class="num muted" title="{{ $c['seller'] }}">—</td>
                                @else
                                    @php
                                        $ct = $cellTone($c);
                                        $titleBits = [__('Sold by :seller', ['seller' => $c['seller']])];
                                        if ($c['delivery_text']) $titleBits[] = __('Delivery :text', ['text' => $c['delivery_text']]);
                                        if ($c['discount_pct'] !== null) $titleBits[] = number_format($c['discount_pct'], 1).'% '.__('off list');
                                        if ($c['over_cost_pct'] !== null) $titleBits[] = number_format($c['over_cost_pct'], 1).'% '.__('vs cost');
                                    @endphp
                                    <td class="num {{ $ct ? 'pm-cell tone-'.$ct : '' }}" title="{{ implode(' · ', $titleBits) }}">
                                        ${{ number_format($c['price'], 2) }}
                                        @if ($ct === 'bad')<span class="sr-only">{{ __('below cost') }}</span>@elseif ($ct === 'warn')<span class="sr-only">{{ __('discounted') }}</span>@elseif ($ct === 'near')<span class="sr-only">{{ __('near cost') }}</span>@endif
                                        @if ($c['delivery_days'] !== null && $c['delivery_days'] > Categorizer::SLOW_SHIPPING_DAYS)
                                            <x-status-badge tone="info" :icon="false" title="{{ __('Delivery estimate: :text', ['text' => $c['delivery_text']]) }}">+{{ $c['delivery_days'] }}d</x-status-badge>
                                        @endif
                                        @if ($c['seller'] && $c['seller'] !== 'Amazon.ca')
                                            <x-status-badge tone="good" :icon="false" title="{{ __('Sold by :seller, not Amazon.ca', ['seller' => $c['seller']]) }}">3P</x-status-badge>
                                        @endif
                                    </td>
                                @endif
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ 3 + $provinces->count() }}">
                            <x-empty-state :title="__('No price data yet')" icon="tag">{{ __('Prices appear here once a scan has run.') }}</x-empty-state>
                        </td></tr>
                    @endforelse
                    @if (! empty($rows))
                        <tr id="pm-no-match" hidden><td colspan="{{ 3 + $provinces->count() }}" class="muted">{{ __('No products in this filter.') }}</td></tr>
                    @endif
                </tbody>
            </table>
        </div>
    </x-card>

    <script>
        (() => {
            const rows = [...document.querySelectorAll('.pm-row')];
            const none = document.getElementById('pm-no-match');
            const toggles = [...document.querySelectorAll('[data-filter], [data-tally-filter]')];

            function apply(key, pressed) {
                toggles.forEach((b) => b.setAttribute('aria-pressed', b === pressed ? 'true' : 'false'));
                let shown = 0;
                rows.forEach((tr) => {
                    const show = key === 'all' || (key === 'flagged' ? tr.dataset.flagged === '1' : (tr.dataset.cats || '').split(' ').includes(key));
                    tr.hidden = !show;
                    shown += show ? 1 : 0;
                });
                if (none) none.hidden = shown > 0;
            }

            document.querySelectorAll('[data-filter]').forEach((b) => b.addEventListener('click', () => apply(b.dataset.filter, b)));
            document.querySelectorAll('[data-tally-filter]').forEach((b) => b.addEventListener('click', () => apply(b.dataset.tallyFilter, b)));

            // Copies the ASINs of the rows the current filter shows, for pasting into an email.
            const copy = document.getElementById('pm-copy-asins');
            copy?.addEventListener('click', async () => {
                const asins = rows.filter((tr) => !tr.hidden).map((tr) => tr.dataset.asin);
                if (!asins.length) return;
                await navigator.clipboard.writeText(asins.join('\n'));
                window.toast?.(@js(__('Copied :n ASINs', ['n' => '__N__'])).replace('__N__', asins.length));
            });
        })();
    </script>
</x-layouts.app>
