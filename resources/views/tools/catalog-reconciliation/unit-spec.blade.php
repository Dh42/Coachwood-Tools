{{-- One ASIN's unit spec (spec 7.3; Phase 1 plan). --}}
@php
    $value = fn (string $field) => old($field, $spec->{$field} ?? ($suggested[$field] ?? null));
    $number = fn ($v) => $v === null || $v === '' ? null : (str_contains((string) $v, '.') ? rtrim(rtrim((string) $v, '0'), '.') : (string) $v);
@endphp
<x-layouts.app title="Unit spec" :heading="__('Unit spec: :asin', ['asin' => $asin])" breadcrumb="Amazon · Catalog Reconciliation" :flash-inline="true">
    <x-slot:subtitle>{{ $product?->title ?? __('This ASIN is not in products.') }}</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-sm" href="{{ route('tools.catalog-reconciliation.index') }}">{{ __('Back to the list') }}</a>
    </x-slot:actions>

    <x-flash-notices />

    @if ($spec === null && array_filter($suggested))
        <x-notice tone="info">{{ __('Form and flavour are filled in from the old app\'s product groups. Check them before saving.') }}</x-notice>
    @endif

    <x-card :title="__('What one unit is')">
        <p class="muted text-sm">{{ __('Used to compare prices per serving, millilitre or gram across pack sizes. Saving a change on a later day keeps the old spec in the history below.') }}</p>
        <form method="post" action="{{ route('tools.catalog-reconciliation.unit-spec.update', $asin) }}" class="flex flex-col gap-4">
            @csrf
            @method('put')
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div class="field">
                    <label for="form">{{ __('Form') }}</label>
                    <select class="select" id="form" name="form">
                        <option value="">{{ __('Not set') }}</option>
                        @foreach ($forms as $f)
                            <option value="{{ $f }}" @selected($value('form') === $f)>{{ $f }}</option>
                        @endforeach
                    </select>
                    @error('form')<p class="field-error"><x-icon name="alert" size="sm" />{{ $message }}</p>@enderror
                </div>
                <x-form-field name="flavour" :label="__('Flavour')" :value="$value('flavour')" maxlength="80" />
                <x-form-field name="gtin" :label="__('GTIN (UPC or EAN)')" :value="$value('gtin')" inputmode="numeric" />
                <div class="field">
                    <label for="unit_basis">{{ __('Unit basis') }}</label>
                    <select class="select" id="unit_basis" name="unit_basis">
                        <option value="">{{ __('Not set') }}</option>
                        @foreach ($bases as $b)
                            <option value="{{ $b }}" @selected($value('unit_basis') === $b)>{{ $b }}</option>
                        @endforeach
                    </select>
                    @error('unit_basis')<p class="field-error"><x-icon name="alert" size="sm" />{{ $message }}</p>@enderror
                </div>
                <x-form-field name="units_per_pack" type="number" min="1" step="1" :label="__('Units per pack')" :value="$value('units_per_pack')" :hint="__('E.g. 12 for a 12-pack of cans, 1 for a tub.')" />
                <x-form-field name="total_servings" type="number" min="0" step="0.01" :label="__('Total servings')" :value="$number($value('total_servings'))" />
                <x-form-field name="total_volume_ml" type="number" min="0" step="0.01" :label="__('Total volume (ml)')" :value="$number($value('total_volume_ml'))" />
                <x-form-field name="net_weight_g" type="number" min="0" step="0.01" :label="__('Net weight (g)')" :value="$number($value('net_weight_g'))" />
                <x-form-field name="ship_weight_g" type="number" min="0" step="0.01" :label="__('Shipping weight (g)')" :value="$number($value('ship_weight_g'))" :hint="__('The packed weight Amazon ships. Net PPM\'s weight signal uses it in Phase 3.')" />
            </div>
            <div><button type="submit" class="btn btn-primary">{{ __('Save unit spec') }}</button></div>
        </form>
        @if ($spec)
            <p class="muted text-xs">{{ __('Current since :date.', ['date' => \Illuminate\Support\Carbon::parse($spec->valid_from)->format('M j, Y')]) }}</p>
        @endif
    </x-card>

    @if ($history->isNotEmpty())
        <x-card :title="__('Earlier specs')">
            <x-data-table caption="Earlier unit specs" :filter="false">
                <thead><tr><x-th>{{ __('From') }}</x-th><x-th>{{ __('To') }}</x-th><x-th>{{ __('Form') }}</x-th><x-th type="number">{{ __('Units per pack') }}</x-th><x-th>{{ __('Basis') }}</x-th><x-th type="number">{{ __('Servings') }}</x-th></tr></thead>
                <tbody>
                    @foreach ($history as $h)
                        <tr>
                            <td>{{ $h->valid_from }}</td>
                            <td>{{ $h->valid_to }}</td>
                            <td>{{ $h->form ?? '—' }}</td>
                            <td class="num">{{ $h->units_per_pack ?? '—' }}</td>
                            <td>{{ $h->unit_basis ?? '—' }}</td>
                            <td class="num">{{ $number($h->total_servings) ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        </x-card>
    @endif
</x-layouts.app>
