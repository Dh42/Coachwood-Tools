{{--
    Found issue 45: which currency the revenue on this tab is in
    ($revenueCurrency: 'CAD', 'USD', 'mixed' or null). The old app pulled
    revenue in US dollars and showed it as a plain "$"; geo:backfill
    --restart pulls the history again in Canadian dollars. A period that
    mixes the two shows no revenue rather than adding them together.
--}}
@if ($revenueCurrency === 'mixed')
    <x-notice tone="warn" id="geo-currency-notice" :title="__('Revenue is hidden for now.')">
        {{ __('This period mixes weeks in US dollars, as the old app pulled them, with weeks in Canadian dollars. The history is being pulled again in Canadian dollars, and revenue comes back here when that finishes. Units are not affected.') }}
    </x-notice>
@elseif ($revenueCurrency === 'USD')
    <x-notice tone="info" id="geo-currency-notice" :title="__('Revenue is in US dollars (US$).')">
        {{ __('The old app pulled revenue in US dollars, Amazon\'s default. It stays in US dollars until the history has been pulled again in Canadian dollars. Units are not affected.') }}
    </x-notice>
@endif
