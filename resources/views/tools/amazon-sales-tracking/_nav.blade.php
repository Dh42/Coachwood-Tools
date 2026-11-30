{{--
    Amazon Sales Trends' sections: the four report tabs (?tab= on the index)
    and the Groups and Products screens. The report tabs keep the chosen
    metric and grain, so switching tabs doesn't reset them.
--}}
@php
    $astNavQuery = array_filter(request()->only(['metric', 'period']));
    $astOnReport = request()->routeIs('tools.amazon-sales-tracking.index');
    $astActiveTab = $astOnReport ? ($tab ?? 'movers') : null;
    $astReportTabs = [
        'movers' => __('Movers'),
        'trend' => __('Group trend'),
        'dimension-breakdown' => __('Dimension breakdown'),
        'cross-tab' => __('Cross-tab'),
    ];
@endphp
<nav class="tabs" id="ast-nav-tabs" aria-label="{{ __('Amazon Sales Trends sections') }}">
    @foreach ($astReportTabs as $key => $label)
        <a class="tab" href="{{ route('tools.amazon-sales-tracking.index', ['tab' => $key] + $astNavQuery) }}" @if ($astActiveTab === $key) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
    <a class="tab" href="{{ route('tools.amazon-sales-tracking.groups.index') }}" @if (request()->routeIs('tools.amazon-sales-tracking.groups.*')) aria-current="page" @endif>{{ __('Groups') }}</a>
    <a class="tab" href="{{ route('tools.amazon-sales-tracking.products.index') }}" @if (request()->routeIs('tools.amazon-sales-tracking.products.index')) aria-current="page" @endif>{{ __('Products') }}</a>
</nav>
