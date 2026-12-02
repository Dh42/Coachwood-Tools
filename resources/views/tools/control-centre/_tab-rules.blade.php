{{--
    The rules (spec 11.1) and the digest (spec 11.4; decision 2026-12-01).
    Every rule starts in shadow; an admin switches it to notifying after its
    shadow days, once its false positives have been reviewed.
--}}
<x-card id="cc-rules" :title="__('Rules')">
    <p class="muted text-sm mt-0">{{ __('A rule in shadow finds incidents that only admins see and nobody is emailed about. After :d days an admin can switch it to notifying: then its incidents are seen by everyone with access and go in the daily digest. Thresholds are versioned settings (exception_params #:id).', ['d' => $params->shadow_days, 'id' => $params->id]) }}</p>
    <x-data-table caption="Rules" :filter="false">
        <thead>
            <tr>
                <x-th>{{ __('Rule') }}</x-th><x-th>{{ __('State') }}</x-th><x-th class="num">{{ __('Open') }}</x-th><x-th class="num">{{ __('Resolved, 30 days') }}</x-th><x-th>{{ __('Version') }}</x-th>
                @if ($isAdmin)<x-th></x-th>@endif
            </tr>
        </thead>
        <tbody>
            @foreach ($rules as $key => $rule)
                @php $state = $states[$key]; @endphp
                <tr>
                    <td class="font-semibold">{{ $rule->label() }}</td>
                    <td>
                        @if ($state->isNotifying())
                            <x-status-badge tone="good">{{ __('Notifying since :d', ['d' => $state->notifying_since->format('M j')]) }}</x-status-badge>
                            @if ($state->switchedOnBy)<div class="muted text-xs">{{ __('by :n', ['n' => $state->switchedOnBy->name]) }}</div>@endif
                        @else
                            <x-status-badge tone="mute">{{ __('Shadow since :d', ['d' => $state->shadow_started_at?->format('M j') ?? '—']) }}</x-status-badge>
                        @endif
                    </td>
                    <td class="num">{{ (int) ($openCounts[$key] ?? 0) }}</td>
                    <td class="num">{{ (int) ($resolvedCounts[$key] ?? 0) }}</td>
                    <td class="mono text-xs">{{ $rule->version() }}</td>
                    @if ($isAdmin)
                        <td>
                            @if ($state->isNotifying())
                                <form method="post" action="{{ route('tools.control-centre.rules.shadow', $key) }}">@csrf<button class="btn btn-sm" type="submit">{{ __('Back to shadow') }}</button></form>
                            @elseif ($state->canStartNotifying($params))
                                <form method="post" action="{{ route('tools.control-centre.rules.notify', $key) }}">@csrf<button class="btn btn-sm btn-primary" type="submit">{{ __('Start notifying') }}</button></form>
                            @else
                                <span class="faint text-xs">{{ __('Can notify from :d', ['d' => $state->shadow_started_at?->copy()->addDays($params->shadow_days)->format('M j') ?? '—']) }}</span>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </x-data-table>
</x-card>

<x-card id="cc-digest" :title="__('Daily digest')">
    <p class="muted text-sm mt-0">{{ __('Every morning at 7:30 Toronto time: incidents from notifying rules that are new, or whose weighted exposure has grown by :p% or gained a rule since they were last emailed. Nothing is sent while every rule is in shadow.', ['p' => rtrim(rtrim(number_format($params->worsened_pct, 2), '0'), '.')]) }}</p>
    <p class="text-sm"><span class="label">{{ __('Recipients') }}</span> {{ $recipients === [] ? __('none (no active admins)') : implode(', ', $recipients) }}</p>
    @if ($isAdmin)
        <form method="post" action="{{ route('tools.control-centre.digest.test') }}" class="mb-3">@csrf
            <button type="submit" class="btn btn-sm">{{ __('Send me a test digest') }}</button>
        </form>
    @endif
    @if ($digests->isNotEmpty())
        <x-data-table caption="Recent digests" :filter="false">
            <thead><tr><x-th>{{ __('Sent') }}</x-th><x-th class="num">{{ __('Recipients') }}</x-th><x-th class="num">{{ __('New') }}</x-th><x-th class="num">{{ __('Worsened') }}</x-th><x-th></x-th></tr></thead>
            <tbody>
                @foreach ($digests as $d)
                    <tr><td>{{ \Illuminate\Support\Carbon::parse($d->sent_at)->format('M j, Y H:i') }}</td><td class="num">{{ $d->recipients }}</td><td class="num">{{ $d->new_count }}</td><td class="num">{{ $d->worsened_count }}</td><td>@if ($d->is_test)<x-status-badge tone="info" :icon="false">{{ __('test') }}</x-status-badge>@endif</td></tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
