{{-- Our margin vs theirs (PpmService::getMarginQuadrant): Net Realized Price's net per unit against net PPM, per product. --}}
@php
    $byQuadrant = ['both_healthy' => [], 'ordering_risk' => [], 'cost_increase_candidate' => [], 'rationalization_candidate' => []];
    foreach ($quadRows as $r) {
        $byQuadrant[$r['quadrant']][] = $r;
    }
    $pct = fn (?float $v, int $d = 1) => $v === null ? '—' : number_format($v * 100, $d).'%';
    $money = fn (?float $v) => $v === null ? '—' : '$'.number_format($v, 2);
    $quadrants = [
        'both_healthy' => ['label' => __('Leave alone'), 'title' => __('Both healthy: leave alone'), 'tone' => 'good', 'hint' => null],
        'ordering_risk' => ['label' => __('Ordering risk'), 'title' => __('Ours healthy, theirs weak: ordering risk'), 'tone' => 'warn', 'hint' => __('Consider funding or a pack-size change before Amazon cuts orders on its own.')],
        'cost_increase_candidate' => ['label' => __('Cost increase candidate'), 'title' => __('Theirs healthy, ours weak: cost increase candidate'), 'tone' => 'info', 'hint' => __('We have the argument: Amazon has room to absorb it.')],
        'rationalization_candidate' => ['label' => __('Rationalization candidate'), 'title' => __('Both weak: rationalization candidate'), 'tone' => 'bad', 'hint' => null],
    ];
@endphp

<x-card id="ppm-quadrant-legend" :title="__('How to read this')">
    <p class="muted text-sm m-0">
        {{ __('Joins') }} <a href="{{ route('tools.net-realized-price.index') }}">{{ __('Net Realized Price') }}</a>
        {{ __('(our side) with net PPM (Amazon\'s margin) per product; neither tool shows this alone. "Theirs healthy" means net PPM is at or above the warning threshold.') }}
        <strong>{{ __('"Ours healthy" means our net per unit is still positive after Amazon\'s deductions,') }}</strong>
        {{ __('not compared with our wholesale price to Amazon. That comparison is close to circular: the wholesale price is what Amazon\'s cost per unit already comes from, so "net per unit below it" fires on almost any deduction. There is no separate landed or manufacturing cost here to compare with, so this is the honest floor Amazon\'s data supports.') }}
    </p>
</x-card>

<div class="grid gap-4 md:grid-cols-2" id="ppm-quadrant-cards">
    @foreach ($quadrants as $key => $q)
        <x-card class="topic-card" style="--tone: var(--{{ $q['tone'] }})">
            <div class="card-head">
                <h3 class="card-title">{{ $q['title'] }}</h3>
                <x-status-badge :tone="$q['tone']" :icon="false">{{ number_format(count($byQuadrant[$key])) }}</x-status-badge>
            </div>
            @if ($q['hint'])<p class="muted text-sm">{{ $q['hint'] }}</p>@endif
            @if (empty($byQuadrant[$key]))
                <p class="faint text-sm m-0">{{ __('None in this window.') }}</p>
            @else
                <ul class="text-sm m-0 flex flex-wrap gap-x-4 gap-y-1">
                    @foreach (array_slice($byQuadrant[$key], 0, 8) as $r)
                        <li title="{{ $r['title'] }}">{{ $r['sku'] ?? $r['asin'] }}</li>
                    @endforeach
                    @if (count($byQuadrant[$key]) > 8)
                        <li class="muted">{{ __('and :n more in the table', ['n' => count($byQuadrant[$key]) - 8]) }}</li>
                    @endif
                </ul>
            @endif
        </x-card>
    @endforeach
</div>

<x-card :title="__('By product')">
    @if (empty($quadRows))
        <x-empty-state :title="__('No products in both tools')" icon="pie">
            {{ __('No product has both Net Realized Price and net PPM figures in this window.') }}
        </x-empty-state>
    @else
        <x-data-table caption="Our margin against Amazon's, by product" csv="ppm-margin-quadrant.csv" copy="asin">
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('SKU / ASIN') }}</x-th>
                    <x-th sort>{{ __('Title') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Our net per unit') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Our wholesale price') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Their net PPM') }}</x-th>
                    <x-th sort>{{ __('Quadrant') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($quadRows as $r)
                    @php $q = $quadrants[$r['quadrant']] ?? null; @endphp
                    <tr>
                        <td data-value="{{ $r['asin'] }}">{{ $r['sku'] ?? $r['asin'] }}<div class="muted text-xs mono">{{ $r['asin'] }}</div></td>
                        <td class="truncate-cell text-sm" title="{{ $r['title'] }}">{{ $r['title'] ?? '—' }}</td>
                        <td @class(['num', 'tone-text-bad' => $r['our_net_per_unit'] < 0]) data-value="{{ $r['our_net_per_unit'] }}">{{ $money($r['our_net_per_unit']) }}</td>
                        <td class="num" data-value="{{ $r['our_wholesale_price'] ?? '' }}">{{ $money($r['our_wholesale_price']) }}</td>
                        <td @class(['num', 'tone-text-bad' => $r['their_net_ppm'] < 0]) data-value="{{ $r['their_net_ppm'] }}">{{ $pct($r['their_net_ppm']) }}</td>
                        <td data-value="{{ $q['label'] ?? $r['quadrant'] }}">
                            <x-status-badge :tone="$q['tone'] ?? 'mute'" :icon="false">{{ $q['label'] ?? $r['quadrant'] }}</x-status-badge>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
