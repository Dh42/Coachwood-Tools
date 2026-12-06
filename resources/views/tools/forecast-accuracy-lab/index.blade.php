{{--
    Forecast Accuracy Lab (Phase 3, batch 5; spec 9.5 to 9.7). The new
    demand models run in shadow beside flat90, the current method; this page
    shows how each would have done (the backtest), the gates a model must
    pass, each model's latest forecast, the demand events and the supply
    export. ForecastAccuracyLabController.
--}}
@php
    use App\Forecast\Engine\DemandEngine;
    use Illuminate\Support\Carbon;

    $tabs = [
        'scores' => __('Accuracy'),
        'gates' => __('Gates and live model'),
        'forecasts' => __('Forecasts'),
        'stock' => __('Stock risk'),
        'events' => __('Demand events'),
        'supply' => __('Supply export'),
    ];
    $date = fn ($d) => $d ? Carbon::parse($d)->format('M j, Y') : '—';
    $live = $params->live_model_key;
@endphp
<x-layouts.app title="Forecast Accuracy Lab" breadcrumb="Amazon · Forecast">
    <x-slot:subtitle>{{ __('The new demand models, scored against the current forecast on what actually sold. A model goes live only when it passes every gate and an admin switches it.') }}</x-slot:subtitle>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <x-tabs id="lab-tabs" :tabs="$tabs" :active="$tab" :label="__('Forecast Accuracy Lab sections')" />
        <span class="label" id="lab-live">{{ __('Live demand model: :m', ['m' => DemandEngine::LABELS[$live] ?? $live]) }}</span>
    </div>

    @if ($lastBacktest && $lastBacktest->status === 'failed')
        <x-notice tone="bad" :title="__('The last backtest failed:')">{{ $lastBacktest->message }} {{ __('The page shows the last one that finished.') }}</x-notice>
    @endif

    @include('tools.forecast-accuracy-lab._tab-'.$tab)
</x-layouts.app>
