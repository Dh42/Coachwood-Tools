{{-- Every payment line, newest payment first, 100 a page. --}}
@use('App\Deductions\Categories')
@php
    $money = fn ($v) => $v === null ? '—' : ((float) $v < 0 ? '-' : '').'$'.number_format(abs((float) $v), 2);
    $tone = ['undisputed' => 'warn', 'disputed' => 'info', 'won' => 'good', 'lost' => 'bad', 'accepted' => 'mute'];
@endphp
<x-card id="dt-lines">
    <form method="get" class="flex flex-wrap items-end gap-3 mb-3">
        <input type="hidden" name="tab" value="lines">
        <div class="field">
            <label for="dt-l-category">{{ __('Category') }}</label>
            <select class="select" id="dt-l-category" name="category">
                <option value="">{{ __('Every category') }}</option>
                @foreach (Categories::LABELS as $k => $v)<option value="{{ $k }}" @selected($category === $k)>{{ __($v) }}</option>@endforeach
            </select>
        </div>
        <div class="field">
            <label for="dt-l-month">{{ __('Payment month') }}</label>
            <select class="select" id="dt-l-month" name="month">
                <option value="">{{ __('Any month') }}</option>
                @foreach ($months as $m)<option value="{{ $m }}" @selected($month === $m)>{{ \Illuminate\Support\Carbon::parse($m.'-01')->format('M Y') }}</option>@endforeach
            </select>
        </div>
        <div class="field">
            <label for="dt-l-q">{{ __('Invoice, payment or description') }}</label>
            <input class="input" type="search" id="dt-l-q" name="q" value="{{ $search }}" maxlength="80">
        </div>
        <button class="btn btn-sm" type="submit">{{ __('Show') }}</button>
    </form>

    @if ($lines->isEmpty())
        <x-empty-state :title="__('No lines')" icon="search">{{ __('Nothing matches.') }}</x-empty-state>
    @else
        <x-data-table caption="Payment lines" csv="remittance-lines.csv">
            <thead>
                <tr>
                    <x-th sort>{{ __('Paid') }}</x-th>
                    <x-th sort>{{ __('Payment') }}</x-th>
                    <x-th sort>{{ __('Invoice') }}</x-th>
                    <x-th>{{ __('Description') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Amount') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Terms discount') }}</x-th>
                    <x-th sort>{{ __('Category') }}</x-th>
                    <x-th sort>{{ __('Dispute') }}</x-th>
                    <x-th></x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr>
                        <td data-value="{{ $line->payment_date }}">{{ \Illuminate\Support\Carbon::parse($line->payment_date)->format('M j, Y') }}</td>
                        <td class="mono text-xs">{{ $line->payment_number ?? '—' }} @if ($line->source === 'upload')<x-status-badge tone="mute" :icon="false">{{ __('upload') }}</x-status-badge>@endif</td>
                        <td class="mono text-xs">{{ $line->invoice_number ?? '—' }}<div class="muted">{{ $line->invoice_type }}</div></td>
                        <td class="dt-wrap text-sm">{{ $line->description ?? '—' }}</td>
                        <td class="num {{ $line->amount < 0 ? 'text-bad' : '' }}" data-value="{{ $line->amount }}">{{ $money($line->amount) }}</td>
                        <td class="num" data-value="{{ $line->terms_discount ?? 0 }}">{{ $line->terms_discount ? $money($line->terms_discount) : '—' }}</td>
                        <td>
                            {{ __(Categories::LABELS[$line->category] ?? $line->category) }}
                            @if ($line->category_source === 'manual')<div class="muted text-xs">{{ __('set by hand') }}</div>@endif
                        </td>
                        <td>
                            @if ($line->dispute_status)
                                <x-status-badge :tone="$tone[$line->dispute_status] ?? 'mute'" :icon="false">{{ __(Categories::DISPUTE_STATUSES[$line->dispute_status] ?? $line->dispute_status) }}</x-status-badge>
                                @if ($line->dispute_note)<div class="muted text-xs">{{ \Illuminate\Support\Str::limit($line->dispute_note, 60) }}</div>@endif
                            @else
                                <span class="faint">—</span>
                            @endif
                        </td>
                        <td>@if ($line->category !== Categories::PAYMENT || $isAdmin)@include('tools.deductions-tracker._line-form', ['line' => $line])@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
        <x-pagination :paginator="$lines" />
    @endif
</x-card>
