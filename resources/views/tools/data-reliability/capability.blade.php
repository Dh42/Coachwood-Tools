{{-- One capability in the registry: the probe's last result in full. Field stats carry no ASINs or amounts (decision 2026-11-24). --}}
@php
    $when = fn ($v) => $v === null ? '—' : \Illuminate\Support\Carbon::parse($v)->format('M j, Y H:i');
    $pct = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format($v * 100, 1), '0'), '.').'%';
    $show = fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (is_bool($v) ? ($v ? 'yes' : 'no') : (string) ($v ?? '—'));
    $familyLabels = ['report' => __('Report'), 'data_kiosk' => __('Data Kiosk'), 'api' => __('API')];
    $statusHelp = \App\Amazon\Probe\CapabilityRegistry::STATUS_HELP;
    $notFilled = $c->notes['fields_never_filled'] ?? $c->notes['expected_fields_never_filled'] ?? [];
    $otherNotes = collect($c->notes)->except(['fields_never_filled', 'expected_fields_never_filled']);
@endphp
<x-layouts.app :title="$c->label" :heading="$c->label" breadcrumb="Amazon · Capability registry">
    <x-slot:subtitle><span class="mono">{{ $c->key }}</span>@if ($c->wanted_for) · {{ $c->wanted_for }}@endif</x-slot:subtitle>
    <x-slot:actions>
        <a class="btn btn-sm" href="{{ route('tools.data-reliability.capabilities.index') }}">{{ __('All capabilities') }}</a>
    </x-slot:actions>

    <x-card :title="__('Last result')">
        <x-data-table caption="Last probe result" :filter="false">
            <tbody>
                <tr><th scope="row">{{ __('Result') }}</th><td><x-status-badge :tone="$c->tone">{{ str_replace('_', ' ', $c->status) }}</x-status-badge> <span class="muted text-sm">{{ $statusHelp[$c->status] ?? '' }}</span></td></tr>
                <tr><th scope="row">{{ __('Tested') }}</th><td>{{ $when($c->probed_at) }}</td></tr>
                <tr><th scope="row">{{ __('Kind') }}</th><td>{{ $familyLabels[$c->family] ?? $c->family }}, {{ $c->account === 'seller' ? __('seller token') : __('vendor token') }}</td></tr>
                @if ($c->http_status)<tr><th scope="row">{{ __('HTTP status') }}</th><td>{{ $c->http_status }}</td></tr>@endif
                @if ($c->error_code)<tr><th scope="row">{{ __('Amazon error code') }}</th><td class="mono text-sm">{{ $c->error_code }}</td></tr>@endif
                @if ($c->error_message)<tr><th scope="row">{{ __('Error') }}</th><td class="text-sm wrap-cell">{{ $c->error_message }}</td></tr>@endif
                <tr><th scope="row">{{ __('Rows returned') }}</th><td>{{ $c->row_count === null ? '—' : number_format($c->row_count) }}</td></tr>
                <tr><th scope="row">{{ __('Used by') }}</th><td>@forelse ($c->used_by as $use)<div>{{ $use }}</div>@empty<span class="muted">{{ __('Nothing yet') }}</span>@endforelse</td></tr>
                @if ($c->gates !== [])<tr><th scope="row">{{ __('Checked before each pull') }}</th><td>{{ __('A "role missing" result stops: :feeds', ['feeds' => implode(', ', $c->gates)]) }}</td></tr>@endif
                <tr><th scope="row">{{ __('If it fails') }}</th><td>{{ $c->fallback ?? '—' }}</td></tr>
                @unless ($c->in_catalog)<tr><th scope="row">{{ __('Probe') }}</th><td>{{ __('No longer in the probe\'s list. This is the last stored result.') }}</td></tr>@endunless
            </tbody>
        </x-data-table>
        @if ($c->in_catalog)<p class="muted text-sm">{{ __('Re-run on the server: amazon:probe --only=:key', ['key' => $c->key]) }}</p>@endif
    </x-card>

    @if ($c->fields_rejected !== [] || $notFilled !== [])
        <x-card :title="__('Fields that didn\'t work')">
            @if ($c->fields_rejected !== [])
                <p class="text-sm">{{ __('Rejected by Amazon:') }} <span class="mono">{{ implode(', ', $c->fields_rejected) }}</span></p>
            @endif
            @if ($notFilled !== [])
                <p class="text-sm">{{ __('Accepted but never filled:') }} <span class="mono">{{ implode(', ', $notFilled) }}</span></p>
            @endif
        </x-card>
    @endif

    <x-card :title="__('Fields returned')">
        @if ($c->field_stats === [])
            <x-empty-state :title="__('No field details')" icon="database">{{ $c->status === 'untested' ? __('Not probed on this server yet.') : __('The probe stored no field details for this capability.') }}</x-empty-state>
        @else
            <x-data-table caption="Fields returned" csv="{{ $c->key }}-fields.csv">
                <thead>
                    <tr>
                        <x-th sort>{{ __('Field') }}</x-th>
                        <x-th sort>{{ __('Type') }}</x-th>
                        <x-th sort type="number">{{ __('Filled') }}</x-th>
                        <x-th sort type="number">{{ __('Empty') }}</x-th>
                        <x-th sort type="number">{{ __('Zero') }}</x-th>
                        <x-th>{{ __('Range or values') }}</x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($c->field_stats as $field => $s)
                        <tr>
                            <td class="mono text-xs">{{ $field }}</td>
                            <td class="text-sm">{{ $s['type'] ?? '—' }}</td>
                            <td class="num">{{ number_format($s['non_empty'] ?? 0) }}</td>
                            <td class="num" data-value="{{ $s['empty_rate'] ?? '' }}">{{ $pct($s['empty_rate'] ?? null) }}</td>
                            <td class="num" data-value="{{ $s['zero_rate'] ?? '' }}">{{ $pct($s['zero_rate'] ?? null) }}@if (! empty($s['has_negative']))<div class="muted text-xs">{{ __('has negatives') }}</div>@endif</td>
                            <td class="text-sm">
                                @if (isset($s['range'])){{ $s['range'][0] }} {{ __('to') }} {{ $s['range'][1] }}
                                @elseif (isset($s['date_range'])){{ $s['date_range'][0] }} {{ __('to') }} {{ $s['date_range'][1] }}
                                @elseif (isset($s['values'])){{ collect($s['values'])->map(fn ($n, $v) => "{$v} ({$n})")->implode(', ') }}
                                @elseif (isset($s['bools']))true {{ $s['bools']['true'] }}, false {{ $s['bools']['false'] }}
                                @elseif (isset($s['distinct'])){{ __(':n distinct', ['n' => $s['distinct']]) }}
                                @elseif (isset($s['list_length'])){{ __('lists of :a to :b', ['a' => $s['list_length'][0], 'b' => $s['list_length'][1]]) }}
                                @else —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>

    @if ($c->fields_requested !== [] || $otherNotes->isNotEmpty())
        <x-card :title="__('What was asked')">
            @if ($c->fields_requested !== [])
                <p class="text-sm">{{ __('Fields requested:') }} <span class="mono">{{ implode(', ', $c->fields_requested) }}</span></p>
            @endif
            @foreach ($otherNotes as $name => $value)
                <p class="text-sm"><span class="muted">{{ str_replace('_', ' ', $name) }}:</span> <span class="mono text-xs">{{ $show($value) }}</span></p>
            @endforeach
        </x-card>
    @endif
</x-layouts.app>
