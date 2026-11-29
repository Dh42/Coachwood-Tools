{{-- Catalog Reconciliation (spec 12.3; Phase 1 plan). Every ASIN from every source and where it is missing. --}}
@php
    $tourSteps = [
        ['element' => '#cr-flags', 'intro' => __('Each count is a kind of gap. Click one to list only those ASINs. An ASIN can have several.')],
        ['element' => '#cr-table', 'intro' => __('"Seen in" lists the Amazon sources that have returned the ASIN, with the last date. An ASIN Amazon returns that isn\'t in products is "Not tracked": the old importer skipped ASINs with no vendor SKU.')],
        ['element' => '#cr-upload', 'intro' => __('Unit specs say what one unit is (form, servings, volume, weight), so prices can be compared per serving across pack sizes. Edit one from its row, or upload a CSV for many.')],
    ];
    $statusTone = ['active' => 'good', 'inactive' => 'mute', 'untracked' => 'warn'];
    $statusLabel = ['active' => __('Active'), 'inactive' => __('Inactive'), 'untracked' => __('Not tracked')];
    $sourceLabel = ['sales' => __('Sales'), 'inventory' => __('Inventory'), 'forecast' => __('Forecast'), 'purchase_orders' => __('POs'), 'price_monitor' => __('Price scan'), 'products' => __('Products')];
@endphp
<x-layouts.app title="Catalog Reconciliation" heading="Catalog Reconciliation" breadcrumb="Amazon · Data" :flash-inline="true">
    <x-slot:subtitle>{{ __('Every ASIN from Amazon\'s sales, inventory, forecast and POs, the price scan and the product list, with what each one is missing. Add or edit products on the Products page.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="cr-tour-btn" :steps="$tourSteps" />
        @can('tool.products')<a class="btn btn-sm" href="{{ route('tools.products.index') }}">{{ __('Products') }}</a>@endcan
        @if ($refreshedAt)<x-freshness-badge :updated-at="\Illuminate\Support\Carbon::parse($refreshedAt)" :stale-after-hours="26" />@endif
    </x-slot:actions>

    <x-flash-notices />

    <x-card id="cr-flags" :title="__('Gaps')">
        <div class="flex flex-wrap gap-2">
            <a class="btn btn-sm" href="{{ route('tools.catalog-reconciliation.index') }}" @if (! $filters['flag']) aria-current="page" @endif>{{ __('All :n ASINs', ['n' => $total]) }}</a>
            @foreach ($flags as $key => $label)
                <a class="btn btn-sm" href="{{ route('tools.catalog-reconciliation.index', ['flag' => $key]) }}" @if ($filters['flag'] === $key) aria-current="page" @endif>
                    {{ $label }} <x-status-badge :tone="$counts[$key] > 0 ? 'warn' : 'good'" :icon="false">{{ $counts[$key] }}</x-status-badge>
                </a>
            @endforeach
        </div>
    </x-card>

    <x-card id="cr-table">
        <x-filter-bar :action="route('tools.catalog-reconciliation.index')">
            @if ($filters['flag'])<input type="hidden" name="flag" value="{{ $filters['flag'] }}">@endif
            <label class="field">
                <span>{{ __('Status') }}</span>
                <select name="status" class="select">
                    <option value="">{{ __('Any') }}</option>
                    @foreach ($statusLabel as $value => $label)
                        <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="field">
                <span>{{ __('Product') }}</span>
                <input type="search" name="q" value="{{ $filters['search'] }}" class="input" placeholder="{{ __('Title, ASIN or SKU') }}">
            </label>
        </x-filter-bar>

        @if ($rows->isEmpty())
            <x-empty-state :title="$total === 0 ? __('No ASINs yet') : __('Nothing matches')" icon="list">
                {{ $total === 0 ? __('ASINs appear once products are copied from the old app and catalog:refresh has run (daily at 13:30 UTC).') : __('No ASIN has this gap with these filters.') }}
            </x-empty-state>
        @else
            <x-data-table caption="ASINs and their gaps" csv="catalog-reconciliation.csv" copy="asin">
                <thead>
                    <tr>
                        <x-th sort column="asin">{{ __('Product') }}</x-th>
                        <x-th sort>{{ __('Status') }}</x-th>
                        <x-th sort>{{ __('Family') }}</x-th>
                        <x-th sort type="number">{{ __('Units, 90 days') }}</x-th>
                        <x-th>{{ __('Seen in') }}</x-th>
                        <x-th>{{ __('Gaps') }}</x-th>
                        <x-th>{{ __('Unit spec') }}</x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $r)
                        <tr>
                            <td class="truncate-cell-sm" data-value="{{ $r->asin }}">
                                <span title="{{ $r->title }}">{{ $r->title ?? __('(not in products)') }}</span>
                                <div class="muted text-xs mono">{{ $r->asin }}{{ $r->sku ? ' · '.$r->sku : '' }}</div>
                            </td>
                            <td data-value="{{ $r->status }}"><x-status-badge :tone="$statusTone[$r->status]" :icon="false">{{ $statusLabel[$r->status] }}</x-status-badge></td>
                            <td>{{ $r->family ?? '—' }}</td>
                            <td class="num" data-value="{{ $r->units_90d ?? -1 }}">{{ $r->units_90d === null ? '—' : number_format($r->units_90d) }}</td>
                            <td class="text-xs cr-seen">
                                @forelse ($r->sources as $source => $date)
                                    <span title="{{ __('Last :date', ['date' => $date]) }}">{{ $sourceLabel[$source] ?? $source }}</span>@if (! $loop->last), @endif
                                @empty
                                    —
                                @endforelse
                            </td>
                            <td class="cr-gaps" data-value="{{ count($r->flags) }}"><div class="flex flex-wrap gap-1">
                                @forelse ($r->flags as $flag)
                                    <x-status-badge tone="warn" :icon="false" :title="$flags[$flag]">{{ \App\Amazon\Catalog\CatalogReconciliation::SHORT[$flag] }}</x-status-badge>
                                @empty
                                    <span class="muted text-sm">{{ __('None') }}</span>
                                @endforelse
                            </div></td>
                            <td>
                                <a class="btn btn-sm" href="{{ route('tools.catalog-reconciliation.unit-spec.edit', $r->asin) }}">{{ $r->spec ? __('Edit') : __('Add') }}</a>
                                @if ($r->status === 'untracked' && $productsEditable)
                                    <a class="btn btn-sm" href="{{ route('tools.products.index', ['asin' => $r->asin]) }}#pr-add">{{ __('Add product') }}</a>
                                @endif
                                @if ($r->spec)<div class="muted text-xs">{{ collect([$r->spec->form, $r->spec->units_per_pack ? $r->spec->units_per_pack.' × '.($r->spec->unit_basis ?? '?') : null])->filter()->implode(' · ') }}</div>@endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>

    <x-card id="cr-upload" :title="__('Upload unit specs')">
        <p class="muted text-sm">{{ __('A CSV with a header row. "asin" is required; the other columns are optional and a column left out keeps its current value: form, flavour, gtin, unit_basis, units_per_pack, total_servings, total_volume_ml, net_weight_g, ship_weight_g.') }}</p>
        <p class="muted text-sm">{{ __('form is one of: tub, stick pack, RTD, bar, capsule, other. unit_basis is one of: serving, ml, gram.') }}</p>
        <form method="post" action="{{ route('tools.catalog-reconciliation.unit-specs.upload') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-2">
            @csrf
            <div class="field">
                <label for="file">{{ __('CSV file') }}</label>
                <input class="input" type="file" id="file" name="file" accept=".csv,text/csv" required>
                @error('file')<p class="field-error"><x-icon name="alert" size="sm" />{{ $message }}</p>@enderror
            </div>
            <button type="submit" class="btn btn-primary">{{ __('Upload') }}</button>
        </form>
    </x-card>
</x-layouts.app>
