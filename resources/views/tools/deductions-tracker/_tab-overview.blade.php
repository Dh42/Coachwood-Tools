{{--
    Deduction rates by month and category (spec 12.1), and the actual rates
    beside Net Realized Price's rate boxes (spec 12.5).
--}}
@use('App\Deductions\Categories')
@php
    $money = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v);
    $pct = fn ($v) => $v === null ? '—' : number_format((float) $v, 2).'%';
    $nrpLabels = ['freight' => __('Freight'), 'damage' => __('Damage'), 'marketing' => __('Marketing'), 'coop' => __('Co-op'), 'early_pay' => __('Early pay')];
    $months = $monthly['months'];
    $total = fn (string $m) => array_sum(array_map(fn ($c) => $monthly['by_category'][$c][$m] ?? 0, Categories::DEDUCTIONS)) + ($monthly['early_pay'][$m] ?? 0);
    $undisputedAmount = collect($undisputedTotals)->sum('total');
    $undisputedCount = collect($undisputedTotals)->sum('n');
    $lastFull = $months[count($months) - 2] ?? null;
@endphp

<x-stat-row id="dt-tiles" class="stat-row-tight">
    <x-stat-tile :label="__('Invoices paid, last 3 full months')" :value="$actual['invoiced'] > 0 ? $money($actual['invoiced']) : null" :sub="\Illuminate\Support\Carbon::parse($actual['from'])->format('M').'–'.\Illuminate\Support\Carbon::parse($actual['to'])->format('M Y')" />
    <x-stat-tile :label="__('Deducted, last full month')" :value="$lastFull && $monthly['invoiced'][$lastFull] > 0 ? $pct($total($lastFull) / $monthly['invoiced'][$lastFull] * 100) : null" :sub="$lastFull ? __('of invoices paid in :m', ['m' => \Illuminate\Support\Carbon::parse($lastFull.'-01')->format('M Y')]) : null" />
    <x-stat-tile :label="__('Not disputed')" :value="$undisputedCount > 0 ? $money($undisputedAmount) : '$0'" :sub="trans_choice(':n line|:n lines', $undisputedCount, ['n' => $undisputedCount])" />
</x-stat-row>

<x-card id="dt-nrp" :title="__('Actual against Net Realized Price\'s rate boxes')">
    <p class="muted text-sm mt-0">{{ __('Payments from :from to :to. A rate box\'s actual is the deductions the category rules assign to it, as a share of the invoices Amazon paid; early pay is the terms discount Amazon took. Change the modelled rates on Net Realized Price.', ['from' => \Illuminate\Support\Carbon::parse($actual['from'])->format('M j, Y'), 'to' => \Illuminate\Support\Carbon::parse($actual['to'])->format('M j, Y')]) }}</p>
    <x-data-table caption="Actual and modelled rates" :filter="false">
        <thead><tr><x-th>{{ __('Rate box') }}</x-th><x-th class="num">{{ __('Modelled') }}</x-th><x-th class="num">{{ __('Actual') }}</x-th><x-th class="num">{{ __('Gap') }}</x-th></tr></thead>
        <tbody>
            @foreach ($nrpLabels as $key => $label)
                @php $m = $modelled[$key] ?? null; $a = $actual['rates'][$key] ?? null; @endphp
                <tr>
                    <td>{{ $label }} @if (($modelledBase[$key] ?? 'gross') === 'running_remainder')<span class="muted text-xs">{{ __('(of remainder)') }}</span>@endif</td>
                    <td class="num">{{ $pct($m) }}</td>
                    <td class="num" data-actual="{{ $key }}">{{ $pct($a) }}</td>
                    <td class="num {{ $m !== null && $a !== null && abs($a - $m) >= 0.5 ? 'text-warn' : '' }}">{{ $m !== null && $a !== null ? ($a - $m >= 0 ? '+' : '').number_format($a - $m, 2) : '—' }}</td>
                </tr>
            @endforeach
            <tr>
                <td>{{ __('No rate box (shortages, chargebacks, returns, other)') }}</td>
                <td class="num">—</td><td class="num">{{ $actual['invoiced'] > 0 ? $pct($actual['unassigned']) : '—' }}</td><td class="num">—</td>
            </tr>
        </tbody>
    </x-data-table>
    @can('tool.net-realized-price')<p class="text-sm m-0"><a href="{{ route('tools.net-realized-price.index') }}#nrp-rate-boxes">{{ __('Open Net Realized Price\'s rate boxes') }}</a></p>@endcan
</x-card>

<x-card id="dt-monthly" :title="__('Deduction rate by month')">
    <p class="muted text-sm mt-0">{{ __('By payment month. Each rate is the category\'s deductions as a share of the invoices Amazon paid that month. A month with no paid invoices shows only amounts.') }}</p>
    <x-data-table caption="Deduction rate by month" csv="deduction-rates.csv" :filter="false">
        <thead>
            <tr>
                <x-th>{{ __('Month') }}</x-th>
                <x-th class="num">{{ __('Invoices paid') }}</x-th>
                @foreach (Categories::DEDUCTIONS as $c)<x-th class="num">{{ __(Categories::LABELS[$c]) }}</x-th>@endforeach
                <x-th class="num">{{ __('Early pay') }}</x-th>
                <x-th class="num">{{ __('All deductions') }}</x-th>
            </tr>
        </thead>
        <tbody>
            @foreach (array_reverse($months) as $m)
                @php $inv = $monthly['invoiced'][$m]; @endphp
                <tr>
                    <td><a href="{{ route('tools.deductions-tracker.index', ['tab' => 'lines', 'month' => $m]) }}">{{ \Illuminate\Support\Carbon::parse($m.'-01')->format('M Y') }}</a></td>
                    <td class="num">{{ $inv > 0 ? $money($inv) : '—' }}</td>
                    @foreach (Categories::DEDUCTIONS as $c)
                        @php $amt = $monthly['by_category'][$c][$m] ?? 0; @endphp
                        <td class="num" title="{{ $money($amt) }}">{{ $amt == 0 ? '—' : ($inv > 0 ? $pct($monthly['rate'][$c][$m]) : $money($amt)) }}</td>
                    @endforeach
                    <td class="num">{{ ($monthly['early_pay'][$m] ?? 0) == 0 ? '—' : ($inv > 0 ? $pct($monthly['rate']['early_pay'][$m]) : $money($monthly['early_pay'][$m])) }}</td>
                    <td class="num font-semibold">{{ $total($m) == 0 ? '—' : ($inv > 0 ? $pct($total($m) / $inv * 100) : $money($total($m))) }}</td>
                </tr>
            @endforeach
        </tbody>
    </x-data-table>
</x-card>
