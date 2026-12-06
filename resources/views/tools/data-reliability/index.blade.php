{{-- Data Reliability (spec 12.4; Phase 1 plan). A view over the ingestion ledger. Read-only apart from releasing a quarantined period. --}}
@php
    $tourSteps = [
        ['element' => '#dr-feeds', 'intro' => __('Each Amazon data feed this app pulls. "Last period" is the newest period published; "Last good pull" is when it last worked. A feed is late when it hasn\'t worked within its usual cadence.')],
        ['element' => '#dr-gate', 'intro' => __('The Phase 1 gate: every day this app\'s own pulls are checked against the old app\'s. Each square is a day: green within 0.5%, red outside, grey nothing to compare yet. The gate needs 14 green days in a row.')],
        ['element' => '#dr-quarantine', 'intro' => __('A period is quarantined when its total moved more than 20% from the last pull, or came back empty. It isn\'t used until someone checks it on Amazon and publishes it.')],
        ['element' => '#dr-revisions', 'intro' => __('Values Amazon changed after first sending them (restatements). The newest pull wins; the old value is kept here.')],
    ];
    $when = fn ($v) => $v === null ? '—' : \Illuminate\Support\Carbon::parse($v)->format('M j, H:i');
    $day = fn ($v) => $v === null ? '—' : \Illuminate\Support\Carbon::parse($v)->format('M j, Y');
    $tone = ['complete' => 'good', 'provisional' => 'info', 'partial' => 'warn', 'missing' => 'bad', 'quarantined' => 'bad'];
    $isAdmin = auth()->user()?->hasRole('admin');
@endphp
<x-layouts.app title="Data Reliability" heading="Data Reliability" breadcrumb="Amazon · Data" :flash-inline="true">
    <x-slot:subtitle>{{ __('Whether each Amazon feed is complete and on time. Missing data is shown as missing, never as zero, and a forecast won\'t use a missing or quarantined period.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="dr-tour-btn" :steps="$tourSteps" />
        @if ($lastActivity)<x-freshness-badge :updated-at="\Illuminate\Support\Carbon::parse($lastActivity)" :stale-after-hours="26" />@endif
    </x-slot:actions>

    <x-flash-notices />

    <x-card id="dr-feeds" :title="__('Feeds')">
        <x-data-table caption="Amazon data feeds" :filter="false">
            <thead>
                <tr>
                    <x-th>{{ __('Feed') }}</x-th>
                    <x-th>{{ __('State') }}</x-th>
                    <x-th>{{ __('Last period') }}</x-th>
                    <x-th>{{ __('Last good pull') }}</x-th>
                    <x-th>{{ __('Last try') }}</x-th>
                    <x-th type="number">{{ __('Missing, 30 days') }}</x-th>
                    <x-th type="number">{{ __('Quarantined, 30 days') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($families as $f)
                    <tr>
                        <td>{{ $f->label }}<div class="muted text-xs mono">{{ $f->family }}</div></td>
                        <td>
                            @if ($f->state === 'fresh')
                                <x-status-badge tone="good">{{ __('On time') }}</x-status-badge>
                            @elseif ($f->state === 'stale')
                                <x-status-badge tone="bad">{{ __('Late') }}</x-status-badge>
                            @else
                                <x-status-badge tone="mute" :icon="false">{{ __('Not pulled yet') }}</x-status-badge>
                            @endif
                        </td>
                        <td>{{ $day($f->last_period) }}@if ($f->last_status)<div class="muted text-xs">{{ $f->last_status }}</div>@endif</td>
                        <td>{{ $when($f->last_good_pull) }}</td>
                        <td>{{ $when($f->last_pull) }}</td>
                        <td class="num">{{ $f->missing_30d ?: '—' }}</td>
                        <td class="num">{{ $f->quarantined_30d ?: '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
        <p class="muted text-sm">{{ __('Copies of the old app\'s history count toward "Last period" but not toward "Last good pull", which is this app\'s own pulls only.') }}</p>
    </x-card>

    <x-card id="dr-gate" :title="__('Match with the old app (Phase 1 gate)')">
        <p class="muted text-sm">{{ __('Rows this app pulled itself against the old app\'s, for settled periods. Needs 14 days in a row within 0.5% for each feed that has data.') }}</p>
        <div class="table-wrap">
            <table class="table dr-gate">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Data') }}</th>
                        @foreach ($gateDays as $d)
                            <th scope="col" class="num text-xs">{{ \Illuminate\Support\Carbon::parse($d)->format('j') }}</th>
                        @endforeach
                        <th scope="col" class="num">{{ __('Days in a row') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($gateFamilies as $family)
                        <tr>
                            <th scope="row" class="mono text-sm">{{ $family }}</th>
                            @foreach ($gateDays as $d)
                                @php $run = $gateRuns[$family][$d] ?? null; @endphp
                                <td class="num">
                                    @if ($run === null)
                                        <span class="dr-dot" title="{{ __('Not run') }}" aria-label="{{ __('Not run') }}">·</span>
                                    @else
                                        <span class="dr-dot dr-{{ $run->status }}" title="{{ __(':date: :status, :n matched, :out outside', ['date' => $d, 'status' => $run->status, 'n' => $run->matched_rows, 'out' => $run->outside_tolerance]) }}" aria-label="{{ $run->status }}">●</span>
                                    @endif
                                </td>
                            @endforeach
                            <td class="num"><strong>{{ $streaks[$family] ?? 0 }}</strong></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>

    <x-card id="dr-quarantine" :title="__('Quarantined periods')">
        @if ($quarantined->isEmpty())
            <x-empty-state :title="__('Nothing quarantined')" icon="check">{{ __('Every period that came in was published or recorded as missing.') }}</x-empty-state>
        @else
            <x-data-table caption="Quarantined periods">
                <thead>
                    <tr>
                        <x-th>{{ __('Feed') }}</x-th>
                        <x-th>{{ __('Period') }}</x-th>
                        <x-th>{{ __('Why') }}</x-th>
                        <x-th type="number">{{ __('Rows') }}</x-th>
                        <x-th>{{ __('Pulled') }}</x-th>
                        @if ($isAdmin)<x-th>{{ __('Action') }}</x-th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($quarantined as $q)
                        <tr>
                            <td>{{ $labels[$q->metric_family] ?? $q->metric_family }}<div class="muted text-xs mono">#{{ $q->id }} · {{ $q->source_key }}</div></td>
                            <td>{{ $day($q->period_start) }}@if ($q->period_end !== $q->period_start) – {{ $day($q->period_end) }}@endif</td>
                            <td class="text-sm">{{ $q->reason }}</td>
                            <td class="num">{{ $q->valid_row_count }}</td>
                            <td>{{ $when($q->validated_at) }}</td>
                            @if ($isAdmin)
                                <td>
                                    @if ($q->valid_row_count > 0)
                                        <button type="button" class="btn btn-sm" data-modal-open="release-{{ $q->id }}">{{ __('Publish') }}</button>
                                        <x-modal id="release-{{ $q->id }}" :title="__('Publish this period?')">
                                            <p>{{ __('Use this once you have checked the numbers in Vendor Central. The values in this pull replace what is stored now, and each change is kept as a revision.') }}</p>
                                            <x-slot:footer>
                                                <button type="button" class="btn" data-modal-close>{{ __('Cancel') }}</button>
                                                <form method="post" action="{{ route('tools.data-reliability.release', $q->id) }}">
                                                    @csrf
                                                    <button type="submit" class="btn btn-primary">{{ __('Publish') }}</button>
                                                </form>
                                            </x-slot:footer>
                                        </x-modal>
                                    @else
                                        <span class="muted text-sm">{{ __('Nothing to publish') }}</span>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>

    <x-card :title="__('Failed requests')">
        @if ($failures->isEmpty())
            <x-empty-state :title="__('No failed requests')" icon="check">{{ __('Every request to Amazon has returned a document.') }}</x-empty-state>
        @else
            <x-data-table caption="Failed requests" :filter="false">
                <thead>
                    <tr>
                        <x-th>{{ __('Source') }}</x-th>
                        <x-th>{{ __('Range') }}</x-th>
                        <x-th>{{ __('Result') }}</x-th>
                        <x-th>{{ __('Error') }}</x-th>
                        <x-th>{{ __('When') }}</x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($failures as $r)
                        <tr>
                            <td class="mono text-sm">{{ $r->source_key }}<div class="muted text-xs">#{{ $r->id }}</div></td>
                            <td>{{ $r->requested_from ? $day($r->requested_from).' – '.$day($r->requested_to) : '—' }}</td>
                            <td><x-status-badge tone="bad">{{ $r->status }}</x-status-badge></td>
                            <td class="text-sm">{{ $r->error_code }}@if ($r->error_message)<div class="muted text-xs">{{ $r->error_message }}</div>@endif</td>
                            <td>{{ $when($r->completed_at) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>

    <x-card id="dr-revisions" :title="__('Restated values')">
        <p class="muted text-sm">{{ trans_choice(':n value changed in the last 7 days.|:n values changed in the last 7 days.', $revisionCount, ['n' => $revisionCount]) }}</p>
        @if ($revisions->isEmpty())
            <x-empty-state :title="__('No restatements yet')" icon="check">{{ __('Amazon hasn\'t changed any value after sending it.') }}</x-empty-state>
        @else
            <x-data-table caption="Restated values" csv="restatements.csv">
                <thead>
                    <tr>
                        <x-th sort>{{ __('Table') }}</x-th>
                        <x-th sort>{{ __('ASIN') }}</x-th>
                        <x-th sort>{{ __('Period') }}</x-th>
                        <x-th sort>{{ __('Field') }}</x-th>
                        <x-th type="number">{{ __('Was') }}</x-th>
                        <x-th type="number">{{ __('Now') }}</x-th>
                        <x-th sort>{{ __('Seen') }}</x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($revisions as $rev)
                        <tr>
                            <td class="mono text-xs">{{ $rev->fact_table }}</td>
                            <td class="mono text-sm">{{ $rev->asin }}</td>
                            <td data-value="{{ $rev->period_start }}">{{ $day($rev->period_start) }}</td>
                            <td class="mono text-xs">{{ $rev->field_name }}</td>
                            <td class="num">{{ $rev->old_value ?? '—' }}</td>
                            <td class="num">{{ $rev->new_value ?? '—' }}</td>
                            <td data-value="{{ $rev->detected_at }}">{{ $when($rev->detected_at) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>

    <div class="grid gap-4 lg:grid-cols-2">
        <x-card :title="__('Amazon.ca scanner')">
            @if ($scanRuns->isEmpty())
                <x-empty-state :title="__('No scans yet')" icon="trend-down">{{ __('Scan runs appear once the price history is copied or the scanner runs.') }}</x-empty-state>
            @else
                <x-data-table caption="Latest scan runs" :filter="false">
                    <thead><tr><x-th>{{ __('Day') }}</x-th><x-th>{{ __('Status') }}</x-th><x-th type="number">{{ __('Done') }}</x-th><x-th>{{ __('Note') }}</x-th></tr></thead>
                    <tbody>
                        @foreach ($scanRuns as $run)
                            <tr>
                                <td>{{ $day($run->run_date) }}<div class="muted text-xs">{{ $run->source === 'new_app' ? __('this app').($run->tier ? ' · '.__('tier :t', ['t' => $run->tier]) : '') : __('old app') }}</div></td>
                                <td><x-status-badge :tone="$run->status === 'complete' ? 'good' : ($run->status === 'in_progress' ? 'info' : 'bad')">{{ $run->status }}</x-status-badge></td>
                                <td class="num">{{ $run->done_items }} / {{ $run->total_items }}</td>
                                <td class="text-sm">{{ $run->note ?? '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-data-table>
            @endif
        </x-card>

        <x-card :title="__('What this account can call')">
            <x-slot:actions><a class="btn btn-sm" href="{{ route('tools.data-reliability.capabilities.index') }}">{{ __('Capability registry') }}</a></x-slot:actions>
            @if ($capabilities->isEmpty())
                <x-empty-state :title="__('No probe results here')" icon="database">{{ __('The probe ran before this app moved to MariaDB, so its results are in docs/context.md (2026-11-26). Run amazon:probe on the server to fill this in.') }}</x-empty-state>
            @else
                <x-data-table caption="Capability registry">
                    <thead><tr><x-th>{{ __('Capability') }}</x-th><x-th>{{ __('Result') }}</x-th><x-th>{{ __('Tested') }}</x-th></tr></thead>
                    <tbody>
                        @foreach ($capabilities as $c)
                            <tr>
                                <td class="mono text-xs">{{ $c->key }}</td>
                                <td><x-status-badge :tone="$c->status === 'pass' ? 'good' : (in_array($c->status, ['partial', 'empty', 'skipped', 'untested'], true) ? 'warn' : 'bad')">{{ $c->status }}</x-status-badge></td>
                                <td>{{ $when($c->probed_at) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-data-table>
            @endif
        </x-card>
    </div>
</x-layouts.app>
