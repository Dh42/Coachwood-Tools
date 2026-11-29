{{-- Products: the Vendor Central product list, ported from the old Price Monitor products page (decision 2026-11-29). --}}
@php
    $tourSteps = [
        ['element' => '#pr-table', 'intro' => __('Every Vendor Central product. Inactive ones are retired, not deleted: their history is kept. Edit a product to change its SKU, prices, COGS or case pack.')],
        ['element' => '#pr-import', 'intro' => __('Upload an unmodified Vendor Central bulk listing export. It updates SKU, title, type, list price and cost by ASIN and adds new products, but never changes Active or COGS.')],
        ['element' => '#pr-add', 'intro' => __('Add one product by hand. An ASIN Catalog Reconciliation lists as "Not tracked" has an Add link that fills in the ASIN here.')],
    ];
    $money = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 2);
@endphp
<x-layouts.app title="Products" heading="Products" breadcrumb="Amazon · Data" :flash-inline="true">
    <x-slot:subtitle>{{ __('The Vendor Central (Amazon.ca) product list that every Amazon tool reads. Retiring a product keeps its history.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="pr-tour-btn" :steps="$tourSteps" />
        <a class="btn btn-sm" href="{{ route('tools.catalog-reconciliation.index') }}">{{ __('Catalog Reconciliation') }}</a>
        @if ($updatedAt)<x-freshness-badge :updated-at="\Illuminate\Support\Carbon::parse($updatedAt)" :stale-after-hours="24 * 30" />@endif
    </x-slot:actions>

    <x-flash-notices />

    @unless ($editable)
        <x-notice tone="info" :title="__('Read-only for now')">{{ __('This list is still copied from the old app every night, so it can\'t be changed here yet. Edit products in the old app until the products group moves (cutover:move products).') }}</x-notice>
    @endunless

    <x-card id="pr-table">
        @if ($products->isEmpty())
            <x-empty-state :title="__('No products yet')" icon="box">{{ __('Products appear once they are copied from the old app, imported from a Vendor Central export, or added below.') }}</x-empty-state>
        @else
            <x-data-table caption="Products" csv="products.csv" copy="asin">
                <thead>
                    <tr>
                        <x-th sort column="asin">{{ __('Product') }}</x-th>
                        <x-th sort>{{ __('Type') }}</x-th>
                        <x-th sort type="number">{{ __('List') }}</x-th>
                        <x-th sort type="number">{{ __('Cost') }}</x-th>
                        <x-th sort type="number">{{ __('COGS') }}</x-th>
                        <x-th sort type="number">{{ __('Case pack') }}</x-th>
                        <x-th sort>{{ __('Status') }}</x-th>
                        <x-th>{{ __('Actions') }}</x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($products as $p)
                        <tr>
                            <td class="truncate-cell-sm" data-value="{{ $p->asin }}">
                                <span title="{{ $p->title }}">{{ $p->title }}</span>
                                <div class="muted text-xs mono">{{ $p->asin }}{{ $p->sku ? ' · '.$p->sku : ' · '.__('no SKU') }}</div>
                            </td>
                            <td class="mono text-xs">{{ $p->type }}</td>
                            <td class="num" data-value="{{ $p->list_price ?? -1 }}">{{ $money($p->list_price) }}</td>
                            <td class="num" data-value="{{ $p->cost ?? -1 }}">{{ $money($p->cost) }}</td>
                            <td class="num" data-value="{{ $p->cogs ?? -1 }}">{{ $money($p->cogs) }}</td>
                            <td class="num" data-value="{{ $casePacks[$p->asin] ?? -1 }}">{{ isset($casePacks[$p->asin]) ? number_format($casePacks[$p->asin]) : '—' }}</td>
                            <td data-value="{{ $p->active ? 1 : 0 }}">
                                @if ($p->active)<x-status-badge tone="good" :icon="false">{{ __('Active') }}</x-status-badge>@else<x-status-badge tone="mute" :icon="false">{{ __('Inactive') }}</x-status-badge>@endif
                            </td>
                            <td>
                                <div class="flex flex-wrap gap-1">
                                    <a class="btn btn-sm" href="{{ route('tools.products.edit', $p) }}">{{ $editable ? __('Edit') : __('View') }}</a>
                                    @if ($editable)
                                        <form method="post" action="{{ route('tools.products.toggle-active', $p) }}">
                                            @csrf
                                            @method('patch')
                                            <button type="submit" class="btn btn-sm">{{ $p->active ? __('Deactivate') : __('Reactivate') }}</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>

    @if ($editable)
        <div class="grid gap-4 lg:grid-cols-2">
            <x-card id="pr-import" :title="__('Import a Vendor Central export')">
                <p class="muted text-sm">{{ __('An unmodified Vendor Central bulk listing export (.xlsm or .xlsx). Matched by ASIN: it refreshes SKU, title, type, list price and cost, and adds new products (active only if they have a SKU). Active and COGS are never changed. Product groups are filled in for new products.') }}</p>
                <form method="post" action="{{ route('tools.products.import') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-2">
                    @csrf
                    <div class="field">
                        <label for="catalog_file">{{ __('Export file') }}</label>
                        <input class="input" type="file" id="catalog_file" name="catalog_file" accept=".xlsm,.xlsx" required>
                        @error('catalog_file')<p class="field-error"><x-icon name="alert" size="sm" />{{ $message }}</p>@enderror
                    </div>
                    <button type="submit" class="btn btn-primary">{{ __('Import') }}</button>
                </form>
            </x-card>

            <x-card id="pr-add" :title="__('Add a product')">
                <form method="post" action="{{ route('tools.products.store') }}" class="flex flex-col gap-3">
                    @csrf
                    <div class="grid gap-3 sm:grid-cols-2">
                        <x-form-field name="asin" :label="__('ASIN')" :value="old('asin', $prefill)" maxlength="20" required />
                        <x-form-field name="sku" :label="__('Vendor SKU')" :value="old('sku')" maxlength="40" required />
                        <x-form-field name="title" :label="__('Title')" :value="old('title')" maxlength="255" required />
                        <x-form-field name="type" :label="__('Product type')" :value="old('type')" maxlength="60" required :hint="__('Amazon\'s, e.g. DRINK_FLAVORED.')" />
                        <x-form-field name="list_price" type="number" step="0.01" min="0" :label="__('List price')" :value="old('list_price')" />
                        <x-form-field name="cost" type="number" step="0.01" min="0" :label="__('Cost')" :value="old('cost')" />
                        <x-form-field name="cogs" type="number" step="0.01" min="0" :label="__('COGS')" :value="old('cogs')" />
                        <x-form-field name="case_pack" type="number" step="1" min="1" :label="__('Case pack')" :value="old('case_pack')" />
                    </div>
                    <div><button type="submit" class="btn btn-primary">{{ __('Add product') }}</button></div>
                </form>
            </x-card>
        </div>
    @endif
</x-layouts.app>
