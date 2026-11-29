{{-- Pricing Intelligence: price events (Phase 2 plan, step 4). Read-only. --}}
@php
    $tourSteps = [
        ['element' => '#pe-filters', 'intro' => __('A price event is one sustained drop in Amazon.ca\'s own price. Filter by whether it is still going, where (all provinces by default: the drop happened everywhere), how deep, or the product.')],
        ['element' => '#pe-table', 'intro' => __('"Dropped" is the first scan that saw the new price; under it, the last scan that saw the old one. The drop happened between the two. Depth is against the old price; "vs median" against the product\'s median over the 30 days before. Alert means it crossed 8% within a day, or 10% below the median.')],
    ];
    $money = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 2);
    $when = fn ($v) => $v === null ? '—' : \Illuminate\Support\Carbon::parse($v)->format('M j, H:i');
@endphp
<x-layouts.app title="Pricing Intelligence price events" heading="Price events" breadcrumb="Amazon · Pricing Intelligence">
    <x-slot:subtitle>{{ __('Each sustained drop in Amazon.ca\'s own price, with when it started, how deep it went and when it ended. :n open now across all provinces.', ['n' => $openCount]) }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="pe-tour-btn" :steps="$tourSteps" />
        <a class="btn btn-sm" href="{{ route('tools.pricing-intelligence.index') }}">{{ __('Dashboard') }}</a>
        @if ($lastRun)<x-freshness-badge :updated-at="\Illuminate\Support\Carbon::parse($lastRun)" :stale-after-hours="3" />@endif
    </x-slot:actions>

    <x-card id="pe-filters">
        <x-filter-bar :action="route('tools.pricing-intelligence.events.index')">
            <label class="field">
                <span>{{ __('Status') }}</span>
                <select name="status" class="select">
                    @foreach (['all' => __('All'), 'open' => __('Open'), 'closed' => __('Closed')] as $value => $label)
                        <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="field">
                <span>{{ __('Where') }}</span>
                <select name="scope" class="select">
                    @foreach ($scopes as $scope)
                        <option value="{{ $scope }}" @selected($filters['scope'] === $scope)>{{ $scope === 'ALL' ? __('All provinces') : $scope }}</option>
                    @endforeach
                </select>
            </label>
            <label class="field">
                <span>{{ __('At least (% deep)') }}</span>
                <input type="number" name="min_depth" min="0" max="90" step="1" value="{{ $filters['minDepth'] ?: '' }}" class="input" placeholder="0">
            </label>
            <label class="field">
                <span>{{ __('Product') }}</span>
                <input type="search" name="q" value="{{ $filters['search'] }}" class="input" placeholder="{{ __('Title, ASIN or SKU') }}">
            </label>
            <label class="check">
                <input type="checkbox" name="alerts" value="1" @checked($filters['alertsOnly'])>
                <span>{{ __('Alerts only') }}</span>
            </label>
        </x-filter-bar>
    </x-card>

    <x-card id="pe-table">
        @if ($events->isEmpty())
            <x-empty-state :title="__('No price events')" icon="trend-down">{{ __('Nothing matches these filters. Events appear once the prices have been checked for drops (pricing:events, hourly).') }}</x-empty-state>
        @else
            <x-data-table caption="Price events" csv="price-events.csv" copy="asin" copy-label="Copy ASINs">
                <thead>
                    <tr>
                        <x-th sort column="asin">{{ __('Product') }}</x-th>
                        <x-th sort>{{ __('Dropped') }}</x-th>
                        <x-th sort type="number">{{ __('Old') }}</x-th>
                        <x-th sort type="number">{{ __('Lowest') }}</x-th>
                        <x-th sort type="number">{{ __('Depth') }}</x-th>
                        <x-th sort type="number">{{ __('vs median') }}</x-th>
                        <x-th sort>{{ __('Status') }}</x-th>
                        <x-th sort>{{ __('Consistent with') }}</x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($events as $e)
                        <tr>
                            <td class="truncate-cell-sm" data-value="{{ $e->asin }}">
                                <a href="{{ route('tools.pricing-intelligence.timeline', ['product' => $e->product_id]) }}" title="{{ $e->title }}">{{ $e->title }}</a>
                                <div class="muted text-xs mono">{{ $e->asin }}{{ $e->sku ? ' · '.$e->sku : '' }}</div>
                            </td>
                            <td data-value="{{ $e->first_new_observed_at }}">
                                {{ $when($e->first_new_observed_at) }}
                                <div class="muted text-xs" title="{{ __('The last scan that saw the old price') }}">{{ __('after :when', ['when' => $when($e->last_old_observed_at)]) }}</div>
                            </td>
                            <td class="num" data-value="{{ $e->old_price }}">{{ $money($e->old_price) }}</td>
                            <td class="num" data-value="{{ $e->new_price }}">{{ $money($e->new_price) }}</td>
                            <td class="num" data-value="{{ $e->depth_pct }}">{{ (float) $e->depth_pct > 0 ? '−' : '' }}{{ number_format((float) $e->depth_pct, 1) }}%</td>
                            <td class="num" data-value="{{ $e->vs_30d_median_pct }}">−{{ number_format((float) $e->vs_30d_median_pct, 1) }}%</td>
                            <td data-value="{{ $e->status }}"><div class="flex flex-wrap gap-1">
                                @if ($e->status === 'open')
                                    <x-status-badge tone="bad">{{ __('Open') }}</x-status-badge>
                                @else
                                    <x-status-badge tone="mute" :icon="false">{{ $e->close_reason === 'max_age' ? __('Closed (60 days)') : __('Back :date', ['date' => \Illuminate\Support\Carbon::parse($e->ended_at)->format('M j')]) }}</x-status-badge>
                                @endif
                                @if ($e->alert)<x-status-badge tone="warn">{{ __('Alert') }}</x-status-badge>@endif
                            </div></td>
                            <td class="pe-match" data-value="{{ $e->classification ?? 'unknown' }}">@include('tools.pricing-intelligence._match', ['event' => $e])</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
            @if ($events->count() === 500)<p class="muted text-sm">{{ __('Showing the latest 500. Narrow the filters to see older ones.') }}</p>@endif
        @endif
    </x-card>
</x-layouts.app>
