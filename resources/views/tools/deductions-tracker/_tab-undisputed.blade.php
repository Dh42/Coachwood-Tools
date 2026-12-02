{{-- Deductions nobody has disputed yet, oldest first, with their age (spec 12.1; decision 2026-12-01). --}}
@use('App\Deductions\Categories')
@php
    $money = fn ($v) => '$'.number_format(abs((float) $v), 2);
@endphp
<x-card id="dt-undisputed">
    <p class="muted text-sm mt-0">{{ __('Disputes are filed in Vendor Central; record the outcome here. Co-op and advertising start as accepted, since they\'re in the vendor terms. Age is days since Amazon\'s payment.') }}</p>
    <form method="get" class="flex flex-wrap items-end gap-3 mb-3">
        <input type="hidden" name="tab" value="undisputed">
        <div class="field">
            <label for="dt-u-category">{{ __('Category') }}</label>
            <select class="select" id="dt-u-category" name="category" onchange="this.form.submit()">
                <option value="">{{ __('Every deduction') }}</option>
                @foreach (Categories::DEDUCTIONS as $c)<option value="{{ $c }}" @selected($category === $c)>{{ __(Categories::LABELS[$c]) }}</option>@endforeach
            </select>
        </div>
        <noscript><button class="btn btn-sm" type="submit">{{ __('Show') }}</button></noscript>
    </form>

    @if ($lines->isEmpty())
        <x-empty-state :title="__('Nothing waiting')" icon="check">{{ __('Every deduction has a dispute status.') }}</x-empty-state>
    @else
        <x-data-table caption="Deductions not disputed" csv="deductions-not-disputed.csv">
            <thead>
                <tr>
                    <x-th sort type="number" class="num">{{ __('Age (days)') }}</x-th>
                    <x-th sort>{{ __('Category') }}</x-th>
                    <x-th sort>{{ __('Invoice') }}</x-th>
                    <x-th>{{ __('Description') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Amount') }}</x-th>
                    <x-th sort>{{ __('Paid') }}</x-th>
                    <x-th>{{ __('Dispute') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr>
                        <td class="num {{ in_array($line->category, Categories::DISPUTABLE, true) && $line->age_days >= 21 ? 'text-bad font-semibold' : '' }}" data-value="{{ $line->age_days }}">{{ $line->age_days }}</td>
                        <td>{{ __(Categories::LABELS[$line->category] ?? $line->category) }}</td>
                        <td class="mono text-xs">{{ $line->invoice_number ?? '—' }}</td>
                        <td class="dt-wrap text-sm">{{ $line->description ?? '—' }}</td>
                        <td class="num" data-value="{{ abs((float) $line->amount) }}">{{ $money($line->amount) }}</td>
                        <td data-value="{{ $line->payment_date }}">{{ \Illuminate\Support\Carbon::parse($line->payment_date)->format('M j, Y') }}</td>
                        <td>@include('tools.deductions-tracker._line-form', ['line' => $line])</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
