{{--
    One product group: rename or reorder it, its members, and products to add
    (each showing the other groups it is already in). Members added here are
    saved as manual. The picker's search box filters the list as you type
    (resources/js/tools/amazon-sales-tracking.js); Enter searches the whole
    catalogue, since only the first 200 matches are listed.
--}}
<x-layouts.app :title="__(':group · Product groups', ['group' => $group->name])" :heading="__(':dimension: :group', ['dimension' => $group->dimension->name, 'group' => $group->name])" breadcrumb="Amazon · Sales Trends">
    <x-slot:subtitle>{{ __('Products added here are saved as added by hand; the seeder never overwrites them.') }}</x-slot:subtitle>
    <x-slot:actions>
        <a href="{{ route('tools.amazon-sales-tracking.groups.index') }}" class="btn btn-sm">{{ __('Back to groups') }}</a>
    </x-slot:actions>

    @include('tools.amazon-sales-tracking._nav')

    @if ($errors->any())
        <x-notice tone="bad" :title="__('Not saved:')">
            {{ implode(' ', $errors->all()) }}
        </x-notice>
    @endif

    <x-card :title="__('Rename or reorder')">
        <form method="post" action="{{ route('tools.amazon-sales-tracking.groups.update', $group) }}" class="filter-bar">
            @csrf
            @method('PUT')
            <label class="field">
                <span>{{ __('Name') }}</span>
                <input type="text" name="name" value="{{ old('name', $group->name) }}" class="input" maxlength="128" required>
            </label>
            <label class="field">
                <span>{{ __('Sort order') }}</span>
                <input type="number" name="sort_order" value="{{ old('sort_order', $group->sort_order) }}" class="input w-24">
            </label>
            <button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
        </form>
    </x-card>

    <div class="grid gap-4 lg:grid-cols-2">
        <x-card :title="__('Current members (:count)', ['count' => number_format($members->count())])" class="min-w-0">
            @if ($members->isEmpty())
                <x-empty-state :title="__('No products in this group yet')" icon="box">
                    {{ __('Add some from the list of products.') }}
                </x-empty-state>
            @else
                <div class="table-wrap">
                    <table class="table">
                        <caption class="sr-only">{{ __('Current members') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Product') }}</th>
                                <th scope="col">{{ __('Added by') }}</th>
                                <th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($members as $member)
                                <tr>
                                    <td>
                                        <div class="truncate-cell-sm" title="{{ $member->product->title ?? $member->asin }}">{{ $member->product->title ?? $member->asin }}</div>
                                        <div class="muted text-xs mono">{{ $member->asin }}@if ($member->product?->sku) · {{ $member->product->sku }}@endif</div>
                                    </td>
                                    <td>
                                        @if ($member->assigned_by === 'manual')
                                            <x-status-badge tone="accent" :icon="false">{{ __('Manual') }}</x-status-badge>
                                        @else
                                            <x-status-badge tone="mute" :icon="false">{{ __('Seeded') }}</x-status-badge>
                                        @endif
                                    </td>
                                    <td class="text-right">
                                        <form method="post" action="{{ route('tools.amazon-sales-tracking.groups.members.remove', [$group, $member->asin]) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm">{{ __('Remove') }}</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>

        <x-card :title="__('Add products')" class="min-w-0" id="ast-picker">
            <form method="get" action="{{ route('tools.amazon-sales-tracking.groups.show', $group) }}" class="filter-bar" role="search">
                <label class="field grow">
                    <span>{{ __('Search') }}</span>
                    <input type="search" name="q" id="ast-picker-search" value="{{ $search }}" class="input" placeholder="{{ __('ASIN, SKU or title…') }}" autocomplete="off">
                </label>
                <button type="submit" class="btn">{{ __('Search') }}</button>
                @if ($search !== '')
                    <a href="{{ route('tools.amazon-sales-tracking.groups.show', $group) }}" class="btn">{{ __('Clear') }}</a>
                @endif
            </form>

            @if ($candidates->isEmpty())
                <x-empty-state :title="$search !== '' ? __('No products match this search') : __('No other products to add')" icon="search" />
            @else
                <form method="post" action="{{ route('tools.amazon-sales-tracking.groups.members.add', $group) }}" class="flex flex-col gap-3">
                    @csrf
                    <div class="table-wrap scroll-box">
                        <table class="table" id="ast-picker-rows">
                            <caption class="sr-only">{{ __('Products to add') }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col"><span class="sr-only">{{ __('Select') }}</span></th>
                                    <th scope="col">{{ __('Product') }}</th>
                                    <th scope="col">{{ __('Already in') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($candidates as $candidate)
                                    @php
                                        $otherGroups = ($otherMemberships[$candidate->asin] ?? collect())->map(fn ($m) => $m->group->dimension->name.': '.$m->group->name);
                                    @endphp
                                    <tr data-search="{{ mb_strtolower($candidate->asin.' '.$candidate->sku.' '.$candidate->title) }}">
                                        <td>
                                            <span class="check"><input type="checkbox" name="asins[]" value="{{ $candidate->asin }}" id="ast-pick-{{ $candidate->asin }}"></span>
                                        </td>
                                        <td>
                                            <label for="ast-pick-{{ $candidate->asin }}" class="block cursor-pointer">
                                                <span class="block truncate-cell-sm" title="{{ $candidate->title }}">{{ $candidate->title }}</span>
                                                <span class="block muted text-xs mono">{{ $candidate->asin }}@if ($candidate->sku) · {{ $candidate->sku }}@endif</span>
                                            </label>
                                        </td>
                                        <td>
                                            @forelse ($otherGroups as $label)
                                                <x-status-badge tone="mute" :icon="false">{{ $label }}</x-status-badge>
                                            @empty
                                                <span class="faint">—</span>
                                            @endforelse
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                        <button type="submit" class="btn btn-primary">{{ __('Add selected') }}</button>
                        <span class="label" id="ast-picker-status" aria-live="polite"></span>
                    </div>
                </form>
            @endif
        </x-card>
    </div>

    @vite('resources/js/tools/amazon-sales-tracking.js')
</x-layouts.app>
