{{--
    Gates (spec 9.7) per model against flat90, the PO gate, and the switch.
    Decision 2026-11-30: an admin switches the live model, with a reason; a
    model is offered only when it passes every gate; flat90 is always allowed.
--}}
@php
    use App\Forecast\Engine\DemandEngine;

    $isAdmin = auth()->user()->hasRole('admin');
    $live = $params->live_model_key;
    $passing = collect($gateResults)->filter(fn ($r, $m) => $m !== $live && ($m === 'flat90' || $r['passes']))->keys();
    $tone = fn (?bool $pass) => $pass === null ? 'mute' : ($pass ? 'good' : 'bad');
    $word = fn (?bool $pass) => $pass === null ? __('Not scored') : ($pass ? __('Pass') : __('Fail'));
@endphp

<x-card id="lab-live-model" :title="__('Live demand model')">
    <p class="muted text-sm">
        {{ __(':m is live. Its weekly forecast is the demand the corrected PO simulator uses, and the supply export names it. The others run every Monday in shadow. Parameters version :v.', ['m' => DemandEngine::LABELS[$live] ?? $live, 'v' => $params->id]) }}
        @if ($live !== 'flat90')
            {{ __('A large planned event nobody has confirmed is left out of the live model\'s runs; confirm it on the Demand events tab.') }}
        @endif
    </p>
    @if (! $isAdmin)
        <p class="muted text-sm m-0">{{ __('Only an admin can switch the live model.') }}</p>
    @elseif ($passing->isEmpty())
        <p class="muted text-sm m-0">{{ __('No other model has passed every gate yet, so there is nothing to switch to.') }}</p>
    @else
        <form method="post" action="{{ route('tools.forecast-accuracy-lab.live-model') }}" class="form-stack">
            @csrf
            <div class="field">
                <label for="lab-model">{{ __('Make live') }}</label>
                <select class="select" id="lab-model" name="model" required>
                    @foreach ($passing as $m)
                        <option value="{{ $m }}">{{ DemandEngine::LABELS[$m] }}</option>
                    @endforeach
                </select>
            </div>
            <x-form-field name="reason" :label="__('Reason')" :value="old('reason')" :placeholder="__('Required, for the history')" maxlength="255" required />
            @error('model')<p class="field-error"><x-icon name="alert" size="sm" />{{ $message }}</p>@enderror
            <div class="form-actions"><button type="submit" class="btn btn-primary">{{ __('Switch from the next run') }}</button></div>
        </form>
    @endif
</x-card>

@foreach (DemandEngine::MODELS as $model)
    @php $r = $gateResults[$model]; @endphp
    @continue(! $r['applicable'])
    <x-card :title="DemandEngine::LABELS[$model]">
        <x-slot:actions>
            <x-status-badge :tone="$r['passes'] ? 'good' : 'mute'">{{ $r['passes'] ? __('Passes every gate') : __('Not yet') }}</x-status-badge>
        </x-slot:actions>
        <x-data-table :caption="__('Gates for :m', ['m' => DemandEngine::LABELS[$model]])">
            <thead><tr><x-th>{{ __('Status') }}</x-th><x-th>{{ __('Gate') }}</x-th><x-th>{{ __('Result') }}</x-th></tr></thead>
            <tbody>
                @foreach ($r['gates'] as $g)
                    <tr>
                        <td><x-status-badge :tone="$tone($g['pass'])">{{ $word($g['pass']) }}</x-status-badge></td>
                        <td>{{ $g['label'] }}<br><span class="muted text-sm">{{ $g['rule'] }}</span></td>
                        <td>{{ $g['value'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    </x-card>
@endforeach

<x-card id="lab-po-gate" :title="__('PO layer, gated separately')">
    <x-slot:actions><x-status-badge :tone="$tone($poGate['pass'])">{{ $word($poGate['pass']) }}</x-status-badge></x-slot:actions>
    <p class="muted text-sm m-0">{{ $poGate['rule'] }}: {{ $poGate['value'] }}. {{ __('A better demand score never switches the PO simulator; that switch is on PO Forecasting\'s Shadow tab.') }}</p>
</x-card>
