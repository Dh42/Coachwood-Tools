{{--
    One Sales-In row. Rendered in the table and again after an adjustment or
    ramp is saved (MarketplaceForecastController::salesInRowResponse).

    Expects $row (a computeSalesIn() row), $monthKeys, $product (?Product),
    $priceInfo (?array{price, as_of}) and $expanded.

    Each month shows the total; under it, the split when there is a bulk buy,
    and whether an adjustment or a ramp applies. A withheld row (suppressed or
    not forecast) counts only its bulk.
--}}
@php
    $money = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 2);
    $rowUrl = route('tools.marketplace-forecast.index', ['tab' => 'sales_in', 'asin' => $row['asin']]);
    $withheld = $row['withheld'];
@endphp
<tr data-asin="{{ $row['asin'] }}" id="mkt-row-{{ \Illuminate\Support\Str::slug($row['asin']) }}" @class(['[&.is-selected>td]:bg-surface-2', 'is-selected' => $expanded])>
    <td data-value="{{ $row['asin'] }}">
        <a href="{{ $rowUrl }}" class="mkt-row-link font-semibold">{{ $row['sku'] ?? $row['asin'] }}</a>
        <div class="muted text-xs mono">{{ $row['asin'] }}</div>
        @if ($row['title'])<div class="muted text-xs truncate-cell-sm" title="{{ $row['title'] }}">{{ $row['title'] }}</div>@endif
        @if ($withheld === 'fetch_error')
            <x-status-badge tone="bad" title="{{ $row['fetch_error'] }}">{{ __('Not forecast: :e', ['e' => \Illuminate\Support\Str::limit($row['fetch_error'], 40)]) }}</x-status-badge>
        @elseif ($withheld === 'overstock_suppressed')
            <x-status-badge tone="warn">{{ __('Suppressed: overstocked') }}</x-status-badge>
        @endif
        @if ($row['is_ramping'])
            <x-status-badge tone="info" :icon="false">{{ __('Ramp') }}</x-status-badge>
        @endif
    </td>
    <td class="num" data-value="{{ $priceInfo['price'] ?? '' }}" title="{{ $priceInfo ? __('As of :d', ['d' => $priceInfo['as_of']]) : '' }}">{{ $money($priceInfo['price'] ?? null) }}</td>
    <td class="num" data-value="{{ $product?->cost ?? '' }}">{{ $money($product?->cost) }}</td>
    <td class="num" data-value="{{ $product?->cogs ?? '' }}">{{ $money($product?->cogs) }}</td>
    @foreach ($monthKeys as $m)
        @php $cell = $row['monthly'][$m] ?? null; @endphp
        @if ($cell === null || ($withheld !== null && $cell['bulk'] === 0))
            <td class="num faint" data-value="0">—</td>
        @else
            @php
                $hints = [];
                if ($cell['has_adjustment']) {
                    $hints[] = __('Adjusted: :n', ['n' => implode('; ', $cell['notes'])]);
                }
                if ($cell['is_ramp']) {
                    $hints[] = __('From the new-product ramp curve');
                }
                if ($cell['has_algorithmic'] && $cell['has_adjustment']) {
                    $hints[] = __('System :s → approved :a', ['s' => number_format((float) $cell['system']), 'a' => number_format((int) $cell['approved'])]);
                }
            @endphp
            <td class="num" data-value="{{ $cell['total'] }}" @if ($hints) title="{{ implode("\n", $hints) }}" @endif>
                <span class="font-semibold">{{ number_format($cell['total']) }}</span>
                @if ($withheld !== null)
                    <div class="muted text-xs">{{ __('bulk only') }}</div>
                @elseif ($cell['bulk'] > 0 && $cell['has_algorithmic'])
                    <div class="muted text-xs">{{ __(':a algo + :b bulk', ['a' => number_format((int) $cell['approved']), 'b' => number_format($cell['bulk'])]) }}</div>
                @elseif ($cell['bulk'] > 0)
                    <div class="muted text-xs">{{ __('bulk') }}</div>
                @endif
                @if ($withheld === null && ($cell['has_adjustment'] || $cell['is_ramp']))
                    <div class="text-xs">
                        @if ($cell['has_adjustment'])<x-status-badge tone="warn" :icon="false">{{ __('adj') }}</x-status-badge>@endif
                        @if ($cell['is_ramp'])<x-status-badge tone="info" :icon="false">{{ __('ramp') }}</x-status-badge>@endif
                    </div>
                @endif
            </td>
        @endif
    @endforeach
    <td>
        <a href="{{ $rowUrl }}" class="mkt-row-link icon-btn icon-btn-sm group" aria-expanded="{{ $expanded ? 'true' : 'false' }}" aria-label="{{ __('Show :asin', ['asin' => $row['asin']]) }}">
            <x-icon name="chevron-down" size="sm" class="transition-transform group-aria-expanded:rotate-180" />
        </a>
    </td>
</tr>
