{{--
    The rules that sort deduction lines into categories (spec 12.1). Amazon
    doesn't document its descriptions, so these start as common wordings and
    an admin adjusts them. A line Amazon paid is always a payment.
--}}
@use('App\Deductions\Categories')
@use('App\Models\DeductionRule')
@php
    $nrpLabels = ['' => __('None'), 'freight' => __('Freight'), 'damage' => __('Damage'), 'marketing' => __('Marketing'), 'coop' => __('Co-op')];
    $money = fn ($v) => '$'.number_format((float) $v);
@endphp

@if ($uncategorised->isNotEmpty())
    <x-card id="dt-uncategorised" :title="__('Deductions no rule matches')">
        <p class="muted text-sm mt-0">{{ __('These count as "other". Add a rule below for any that belong in a category, largest first.') }}</p>
        <x-data-table caption="Uncategorised deductions" :filter="false">
            <thead><tr><x-th>{{ __('Description') }}</x-th><x-th>{{ __('Invoice type') }}</x-th><x-th class="num">{{ __('Lines') }}</x-th><x-th class="num">{{ __('Amount') }}</x-th></tr></thead>
            <tbody>
                @foreach ($uncategorised as $u)
                    <tr><td class="dt-wrap">{{ $u->description ?? '—' }}</td><td>{{ $u->invoice_type ?? '—' }}</td><td class="num">{{ $u->n }}</td><td class="num">{{ $money($u->total) }}</td></tr>
                @endforeach
            </tbody>
        </x-data-table>
    </x-card>
@endif

<x-card id="dt-rules" :title="__('Category rules')">
    <p class="muted text-sm mt-0">{{ __('Checked in priority order, lowest first; the first match decides a deduction\'s category and the Net Realized Price rate box it counts toward. Matching ignores case. Saving a rule re-sorts every line not categorised by hand.') }}</p>
    <x-data-table caption="Category rules" :filter="false">
        <thead><tr><x-th class="num">{{ __('Priority') }}</x-th><x-th>{{ __('When') }}</x-th><x-th>{{ __('Category') }}</x-th><x-th>{{ __('Rate box') }}</x-th><x-th>{{ __('Active') }}</x-th>@if ($isAdmin)<x-th></x-th>@endif</tr></thead>
        <tbody>
            @foreach ($rules as $rule)
                <tr>
                    @if ($isAdmin)
                        <td colspan="5">
                            <form method="post" action="{{ route('tools.deductions-tracker.rules.update', $rule) }}" class="flex flex-wrap items-end gap-2" id="dt-rule-{{ $rule->id }}">
                                @csrf
                                <label class="sr-only" for="dt-r{{ $rule->id }}-priority">{{ __('Priority') }}</label>
                                <input class="input input-sm w-20" type="number" min="1" max="9999" id="dt-r{{ $rule->id }}-priority" name="priority" value="{{ $rule->priority }}">
                                <label class="sr-only" for="dt-r{{ $rule->id }}-field">{{ __('Field') }}</label>
                                <select class="select select-sm" id="dt-r{{ $rule->id }}-field" name="field">@foreach (DeductionRule::FIELDS as $k => $v)<option value="{{ $k }}" @selected($rule->field === $k)>{{ __($v) }}</option>@endforeach</select>
                                <label class="sr-only" for="dt-r{{ $rule->id }}-match">{{ __('Match') }}</label>
                                <select class="select select-sm" id="dt-r{{ $rule->id }}-match" name="match">@foreach (DeductionRule::MATCHES as $k => $v)<option value="{{ $k }}" @selected($rule->match === $k)>{{ __($v) }}</option>@endforeach</select>
                                <label class="sr-only" for="dt-r{{ $rule->id }}-pattern">{{ __('Text') }}</label>
                                <input class="input input-sm dt-note" id="dt-r{{ $rule->id }}-pattern" name="pattern" value="{{ $rule->pattern }}" maxlength="80" required>
                                <label class="sr-only" for="dt-r{{ $rule->id }}-category">{{ __('Category') }}</label>
                                <select class="select select-sm" id="dt-r{{ $rule->id }}-category" name="category">@foreach (Categories::DEDUCTIONS as $c)<option value="{{ $c }}" @selected($rule->category === $c)>{{ __(Categories::LABELS[$c]) }}</option>@endforeach</select>
                                <label class="sr-only" for="dt-r{{ $rule->id }}-nrp">{{ __('Rate box') }}</label>
                                <select class="select select-sm" id="dt-r{{ $rule->id }}-nrp" name="nrp_rate_key">@foreach ($nrpLabels as $k => $v)<option value="{{ $k }}" @selected((string) $rule->nrp_rate_key === $k)>{{ $v }}</option>@endforeach</select>
                                <label class="flex items-center gap-1 text-sm"><input type="checkbox" name="active" value="1" @checked($rule->active)> {{ __('Active') }}</label>
                                <input type="hidden" name="note" value="{{ $rule->note }}">
                                <button class="btn btn-sm" type="submit">{{ __('Save') }}</button>
                            </form>
                        </td>
                        <td>
                            <form method="post" action="{{ route('tools.deductions-tracker.rules.destroy', $rule) }}">@csrf<button class="btn btn-sm btn-danger" type="submit">{{ __('Remove') }}</button></form>
                        </td>
                    @else
                        <td class="num">{{ $rule->priority }}</td>
                        <td>{{ __(DeductionRule::FIELDS[$rule->field] ?? $rule->field) }} {{ __(DeductionRule::MATCHES[$rule->match] ?? $rule->match) }} “{{ $rule->pattern }}”</td>
                        <td>{{ __(Categories::LABELS[$rule->category] ?? $rule->category) }}</td>
                        <td>{{ $nrpLabels[(string) $rule->nrp_rate_key] ?? '—' }}</td>
                        <td>{{ $rule->active ? __('Yes') : __('No') }}</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </x-data-table>
</x-card>

@if ($isAdmin)
    <x-card id="dt-rule-add" :title="__('Add a rule')">
        <form method="post" action="{{ route('tools.deductions-tracker.rules.store') }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <div class="field"><label for="dt-new-priority">{{ __('Priority') }}</label><input class="input w-24" type="number" min="1" max="9999" id="dt-new-priority" name="priority" value="{{ old('priority', 5) }}" required></div>
            <div class="field"><label for="dt-new-field">{{ __('Field') }}</label><select class="select" id="dt-new-field" name="field">@foreach (DeductionRule::FIELDS as $k => $v)<option value="{{ $k }}">{{ __($v) }}</option>@endforeach</select></div>
            <div class="field"><label for="dt-new-match">{{ __('Match') }}</label><select class="select" id="dt-new-match" name="match">@foreach (DeductionRule::MATCHES as $k => $v)<option value="{{ $k }}">{{ __($v) }}</option>@endforeach</select></div>
            <div class="field"><label for="dt-new-pattern">{{ __('Text') }}</label><input class="input" id="dt-new-pattern" name="pattern" value="{{ old('pattern') }}" maxlength="80" required></div>
            <div class="field"><label for="dt-new-category">{{ __('Category') }}</label><select class="select" id="dt-new-category" name="category">@foreach (Categories::DEDUCTIONS as $c)<option value="{{ $c }}">{{ __(Categories::LABELS[$c]) }}</option>@endforeach</select></div>
            <div class="field"><label for="dt-new-nrp">{{ __('Rate box') }}</label><select class="select" id="dt-new-nrp" name="nrp_rate_key">@foreach ($nrpLabels as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
            <button class="btn btn-primary" type="submit">{{ __('Add rule') }}</button>
        </form>
    </x-card>
@endif
