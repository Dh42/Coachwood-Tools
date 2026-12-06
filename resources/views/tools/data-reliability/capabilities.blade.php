{{-- Capability registry (spec 6 layer 2; screen inventory, Data). What this Amazon account can call, as amazon:probe last found. Read-only. --}}
@php
    $tourSteps = [
        ['element' => '#cr-counts', 'intro' => __('The last probe in four numbers. "Can\'t be used" means Amazon refused or failed: nothing new is built on those until a later probe passes (working rule 4).')],
        ['element' => '#cr-table', 'intro' => __('One row per capability the probe tries. "Used by" is what in this app relies on it; "If it fails" is the spec\'s fallback. Open a row for the fields Amazon returned.')],
    ];
    $when = fn ($v) => $v === null ? '—' : \Illuminate\Support\Carbon::parse($v)->format('M j, Y H:i');
    $familyLabels = ['report' => __('Report'), 'data_kiosk' => __('Data Kiosk'), 'api' => __('API')];
@endphp
<x-layouts.app title="Capability registry" heading="Capability registry" breadcrumb="Amazon · Data">
    <x-slot:subtitle>{{ __('What this Amazon.ca vendor account can call, as the probe last found it. Documentation isn\'t proof for Canada: nothing new is built on an endpoint or field until it passes here.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="cr-tour-btn" :steps="$tourSteps" />
        <a class="btn btn-sm" href="{{ route('tools.data-reliability.index') }}">{{ __('Data Reliability') }}</a>
    </x-slot:actions>

    <x-stat-row id="cr-counts" class="stat-row-tight">
        <x-stat-tile :label="__('Pass')" :value="$counts['pass']" />
        <x-stat-tile :label="__('Partial or empty')" :value="$counts['partial']" />
        <x-stat-tile :label="__('Can\'t be used')" :value="$counts['blocked']" />
        <x-stat-tile :label="__('Not tested or skipped')" :value="$counts['unanswered']" :sub="$lastProbe ? __('Last probe :d', ['d' => $when($lastProbe)]) : __('No probe on this server yet')" />
    </x-stat-row>

    @if ($lastProbe === null)
        <x-notice tone="info">{{ __('No probe results on this server yet. The 2026-11-26 run is recorded in docs/context.md; run amazon:probe on the server to fill this in.') }}</x-notice>
    @endif

    <x-card id="cr-table" :title="__('Capabilities')">
        <x-data-table caption="Amazon capabilities" csv="amazon-capabilities.csv">
            <thead>
                <tr>
                    <x-th sort>{{ __('Capability') }}</x-th>
                    <x-th sort>{{ __('Result') }}</x-th>
                    <x-th sort>{{ __('Tested') }}</x-th>
                    <x-th>{{ __('Used by') }}</x-th>
                    <x-th>{{ __('If it fails') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($capabilities as $c)
                    <tr>
                        <td class="wrap-cell">
                            <a href="{{ route('tools.data-reliability.capabilities.show', $c->key) }}">{{ $c->label }}</a>
                            <div class="muted text-xs"><span class="mono">{{ $c->key }}</span> · {{ $familyLabels[$c->family] ?? $c->family }}, {{ $c->account === 'seller' ? __('seller token') : __('vendor token') }}</div>
                            @unless ($c->in_catalog)<div class="text-xs"><x-status-badge tone="mute" :icon="false">{{ __('no longer probed') }}</x-status-badge></div>@endunless
                        </td>
                        <td data-value="{{ $c->status }}">
                            <x-status-badge :tone="$c->tone">{{ str_replace('_', ' ', $c->status) }}</x-status-badge>
                            @if ($c->http_status >= 400)<div class="muted text-xs">HTTP {{ $c->http_status }}{{ $c->error_code ? ' · '.$c->error_code : '' }}</div>@endif
                            @if ($c->fields_rejected !== [])<div class="muted text-xs">{{ trans_choice(':n field rejected|:n fields rejected', count($c->fields_rejected), ['n' => count($c->fields_rejected)]) }}</div>@endif
                        </td>
                        <td data-value="{{ $c->probed_at?->toIso8601String() }}">{{ $when($c->probed_at) }}</td>
                        <td class="text-sm wrap-cell">
                            @forelse ($c->used_by as $use)<div>{{ $use }}</div>@empty<span class="muted">{{ __('Nothing yet') }}</span>@endforelse
                            @if ($c->gates !== [])<div class="muted text-xs">{{ __('Checked before each pull') }}</div>@endif
                        </td>
                        <td class="text-sm wrap-cell">{{ $c->fallback ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
        <p class="muted text-sm">{{ __('Re-run one capability on the server with: amazon:probe --only=<key>. Every probe call is a read.') }}</p>
    </x-card>
</x-layouts.app>
