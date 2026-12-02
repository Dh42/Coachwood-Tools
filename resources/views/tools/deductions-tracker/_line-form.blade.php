{{-- One line's dispute status and note; an admin can also change its category. $line, $isAdmin. --}}
<form method="post" action="{{ route('tools.deductions-tracker.lines.update', $line->id) }}" class="flex flex-wrap items-end gap-2">
    @csrf
    @if ($line->category !== \App\Deductions\Categories::PAYMENT)
        <label class="sr-only" for="dt-status-{{ $line->id }}">{{ __('Dispute status') }}</label>
        <select class="select select-sm" id="dt-status-{{ $line->id }}" name="dispute_status">
            @foreach (\App\Deductions\Categories::DISPUTE_STATUSES as $k => $v)
                <option value="{{ $k }}" @selected($line->dispute_status === $k)>{{ __($v) }}</option>
            @endforeach
        </select>
        <label class="sr-only" for="dt-note-{{ $line->id }}">{{ __('Note') }}</label>
        <input class="input input-sm dt-note" id="dt-note-{{ $line->id }}" name="dispute_note" value="{{ $line->dispute_note }}" placeholder="{{ __('Note, e.g. the case ID') }}" maxlength="2000">
    @endif
    @if ($isAdmin)
        <label class="sr-only" for="dt-cat-{{ $line->id }}">{{ __('Category') }}</label>
        <select class="select select-sm" id="dt-cat-{{ $line->id }}" name="category">
            @foreach (\App\Deductions\Categories::LABELS as $k => $v)
                <option value="{{ $k }}" @selected($line->category === $k)>{{ __($v) }}</option>
            @endforeach
        </select>
    @endif
    <button class="btn btn-sm" type="submit">{{ __('Save') }}</button>
</form>
