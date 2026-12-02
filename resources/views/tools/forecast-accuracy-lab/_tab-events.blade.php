{{--
    Demand events (spec 9.1 steps 1 and 5; decision 2026-11-30): filled from
    Pricing Intelligence and Deal Funding every morning, plus any a person
    adds here. Nobody has to add or confirm anything while flat90 is live.
--}}
@php
    use App\Models\DemandEvent;

    $sources = ['price_monitor' => __('Pricing Intelligence'), 'deal_funding' => __('Deal Funding'), 'amazon_promotion' => __('Amazon promotion report'), 'amazon_coupon' => __('Amazon coupon report'), 'manual' => __('Added here')];
    $types = ['deal' => __('Deal'), 'coupon' => __('Coupon'), 'price_event' => __('Price drop'), 'prime_day' => __('Prime Day'), 'other' => __('Other')];
    $today = now()->toDateString();
@endphp

<x-card id="lab-events-explainer" :title="__('How events are used')">
    <p class="muted text-sm m-0">
        {{ __('A past week with an event (any deal, coupon or planned event, or a price drop of at least :d%) is left out of the baseline, so a promotion doesn\'t inflate normal demand. A future week with a planned event (from Deal Funding or added here) is lifted by its factor: the one you give, or the family\'s measured lift in past event weeks. Price drops and badges are only seen as they happen, so they never lift a forecast.', ['d' => rtrim(rtrim(number_format($params->event_depth_pct, 2), '0'), '.')]) }}
        @if ($needsConfirming)
            {{ __('A model other than flat90 is live, so a future event with a factor of :f or more must be confirmed before the live forecast uses it.', ['f' => $params->large_event_factor]) }}
        @else
            {{ __('While flat90 is live, nobody needs to confirm anything.') }}
        @endif
    </p>
</x-card>

<x-card id="lab-event-form" :title="__('Add a planned event')">
    <form method="post" action="{{ route('tools.forecast-accuracy-lab.events.store') }}" class="form-stack">
        @csrf
        <div class="grid gap-3 sm:grid-cols-3">
        <div class="field">
            <label for="ev-target">{{ __('Product or family') }}</label>
            <select class="select" id="ev-target" name="target" required>
                <optgroup label="{{ __('Families') }}">
                    @foreach ($eventFamilies as $id => $name)<option value="family:{{ $id }}">{{ $name }}</option>@endforeach
                </optgroup>
                <optgroup label="{{ __('Products') }}">
                    @foreach ($eventAsins as $p)<option value="asin:{{ $p->asin }}" @selected(old('target') === 'asin:'.$p->asin)>{{ $p->asin }} · {{ $p->sku }}</option>@endforeach
                </optgroup>
            </select>
            @error('target')<p class="field-error"><x-icon name="alert" size="sm" />{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="ev-type">{{ __('Type') }}</label>
            <select class="select" id="ev-type" name="event_type">
                @foreach (['prime_day', 'deal', 'coupon', 'other'] as $t)<option value="{{ $t }}">{{ $types[$t] }}</option>@endforeach
            </select>
        </div>
        <x-form-field name="start_date" type="date" :label="__('From')" :value="old('start_date')" required />
        <x-form-field name="end_date" type="date" :label="__('To')" :value="old('end_date')" required />
        <x-form-field name="expected_multiplier" type="number" step="0.05" min="0.1" max="10" :label="__('Expected lift (optional)')" :value="old('expected_multiplier')" :hint="__('1.5 means half as much again. Blank uses the family\'s measured lift.')" />
        <x-form-field name="note" :label="__('Note')" :value="old('note')" maxlength="255" />
        </div>
        <div class="form-actions"><button type="submit" class="btn btn-primary">{{ __('Add event') }}</button></div>
    </form>
</x-card>

<x-card id="lab-events" :title="__('Events, the last 26 weeks and ahead')">
    @if ($events->isEmpty())
        <x-empty-state :title="__('No events')" icon="calendar">{{ __('forecast:sync-demand-events fills these every morning at 11:05 UTC.') }}</x-empty-state>
    @else
        <x-data-table caption="Demand events" csv="demand-events.csv">
            <thead>
                <tr>
                    <x-th sort>{{ __('From') }}</x-th><x-th sort>{{ __('To') }}</x-th><x-th sort>{{ __('Product or family') }}</x-th><x-th sort>{{ __('Type') }}</x-th>
                    <x-th sort>{{ __('Source') }}</x-th><x-th class="num">{{ __('Depth') }}</x-th><x-th class="num">{{ __('Lift') }}</x-th><x-th>{{ __('Note') }}</x-th><x-th>{{ __('Confirmed') }}</x-th><x-th></x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($events as $e)
                    @php $planned = in_array($e->source, DemandEvent::PLANNED_SOURCES, true); $future = $e->end_date->toDateString() >= $today; @endphp
                    <tr>
                        <td data-value="{{ $e->start_date->toDateString() }}">{{ $e->start_date->format('M j, Y') }}</td>
                        <td data-value="{{ $e->end_date->toDateString() }}">{{ $e->end_date->format('M j, Y') }}</td>
                        <td class="mono">{{ $e->asin ?? ($eventFamilies[$e->family_group_id] ?? __('Family #:id', ['id' => $e->family_group_id])) }}</td>
                        <td>{{ $types[$e->event_type] ?? $e->event_type }}</td>
                        <td>{{ $sources[$e->source] ?? $e->source }}</td>
                        <td class="num">{{ $e->depth_pct !== null ? number_format($e->depth_pct, 1).'%' : '—' }}</td>
                        <td class="num">{{ $e->expected_multiplier !== null ? '×'.number_format($e->expected_multiplier, 2) : ($planned ? __('family') : '—') }}</td>
                        <td class="muted text-sm">{{ $e->note }}</td>
                        <td>
                            @if ($e->confirmed_at)<x-status-badge tone="good">{{ $e->confirmer?->name ?? __('yes') }}</x-status-badge>
                            @elseif ($planned && $future && $needsConfirming)<x-status-badge tone="warn">{{ __('needs confirming') }}</x-status-badge>
                            @else —
                            @endif
                        </td>
                        <td class="flex gap-2">
                            @if ($planned && $future && ! $e->confirmed_at)
                                <form method="post" action="{{ route('tools.forecast-accuracy-lab.events.confirm', $e) }}">@csrf<button class="btn btn-sm" type="submit">{{ __('Confirm') }}</button></form>
                            @endif
                            @if ($e->source === 'manual')
                                <form method="post" action="{{ route('tools.forecast-accuracy-lab.events.destroy', $e) }}">@csrf<button class="btn btn-sm" type="submit">{{ __('Remove') }}</button></form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>
