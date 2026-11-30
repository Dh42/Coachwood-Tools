{{--
    Amazon Sales Trends: every child ASIN with the groups it is in, filterable
    to the products not yet in any group of one dimension.
--}}
<x-layouts.app title="Products · Amazon Sales Trends" heading="Products and their groups" breadcrumb="Amazon · Sales Trends">
    <x-slot:subtitle>{{ __('Every product with the groups it is in. Filter to a dimension to find the products not yet in any of its groups.') }}</x-slot:subtitle>

    @include('tools.amazon-sales-tracking._nav')

    <x-card>
        <x-filter-bar :action="route('tools.amazon-sales-tracking.products.index')" :submit="__('Filter')">
            <label class="field">
                <span>{{ __('Search') }}</span>
                <input type="search" name="q" value="{{ $search }}" class="input" placeholder="{{ __('ASIN, SKU or title…') }}">
            </label>
            <label class="field">
                <span>{{ __('Not in any group of') }}</span>
                <select name="unassigned_in" class="input">
                    <option value="">{{ __('Any dimension') }}</option>
                    @foreach ($dimensions as $dimension)
                        <option value="{{ $dimension->slug }}" @selected($unassignedDimensionSlug === $dimension->slug)>{{ $dimension->name }}</option>
                    @endforeach
                </select>
            </label>
            @if ($search !== '' || $unassignedDimensionSlug !== '')
                <x-slot:actions>
                    <a href="{{ route('tools.amazon-sales-tracking.products.index') }}" class="btn">{{ __('Clear') }}</a>
                </x-slot:actions>
            @endif
        </x-filter-bar>
    </x-card>

    <x-card :title="trans_choice(':count product|:count products', $products->count(), ['count' => number_format($products->count())])">
        @if ($products->isEmpty())
            <x-empty-state :title="__('No products match this filter')" icon="search" />
        @else
            <p class="muted text-sm">{{ __('Highlighted groups were added by hand; the others came from the seeder. Hover a group for its dimension.') }}</p>
            <x-data-table :caption="__('Products and their groups')" csv="sales-trends-products.csv" copy="asin">
                <thead>
                    <tr>
                        <x-th sort column="asin">{{ __('Product') }}</x-th>
                        <th scope="col">{{ __('Groups') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($products as $product)
                        <tr>
                            <td data-value="{{ $product->asin }}">
                                <div class="truncate-cell" title="{{ $product->title }}">{{ $product->title }}</div>
                                <div class="muted text-xs mono">{{ $product->asin }}@if ($product->sku) · {{ $product->sku }}@endif</div>
                            </td>
                            <td>
                                <div class="flex flex-wrap gap-1">
                                    @forelse ($product->groupMemberships as $membership)
                                        <x-status-badge :tone="$membership->assigned_by === 'manual' ? 'accent' : 'mute'" :icon="false"
                                                        title="{{ $membership->group->dimension->name }}: {{ $membership->assigned_by === 'manual' ? __('added by hand') : __('seeded') }}">{{ $membership->group->name }}</x-status-badge>
                                    @empty
                                        <span class="muted text-sm">{{ __('In no group') }}</span>
                                    @endforelse
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>
</x-layouts.app>
