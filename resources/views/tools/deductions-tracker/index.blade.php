{{--
    Deductions Tracker (Phase 4, batch 2; spec 12.1): what Amazon paid and
    deducted, by month and category, against Net Realized Price's rate boxes,
    and each deduction's dispute status. DeductionsTrackerController.
--}}
@php
    $tabs = ['overview' => __('Overview'), 'undisputed' => __('Not disputed'), 'lines' => __('Every line'), 'rules' => __('Categories'), 'sources' => __('Sources')];
@endphp
<x-layouts.app title="Deductions Tracker" breadcrumb="Amazon">
    <x-slot:subtitle>{{ __('What Amazon actually paid and deducted, against the rates Net Realized Price models, and which deductions are disputed.') }}</x-slot:subtitle>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <x-tabs id="dt-tabs" :tabs="$tabs" :active="$tab" :label="__('Deductions Tracker sections')" />
        <div class="flex flex-wrap items-center gap-2">
            <x-freshness-badge id="dt-freshness" :updated-at="$lastPull" :stale-after-hours="50" source="deductions:pull" />
            <x-tour-button id="dt-tour-btn" :steps="array_values(array_filter([
                ['element' => '#dt-tabs', 'intro' => __('Overview: deduction rates by month and category, and the actual rates beside Net Realized Price\'s rate boxes. Not disputed: deductions nobody has disputed yet, oldest first. Every line: each payment line. Categories: the rules that sort lines into categories. Sources: the Amazon pulls and the export upload.')],
                $tab === 'overview' && $hasData ? ['element' => '#dt-monthly', 'intro' => __('Each rate is what Amazon deducted in a category as a share of the invoices it paid that month.')] : null,
                ['element' => '#dt-freshness', 'intro' => __('Amazon\'s payments are read every morning from its Finance Remittance API.')],
            ]))" />
        </div>
    </div>

    @if (! $hasData && $tab !== 'sources' && $tab !== 'rules')
        <x-empty-state :title="__('No payments yet')" icon="receipt">
            {{ __('Amazon\'s payments arrive with the first deductions:pull. If the API isn\'t available, an admin can upload the Vendor Central remittance export under Sources.') }}
        </x-empty-state>
    @else
        @include('tools.deductions-tracker._tab-'.$tab)
    @endif
</x-layouts.app>
