{{--
    One PO, opened under its row on the PO Classification page (?ajax=1) and
    re-rendered after an override is saved. The root's data-* attributes let
    the page update the row and the counts without a reload.

    Expects $poNumber, $lines, $history, $computedType, $activeOverride and
    $effectiveType (PoClassificationController::poDetail).
--}}
@php
    $typeLabels = [
        'bulk_buy' => __('Bulk buy'),
        'algorithmic' => __('Algorithmic'),
        'review' => __('Review'),
        'review_queue' => __('Review'),
        'born_to_run' => __('Born to run'),
        'manual_order' => __('Manual order'),
    ];
    $typeTones = ['bulk_buy' => 'info', 'algorithmic' => 'mute', 'review' => 'warn', 'review_queue' => 'warn', 'born_to_run' => 'accent', 'manual_order' => 'gap'];
    $label = fn ($type) => $typeLabels[$type] ?? \Illuminate\Support\Str::headline((string) $type);
    $money = fn ($v) => $v === null ? '—' : number_format((float) $v, 2);
    $overrideOptions = ['bulk_buy', 'algorithmic', 'born_to_run', 'manual_order'];
@endphp
<div class="grid gap-6 lg:grid-cols-[minmax(0,7fr)_minmax(0,5fr)]" data-po-detail
     data-po="{{ $poNumber }}" data-effective-type="{{ $effectiveType }}" data-overridden="{{ $history->isNotEmpty() ? 1 : 0 }}">
    <section class="flex min-w-0 flex-col gap-3">
        <h3 class="font-semibold">{{ __('Lines') }}</h3>
        @if ($lines->isEmpty())
            <p class="muted text-sm">{{ __('No classified lines for this PO with the current parameters.') }}</p>
        @else
            <div class="table-wrap">
                <table class="table">
                    <caption class="sr-only">{{ __('Lines of PO :po', ['po' => $poNumber]) }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Product') }}</th>
                            <th scope="col">{{ __('Order date') }}</th>
                            <th scope="col">{{ __('Weekday') }}</th>
                            <th scope="col" class="num">{{ __('Lead days') }}</th>
                            <th scope="col" class="num">{{ __('Cost') }}</th>
                            <th scope="col" class="num">{{ __('Std. cost') }}</th>
                            <th scope="col" class="num">{{ __('Discount') }}</th>
                            <th scope="col">{{ __('Computed') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lines as $line)
                            <tr>
                                <td>
                                    <span class="mono" title="{{ $line->product_name }}">{{ $line->asin }}</span>
                                    <div class="muted text-xs mono">{{ $line->sku ?? '—' }}</div>
                                </td>
                                <td>{{ $line->order_date ? \Illuminate\Support\Carbon::parse($line->order_date)->format('M j, Y') : '—' }}</td>
                                <td>{{ $line->order_weekday ?? '—' }}</td>
                                <td class="num">{{ $line->lead_days ?? '—' }}</td>
                                <td class="num">{{ $money($line->cost) }}</td>
                                <td class="num" title="{{ __('Confidence: :c', ['c' => $line->standard_cost_confidence ?? __('unknown')]) }}">
                                    {{ $money($line->standard_cost_used) }}
                                    @if ($line->standard_cost_confidence === 'low')
                                        <x-status-badge tone="warn" :icon="false">{{ __('Low confidence') }}</x-status-badge>
                                    @endif
                                </td>
                                <td class="num">{{ $line->discount_pct === null ? '—' : number_format((float) $line->discount_pct, 1).'%' }}</td>
                                <td><x-status-badge :tone="$typeTones[$line->line_classification] ?? 'mute'" :icon="false">{{ $label($line->line_classification) }}</x-status-badge></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="flex min-w-0 flex-col gap-4">
        <div class="flex flex-col gap-2">
            <h3 class="font-semibold">{{ __('Classification') }}</h3>
            <dl class="grid grid-cols-[auto_1fr] items-center gap-x-4 gap-y-2 text-sm">
                <dt class="muted">{{ __('Computed') }}</dt>
                <dd><x-status-badge :tone="$typeTones[$computedType] ?? 'mute'" :icon="false">{{ $label($computedType) }}</x-status-badge></dd>
                <dt class="muted">{{ __('Effective') }}</dt>
                <dd class="flex flex-wrap items-center gap-1">
                    <x-status-badge :tone="$typeTones[$effectiveType] ?? 'mute'" :icon="false">{{ $label($effectiveType) }}</x-status-badge>
                    @if ($activeOverride !== null)
                        <x-status-badge tone="mute" icon="edit">{{ __('Overridden') }}</x-status-badge>
                    @elseif ($history->isNotEmpty())
                        <span class="muted text-xs">{{ __('Override cleared; using the computed type') }}</span>
                    @endif
                </dd>
            </dl>
        </div>

        <form class="form-stack" data-override-form data-po="{{ $poNumber }}" method="post" action="{{ route('tools.po-classification.override') }}">
            @csrf
            <div class="field">
                <label for="poc-override-type">{{ __('Set override') }}</label>
                <select class="select" id="poc-override-type" name="override_type">
                    <option value="">{{ __('None: use the computed type (:type)', ['type' => $label($computedType)]) }}</option>
                    @foreach ($overrideOptions as $option)
                        <option value="{{ $option }}" @selected($activeOverride === $option)>{{ $label($option) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="poc-override-reason">{{ __('Reason') }}</label>
                <input class="input" type="text" id="poc-override-reason" name="reason" maxlength="255" required placeholder="{{ __('Why, for the history') }}">
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary btn-sm">{{ __('Save override') }}</button>
            </div>
        </form>

        <div class="flex flex-col gap-2">
            <h3 class="font-semibold">{{ __('Override history') }}</h3>
            @if ($history->isEmpty())
                <p class="muted text-sm">{{ __('No override has ever been set for this PO.') }}</p>
            @else
                <div class="table-wrap">
                    <table class="table">
                        <caption class="sr-only">{{ __('Override history of PO :po', ['po' => $poNumber]) }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('When') }}</th>
                                <th scope="col">{{ __('Override') }}</th>
                                <th scope="col">{{ __('By') }}</th>
                                <th scope="col">{{ __('Reason') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($history as $entry)
                                <tr>
                                    <td title="{{ $entry->changed_at->format('Y-m-d H:i T') }}">{{ $entry->changed_at->format('M j, Y H:i') }}</td>
                                    <td>{{ $entry->override_type ? $label($entry->override_type) : __('Cleared') }}</td>
                                    <td>{{ $entry->changedByUser?->name ?? __('Imported from the old app') }}</td>
                                    <td class="whitespace-normal">{{ $entry->reason ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>
</div>
