{{-- One product (Products; decision 2026-11-29). --}}
<x-layouts.app title="Product" :heading="$product->asin" breadcrumb="Amazon · Products" :flash-inline="true">
    <x-slot:subtitle>{{ $product->title }}</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-sm" href="{{ route('tools.catalog-reconciliation.unit-spec.edit', $product->asin) }}">{{ __('Unit spec') }}</a>
        <a class="btn btn-sm" href="{{ route('tools.products.index') }}">{{ __('Back to the list') }}</a>
    </x-slot:actions>

    <x-flash-notices />

    @unless ($editable)
        <x-notice tone="info" :title="__('Read-only for now')">{{ __('Edit products in the old app until the products group moves (cutover:move products).') }}</x-notice>
    @endunless

    <x-card :title="__('Product')">
        <form method="post" action="{{ route('tools.products.update', $product) }}" class="flex flex-col gap-4">
            @csrf
            @method('put')
            <fieldset class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" @disabled(! $editable)>
                <legend class="sr-only">{{ __('Product details') }}</legend>
                <x-form-field name="asin" :label="__('ASIN')" :value="old('asin', $product->asin)" maxlength="20" required />
                <x-form-field name="sku" :label="__('Vendor SKU')" :value="old('sku', $product->sku)" maxlength="40" required />
                <x-form-field name="title" :label="__('Title')" :value="old('title', $product->title)" maxlength="255" required />
                <x-form-field name="type" :label="__('Product type')" :value="old('type', $product->type)" maxlength="60" required />
                <x-form-field name="list_price" type="number" step="0.01" min="0" :label="__('List price')" :value="old('list_price', $product->list_price)" />
                <x-form-field name="cost" type="number" step="0.01" min="0" :label="__('Cost')" :value="old('cost', $product->cost)" />
                <x-form-field name="cogs" type="number" step="0.01" min="0" :label="__('COGS')" :value="old('cogs', $product->cogs)" />
                <x-form-field name="case_pack" type="number" step="1" min="1" :label="__('Case pack')" :value="old('case_pack', $casePack)" :hint="__('A change starts today; the old value is kept for earlier dates.')" />
            </fieldset>
            @if ($editable)<div><button type="submit" class="btn btn-primary">{{ __('Save product') }}</button></div>@endif
        </form>
        <p class="muted text-sm">{{ $product->active ? __('Active.') : __('Inactive (retired): its history is kept.') }} {{ __('Activate or retire it from the list.') }}</p>
    </x-card>

    <x-card :title="__('Product groups')">
        @if ($groups->isEmpty())
            <p class="muted text-sm">{{ __('Not in any group yet. The Vendor Central import fills these in for new products.') }}</p>
        @else
            <dl class="grid gap-2 sm:grid-cols-2">
                @foreach ($groups as $g)
                    <div><dt class="muted text-xs">{{ $g->dimension }}</dt><dd>{{ $g->group }}</dd></div>
                @endforeach
            </dl>
        @endif
    </x-card>
</x-layouts.app>
