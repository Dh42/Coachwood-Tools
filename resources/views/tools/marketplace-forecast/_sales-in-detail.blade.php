{{--
    One ASIN's Sales-In detail, opened under its row (?ajax=1) and
    re-rendered after an adjustment or ramp is saved.

    Expects $asin, $row (?array, a computeSalesIn() row), $monthKeys,
    $adjustments, $ramp (?MktNewProductRamp) and $reasonCodes
    (MarketplaceForecastController::salesInDetail).
--}}
@php
    use Illuminate\Support\Carbon;

    $units = fn ($v) => $v === null ? '—' : number_format((float) $v);
    $signed = fn ($v, $suffix) => ((float) $v >= 0 ? '+' : '').rtrim(rtrim(number_format((float) $v, 2), '0'), '.').$suffix;
    $withheld = $row['withheld'] ?? null;
@endphp
<div class="flex flex-col gap-6" data-mkt-detail data-asin="{{ $asin }}">
    <h3 class="font-semibold">{{ $asin }}{{ $row && $row['sku'] ? ' — '.$row['sku'] : '' }}</h3>

    <section class="flex min-w-0 flex-col gap-2">
        <h4 class="font-semibold text-sm">{{ __('Month by month') }}</h4>
        @if (! $row || empty($row['monthly']))
            <p class="muted text-sm">{{ __('No algorithmic units or bulk buys in PO Forecasting\'s latest run for this ASIN.') }}</p>
        @else
            @if ($withheld === 'overstock_suppressed')
                <x-notice tone="warn">{{ __('PO Forecasting suppressed this ASIN as overstocked, so its algorithmic units aren\'t counted; the total is the bulk alone.') }}</x-notice>
            @elseif ($withheld === 'fetch_error')
                <x-notice tone="bad">{{ __('PO Forecasting couldn\'t forecast this ASIN (:e), so its algorithmic units aren\'t counted; the total is the bulk alone.', ['e' => $row['fetch_error']]) }}</x-notice>
            @endif
            <div class="table-wrap">
                <table class="table">
                    <caption class="sr-only">{{ __('Sales-In for :asin by month', ['asin' => $asin]) }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Month') }}</th>
                            <th scope="col" class="num">{{ __('System') }}</th>
                            <th scope="col" class="num">{{ __('Approved algorithmic') }}</th>
                            <th scope="col" class="num">{{ __('Bulk') }}</th>
                            <th scope="col" class="num">{{ __('Total') }}</th>
                            <th scope="col">{{ __('Why') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($row['monthly'] as $m => $cell)
                            <tr>
                                <td>{{ Carbon::parse($m.'-01')->format('M Y') }}</td>
                                <td class="num">{{ $units($cell['system']) }}</td>
                                <td class="num">{{ $withheld !== null && $cell['has_algorithmic'] ? __('not counted') : $units($cell['approved']) }}</td>
                                <td class="num">{{ $units($cell['bulk']) }}</td>
                                <td class="num font-semibold">{{ $units($cell['total']) }}</td>
                                <td class="whitespace-normal text-sm">
                                    @if ($cell['is_ramp'])<x-status-badge tone="info" :icon="false">{{ __('Ramp curve') }}</x-status-badge>@endif
                                    {{ implode('; ', $cell['notes']) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="flex min-w-0 flex-col gap-3">
            <h4 class="font-semibold text-sm">{{ __('Marketplace adjustments') }}</h4>
            @if ($adjustments->isEmpty())
                <p class="muted text-sm">{{ __('None active.') }}</p>
            @else
                <div class="table-wrap">
                    <table class="table">
                        <caption class="sr-only">{{ __('Active adjustments for :asin', ['asin' => $asin]) }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Period') }}</th>
                                <th scope="col" class="num">{{ __('Change') }}</th>
                                <th scope="col">{{ __('Reason') }}</th>
                                <th scope="col"><span class="sr-only">{{ __('Remove') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($adjustments as $a)
                                <tr>
                                    <td>{{ $a->period_start->format('M j, Y') }} – {{ $a->period_end->format('M j, Y') }}</td>
                                    <td class="num">{{ $a->adjustment_type === 'pct' ? $signed($a->adjustment_value, '%') : $signed($a->adjustment_value, ' u') }}</td>
                                    <td class="whitespace-normal">{{ $reasonCodes[$a->reason_code] ?? $a->reason_code }}{{ $a->note ? ' — '.$a->note : '' }}</td>
                                    <td>
                                        <button type="button" class="icon-btn icon-btn-sm" data-mkt-remove="{{ route('tools.marketplace-forecast.adjustments.deactivate', $a) }}" aria-label="{{ __('Remove this adjustment') }}">
                                            <x-icon name="x" size="sm" />
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <form class="flex flex-col gap-3" data-mkt-form="adjustment" data-asin="{{ $asin }}">
                @csrf
                <input type="hidden" name="asin" value="{{ $asin }}">
                <input type="hidden" name="layer" value="sales_in">
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="field">
                        <label for="mkt-adj-from">{{ __('From') }}</label>
                        <input class="input" type="date" id="mkt-adj-from" name="period_start" required>
                    </div>
                    <div class="field">
                        <label for="mkt-adj-to">{{ __('To') }}</label>
                        <input class="input" type="date" id="mkt-adj-to" name="period_end" required>
                    </div>
                    <div class="field">
                        <label for="mkt-adj-type">{{ __('Type') }}</label>
                        <select class="select" id="mkt-adj-type" name="adjustment_type">
                            <option value="pct">{{ __('% change') }}</option>
                            <option value="absolute">{{ __('Units (+ or −)') }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="mkt-adj-value">{{ __('Value') }}</label>
                        <input class="input" type="number" step="0.1" id="mkt-adj-value" name="adjustment_value" placeholder="{{ __('20 or -15') }}" required>
                    </div>
                    <div class="field">
                        <label for="mkt-adj-reason">{{ __('Reason') }}</label>
                        <select class="select" id="mkt-adj-reason" name="reason_code" required>
                            @foreach ($reasonCodes as $code => $label)
                                <option value="{{ $code }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="mkt-adj-note">{{ __('Note (optional)') }}</label>
                        <input class="input" type="text" id="mkt-adj-note" name="note" maxlength="255">
                    </div>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary btn-sm">{{ __('Add adjustment') }}</button>
                </div>
            </form>
        </section>

        <section class="flex min-w-0 flex-col gap-3">
            <h4 class="font-semibold text-sm">{{ __('New-product ramp curve') }}</h4>
            @if ($ramp)
                <p class="text-sm">
                    {{ __('Launch :m · initial :u units a month · ramp over :p months', ['m' => $ramp->launch_month->format('M Y'), 'u' => number_format($ramp->initial_monthly_units), 'p' => $ramp->ramp_period_months]) }}
                    <br>
                    <span class="muted">{{ $ramp->ramp_profile_source_asin ? __('Shaped on the Born to Run analog :a.', ['a' => $ramp->ramp_profile_source_asin]) : __('No analog: a placeholder straight-line ramp to twice the initial units.') }}</span>
                </p>
                <div>
                    <button type="button" class="btn btn-sm btn-danger" data-mkt-remove="{{ route('tools.marketplace-forecast.ramps.remove', $ramp) }}">{{ __('Remove ramp: back to the algorithmic units') }}</button>
                </div>
            @else
                <form class="flex flex-col gap-3" data-mkt-form="ramp" data-asin="{{ $asin }}">
                    @csrf
                    <input type="hidden" name="asin" value="{{ $asin }}">
                    <div class="grid gap-3 sm:grid-cols-3">
                        <div class="field">
                            <label for="mkt-ramp-launch">{{ __('Launch month') }}</label>
                            <input class="input" type="month" id="mkt-ramp-launch" name="launch_month" required>
                        </div>
                        <div class="field">
                            <label for="mkt-ramp-units">{{ __('Initial units a month') }}</label>
                            <input class="input" type="number" min="1" id="mkt-ramp-units" name="initial_monthly_units" required>
                        </div>
                        <div class="field">
                            <label for="mkt-ramp-months">{{ __('Ramp period (months)') }}</label>
                            <input class="input" type="number" min="1" value="3" id="mkt-ramp-months" name="ramp_period_months">
                        </div>
                    </div>
                    <div class="field">
                        <label for="mkt-ramp-analog">{{ __('Analog ASIN (optional)') }}</label>
                        <input class="input mono" type="text" id="mkt-ramp-analog" name="ramp_profile_source_asin" maxlength="20" placeholder="{{ __('A profiled Born to Run launch, from the Bulk-buy tab') }}">
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary btn-sm">{{ __('Set ramp curve') }}</button>
                    </div>
                </form>
            @endif
        </section>
    </div>
</div>
