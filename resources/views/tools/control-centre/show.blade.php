{{--
    One incident (spec 11.2, 11.4): its signals with their evidence, its
    three money figures (never added together) and, for admins, acknowledge,
    owner and resolve.
--}}
@php
    $money = fn ($v) => $v === null ? '—' : '$'.number_format($v);
    $statusTone = ['open' => 'bad', 'acknowledged' => 'warn', 'resolved' => 'good'];
    $title = ($labels[$incident->primary_type] ?? $incident->primary_type).($incident->product ? ': '.$incident->asin : '');
    $links = ['price_events' => route('tools.pricing-intelligence.index'), 'offer_observations' => route('tools.pricing-intelligence.index'),
        'amazon_asin_weekly_metrics' => route('tools.ppm-monitor.index'), 'stock_forecast' => route('tools.stock-forecast.index'),
        'amazon_po_lines' => route('tools.po-forecasting.index'), 'forecast_result_weeks' => route('tools.forecast-accuracy-lab.index', ['tab' => 'forecasts', 'asin' => $incident->asin]),
        'amazon_ingestion_coverage' => route('tools.data-reliability.index'), 'scan_runs' => route('tools.data-reliability.index')];
@endphp
<x-layouts.app :title="$title" breadcrumb="Amazon · Control Centre">
    <x-slot:subtitle>
        @if ($incident->product){{ $incident->product->title }} · {{ $incident->product->sku }}@else{{ str_replace(['subject:', 'feed:', 'deductions:'], ['', __('Feed: '), __('Deductions: ')], $incident->subject_key) }}@endif
    </x-slot:subtitle>

    <div class="flex flex-wrap items-center gap-2">
        <a href="{{ route('tools.control-centre.index') }}" class="btn btn-sm">← {{ __('All incidents') }}</a>
        <x-status-badge :tone="$statusTone[$incident->status] ?? 'mute'">{{ __(ucfirst($incident->status)) }}</x-status-badge>
        @if ($incident->in_shadow)<x-status-badge tone="mute">{{ __('Shadow: admins only, not emailed') }}</x-status-badge>@endif
        <span class="label">{{ __('Opened :d, last found :e', ['d' => $incident->opened_at->format('M j, Y'), 'e' => $incident->window_end->format('M j, Y')]) }}</span>
    </div>

    <div class="grid gap-3 sm:grid-cols-4">
        <x-stat-tile :label="__('Weighted exposure')" :value="$incident->weighted_exposure === null ? null : $money($incident->weighted_exposure)" :sub="__('Expected contribution loss')" />
        <x-stat-tile :label="__('Gross sales at risk')" :value="$incident->gross_at_risk === null ? null : $money($incident->gross_at_risk)" :sub="__('Sales, not profit')" />
        <x-stat-tile :label="__('Realized loss')" :value="$incident->realized_loss === null ? null : $money($incident->realized_loss)" :sub="__('Already lost')" />
        <x-stat-tile :label="__('Rank')" :value="$incident->rank_score === null ? null : number_format($incident->rank_score * 100)" :sub="__('Out of 100')" />
    </div>
    <p class="muted text-sm m-0">{{ __('Each figure is the largest of the open signals\', so the same money is never counted twice, and the three are never added together.') }}</p>

    <x-card id="cc-signals" :title="__('What the rules found')">
        <div class="flex flex-col gap-4">
            @foreach ($incident->signals as $s)
                <section @class(['opacity-60' => $s->cleared_at !== null])>
                    <div class="flex flex-wrap items-center gap-2">
                        <strong>{{ $labels[$s->signal_type] ?? $s->signal_type }}</strong>
                        @if ($s->cleared_at)<x-status-badge tone="good">{{ __('Cleared :d', ['d' => $s->cleared_at->format('M j')]) }}</x-status-badge>@endif
                        <span class="faint text-xs">{{ __('First found :a, last :b', ['a' => $s->detected_at->format('M j'), 'b' => $s->last_seen_at->format('M j')]) }} · {{ $s->rule_version }}</span>
                    </div>
                    <p class="m-0 mt-1">{{ $s->summary }}</p>
                    <p class="muted text-sm m-0">
                        {{ __('Weighted :w · at risk :g · realized :r', ['w' => $money($s->weighted_exposure), 'g' => $money($s->gross_at_risk), 'r' => $money($s->realized_loss)]) }}
                        @if (isset($links[$s->source_table])) · <a href="{{ $links[$s->source_table] }}">{{ __('Open the source →') }}</a>@endif
                    </p>
                    <details class="mt-1">
                        <summary class="text-sm">{{ __('Evidence') }}</summary>
                        <pre class="mono text-xs overflow-x-auto whitespace-pre-wrap break-words">{{ json_encode($s->evidence_json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                    </details>
                </section>
            @endforeach
        </div>
    </x-card>

    <x-card id="cc-workflow" :title="__('Who has it')">
        <dl class="grid gap-2 sm:grid-cols-3 text-sm m-0">
            <div><dt class="label">{{ __('Owner') }}</dt><dd class="m-0">{{ $incident->owner?->name ?? __('Nobody') }}</dd></div>
            <div><dt class="label">{{ __('Acknowledged') }}</dt><dd class="m-0">{{ $incident->acknowledged_at ? $incident->acknowledged_at->format('M j').' · '.($incident->acknowledger?->name ?? '') : __('No') }}</dd></div>
            <div><dt class="label">{{ __('Resolved') }}</dt><dd class="m-0">{{ $incident->resolved_at ? $incident->resolved_at->format('M j').' · '.($incident->resolver?->name ?? __('automatically')) : __('No') }}</dd></div>
        </dl>
        @if ($incident->resolution_note)<p class="text-sm"><span class="label">{{ __('Note') }}</span> {{ $incident->resolution_note }}</p>@endif

        @if ($isAdmin)
            <div class="flex flex-col gap-3 mt-3">
                @if ($incident->status !== 'resolved')
                    <form method="post" action="{{ route('tools.control-centre.owner', $incident) }}" class="flex flex-wrap items-end gap-2">@csrf
                        <div class="field">
                            <label for="cc-owner">{{ __('Owner') }}</label>
                            <select class="select" id="cc-owner" name="owner_id">
                                <option value="">{{ __('Nobody') }}</option>
                                @foreach ($owners as $u)<option value="{{ $u->id }}" @selected($incident->owner_id === $u->id)>{{ $u->name }}</option>@endforeach
                            </select>
                        </div>
                        <button class="btn btn-sm" type="submit">{{ __('Set owner') }}</button>
                    </form>
                    @if ($incident->status === 'open')
                        <form method="post" action="{{ route('tools.control-centre.acknowledge', $incident) }}">@csrf<button class="btn btn-sm" type="submit">{{ __('Acknowledge') }}</button></form>
                    @endif
                    <form method="post" action="{{ route('tools.control-centre.resolve', $incident) }}" class="form-stack">@csrf
                        <x-form-field name="note" :label="__('Resolution note (optional)')" maxlength="1000" />
                        <div class="form-actions"><button class="btn btn-sm btn-primary" type="submit">{{ __('Resolve') }}</button></div>
                    </form>
                @else
                    <form method="post" action="{{ route('tools.control-centre.reopen', $incident) }}">@csrf<button class="btn btn-sm" type="submit">{{ __('Reopen') }}</button></form>
                @endif
            </div>
        @else
            <p class="muted text-sm">{{ __('Only an admin can acknowledge, assign or resolve an incident.') }}</p>
        @endif
    </x-card>
</x-layouts.app>
