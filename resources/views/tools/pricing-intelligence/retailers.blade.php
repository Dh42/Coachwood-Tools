{{--
    Pricing Intelligence: retailer prices and product matching (Phase 2 step 6;
    spec 10.4, 10.5). RetailerPriceController. Nothing here fetches anything;
    BioSteel and Canadian Protein Shopify prices arrive with pricing:retail-prices.
--}}
@php
    $tabs = [
        'prices' => __('Prices'),
        'matches' => $reviewCount > 0 ? __('Matches (:n to review)', ['n' => $reviewCount]) : __('Matches'),
        'costco' => __('Costco'),
        'add' => __('Add prices'),
    ];
    $tourSteps = [
        ['element' => '#rp-tabs', 'intro' => __('Prices: every retailer listing with its latest price. Matches: which listings are the same product as an Amazon ASIN, for a person to check. Costco: the Costco table, kept by an admin. Add prices: a price from any retailer, with a link or screenshot as evidence, or a CSV of them.')],
        ['element' => '#rp-freshness', 'intro' => __('BioSteel\'s own Shopify prices are read every morning. Costco and other retailers are entered by hand.')],
    ];
@endphp
<x-layouts.app title="Pricing Intelligence retailer prices" heading="Retailer prices" breadcrumb="Amazon · Pricing Intelligence" :flash-inline="true">
    <x-slot:subtitle>{{ __('Prices at other retailers, and which of their products match BioSteel\'s Amazon listings. Only verified exact and equivalent-pack matches are used as evidence for Amazon\'s price drops.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="rp-tour-btn" :steps="$tourSteps" />
        <a class="btn btn-sm" href="{{ route('tools.pricing-intelligence.index') }}">{{ __('Dashboard') }}</a>
        <a class="btn btn-sm" href="{{ route('tools.pricing-intelligence.events.index') }}">{{ __('Price events') }}</a>
        <x-freshness-badge id="rp-freshness" :updated-at="$lastPull ? \Illuminate\Support\Carbon::parse($lastPull) : null" :stale-after-hours="50" source="pricing:retail-prices" />
    </x-slot:actions>

    <x-flash-notices />
    @if ($errors->any())
        <x-notice tone="bad">{{ implode(' ', $errors->all()) }}</x-notice>
    @endif

    <x-tabs id="rp-tabs" :tabs="$tabs" :active="$tab" :label="__('Retailer price sections')" />

    @include('tools.pricing-intelligence.retailers._'.$tab)
</x-layouts.app>
