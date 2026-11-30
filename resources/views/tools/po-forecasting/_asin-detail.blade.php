{{--
    One ASIN, opened under its row on PO Forecasting (?ajax=1) and
    re-rendered after each edit. Forms post as JSON (po-forecasting.js reads
    data-fc-form to pick the route).

    Expects $asin, $sku, $result, $coverageTarget, $velocityModifiers,
    $monthOverrides, $bulkScenarios, $byMonth, $events and $rangeWidthFrac
    (PoForecastController::asinDetail).
--}}
@php
    use Illuminate\Support\Carbon;

    $date = fn ($d) => $d ? Carbon::parse($d)->format('M j, Y') : '—';
    $monthLabel = fn (string $mk) => Carbon::createFromFormat('!Y-m', $mk)->format('M Y');
    $sourceLabels = ['override' => __('override'), 'inferred' => __('inferred'), 'default' => __('default')];
@endphp
<div class="grid gap-6 lg:grid-cols-3" data-asin-detail data-asin="{{ $asin }}">
    <section class="flex min-w-0 flex-col gap-4">
        <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
            <dt class="muted">{{ __('SKU') }}</dt><dd>{{ $sku ?? '—' }}</dd>
            <dt class="muted">{{ __('Velocity/wk') }}</dt><dd>{{ $result ? number_format((float) $result->baseline_weekly_velocity, 1) : '—' }}</dd>
            <dt class="muted">{{ __('Inventory') }}</dt><dd>{{ $result?->current_inventory_units === null ? '—' : number_format($result->current_inventory_units) }}</dd>
            <dt class="muted">{{ __('Coverage used') }}</dt><dd>{{ $result ? number_format((float) $result->coverage_weeks_used, 2).' '.__('wks').' ('.($sourceLabels[$result->coverage_source] ?? $result->coverage_source).')' : '—' }}</dd>
            <dt class="muted">{{ __('Bulk buy in horizon') }}</dt><dd>{{ number_format($result?->bulk_buy_units_in_horizon ?? 0) }}</dd>
            @if ($result?->fetch_error)
                <dt class="muted">{{ __('Not forecast') }}</dt><dd><x-status-badge tone="warn">{{ \Illuminate\Support\Str::ucfirst($result->fetch_error) }}</x-status-badge></dd>
            @endif
        </dl>

        <div class="flex flex-col gap-2">
            <h3 class="font-semibold">{{ __('Coverage target') }}</h3>
            <p class="muted text-sm m-0">
                {{ __('Inferred: :w', ['w' => $coverageTarget?->inferred_weeks !== null ? __(':n wks from :e reorders', ['n' => number_format((float) $coverageTarget->inferred_weeks, 2), 'e' => $coverageTarget->inferred_from_events]) : __('not enough data')]) }}
            </p>
            <form class="flex flex-wrap items-end gap-2" data-fc-form="coverage-override" data-asin="{{ $asin }}">
                <label class="field w-24"><span>{{ __('Weeks') }}</span><input class="input" type="number" step="0.01" min="0" name="weeks" value="{{ $coverageTarget?->override_weeks }}"></label>
                <label class="field min-w-0 flex-1"><span>{{ __('Reason') }}</span><input class="input" type="text" name="reason" maxlength="255"></label>
                <button type="submit" class="btn btn-sm">{{ __('Set') }}</button>
            </form>
            <p class="faint text-xs m-0">{{ __('Leave weeks empty to clear the override.') }}</p>
        </div>

        <div class="flex flex-col gap-2">
            <h3 class="font-semibold">{{ __('Overstock threshold override') }}</h3>
            <p class="muted text-sm m-0">{{ __('By default, no reorder is predicted when the starting supply already covers more days than the global overstock threshold. Set a different number of days for this ASIN.') }}</p>
            <form class="flex flex-wrap items-end gap-2" data-fc-form="overstock-override" data-asin="{{ $asin }}">
                <label class="field w-24"><span>{{ __('Days') }}</span><input class="input" type="number" min="0" step="1" name="days" value="{{ $coverageTarget?->overstock_override_days }}"></label>
                <label class="field min-w-0 flex-1"><span>{{ __('Reason') }}</span><input class="input" type="text" name="reason" maxlength="255"></label>
                <button type="submit" class="btn btn-sm">{{ __('Set') }}</button>
            </form>
        </div>
    </section>

    <section class="flex min-w-0 flex-col gap-4">
        <div class="flex flex-col gap-2">
            <h3 class="font-semibold">{{ __('Velocity modifiers') }}</h3>
            <p class="muted text-sm m-0">{{ __('The simulation holds this ASIN\'s velocity flat for the whole horizon. A modifier adjusts the weekly rate by a percentage over a date range you know about in advance, e.g. +40 for December. Use a negative percentage for a slowdown; leave "to" empty for no end date. If two overlap, the one added last wins. The next forecast run uses it.') }}</p>
            @if ($velocityModifiers->isEmpty())
                <p class="faint text-sm m-0">{{ __('None active.') }}</p>
            @else
                <ul class="m-0 flex list-none flex-col gap-1 p-0 text-sm">
                    @foreach ($velocityModifiers as $modifier)
                        <li class="flex flex-wrap items-center gap-2">
                            <x-status-badge :tone="$modifier->adjustment_pct > 0 ? 'good' : 'warn'" :icon="false">{{ $modifier->adjustment_pct > 0 ? '+' : '' }}{{ rtrim(rtrim(number_format((float) $modifier->adjustment_pct, 2), '0'), '.') }}%</x-status-badge>
                            <span>{{ $date($modifier->effective_from) }} – {{ $modifier->effective_to ? $date($modifier->effective_to) : __('open') }}</span>
                            <span class="muted">{{ $modifier->reason }}</span>
                            <button type="button" class="icon-btn icon-btn-sm" data-fc-remove="{{ route('tools.po-forecasting.velocity-modifiers.remove', $modifier) }}" aria-label="{{ __('Remove modifier') }}"><x-icon name="x" size="sm" /></button>
                        </li>
                    @endforeach
                </ul>
            @endif
            <form class="grid grid-cols-3 items-end gap-2" data-fc-form="velocity-modifier" data-asin="{{ $asin }}">
                <label class="field"><span>{{ __('%') }}</span><input class="input" type="number" step="0.01" name="adjustment_pct" required></label>
                <label class="field"><span>{{ __('From') }}</span><input class="input" type="date" name="effective_from" required></label>
                <label class="field"><span>{{ __('To') }}</span><input class="input" type="date" name="effective_to"></label>
                <label class="field col-span-2"><span>{{ __('Reason') }}</span><input class="input" type="text" name="reason" maxlength="255"></label>
                <button type="submit" class="btn btn-sm">{{ __('Add') }}</button>
            </form>
        </div>

        <div class="flex flex-col gap-2">
            <h3 class="font-semibold">{{ __('Bulk-buy scenarios') }}</h3>
            <p class="muted text-sm m-0">{{ __('Known or expected bulk buys, added on top of the algorithmic forecast. Never predicted.') }}</p>
            @if ($bulkScenarios->isEmpty())
                <p class="faint text-sm m-0">{{ __('None active.') }}</p>
            @else
                <ul class="m-0 flex list-none flex-col gap-1 p-0 text-sm">
                    @foreach ($bulkScenarios as $scenario)
                        <li class="flex flex-wrap items-center gap-2">
                            <span>{{ $date($scenario->expected_date) }}</span>
                            <span class="num font-semibold">{{ number_format($scenario->expected_units) }} {{ __('units') }}</span>
                            <span class="muted">{{ $scenario->note }}</span>
                            <button type="button" class="icon-btn icon-btn-sm" data-fc-remove="{{ route('tools.po-forecasting.bulk-buy-scenarios.remove', $scenario) }}" aria-label="{{ __('Remove scenario') }}"><x-icon name="x" size="sm" /></button>
                        </li>
                    @endforeach
                </ul>
            @endif
            <form class="grid grid-cols-3 items-end gap-2" data-fc-form="bulk-scenario" data-asin="{{ $asin }}">
                <label class="field"><span>{{ __('Date') }}</span><input class="input" type="date" name="expected_date" required></label>
                <label class="field"><span>{{ __('Units') }}</span><input class="input" type="number" min="1" step="1" name="expected_units" required></label>
                <button type="submit" class="btn btn-sm">{{ __('Add') }}</button>
                <label class="field col-span-3"><span>{{ __('Note') }}</span><input class="input" type="text" name="note" maxlength="255"></label>
            </form>
        </div>
    </section>

    <section class="flex min-w-0 flex-col gap-4">
        <div class="flex flex-col gap-2">
            <h3 class="font-semibold">{{ __('Predicted reorders by month') }}</h3>
            @if (empty($byMonth))
                <p class="faint text-sm m-0">{{ __('No predicted reorders in the horizon.') }}</p>
            @else
                <div class="table-wrap">
                    <table class="table">
                        <caption class="sr-only">{{ __('Predicted reorders by month for :asin', ['asin' => $asin]) }}</caption>
                        <thead><tr><th scope="col">{{ __('Month') }}</th><th scope="col" class="num">{{ __('Units') }}</th><th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th></tr></thead>
                        <tbody>
                            @foreach ($byMonth as $month => $units)
                                @php $override = $monthOverrides->firstWhere('month_key', $month); @endphp
                                <tr>
                                    <td>{{ $monthLabel($month) }}</td>
                                    <td class="num">
                                        {{ number_format($override ? $override->override_units : $units) }}
                                        @if ($override)<x-status-badge tone="warn" :icon="false" title="{{ __('Simulated: :n', ['n' => $units]) }}">{{ __('Override') }}</x-status-badge>@endif
                                    </td>
                                    <td>
                                        @if ($override)
                                            <button type="button" class="btn btn-sm" data-fc-remove="{{ route('tools.po-forecasting.month-overrides.clear', $override) }}">{{ __('Clear') }}</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <p class="faint text-xs m-0">{{ __('A month override replaces the simulated total on this page and in the export only. The simulation itself is unchanged.') }}</p>
            <form class="grid grid-cols-3 items-end gap-2" data-fc-form="month-override" data-asin="{{ $asin }}">
                <label class="field"><span>{{ __('Month') }}</span><input class="input" type="month" name="month_key" required></label>
                <label class="field"><span>{{ __('Units') }}</span><input class="input" type="number" min="0" step="1" name="override_units" required></label>
                <button type="submit" class="btn btn-sm">{{ __('Override') }}</button>
                <label class="field col-span-3"><span>{{ __('Reason') }}</span><input class="input" type="text" name="reason" maxlength="255"></label>
            </form>
        </div>

        <div class="flex flex-col gap-2">
            <h3 class="font-semibold">{{ __('Raw predicted events') }}</h3>
            @if (empty($events))
                <p class="faint text-sm m-0">{{ __('No predicted events.') }}</p>
            @else
                <ul class="m-0 flex list-none flex-col gap-1 p-0 text-sm">
                    @foreach ($events as $event)
                        <li>{{ $date($event['date']) }}: {{ number_format($event['units']) }} {{ __('units') }}
                            <span class="muted">({{ number_format((int) round($event['units'] * (1 - $rangeWidthFrac))) }}–{{ number_format((int) round($event['units'] * (1 + $rangeWidthFrac))) }})</span></li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
</div>
