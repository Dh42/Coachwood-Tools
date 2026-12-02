{{-- The ranked incidents (spec 11.4). Non-admins don't see incidents from rules in shadow. --}}
@php
    $money = fn ($v) => $v === null ? '—' : '$'.number_format($v);
    $statusTone = ['open' => 'bad', 'acknowledged' => 'warn', 'resolved' => 'good'];
@endphp
<x-card id="cc-incidents">
    <form method="get" class="flex flex-wrap items-end gap-3 mb-3">
        <input type="hidden" name="tab" value="incidents">
        <div class="field">
            <label for="cc-status">{{ __('Status') }}</label>
            <select class="select" id="cc-status" name="status" onchange="this.form.submit()">
                @foreach (['unresolved' => __('Open and acknowledged'), 'resolved' => __('Resolved'), 'all' => __('All')] as $k => $v)
                    <option value="{{ $k }}" @selected($status === $k)>{{ $v }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label for="cc-type">{{ __('Rule') }}</label>
            <select class="select" id="cc-type" name="type" onchange="this.form.submit()">
                <option value="">{{ __('Every rule') }}</option>
                @foreach ($labels as $k => $v)<option value="{{ $k }}" @selected($type === $k)>{{ $v }}</option>@endforeach
            </select>
        </div>
        <noscript><button class="btn btn-sm" type="submit">{{ __('Show') }}</button></noscript>
    </form>

    @if ($incidents->isEmpty())
        <x-empty-state :title="__('No incidents')" icon="check">
            {{ $status === 'unresolved' ? __('No rule has found anything open. They run every morning (incidents:evaluate).') : __('Nothing matches.') }}
        </x-empty-state>
    @else
        <x-data-table caption="Incidents" csv="incidents.csv" copy="asin">
            <thead>
                <tr>
                    <x-th sort type="number" class="num">{{ __('Rank') }}</x-th>
                    <x-th sort>{{ __('Problem') }}</x-th>
                    <x-th sort column="asin">{{ __('Product or feed') }}</x-th>
                    <x-th>{{ __('What the rules found') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Weighted exposure') }}</x-th>
                    <x-th sort type="number" class="num">{{ __('Sales at risk') }}</x-th>
                    <x-th sort>{{ __('Status') }}</x-th>
                    <x-th sort>{{ __('Since') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($incidents as $i)
                    @php $open = $i->signals->whereNull('cleared_at'); @endphp
                    <tr>
                        <td class="num" data-value="{{ $i->rank_score ?? 0 }}">{{ $i->status === 'resolved' || $i->rank_score === null ? '—' : number_format($i->rank_score * 100) }}</td>
                        <td>
                            <a href="{{ route('tools.control-centre.show', $i) }}" class="font-semibold">{{ $labels[$i->primary_type] ?? $i->primary_type }}</a>
                            @if ($i->in_shadow)<x-status-badge tone="mute" :icon="false">{{ __('shadow') }}</x-status-badge>@endif
                        </td>
                        <td data-value="{{ $i->asin ?? $i->subject_key }}">
                            @if ($i->product)
                                <span class="mono">{{ $i->asin }}</span><div class="muted text-xs">{{ \Illuminate\Support\Str::limit($i->product->title, 60) }}</div>
                            @else
                                <span class="muted">{{ str_replace(['subject:', 'feed:', 'deductions:'], ['', __('Feed: '), __('Deductions: ')], $i->subject_key) }}</span>
                            @endif
                        </td>
                        <td class="text-sm cc-wrap">
                            @foreach (($open->isNotEmpty() ? $open : $i->signals)->take(3) as $s)
                                <div @class(['faint' => $s->cleared_at !== null])>{{ $s->summary }}</div>
                            @endforeach
                            @if ($open->count() > 3)<div class="faint text-xs">{{ __('and :n more', ['n' => $open->count() - 3]) }}</div>@endif
                        </td>
                        <td class="num" data-value="{{ $i->weighted_exposure ?? -1 }}">{{ $money($i->weighted_exposure) }}</td>
                        <td class="num" data-value="{{ $i->gross_at_risk ?? -1 }}">{{ $money($i->gross_at_risk) }}</td>
                        <td>
                            <x-status-badge :tone="$statusTone[$i->status] ?? 'mute'">{{ __(ucfirst($i->status)) }}</x-status-badge>
                            @if ($i->owner)<div class="muted text-xs">{{ $i->owner->name }}</div>@endif
                        </td>
                        <td data-value="{{ $i->opened_at->toIso8601String() }}">{{ $i->opened_at->format('M j') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
