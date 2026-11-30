{{--
    EOL review (MarketplaceForecastService::detectEolCandidates): pending
    candidates grouped by ASIN, each resolved as a whole, and the last 30
    decisions.
--}}
@php
    $signalLabels = [
        'no_po_in_window' => __('No POs in the review window'),
        'no_amazon_forecast' => __('Not in Amazon\'s forecast'),
        'possible_successor' => __('Possible successor in the product list'),
        'not_sold_flag' => __('Third-party seller on the price scan'),
    ];
    $statusLabels = ['confirmed_eol' => __('Confirmed EOL'), 'dismissed' => __('Dismissed')];
@endphp

<x-card id="mkt-eol-legend" :title="__('How to read this')">
    <x-slot:actions>
        <form method="post" action="{{ route('tools.marketplace-forecast.eol.run-detection') }}" id="mkt-eol-run-btn">
            @csrf
            <button type="submit" class="btn btn-sm"><x-icon name="play" size="sm" />{{ __('Run detection pass') }}</button>
        </form>
    </x-slot:actions>
    <p class="muted text-sm m-0">{{ __('Candidates come from four signals: no recent POs, absent from Amazon\'s forecast, a similar-titled product of the same type still being ordered, or a third-party seller on Pricing Intelligence\'s latest scan. Confirm or dismiss each; nothing here is applied automatically.') }}</p>
</x-card>

<x-card id="mkt-eol-table" :title="__('Pending review')">
    @if ($pending->isEmpty())
        <x-empty-state :title="__('Nothing pending review')" icon="check">
            {{ __('Run a detection pass to look for candidates.') }}
        </x-empty-state>
    @else
        <x-data-table caption="Pending EOL candidates" copy="asin">
            <thead>
                <tr>
                    <x-th sort column="asin">{{ __('SKU / ASIN') }}</x-th>
                    <x-th sort>{{ __('Title') }}</x-th>
                    <x-th>{{ __('Signals') }}</x-th>
                    <x-th>{{ __('Decision') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($pending as $asin => $candidates)
                    @php $p = $products->get($asin); @endphp
                    <tr>
                        <td data-value="{{ $asin }}">
                            {{ $p?->sku ?? $asin }}
                            <div class="muted text-xs mono">{{ $asin }}</div>
                        </td>
                        <td class="truncate-cell-sm text-sm" title="{{ $p?->title }}">{{ $p?->title ?? '—' }}</td>
                        <td class="whitespace-normal">
                            <ul class="flex flex-col gap-1 text-sm">
                                @foreach ($candidates as $c)
                                    <li><strong>{{ $signalLabels[$c->detection_signal] ?? $c->detection_signal }}</strong>: <span class="muted">{{ $c->detail }}</span></li>
                                @endforeach
                            </ul>
                        </td>
                        <td>
                            <div class="flex flex-col gap-2">
                                <form method="post" action="{{ route('tools.marketplace-forecast.eol.review') }}" class="flex flex-wrap items-center gap-2">
                                    @csrf
                                    <input type="hidden" name="asin" value="{{ $asin }}">
                                    <input type="hidden" name="status" value="confirmed_eol">
                                    <label class="sr-only" for="mkt-eol-successor-{{ $loop->index }}">{{ __('Successor ASIN') }}</label>
                                    <input class="input mono w-36" type="text" id="mkt-eol-successor-{{ $loop->index }}" name="successor_asin" maxlength="20" placeholder="{{ __('Successor (optional)') }}">
                                    <label class="sr-only" for="mkt-eol-end-{{ $loop->index }}">{{ __('End date') }}</label>
                                    <input class="input" type="date" id="mkt-eol-end-{{ $loop->index }}" name="end_date">
                                    <button type="submit" class="btn btn-sm">{{ __('Confirm EOL') }}</button>
                                </form>
                                <form method="post" action="{{ route('tools.marketplace-forecast.eol.review') }}">
                                    @csrf
                                    <input type="hidden" name="asin" value="{{ $asin }}">
                                    <input type="hidden" name="status" value="dismissed">
                                    <button type="submit" class="btn btn-sm">{{ __('Dismiss') }}</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    @endif
</x-card>

@if ($reviewed->isNotEmpty())
    <x-card id="mkt-eol-reviewed" :title="__('Recently reviewed')">
        <x-data-table caption="Recently reviewed EOL candidates" :filter="false">
            <thead>
                <tr>
                    <x-th sort>{{ __('ASIN') }}</x-th>
                    <x-th sort>{{ __('Signal') }}</x-th>
                    <x-th sort>{{ __('Decision') }}</x-th>
                    <x-th sort>{{ __('Reviewed') }}</x-th>
                    <x-th sort>{{ __('Successor') }}</x-th>
                    <x-th sort>{{ __('End date') }}</x-th>
                </tr>
            </thead>
            <tbody>
                @foreach ($reviewed as $c)
                    <tr>
                        <td class="mono">{{ $c->asin }}</td>
                        <td class="text-sm">{{ $signalLabels[$c->detection_signal] ?? $c->detection_signal }}</td>
                        <td><x-status-badge :tone="$c->status === 'confirmed_eol' ? 'bad' : 'mute'" :icon="false">{{ $statusLabels[$c->status] ?? $c->status }}</x-status-badge></td>
                        <td class="text-sm" data-value="{{ $c->reviewed_at?->toIso8601String() }}">
                            {{ $c->reviewed_at?->format('M j, Y') ?? '—' }}
                            @if ($c->reviewedByUser)<div class="muted text-xs">{{ $c->reviewedByUser->name }}</div>@endif
                        </td>
                        <td class="mono text-sm">{{ $c->successor_asin ?? '—' }}</td>
                        <td class="text-sm">{{ $c->end_date?->format('M j, Y') ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-data-table>
    </x-card>
@endif
