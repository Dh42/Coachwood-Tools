{{--
    PO Stats, ported from the old app onto the new design. Read-only.
    Every figure counts only lines whose accepted quantity is known (spec
    12.5); $unconfirmedPoCount says how many POs in the range are left out.
    The weekly charts are drawn by resources/js/tools/po-stats.js from the
    po-stats-data JSON below.
--}}
@php
    use Illuminate\Support\Carbon;

    $today = now()->toDateString();
    $presets = [
        ['label' => __('30 days'), 'start' => now()->subDays(30)->toDateString(), 'end' => $today],
        ['label' => __('90 days'), 'start' => now()->subDays(90)->toDateString(), 'end' => $today],
        ['label' => __('180 days'), 'start' => now()->subDays(180)->toDateString(), 'end' => $today],
        ['label' => __('This month'), 'start' => now()->startOfMonth()->toDateString(), 'end' => $today],
        ['label' => __('Year to date'), 'start' => now()->startOfYear()->toDateString(), 'end' => $today],
        // Both bounds present but empty: the controller reads that as "no bound", not the 90-day default.
        ['label' => __('All time'), 'start' => '', 'end' => ''],
    ];
    $rangeQuery = ['start' => $start ?? '', 'end' => $end ?? ''];
    $fmtDate = fn (?string $d) => $d ? Carbon::parse($d)->format('M j, Y') : null;
    $period = match (true) {
        $start && $end => $fmtDate($start).' – '.$fmtDate($end),
        (bool) $start => __('From :date', ['date' => $fmtDate($start)]),
        (bool) $end => __('Up to :date', ['date' => $fmtDate($end)]),
        default => __('All time'),
    };

    // Overall fill rate across every SKU row: accepted ÷ requested. Unknown (null), never 0, when nothing was requested.
    $totalRequested = array_sum(array_column($skuRows, 'requested'));
    $totalAccepted = array_sum(array_column($skuRows, 'accepted'));
    $fillRate = $totalRequested > 0 ? $totalAccepted / $totalRequested : null;
    $hasData = $kpis['po_count'] > 0;
    $money = fn (?float $v, int $decimals = 2) => $v === null ? '—' : '$'.number_format($v, $decimals);
    $topLocationMax = $topLocations[0]['units'] ?? 0;
    $topProductMax = $topProducts[0]['units'] ?? 0;

    $tourSteps = [
        ['element' => '#po-stats-range-form', 'intro' => __('Pick a range or use a quick range. Every figure is filtered on the delivery window start, with both ends bounded. A future end date includes orders already committed, not just history. All time clears both dates.')],
        ['element' => '#po-stats-unconfirmed', 'intro' => __('POs whose accepted quantities aren\'t known yet are left out of every figure, so a fill rate is never guessed. They count once PO Checker has confirmed them.')],
        ['element' => '#po-stats-kpis', 'intro' => __('POs and uploads count distinct purchase orders and file uploads in the range. Units accepted and $ sent are what was confirmed. Units short and lost revenue are the gap between what Amazon requested and what was accepted.')],
        ['element' => '#po-stats-charts', 'intro' => __('Weekly totals for the same range, by the week the delivery window starts.')],
        ['element' => '#po-stats-breakdowns', 'intro' => __('Top locations and top products rank by units accepted, each bar relative to the top row. By province is a relative grid, not real geography: each cell shows its units, and a stronger shade means more units.')],
        ['element' => '#po-stats-sku-table', 'intro' => __('Every SKU in the range: POs, units requested and accepted, fill rate, dollars sent, the PO price next to Amazon cost and our COGS, and what was short. Export CSV downloads it for the same range.')],
        ['element' => '#po-stats-lost-revenue', 'intro' => __('Where the lost revenue from the tile above is concentrated, largest first.')],
    ];
    $chartData = [
        'labels' => array_column($weekly, 'week'),
        'units' => array_column($weekly, 'units'),
        'dollars' => array_column($weekly, 'dollars'),
    ];
@endphp
<x-layouts.app title="PO Stats" breadcrumb="Amazon · Purchase orders">
    <x-slot:subtitle>{{ __('How Amazon Vendor Central POs have been handled: volume, acceptance and lost revenue.') }} {{ $period }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="po-stats-tour-btn" :steps="$tourSteps" />
        @if ($updatedAt)<x-freshness-badge :updated-at="\Illuminate\Support\Carbon::parse($updatedAt)" :stale-after-hours="26" />@endif
    </x-slot:actions>

    <x-card id="po-stats-range-form">
        <x-filter-bar :action="route('tools.po-stats.index')">
            <label class="field">
                <span>{{ __('From') }}</span>
                <input type="date" name="start" value="{{ $start }}" class="input">
            </label>
            <label class="field">
                <span>{{ __('To') }}</span>
                <input type="date" name="end" value="{{ $end }}" class="input">
            </label>
            <x-slot:actions>
                <nav class="flex flex-wrap gap-1 ml-auto" aria-label="{{ __('Quick ranges') }}">
                    @foreach ($presets as $preset)
                        @php $isOn = ($start ?? '') === $preset['start'] && ($end ?? '') === $preset['end']; @endphp
                        <a class="btn btn-sm {{ $isOn ? 'btn-primary' : '' }}" @if ($isOn) aria-current="true" @endif
                           href="{{ route('tools.po-stats.index', ['start' => $preset['start'], 'end' => $preset['end']]) }}">{{ $preset['label'] }}</a>
                    @endforeach
                </nav>
            </x-slot:actions>
        </x-filter-bar>
        <p class="muted text-sm mt-3">{{ __('Filtered on delivery window start. A future end date shows orders already committed, not just history.') }}</p>
    </x-card>

    @if ($unconfirmedPoCount > 0)
        <x-notice id="po-stats-unconfirmed" tone="info">
            {{ trans_choice(':count PO in this range has no accepted quantities yet, so it isn\'t counted in units, fill rate or lost revenue.|:count POs in this range have no accepted quantities yet, so they aren\'t counted in units, fill rate or lost revenue.', $unconfirmedPoCount, ['count' => number_format($unconfirmedPoCount)]) }}
        </x-notice>
    @endif

    @if (! $hasData)
        <x-card>
            <x-empty-state :title="__('No confirmed POs in this range')" icon="receipt">
                {{ __('Try a wider range, or All time. POs count here once their accepted quantities are known.') }}
            </x-empty-state>
        </x-card>
    @else
        <x-stat-row id="po-stats-kpis" class="stat-row-tight">
            <x-stat-tile :label="__('POs')" :value="number_format($kpis['po_count'])" />
            <x-stat-tile :label="__('Uploads')" :value="number_format($kpis['import_count'])" />
            <x-stat-tile :label="__('Units accepted')" :value="number_format($kpis['units_accepted'])" />
            <div class="stat-tile">
                <div class="label">{{ __('Fill rate') }}</div>
                @if ($fillRate === null)
                    <div class="stat-value faint" title="{{ __('Unknown: no units requested') }}">—<span class="sr-only">{{ __('unknown') }}</span></div>
                @else
                    <div class="stat-value">{{ number_format($fillRate * 100, 1) }}%</div>
                @endif
                <div class="stat-sub">{{ __('accepted ÷ requested') }}</div>
            </div>
            <x-stat-tile :label="__('$ sent to Amazon')" :value="$money($kpis['dollars_sent'], 0)" />
            <x-stat-tile :label="__('Units short')" :value="number_format($kpis['units_short'])" />
            <x-stat-tile :label="__('Lost revenue')" :value="$money($kpis['lost_revenue'], 0)" />
        </x-stat-row>

        <div class="grid gap-4 lg:grid-cols-2" id="po-stats-charts">
            <x-card :title="__('Units accepted per week')">
                <div class="chart-box"><canvas id="po-stats-units-chart" role="img" aria-label="{{ __('Units accepted per week, by delivery window start') }}"></canvas></div>
            </x-card>
            <x-card :title="__('$ sent per week')">
                <div class="chart-box"><canvas id="po-stats-dollars-chart" role="img" aria-label="{{ __('Dollars sent to Amazon per week, by delivery window start') }}"></canvas></div>
            </x-card>
        </div>

        <div class="grid gap-4 lg:grid-cols-3" id="po-stats-breakdowns">
            <x-card :title="__('Top locations')">
                <ol class="flex flex-col gap-3 m-0 p-0 list-none">
                    @foreach ($topLocations as $row)
                        <li>
                            <div class="flex justify-between gap-2 text-sm">
                                <span>{{ $row['label'] }} @if ($row['province'])<span class="muted">({{ $row['province'] }})</span>@endif</span>
                                <span class="num">{{ number_format($row['units']) }}</span>
                            </div>
                            <div class="h-1.5 mt-1 rounded-full bg-surface-2" aria-hidden="true">
                                <div class="h-full rounded-full bg-accent" style="width: {{ $topLocationMax > 0 ? round($row['units'] / $topLocationMax * 100) : 0 }}%"></div>
                            </div>
                        </li>
                    @endforeach
                </ol>
            </x-card>

            <x-card :title="__('Top products')">
                <ol class="flex flex-col gap-3 m-0 p-0 list-none">
                    @foreach ($topProducts as $row)
                        <li>
                            <div class="flex justify-between gap-2 text-sm">
                                <span class="truncate" title="{{ $row['product_name'] }}">{{ $row['sku'] }}</span>
                                <span class="num">{{ number_format($row['units']) }}</span>
                            </div>
                            <div class="h-1.5 mt-1 rounded-full bg-surface-2" aria-hidden="true">
                                <div class="h-full rounded-full bg-accent" style="width: {{ $topProductMax > 0 ? round($row['units'] / $topProductMax * 100) : 0 }}%"></div>
                            </div>
                        </li>
                    @endforeach
                </ol>
            </x-card>

            <x-card :title="__('By province')">
                {{-- Every cell names its province and shows its units as text; the shade only repeats the number. --}}
                <div class="grid grid-cols-8 gap-1" role="list" aria-label="{{ __('Units accepted by province') }}">
                    @foreach ($byProvince as $cell)
                        <div role="listitem" class="rounded-md px-0.5 py-1.5 text-center text-xs border border-border"
                             style="grid-column: {{ $cell['col'] + 1 }}; grid-row: {{ $cell['row'] + 1 }}; background: color-mix(in srgb, var(--accent) {{ $cell['units'] > 0 ? round(8 + $cell['intensity'] * 37) : 0 }}%, transparent);"
                             title="{{ $cell['code'] }}: {{ trans_choice(':count unit|:count units', $cell['units'], ['count' => number_format($cell['units'])]) }}">
                            <div class="font-semibold">{{ $cell['code'] }}</div>
                            {{-- Compact (e.g. 92.8k) so large totals fit the tile; the exact number is in the title. --}}
                            <div class="num text-xs {{ $cell['units'] > 0 ? '' : 'muted' }}">{{ \Illuminate\Support\Number::abbreviate($cell['units'], maxPrecision: 1) }}</div>
                        </div>
                    @endforeach
                </div>
                <p class="muted text-xs mt-3 mb-0">{{ __('Relative grid position, not real geography.') }}</p>
            </x-card>
        </div>

        <x-card id="po-stats-sku-table" :title="__('By SKU')">
            <x-slot:actions>
                <a class="btn btn-sm" id="po-stats-export" href="{{ route('tools.po-stats.export-csv', $rangeQuery) }}"><x-icon name="csv" size="sm" />{{ __('Export CSV') }}</a>
            </x-slot:actions>
            <x-data-table caption="Units, fill rate and lost revenue by SKU">
                <thead>
                    <tr>
                        <x-th sort>{{ __('SKU / ASIN') }}</x-th>
                        <x-th sort>{{ __('Title') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('POs') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Requested') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Accepted') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Fill rate') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('$ sent') }}</x-th>
                        <x-th sort type="number" class="num" title="{{ __('What the POs priced it at, averaged over units requested') }}">{{ __('PO unit cost') }}</x-th>
                        <x-th sort type="number" class="num" title="{{ __('What Amazon pays us per unit, from the product (same as Net Realized Price)') }}">{{ __('Amazon cost') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Our COGS') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Units short') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Lost revenue') }}</x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($skuRows as $r)
                        <tr>
                            <td>
                                {{ $r['sku'] }}
                                @if ($r['asin'] && $r['asin'] !== $r['sku'])<div class="muted text-xs mono">{{ $r['asin'] }}</div>@endif
                            </td>
                            <td class="truncate-cell text-sm" title="{{ $r['title'] }}">{{ $r['title'] ?? '—' }}</td>
                            <td class="num">{{ number_format($r['po_count']) }}</td>
                            <td class="num">{{ number_format($r['requested']) }}</td>
                            <td class="num">{{ number_format($r['accepted']) }}</td>
                            <td class="num" data-value="{{ $r['fill_rate'] ?? -1 }}">@if ($r['fill_rate'] === null)<span title="{{ __('Unknown') }}">—</span>@else{{ number_format($r['fill_rate'] * 100, 1) }}%@endif</td>
                            <td class="num" data-value="{{ $r['dollars_sent'] }}">{{ $money($r['dollars_sent']) }}</td>
                            <td class="num" data-value="{{ $r['po_unit_cost'] ?? -1 }}">{{ $money($r['po_unit_cost']) }}</td>
                            <td class="num" data-value="{{ $r['amazon_cost'] ?? -1 }}">{{ $money($r['amazon_cost']) }}</td>
                            <td class="num" data-value="{{ $r['our_cogs'] ?? -1 }}">{{ $money($r['our_cogs']) }}</td>
                            <td class="num">{{ number_format($r['units_short']) }}</td>
                            <td class="num {{ $r['lost_revenue'] > 0 ? 'tone-text-bad' : '' }}" data-value="{{ $r['lost_revenue'] }}">{{ $money($r['lost_revenue']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
            <x-slot:footer>
                <p class="muted text-sm m-0">{{ __('Every SKU with a confirmed PO in the range, most units accepted first. Fill rate is accepted ÷ requested. Amazon cost and our COGS are the product\'s current values (edit them on the Products page); PO unit cost is what the POs priced it at.') }}</p>
            </x-slot:footer>
        </x-card>

        <x-card id="po-stats-lost-revenue" :title="__('Lost revenue by SKU')">
            @if (empty($lostRevenueBySku))
                <x-empty-state :title="__('No lost revenue in this range')" icon="check">
                    {{ __('Every unit Amazon requested was accepted.') }}
                </x-empty-state>
            @else
                <x-data-table caption="Lost revenue by SKU, largest first" :filter="false">
                    <thead>
                        <tr>
                            <x-th sort>{{ __('SKU') }}</x-th>
                            <x-th sort>{{ __('Product') }}</x-th>
                            <x-th sort type="number" class="num">{{ __('Units short') }}</x-th>
                            <x-th sort type="number" class="num">{{ __('Lost revenue') }}</x-th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lostRevenueBySku as $row)
                            <tr>
                                <td>{{ $row['sku'] }}</td>
                                <td class="truncate-cell text-sm muted" title="{{ $row['product_name'] }}">{{ $row['product_name'] ?? '—' }}</td>
                                <td class="num">{{ number_format($row['units_short']) }}</td>
                                <td class="num tone-text-bad" data-value="{{ $row['lost_revenue'] }}">{{ $money($row['lost_revenue']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-data-table>
            @endif
        </x-card>

        <script type="application/json" id="po-stats-data">@json($chartData)</script>
        @vite('resources/js/tools/po-stats.js')
    @endif
</x-layouts.app>
