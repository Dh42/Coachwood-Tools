{{--
    One SKU of a PO upload: its Cin7 check, batches, forecast status and PO
    lines. Rendered by the index page and by the check-batch and refresh-sku
    AJAX endpoints, which swap it in by data-sku. Behaviour is in
    resources/js/tools/po-checker.js.

    $sku, $lines (PoImportLine rows for this SKU), $priceEvent (optional:
    a price_events row this PO follows, spec 12.5).

    The detail wrapper keeps the class string "collapse" / "collapse show"
    the tests check, but the hidden attribute does the hiding. Tailwind
    also has a "collapse" utility (visibility: collapse), so the inner
    wrapper sets "visible" to undo it.
--}}
@php
    use App\Models\PoImportForecast;
    use App\Models\PoSkuCheck;
    use App\Services\PurchaseOrders\Cin7StockService;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $first = $lines->first();
    $requestedTotal = $lines->sum('requested_qty');
    $acceptedTotal = $lines->sum('accepted_qty');
    $fullyAccepted = $acceptedTotal >= $requestedTotal;
    $minDays = Cin7StockService::MIN_DAYS_TO_EXPIRY;

    // The over-forecast check is keyed by the first line's ASIN, as in the
    // old tool: one SKU group is one logical order line.
    $forecast = $first->asin
        ? PoImportForecast::where('import_id', $first->import_id)->where('asin', $first->asin)->first()
        : null;
    $totalThisMonth = $forecast ? (float) $forecast->existing_sum + $acceptedTotal : null;
    $isOverForecast = $forecast && (float) $forecast->new_fcst > 0 && $totalThisMonth > (float) $forecast->new_fcst;

    // The rest of the Cin7 eligibility result that set accepted_qty. Null
    // until the SKU has been checked once.
    $check = PoSkuCheck::where('import_id', $first->import_id)->where('amazon_sku', $sku)->first();

    $cin7Badge = null;
    if ($check) {
        if ($check->eligible_stock <= 0) {
            $cin7Badge = ['tone' => 'bad', 'label' => __('No eligible stock')];
        } elseif ($check->can_fill) {
            $cin7Badge = ['tone' => 'good', 'label' => __(':n available', ['n' => number_format($check->eligible_stock)])];
        } else {
            $cin7Badge = ['tone' => 'warn', 'label' => __('Short by :n units', ['n' => number_format($requestedTotal - $check->eligible_stock)])];
        }
    }

    $batchRows = [];
    if ($check && ! $check->is_non_batch) {
        $today = Carbon::today();
        foreach ($check->batches ?? [] as $b) {
            $expiry = Carbon::parse($b['expiry']);
            // Carbon 3's diffInDays() is signed: negative once the batch has expired.
            $daysLeft = (int) round($today->diffInDays($expiry));
            $tag = match (true) {
                $daysLeft < 0 => ['tone' => 'bad', 'label' => __('Expired')],
                ! $b['ok'] || $daysLeft < $minDays => ['tone' => 'warn', 'label' => __('Under :n days', ['n' => $minDays])],
                default => null,
            };
            $batchRows[] = ['batch' => $b['batch'], 'expiry' => $expiry, 'days_left' => $daysLeft, 'available' => $b['available'], 'ok' => $b['ok'], 'tag' => $tag];
        }
    }
    $ineligibleTotal = collect($batchRows)->where('ok', false)->sum('available');
    $unitLabel = $first->is_caddy ? __('Available (eaches, ×:n)', ['n' => Cin7StockService::CADDY_SIZE]) : __('Available (cases)');

    // Fully fillable and not over forecast: nothing to decide, so it starts
    // collapsed. Never checked, short, no stock or over forecast: expanded.
    $isCollapsedByDefault = (bool) ($check && $check->can_fill && ! $isOverForecast);
    $slug = Str::slug($sku);
    $detailId = 'sku-detail-'.$slug;

    $money = fn ($v) => '$'.number_format((float) $v, 2);
@endphp
<section class="card sku-card" data-sku="{{ $sku }}" id="sku-card-{{ $slug }}"
         @if ($forecast) data-new-fcst="{{ $forecast->new_fcst }}" data-existing-sum="{{ $forecast->existing_sum }}" @endif
         @if ($check) data-po-qtys="{{ $lines->pluck('requested_qty')->values()->toJson() }}" data-eligible-stock="{{ $check->eligible_stock }}" @endif>
    <div class="card-body">
        <div class="card-head items-start">
            <div class="flex min-w-0 flex-col gap-1">
                <div class="flex flex-wrap items-center gap-2">
                    <h3 class="card-title">{{ $sku }}</h3>
                    @if ($first->is_caddy)
                        <x-status-badge tone="info" :title="__('Sold as eaches on Amazon, stocked in Cin7 as cases of :n', ['n' => Cin7StockService::CADDY_SIZE])">{{ __('Caddy ×:n', ['n' => Cin7StockService::CADDY_SIZE]) }}</x-status-badge>
                    @endif
                </div>
                <div class="sku-product-name muted line-clamp-2 text-sm" title="{{ $first->product_name }}">{{ $first->product_name }}</div>
                <div class="label">
                    {{ trans_choice('Need :n units across :count PO line.|Need :n units across :count PO lines.', $lines->count(), ['n' => number_format($requestedTotal), 'count' => $lines->count()]) }}
                    @if ($check?->checked_at)
                        <span class="faint">· {{ __('Checked :time', ['time' => $check->checked_at->diffForHumans()]) }}</span>
                    @endif
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if ($forecast)
                    <x-status-badge :tone="$isOverForecast ? 'bad' : 'good'" class="forecast-status-badge"
                                    :title="__('Forecast :fcst, :sum already ordered this month', ['fcst' => number_format((float) $forecast->new_fcst), 'sum' => number_format((float) $forecast->existing_sum)])">
                        <span class="forecast-status-text">{{ $isOverForecast ? __('Over forecast') : __('Forecast OK') }}</span>
                    </x-status-badge>
                @endif
                @if ($cin7Badge)
                    <x-status-badge :tone="$cin7Badge['tone']" class="cin7-status-badge">{{ $cin7Badge['label'] }}</x-status-badge>
                @else
                    <x-status-badge tone="mute" class="cin7-status-badge">{{ __('Not checked') }}</x-status-badge>
                @endif
                <x-status-badge :tone="$fullyAccepted ? 'good' : ($acceptedTotal > 0 ? 'warn' : 'mute')" :icon="false" class="sku-status-badge">
                    {{ __(':accepted / :requested accepted', ['accepted' => number_format($acceptedTotal), 'requested' => number_format($requestedTotal)]) }}
                </x-status-badge>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <label class="sr-only" for="cin7-sku-{{ $slug }}">{{ __('Cin7 SKU override for :sku', ['sku' => $sku]) }}</label>
            <input type="text" id="cin7-sku-{{ $slug }}" class="input cin7-sku-input w-44" placeholder="{{ __('Cin7 SKU override') }}" value="{{ $first->cin7_sku }}">
            <button type="button" class="btn btn-sm refresh-sku-btn">{{ __('Re-check') }}</button>
            <button type="button" class="btn btn-sm sku-collapse-toggle ml-auto aria-[expanded=false]:[&_.icon]:-rotate-90"
                    aria-expanded="{{ $isCollapsedByDefault ? 'false' : 'true' }}" aria-controls="{{ $detailId }}">
                <x-icon name="chevron-down" size="sm" class="transition-transform" />{{ __('Details') }}
            </button>
        </div>

        @isset($priceEvent)
            @php
                $eventFrom = Carbon::parse($priceEvent->first_new_observed_at)->format('M j');
                $eventEnd = $priceEvent->status === 'open'
                    ? __('still open')
                    : ($priceEvent->ended_at ? __('ended :date', ['date' => Carbon::parse($priceEvent->ended_at)->format('M j')]) : __('now closed'));
                $depth = ((float) $priceEvent->depth_pct > 0 ? '−' : '').number_format((float) $priceEvent->depth_pct, 1).'%';
            @endphp
            <x-notice tone="warn" class="sku-price-event">
                {{ __('Follows an Amazon.ca price drop: :old → :new (:depth) from :from, :end.', ['old' => $money($priceEvent->old_price), 'new' => $money($priceEvent->new_price), 'depth' => $depth, 'from' => $eventFrom, 'end' => $eventEnd]) }}
                @can('tool.pricing-intelligence')
                    <a href="{{ route('tools.pricing-intelligence.timeline', ['product' => $priceEvent->product_id]) }}">{{ __('See the price timeline') }}</a>
                @endcan
            </x-notice>
        @endisset

        <div class="collapse {{ $isCollapsedByDefault ? '' : 'show' }}" id="{{ $detailId }}" data-sku-detail @if ($isCollapsedByDefault) hidden @endif>
            <div class="visible flex flex-col gap-4">
                @if ($check)
                    @if ($check->is_non_batch)
                        <p class="text-sm">
                            <span class="muted">{{ __('No batch/lot tracking:') }}</span>
                            <strong>{{ number_format($check->eligible_stock) }}{{ $first->is_caddy ? __(' eaches (×:n from cases)', ['n' => Cin7StockService::CADDY_SIZE]) : __(' units') }}</strong>
                            {{ __('available.') }}
                            <span class="muted">{{ __('All stock counts as eligible, as there is no expiry tracking.') }}</span>
                        </p>
                    @elseif (empty($batchRows))
                        <x-notice tone="warn">{{ __('No batch records found in Cin7 for SKU :sku. Check the SKU, or enter a Cin7 SKU override and re-check.', ['sku' => $first->cin7_sku ?: $sku]) }}</x-notice>
                    @else
                        <div class="flex flex-col gap-2">
                            <div class="label">{{ __('Batches on hand, first to expire first') }}</div>
                            <div class="table-wrap">
                                <table class="table">
                                    <caption class="sr-only">{{ __('Cin7 batches for :sku', ['sku' => $sku]) }}</caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('Batch') }}</th>
                                            <th scope="col">{{ __('Expiry') }}</th>
                                            <th scope="col" class="num">{{ __('Days left') }}</th>
                                            <th scope="col" class="num">{{ $unitLabel }}</th>
                                            <th scope="col">{{ __('Amazon eligible') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($batchRows as $b)
                                            <tr>
                                                <td class="mono">{{ $b['batch'] }}</td>
                                                <td>{{ $b['expiry']->format('M j, Y') }}</td>
                                                <td class="num">
                                                    {{ trans_choice(':n day|:n days', abs($b['days_left']), ['n' => number_format($b['days_left'])]) }}
                                                    @if ($b['tag'])<x-status-badge :tone="$b['tag']['tone']" :icon="false" class="ml-1">{{ $b['tag']['label'] }}</x-status-badge>@endif
                                                </td>
                                                <td class="num">{{ number_format($b['available']) }}</td>
                                                <td>
                                                    @if ($b['ok'])
                                                        <x-status-badge tone="good">{{ __('Eligible') }}</x-status-badge>
                                                    @else
                                                        <x-status-badge tone="bad">{{ __('Not eligible') }}</x-status-badge>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif

                    <div class="flex flex-wrap gap-x-6 gap-y-1 text-sm">
                        @unless ($check->is_non_batch)
                            <span>{{ __('Eligible stock:') }} <strong>{{ number_format($check->eligible_stock) }}</strong></span>
                            @if ($ineligibleTotal > 0)
                                <span class="muted">{{ __('Not eligible (expires within :n days):', ['n' => $minDays]) }} {{ number_format($ineligibleTotal) }}</span>
                            @endif
                        @endunless
                        <span>{{ __('Required:') }} <strong>{{ number_format($requestedTotal) }}</strong></span>
                        @if (! $check->can_fill && $check->eligible_stock > 0)
                            <span>{{ __('Short:') }} <strong>{{ number_format($requestedTotal - $check->eligible_stock) }}</strong></span>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-end gap-2">
                        <div class="field">
                            <label for="supply-cap-{{ $slug }}">{{ __('Internal supply cap') }}</label>
                            <input type="number" min="0" step="1" id="supply-cap-{{ $slug }}" class="input supply-cap-input w-32 data-applied:border-(--warn)" placeholder="{{ __('e.g. 300') }}">
                        </div>
                        <button type="button" class="btn btn-sm apply-cap-btn">{{ __('Apply') }}</button>
                        <button type="button" class="btn btn-sm clear-cap-btn">{{ __('Reset') }}</button>
                        <x-status-badge tone="warn" class="cap-applied-badge" hidden>{{ __('Cap applied') }}</x-status-badge>
                        <span class="field-hint basis-full">{{ __('Caps the total units sent; accepted quantities are shared out in proportion. Reset goes back to the Cin7 eligible stock.') }}</span>
                    </div>
                @endif

                <div class="table-wrap">
                    <table class="table po-lines-table">
                        <caption class="sr-only">{{ __('PO lines for :sku', ['sku' => $sku]) }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('PO') }}</th>
                                <th scope="col">{{ __('ASIN') }}</th>
                                <th scope="col">{{ __('Ship to') }}</th>
                                <th scope="col">{{ __('Window') }}</th>
                                <th scope="col" class="num">{{ __('Requested') }}</th>
                                <th scope="col" class="num">{{ __('Accepted') }}</th>
                                <th scope="col" class="num">{{ __('Cost') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($lines as $line)
                                <tr>
                                    <td class="mono">{{ $line->po_number }}</td>
                                    <td class="mono">{{ $line->asin }}</td>
                                    <td class="truncate-cell-sm" title="{{ $line->ship_to_location }}">{{ $line->ship_to_location }}</td>
                                    <td>{{ $line->window_start?->format('M j') }} – {{ $line->window_end?->format('M j') }}</td>
                                    <td class="num">{{ number_format($line->requested_qty) }}</td>
                                    <td class="num">
                                        <label class="sr-only" for="accepted-{{ $slug }}-{{ $line->line_index }}">{{ __('Accepted quantity, :po line :n', ['po' => $line->po_number, 'n' => $line->line_index + 1]) }}</label>
                                        <input type="number" min="0" step="1" id="accepted-{{ $slug }}-{{ $line->line_index }}" class="input accepted-qty-input w-24 text-right"
                                               data-sku="{{ $sku }}" data-index="{{ $line->line_index }}" value="{{ $line->accepted_qty }}">
                                    </td>
                                    <td class="num">{{ $money($line->cost) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</section>
