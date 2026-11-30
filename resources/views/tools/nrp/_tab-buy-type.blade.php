@php
    /** @var array $summary */
    /** @var array $byAsin */
    $tones = ['bulk_buy' => 'info', 'born_to_run' => 'accent', 'algorithmic' => 'mute'];
    $labels = ['bulk_buy' => __('Bulk buy'), 'born_to_run' => __('Born to run'), 'algorithmic' => __('Algorithmic')];
    $money = fn ($v, int $decimals = 2) => $v === null ? '—' : ((float) $v < 0 ? '-' : '').'$'.number_format(abs((float) $v), $decimals);
@endphp

<x-notice tone="info">
    {{ __('The PO-cost side of every row below is exact: our own negotiated PO line cost, nothing modeled. Contra-COGS only comes back from Amazon at ASIN grain (not per PO), so it\'s allocated pro-rata by unit share within each ASIN/period. These two halves are never blended silently: the columns are labeled exact vs. allocated.') }}
</x-notice>

<x-card id="nrp-buytype-summary" :title="__('By buy type')">
    <x-slot:actions>
        <a class="btn btn-sm" id="nrp-export-buytype-summary" href="{{ route('tools.net-realized-price.export-csv', ['table' => 'buy_type_summary', 'start' => $start, 'end' => $end]) }}"><x-icon name="csv" size="sm" />{{ __('Export CSV') }}</a>
    </x-slot:actions>
    @if (empty($summary))
        <x-empty-state :title="__('No PO data in this window')" icon="receipt" />
    @else
        <x-data-table caption="Net realized price by buy type" :filter="false">
            <thead>
                <tr>
                    <x-th sort>{{ __('Buy type') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('PO units') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('PO cost (exact)') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('PO unit cost') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Contra-COGS (allocated)') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Net/unit') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($summary as $s)
                    <tr>
                        <td data-value="{{ $labels[$s['buy_type']] ?? $s['buy_type'] }}"><x-status-badge :tone="$tones[$s['buy_type']] ?? 'mute'" :icon="false">{{ $labels[$s['buy_type']] ?? ucfirst($s['buy_type']) }}</x-status-badge></td>
                        <td class="num">{{ number_format($s['po_units']) }}</td>
                        <td class="num" data-value="{{ $s['po_cost_total'] }}">{{ $money($s['po_cost_total']) }}</td>
                        <td class="num" data-value="{{ $s['po_unit_cost'] ?? -1 }}">{{ $money($s['po_unit_cost']) }}</td>
                        <td class="num" data-value="{{ $s['allocated_contra_cogs'] }}">{{ $money($s['allocated_contra_cogs']) }}</td>
                        <td class="num" data-value="{{ $s['net_per_unit'] ?? -1 }}">{{ $money($s['net_per_unit']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>

<x-card id="nrp-buytype-detail" :title="__('Per-ASIN / buy-type detail')">
    <x-slot:actions>
        <a class="btn btn-sm" id="nrp-export-buytype-detail" href="{{ route('tools.net-realized-price.export-csv', ['table' => 'buy_type_detail', 'start' => $start, 'end' => $end]) }}"><x-icon name="csv" size="sm" />{{ __('Export CSV') }}</a>
    </x-slot:actions>
    @if (empty($byAsin))
        <x-empty-state :title="__('No PO data in this window')" icon="receipt" />
    @else
        <x-data-table caption="Net realized price by ASIN and buy type" copy="asin">
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('SKU / ASIN') }}</x-th>
                    <x-th sort>{{ __('Title') }}</x-th>
                    <x-th sort>{{ __('Buy type') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('PO units') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('PO unit cost') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Alloc. share') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Alloc. contra-COGS') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Net/unit') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($byAsin as $r)
                    <tr>
                        <td data-value="{{ $r['asin'] }}">
                            {{ $r['sku'] ?? $r['asin'] }}
                            <div class="muted text-xs mono">{{ $r['asin'] }}</div>
                        </td>
                        <td class="truncate-cell text-sm" title="{{ $r['title'] }}">{{ $r['title'] ?? '—' }}</td>
                        <td data-value="{{ $labels[$r['buy_type']] ?? $r['buy_type'] }}"><x-status-badge :tone="$tones[$r['buy_type']] ?? 'mute'" :icon="false">{{ $labels[$r['buy_type']] ?? ucfirst($r['buy_type']) }}</x-status-badge></td>
                        <td class="num">{{ number_format($r['po_units']) }}</td>
                        <td class="num" data-value="{{ $r['po_unit_cost'] }}">{{ $money($r['po_unit_cost']) }}</td>
                        <td class="num" data-value="{{ $r['allocation_share'] }}">{{ number_format($r['allocation_share'] * 100, 1) }}%</td>
                        <td class="num" data-value="{{ $r['allocated_contra_cogs'] }}">{{ $money($r['allocated_contra_cogs']) }}</td>
                        <td class="num" data-value="{{ $r['net_per_unit'] }}">{{ $money($r['net_per_unit']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
