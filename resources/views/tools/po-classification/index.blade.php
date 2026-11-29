{{--
    PO Classification, ported from the old app's page onto the new design.
    po:classify classifies every PO line; this page rolls the lines up to
    one type per PO and lets a person override it with a reason. Born to run
    and manual orders only ever exist as overrides: Amazon sends nothing that
    tells them apart from a regular PO.

    Appendix B.2: a PO with review-queue lines and no bulk buy line is now
    "Review", not algorithmic. "Needs review" is separate: review lines and
    no override yet. Any override, even one back to the computed type,
    clears it.

    Behaviour is in resources/js/tools/po-classification.js; page data is in
    #po-classification-config. Expanding a row loads _po-detail (?ajax=1).
--}}
@php
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $typeLabels = [
        'bulk_buy' => __('Bulk buy'),
        'algorithmic' => __('Algorithmic'),
        'review' => __('Review'),
        'born_to_run' => __('Born to run'),
        'manual_order' => __('Manual order'),
    ];
    $typeTones = ['bulk_buy' => 'info', 'algorithmic' => 'mute', 'review' => 'warn', 'born_to_run' => 'accent', 'manual_order' => 'gap'];

    $tiles = [
        ['key' => 'all', 'label' => __('All POs'), 'sub' => null, 'tone' => null],
        ['key' => 'bulk_buy', 'label' => $typeLabels['bulk_buy'], 'sub' => null, 'tone' => $typeTones['bulk_buy']],
        ['key' => 'algorithmic', 'label' => $typeLabels['algorithmic'], 'sub' => null, 'tone' => $typeTones['algorithmic']],
        ['key' => 'review', 'label' => $typeLabels['review'], 'sub' => __('Review lines, no bulk buy'), 'tone' => $typeTones['review']],
        ['key' => 'born_to_run', 'label' => $typeLabels['born_to_run'], 'sub' => __('Override only'), 'tone' => $typeTones['born_to_run']],
        ['key' => 'manual_order', 'label' => $typeLabels['manual_order'], 'sub' => __('Override only'), 'tone' => $typeTones['manual_order']],
        ['key' => 'needs_review', 'label' => __('Needs review'), 'sub' => __('No override yet'), 'tone' => 'bad'],
    ];

    $tourSteps = [
        ['element' => '#poc-summary', 'intro' => __('Each count is a filter: click one to list only those POs. Bulk buy and algorithmic come from the rules shown here. Review means a line fits neither rule. Born to run and manual orders have nothing in Amazon\'s data to tell them apart, so they only ever come from an override.')],
        ['element' => '#poc-tile-needs_review', 'intro' => __('Needs review is a PO with review lines and no override yet. It clears once the PO has any override, even one that keeps the computed type.')],
        ['element' => '#poc-table', 'intro' => __('Click a PO number or the arrow to open it: each line\'s classification, the standard cost and discount behind it, a form to set or clear an override, and the override history. The address updates, so an open PO can be shared.')],
        ['element' => '#poc-detail-content', 'intro' => __('Computed is what the rules say; effective is what counts once an override is applied. Every override needs a reason and is added to the history; nothing in the history is ever edited.')],
    ];

    $pageConfig = [
        'overrideUrl' => route('tools.po-classification.override'),
        'indexUrl' => route('tools.po-classification.index'),
        't' => [
            'loading' => __('Loading the PO…'),
            'loadFailed' => __('Couldn\'t load this PO. Try again in a minute.'),
            'saved' => __('Override saved for :po.'),
            'saveFailed' => __('Couldn\'t save the override. Try again in a minute.'),
            'rowsShown' => __(':shown of :total POs'),
        ],
    ];

    $leadDays = fn ($row) => $row['min_lead_days'] === null ? '—'
        : ($row['min_lead_days'] === $row['max_lead_days'] ? (string) $row['min_lead_days'] : $row['min_lead_days'].'–'.$row['max_lead_days']);
@endphp
<x-layouts.app title="PO Classification" breadcrumb="Amazon · Purchase orders">
    <x-slot:subtitle>{{ __('Each PO\'s type from the daily classifier: bulk buy, algorithmic or review. Set an override, with a reason, when the rules get it wrong or for born to run and manual orders, which Amazon gives no sign of.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="poc-tour-btn" :steps="$tourSteps" />
    </x-slot:actions>

    <x-card id="poc-summary" :title="__('Classified POs')">
        <x-slot:actions>
            <span class="label">{{ __('Parameter version :v, effective :d', ['v' => $params->id, 'd' => $params->effective_from->format('M j, Y')]) }}</span>
        </x-slot:actions>

        <p class="muted text-sm">
            {{ __('A line is bulk buy at a discount against standard cost of :d% or lower, or a lead time of :n days or more; otherwise algorithmic if ordered on a :w (moved for holidays); otherwise review. A PO is bulk buy if any line is, review if any line needs review, and algorithmic otherwise.', [
                'd' => rtrim(rtrim(number_format((float) $params->discount_threshold_pct, 2), '0'), '.'),
                'n' => $params->lead_days_threshold,
                'w' => $params->replenishment_weekday,
            ]) }}
        </p>

        <div class="pm-tally" id="poc-tallies" role="group" aria-label="{{ __('Show POs by type') }}">
            @foreach ($tiles as $tile)
                <button type="button" id="poc-tile-{{ $tile['key'] }}" @class(['pm-tally-tile', 'tone-'.$tile['tone'] => $tile['tone']])
                        data-filter="{{ $tile['key'] }}" aria-pressed="{{ $tile['key'] === 'all' ? 'true' : 'false' }}">
                    <span class="stat-value" data-count>{{ number_format($statusCounts[$tile['key']] ?? 0) }}</span>
                    <span class="label">{{ $tile['label'] }}</span>
                    @if ($tile['sub'])<span class="faint text-xs">{{ $tile['sub'] }}</span>@endif
                </button>
            @endforeach
        </div>
    </x-card>

    <x-card id="poc-table">
        @if (empty($poList))
            <x-empty-state :title="__('No classified POs yet')" icon="layers">
                {{ __('POs appear here once po:classify has run against the imported PO lines with the current parameters.') }}
            </x-empty-state>
        @else
            <x-data-table caption="Classified POs" csv="po-classification.csv" :filter="false" id="poc-data-table">
                <x-slot:tools>
                    <label class="sr-only" for="poc-search">{{ __('Search POs') }}</label>
                    <input id="poc-search" class="input" type="search" placeholder="{{ __('Search by PO number') }}">
                    <span class="label" data-rows-status aria-live="polite"></span>
                </x-slot:tools>
                <thead>
                    <tr>
                        <x-th sort>{{ __('PO') }}</x-th>
                        <x-th sort>{{ __('Order date') }}</x-th>
                        <x-th sort type="number">{{ __('Lines') }}</x-th>
                        <x-th sort type="number">{{ __('Units') }}</x-th>
                        <x-th sort type="number">{{ __('Lead days') }}</x-th>
                        <x-th sort>{{ __('Type') }}</x-th>
                        <x-th><span class="sr-only">{{ __('Details') }}</span></x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($poList as $row)
                        @php $rowUrl = route('tools.po-classification.index', ['po' => $row['po_number']]); @endphp
                        <tr id="row-{{ Str::slug($row['po_number']) }}" class="[&.is-selected>td]:bg-surface-2"
                            data-po="{{ $row['po_number'] }}" data-type="{{ $row['effective_type'] }}"
                            data-needs-review="{{ $row['needs_review'] ? 1 : 0 }}" data-overridden="{{ $row['is_overridden'] ? 1 : 0 }}">
                            <td class="mono" data-value="{{ $row['po_number'] }}">
                                <a href="{{ $rowUrl }}" class="poc-row-link font-semibold">{{ $row['po_number'] }}</a>
                            </td>
                            <td data-value="{{ $row['order_date'] }}">{{ $row['order_date'] ? Carbon::parse($row['order_date'])->format('M j, Y') : '—' }}</td>
                            <td class="num">{{ number_format((int) $row['line_count']) }}</td>
                            <td class="num" data-value="{{ $row['total_units'] ?? -1 }}">{{ $row['total_units'] === null ? '—' : number_format((float) $row['total_units']) }}</td>
                            <td class="num" data-value="{{ $row['min_lead_days'] ?? -1 }}">{{ $leadDays($row) }}</td>
                            <td data-value="{{ $typeLabels[$row['effective_type']] ?? $row['effective_type'] }}" data-type-cell>
                                <div class="flex flex-wrap gap-1">
                                    <x-status-badge :tone="$typeTones[$row['effective_type']] ?? 'mute'" :icon="false">{{ $typeLabels[$row['effective_type']] ?? Str::headline($row['effective_type']) }}</x-status-badge>
                                    @if ($row['is_overridden'])<x-status-badge tone="mute" icon="edit">{{ __('Overridden') }}</x-status-badge>@endif
                                    @if ($row['needs_review'])<x-status-badge tone="bad">{{ __('Needs review') }}</x-status-badge>@endif
                                </div>
                            </td>
                            <td>
                                <a href="{{ $rowUrl }}" class="poc-row-link icon-btn icon-btn-sm group" aria-expanded="false" aria-label="{{ __('Show PO :po', ['po' => $row['po_number']]) }}">
                                    <x-icon name="chevron-down" size="sm" class="transition-transform group-aria-expanded:rotate-180" />
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>

    {{-- The type cell's badges, cloned by the script when an override changes a row. --}}
    <template id="poc-badges">
        @foreach ($typeLabels as $type => $label)
            <x-status-badge :tone="$typeTones[$type]" :icon="false" data-badge="{{ $type }}">{{ $label }}</x-status-badge>
        @endforeach
        <x-status-badge tone="mute" icon="edit" data-badge="overridden">{{ __('Overridden') }}</x-status-badge>
    </template>

    <script type="application/json" id="po-classification-config">@json($pageConfig)</script>
    @vite('resources/js/tools/po-classification.js')
</x-layouts.app>
