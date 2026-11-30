{{--
    Amazon Sales Trends: dimensions and the groups in each. Products moved to
    this app, so groups are edited only here now. Manual edits are saved as
    assigned_by = manual, which the seeder never overwrites.
--}}
<x-layouts.app title="Product groups" heading="Product groups" breadcrumb="Amazon · Sales Trends">
    <x-slot:subtitle>{{ __('Products moved to this app, so product groups are edited only here now.') }}</x-slot:subtitle>

    @include('tools.amazon-sales-tracking._nav')

    @if ($errors->any())
        <x-notice tone="bad" :title="__('Not saved:')">
            {{ implode(' ', $errors->all()) }}
        </x-notice>
    @endif

    <x-card id="ast-new-dimension" :title="__('New dimension')">
        <form method="post" action="{{ route('tools.amazon-sales-tracking.groups.dimensions.store') }}" class="filter-bar">
            @csrf
            <label class="field">
                <span>{{ __('Name') }}</span>
                <input type="text" name="name" class="input" maxlength="64" placeholder="{{ __('e.g. Packaging') }}" required>
            </label>
            <button type="submit" class="btn btn-primary">{{ __('Add dimension') }}</button>
        </form>
    </x-card>

    @forelse ($dimensions as $dimension)
        <x-card :title="$dimension->name">
            <x-slot:actions>
                <button type="button" class="btn btn-sm" data-modal-open="new-group-{{ $dimension->id }}">{{ __('New group') }}</button>
            </x-slot:actions>

            <x-modal id="new-group-{{ $dimension->id }}" :title="__('New group in :dimension', ['dimension' => $dimension->name])">
                <form method="post" action="{{ route('tools.amazon-sales-tracking.groups.store') }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dimension_id" value="{{ $dimension->id }}">
                    <label class="field">
                        <span>{{ __('Name') }}</span>
                        <input type="text" name="name" class="input" maxlength="128" required>
                    </label>
                    <div class="modal-foot">
                        <button type="button" class="btn" data-modal-close>{{ __('Cancel') }}</button>
                        <button type="submit" class="btn btn-primary">{{ __('Add group') }}</button>
                    </div>
                </form>
            </x-modal>

            @if ($dimension->groups->isEmpty())
                <x-empty-state :title="__('No groups in this dimension yet')" icon="layers" />
            @else
                <div class="table-wrap">
                    <table class="table">
                        <caption class="sr-only">{{ __(':dimension groups', ['dimension' => $dimension->name]) }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Group') }}</th>
                                <th scope="col" class="num">{{ __('Members') }}</th>
                                <th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($dimension->groups as $group)
                                <tr>
                                    <td>
                                        <a href="{{ route('tools.amazon-sales-tracking.groups.show', $group) }}">{{ $group->name }}</a>
                                    </td>
                                    <td class="num">{{ number_format($group->members_count) }}</td>
                                    <td class="text-right">
                                        <div class="flex justify-end gap-2">
                                            <a href="{{ route('tools.amazon-sales-tracking.groups.show', $group) }}" class="btn btn-sm">{{ __('Edit membership') }}</a>
                                            <button type="button" class="btn btn-sm" data-modal-open="delete-group-{{ $group->id }}">{{ __('Delete') }}</button>
                                        </div>
                                        <x-modal id="delete-group-{{ $group->id }}" :title="__('Delete :name?', ['name' => $group->name])" class="text-left">
                                            <p class="text-sm">{{ trans_choice('This removes the group and its :count product membership. It cannot be undone.|This removes the group and all :count product memberships in it. It cannot be undone.', $group->members_count, ['count' => number_format($group->members_count)]) }}</p>
                                            <x-slot:footer>
                                                <button type="button" class="btn" data-modal-close>{{ __('Cancel') }}</button>
                                                <form method="post" action="{{ route('tools.amazon-sales-tracking.groups.destroy', $group) }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-danger">{{ __('Delete group') }}</button>
                                                </form>
                                            </x-slot:footer>
                                        </x-modal>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @empty
        <x-card>
            <x-empty-state :title="__('No dimensions yet')" icon="layers">
                {{ __('Add a dimension above (flavour, format, size, product line…), then the groups in it.') }}
            </x-empty-state>
        </x-card>
    @endforelse
</x-layouts.app>
