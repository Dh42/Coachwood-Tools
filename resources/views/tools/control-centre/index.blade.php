{{--
    Control Centre (Phase 4, batch 1; spec 11.4, 11.5): the ranked incidents
    from every rule, the old VC Birdseye's product cards, and the rules with
    their shadow state. ControlCentreController.
--}}
@php
    $tabs = ['incidents' => __('Incidents'), 'products' => __('Products'), 'rules' => __('Rules and digest')];
@endphp
<x-layouts.app title="Control Centre" breadcrumb="Amazon">
    <x-slot:subtitle>{{ __('Problems across the Amazon tools, ranked by the money and time at stake, with each product\'s full picture below.') }}</x-slot:subtitle>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <x-tabs id="cc-tabs" :tabs="$tabs" :active="$tab" :label="__('Control Centre sections')" />
        <div class="flex flex-wrap items-center gap-2">
            <x-freshness-badge id="cc-freshness" :updated-at="$lastEvaluated" :stale-after-hours="26" source="incidents:evaluate" />
            <x-tour-button id="cc-tour-btn" :steps="array_values(array_filter([
                ['element' => '#cc-tabs', 'intro' => __('Incidents are problems the rules found; Products is the old VC Birdseye, one card per product; Rules and digest shows each rule, whether it notifies, and who gets the daily email.')],
                $tab === 'incidents' ? ['element' => '#cc-incidents', 'intro' => __('Highest rank first. Rank weighs the money exposed, how soon it bites, how good the evidence is, and whether it can still be fixed. The three money figures are kept apart and never added: realized loss, weighted exposure, and gross sales at risk.')] : null,
                ['element' => '#cc-freshness', 'intro' => __('The rules run every morning after the Amazon pulls. Rules that read sales wait while a recent day of sales is missing.')],
            ]))" />
        </div>
    </div>

    @if ($isAdmin && $shadowCount > 0 && $tab !== 'rules')
        <x-notice tone="info">{{ trans_choice(':n unresolved incident is from rules still in shadow: only admins see it, and it isn\'t emailed. Switch a rule to notifying under Rules and digest once you\'ve reviewed it.|:n unresolved incidents are from rules still in shadow: only admins see them, and they aren\'t emailed. Switch a rule to notifying under Rules and digest once you\'ve reviewed it.', $shadowCount, ['n' => $shadowCount]) }}</x-notice>
    @endif

    @include('tools.control-centre._tab-'.$tab)
</x-layouts.app>
