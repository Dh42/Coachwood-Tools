{{-- Pricing Intelligence trends: the Price Monitor's trends page, ported onto the new design (Phase 2 plan, step 3). Read-only. --}}
@php
    // Each category's tone, the same as the dashboard's tiles.
    $tones = ['gap' => 'gap', 'belowcost' => 'bad', 'nearcost' => 'near', 'discounted' => 'warn', 'slow' => 'info', 'thirdparty' => 'good', 'ok' => 'muted', 'none' => 'muted', 'blocked' => 'muted'];
    $tourSteps = [
        ['element' => '#pmt-range', 'intro' => __('How far back to look: the last 7, 30 or 90 days, or everything.')],
        ['element' => '#pmt-grid', 'intro' => __('One chart per category, one point per completed scan day. Click a point to list the products in that day\'s count.')],
        ['element' => '#pmt-toggle', 'intro' => __('The same numbers as a table, one row per scan day.')],
    ];
@endphp
<x-layouts.app title="Pricing Intelligence trends" heading="Trends" breadcrumb="Amazon · Pricing Intelligence">
    <x-slot:subtitle>{{ __('Daily counts per category, one point per completed scan day. Click any point to see which products made up that day\'s count.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="pmt-tour-btn" :steps="$tourSteps" />
        <a class="btn btn-sm" href="{{ route('tools.pricing-intelligence.index') }}">{{ __('Dashboard') }}</a>
    </x-slot:actions>

    @if ($dayCount < 3)
        <x-notice tone="info" class="mb-4">{{ __(':count day(s) of completed scan data so far. These charts fill in day by day as the scan keeps running.', ['count' => $dayCount]) }}</x-notice>
    @endif

    <div class="flex flex-wrap items-center gap-2 mb-4">
        <nav class="segmented segmented-inline" id="pmt-range" aria-label="{{ __('Range') }}">
            @foreach ($rangeOptions as $key => $label)
                <a href="{{ route('tools.pricing-intelligence.trends.index', ['range' => $key]) }}" @if ($key === $range) aria-current="true" @endif>{{ __($label) }}</a>
            @endforeach
        </nav>
        <button type="button" class="btn btn-sm ml-auto" id="pmt-toggle" aria-pressed="false">{{ __('View as table') }}</button>
    </div>

    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3" id="pmt-grid">
        @foreach ($categories as $catKey => $meta)
            <x-card class="tone-{{ $tones[$catKey] }}">
                <div class="flex items-center gap-2 mb-2">
                    <x-status-badge :tone="$tones[$catKey] === 'muted' ? 'mute' : $tones[$catKey]" :icon="false">{{ __($meta['label']) }}</x-status-badge>
                </div>
                @if (empty($series[$catKey]))
                    <p class="muted text-sm">{{ __('No data yet.') }}</p>
                @else
                    <div class="chart-box chart-box-short"><canvas id="pmt-chart-{{ $catKey }}" role="img" aria-label="{{ __(':label per scan day', ['label' => $meta['label']]) }}"></canvas></div>
                @endif
            </x-card>
        @endforeach
    </div>

    <x-card id="pmt-drilldown" class="mt-4" hidden>
        <x-slot:actions>
            <button type="button" class="btn btn-sm" id="pmt-copy"><x-icon name="copy" size="sm" />{{ __('Copy ASINs') }}</button>
            <button type="button" class="btn btn-sm" id="pmt-close">{{ __('Close') }}</button>
        </x-slot:actions>
        <h3 class="section-title" id="pmt-drilldown-title"></h3>
        <p class="muted text-sm" id="pmt-drilldown-meta"></p>
        <ul class="grid gap-1 md:grid-cols-2 text-sm" id="pmt-drilldown-list"></ul>
    </x-card>

    <x-card id="pmt-table" class="mt-4" hidden>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Date') }}</th>
                        @foreach ($categories as $meta)
                            <th scope="col" class="num">{{ __($meta['label']) }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($runs as $run)
                        <tr>
                            <td>{{ $run->run_date->toDateString() }}</td>
                            @foreach ($categories as $catKey => $meta)
                                @php $point = collect($series[$catKey])->firstWhere('run_id', $run->id); @endphp
                                <td class="num">{{ $point ? $point['count'] : '—' }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($categories) + 1 }}" class="muted">{{ __('No completed scans in this range yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-card>

    <script type="application/json" id="pmt-series">@json($series)</script>
    <script type="application/json" id="pmt-tones">@json($tones)</script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const series = JSON.parse(document.getElementById('pmt-series').textContent);
            const tones = JSON.parse(document.getElementById('pmt-tones').textContent);
            const drilldown = document.getElementById('pmt-drilldown');
            const title = document.getElementById('pmt-drilldown-title');
            const meta = document.getElementById('pmt-drilldown-meta');
            const list = document.getElementById('pmt-drilldown-list');
            const url = @js(route('tools.pricing-intelligence.trends.drilldown'));

            Object.entries(series).forEach(([cat, points]) => {
                const canvas = document.getElementById('pmt-chart-' + cat);
                if (!canvas || !points.length) return;
                window.themedChart(canvas, {
                    type: 'line',
                    data: { labels: points.map((p) => p.date), datasets: [{ data: points.map((p) => p.count), toneKey: tones[cat], tension: 0.15, borderWidth: 2, pointRadius: 2, pointHoverRadius: 5 }] },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: { legend: { display: false } },
                        scales: { x: { grid: { display: false }, ticks: { maxTicksLimit: 5, maxRotation: 0 } }, y: { beginAtZero: true, ticks: { precision: 0 } } },
                        onClick: (event, elements) => { if (elements.length) open(cat, points[elements[0].index].run_id); },
                    },
                });
            });

            async function open(cat, runId) {
                title.textContent = @js(__('Loading…'));
                meta.textContent = '';
                list.replaceChildren();
                drilldown.hidden = false;
                drilldown.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                try {
                    const res = await fetch(`${url}?run_id=${encodeURIComponent(runId)}&cat=${encodeURIComponent(cat)}`, { headers: { Accept: 'application/json' } });
                    const data = await res.json();
                    if (!res.ok) throw new Error(data.error || 'Request failed');
                    title.textContent = `${data.label} — ${data.date}`;
                    meta.textContent = `${data.products.length} ${data.products.length === 1 ? 'product' : 'products'}`;
                    if (!data.products.length) {
                        const li = document.createElement('li');
                        li.className = 'muted';
                        li.textContent = @js(__('No products matched this category on this day.'));
                        list.append(li);
                    }
                    data.products.forEach((p) => {
                        const li = document.createElement('li');
                        li.dataset.asin = p.asin;
                        li.textContent = `${p.title} (${p.asin})`;
                        list.append(li);
                    });
                } catch (e) {
                    title.textContent = @js(__('Could not load this day\'s products.'));
                    meta.textContent = e.message || '';
                }
            }

            document.getElementById('pmt-close').addEventListener('click', () => { drilldown.hidden = true; });
            document.getElementById('pmt-copy').addEventListener('click', async () => {
                const asins = [...list.querySelectorAll('li[data-asin]')].map((li) => li.dataset.asin);
                if (!asins.length) return;
                await navigator.clipboard.writeText(asins.join('\n'));
                window.toast?.(`Copied ${asins.length} ASINs`, 'good');
            });

            const toggle = document.getElementById('pmt-toggle');
            const table = document.getElementById('pmt-table');
            const grid = document.getElementById('pmt-grid');
            toggle.addEventListener('click', () => {
                const showTable = table.hidden;
                table.hidden = !showTable;
                grid.hidden = showTable;
                toggle.setAttribute('aria-pressed', showTable ? 'true' : 'false');
                toggle.textContent = showTable ? @js(__('View as charts')) : @js(__('View as table'));
            });
        });
    </script>
</x-layouts.app>
