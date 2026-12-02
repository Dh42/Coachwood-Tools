{{--
    Amazon ASP & Deal Funding, ported from the old app onto the new design.
    What Amazon.ca actually sold each product for (unit-weighted ASP over a
    window) and an estimated per-SKU funding ask for 15/20/25% off deals,
    calibrated by the asks logged at the bottom.

    The weekly figures now come from the Amazon data pipeline's weekly costs
    (the `amazon_weekly_costs` view, `amazon:ingest weekly-costs`), not Net
    Realized Price's own pull, and the 30-day low from Pricing Intelligence's
    price checks (`price_observations`). See DealFundingService.

    Behaviour is in resources/js/tools/deal-funding.js: the window and
    reference selectors submit on change, the event estimate updates as you
    type, and a product's week detail opens under its row from a <template>.
--}}
@php
    use App\Services\DealFunding\DealFundingService;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $money = fn ($v) => $v === null ? '—' : '$'.number_format($v, 2);
    $pct = fn ($v) => $v === null ? '—' : number_format($v * 100, 1).'%';
    $window = $report['window'];
    $sourceBadge = [
        'sku' => ['tone' => 'good', 'label' => __('SKU history')],
        'type' => ['tone' => 'info', 'label' => __('Type history')],
        'default' => ['tone' => 'mute', 'label' => __('No history')],
    ];
    $tierCount = count(DealFundingService::TIERS);
    $query = ['days' => $days, 'ref' => $reference];

    // The weekly costs land on Mondays and Amazon lags about a week, so the
    // newest week is normally one to two weeks old. Three weeks means a pull was missed.
    $windowEnd = $window ? Carbon::parse($window['end']) : null;
    $stale = $windowEnd && $windowEnd->lt(now()->subDays(17)->startOfDay());
    $fmtDate = fn (string $d) => Carbon::parse($d)->format('M j, Y');

    $tourSteps = [
        ['element' => '#df-empty-state', 'intro' => __('Nothing to show until the Amazon data pipeline\'s weekly costs (amazon:ingest weekly-costs, Mondays) have stored at least one week.')],
        ['element' => '#df-freshness', 'intro' => __('The sales weeks this page covers. They come from Amazon\'s weekly figures, which lag about a week, so the newest week is never this week.')],
        ['element' => '#df-options', 'intro' => __('Pick the sales window (30/60/90 days) and which price each deal tier\'s % comes off. Event length and sales lift only feed the event funding estimate in each tier cell; they update as you type.')],
        ['element' => '#df-legend', 'intro' => __('Worth reading once: how ASP is weighted, the funding formula, and where each product\'s target margin comes from.')],
        ['element' => '#df-col-asp', 'intro' => __('What customers actually paid Amazon on average: total revenue ÷ total units, not an average of weekly prices.')],
        ['element' => '#df-expand', 'intro' => __('Open a product to see its units grouped by price band, and week by week.')],
        ['element' => '#df-col-margin', 'intro' => __('The margin Amazon is assumed to protect on a deal. The badge says where it came from: SKU history (this SKU\'s own logged asks) is the most reliable; No history means nothing is logged yet, so it assumes Amazon keeps its current margin %.')],
        ['element' => '#df-col-tier', 'intro' => __('The funding Amazon is likely to ask for per unit, as a % of what Amazon pays us, at the resulting deal price, plus an estimated event total.')],
        ['element' => '#df-export', 'intro' => __('Download the whole guide as a CSV, with the window and discount basis currently selected.')],
        ['element' => '#df-asks', 'intro' => __('Log what Amazon actually asked for after each deal. This is what makes the guide accurate: each ask teaches it the margin Amazon protects on that product.')],
        ['element' => '#df-import', 'intro' => __('After each event, paste Amazon\'s funding agreement here. Deal prices are filled in from Pricing Intelligence\'s price checks, and every imported ask calibrates that SKU.')],
    ];
@endphp
<x-layouts.app title="Amazon ASP & Deal Funding" breadcrumb="Amazon · Margin">
    <x-slot:subtitle>{{ __('What Amazon.ca actually sold each product for (total revenue ÷ total units, so busy weeks count for more than quiet ones) and an estimate of the funding Amazon will ask for on a 15/20/25% off deal. Funding figures are estimates; see "How this is calculated" before quoting one.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="df-tour-btn" :steps="$tourSteps" />
        @if ($window)
            <span class="inline-flex flex-wrap items-center gap-2" id="df-freshness" data-freshness>
                <span class="label">{{ $fmtDate($window['start']) }} – {{ $fmtDate($window['end']) }}</span>
                <x-status-badge :tone="$stale ? 'warn' : 'good'" :icon="$stale ? 'alert' : 'calendar'">
                    {{ $stale ? __('Stale') . ' · ' : '' }}{{ trans_choice(':count week|:count weeks', $window['weeks'], ['count' => $window['weeks']]) }} · {{ __('latest ended :ago', ['ago' => $windowEnd->diffForHumans()]) }}
                </x-status-badge>
            </span>
        @else
            <x-freshness-badge id="df-freshness" />
        @endif
    </x-slot:actions>

    @if (! $window)
        <x-card>
            <x-empty-state id="df-empty-state" :title="__('No weekly sales data yet')" icon="tag">
                {{ __('This tool reads the Amazon data pipeline\'s weekly costs (:cmd, which runs on Mondays). Nothing to show until that has stored at least one week.', ['cmd' => 'amazon:ingest weekly-costs']) }}
                @can('tool.data-reliability')
                    <a href="{{ route('tools.data-reliability.index') }}">{{ __('Check its status on Data Reliability.') }}</a>
                @else
                    {{ __('Data Reliability shows its status.') }}
                @endcan
            </x-empty-state>
        </x-card>
    @else
        <x-card id="df-options">
            <x-filter-bar :action="route('tools.deal-funding.index')" id="df-options-form">
                <fieldset class="field">
                    <span>{{ __('Window') }}</span>
                    <div class="segmented radio-segmented">
                        @foreach (DealFundingService::WINDOWS as $w)
                            <input type="radio" class="sr-only" name="days" id="df-days-{{ $w }}" value="{{ $w }}" @checked($days === $w) data-autosubmit>
                            <label for="df-days-{{ $w }}">{{ $w }} {{ __('days') }}</label>
                        @endforeach
                    </div>
                </fieldset>
                <label class="field">
                    <span>{{ __('Discount off') }}</span>
                    <select name="ref" id="df-ref" class="select" data-autosubmit>
                        @foreach (DealFundingService::REFERENCES as $key => $label)
                            <option value="{{ $key }}" @selected($reference === $key)>{{ $key === 'asp' ? __(':n-day ASP', ['n' => $days]) : __($label) }}</option>
                        @endforeach
                    </select>
                </label>
            </x-filter-bar>

            {{-- Not part of the form: these only feed the event estimate, in the browser. --}}
            <div class="filter-bar mt-3" id="df-event-inputs">
                <label class="field">
                    <span>{{ __('Event length (days)') }}</span>
                    <input type="number" id="df-event-days" class="input w-28" min="1" step="1" value="2">
                </label>
                <label class="field">
                    <span>{{ __('Sales lift (×)') }}</span>
                    <input type="number" id="df-event-lift" class="input w-28" min="0.1" step="0.1" value="3">
                </label>
            </div>

            <p class="muted text-sm mt-3 mb-0">
                {{ __('Sales weeks :start to :end (:n weeks, the latest available from Amazon), from the Amazon data pipeline\'s weekly costs (:cmd, Mondays).', ['start' => $window['start'], 'end' => $window['end'], 'n' => $window['weeks'], 'cmd' => 'amazon:ingest weekly-costs']) }}
                @if ($report['unsold_count'] > 0)
                    {{ trans_choice(':count active product with no Amazon sales in this window isn\'t shown.|:count active products with no Amazon sales in this window aren\'t shown.', $report['unsold_count'], ['count' => number_format($report['unsold_count'])]) }}
                @endif
            </p>
        </x-card>

        <details class="card scope-card" id="df-legend">
            <summary class="card-body font-semibold">{{ __('How this is calculated') }}</summary>
            <dl class="scope-list">
                <dt>{{ __('ASP') }}</dt>
                <dd>{{ __('Total shipped revenue ÷ total shipped units over the window, from Amazon\'s own weekly Vendor Central numbers: the price customers actually paid Amazon, weighted by how many sold at it. Weekly is the finest detail stored, so a week where the price changed part-way through counts as a blend of both prices.') }}</dd>

                <dt>{{ __('Discount off') }}</dt>
                <dd>{{ __('The price each tier\'s % comes off. Funding follows the discount from what Amazon has actually been selling at (ASP), not from list or the price on the day before the sale: on the Oct 2026 Prime Big Deal Days agreement, the 100-serving tubs were 25% under their pre-sale price but only ~17% under ASP, and funding came in at ~15% of cost. Use ASP unless you have a reason not to. "30-day Amazon.ca low" is the lowest price Pricing Intelligence\'s price checks saw Amazon.ca selling at in the last 30 days.') }}</dd>

                <dt>{{ __('Funding') }}</dt>
                <dd>
                    {{ __('Amazon asks for enough funding to keep its own margin on the deal at a level it\'s protecting:') }}
                    <code>{{ __('funding per unit = Amazon cost − deal price × (1 − target margin)') }}</code>.
                    {{ __('That\'s why the same % off can need very different funding: a product Amazon is already selling on a thin margin needs much more. "Amazon cost" is what Amazon pays us per unit.') }}
                </dd>

                <dt>{{ __('Target margin') }}</dt>
                <dd>
                    {{ __('Amazon doesn\'t publish this, so it\'s learned from the asks it has actually made. Each logged ask (bottom of the page) works backwards to the margin Amazon was protecting on that deal.') }}
                    <x-status-badge tone="good" :icon="false">{{ __('SKU history') }}</x-status-badge> {{ __('median of that SKU\'s last 5 logged asks.') }}
                    <x-status-badge tone="info" :icon="false">{{ __('Type history') }}</x-status-badge> {{ __('no asks for this SKU, so the median across its product type.') }}
                    <x-status-badge tone="mute" :icon="false">{{ __('No history') }}</x-status-badge> {{ __('nothing logged for this SKU or its type, so it assumes Amazon keeps the margin % it makes today at the window\'s ASP, never less than :floor%. Discounting off ASP, that works out to funding ≈ % off × Amazon cost. Checked against the Oct 2026 Prime Big Deal Days agreement it was right on median, but individual SKUs can be off by a few dollars. Log real asks to replace it.', ['floor' => (int) (DealFundingService::DEFAULT_MARGIN_FLOOR * 100)]) }}
                </dd>

                <dt>{{ __('Event estimate') }}</dt>
                <dd>{{ __('Funding per unit × average daily units over the window × event length × sales lift. Change the length and lift above; the estimates update as you type.') }}</dd>
            </dl>
        </details>

        <x-card id="df-guide" :title="__('Funding guide')">
            <x-slot:actions>
                <a class="btn btn-sm" id="df-export" href="{{ route('tools.deal-funding.export-csv', $query) }}"><x-icon name="csv" size="sm" />{{ __('Export CSV') }}</a>
            </x-slot:actions>
            <x-data-table caption="Amazon.ca ASP and estimated deal funding by product" id="df-table">
                <thead>
                    <tr>
                        <x-th sort>{{ __('Product') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Units') }}</x-th>
                        <x-th sort type="number" class="num" id="df-col-asp">{{ __('ASP') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Weekly range') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('List') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('30-day low') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Amazon cost') }}</x-th>
                        <x-th sort type="number" class="num" id="df-col-margin">{{ __('Target margin') }}</x-th>
                        @foreach (DealFundingService::TIERS as $tier)
                            <x-th sort type="number" class="num" :id="$loop->first ? 'df-col-tier' : null">{{ $tier }}% {{ __('off') }}</x-th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['rows'] as $row)
                        <tr data-asin="{{ $row['asin'] }}" data-daily-units="{{ $row['avg_daily_units'] }}">
                            <td class="wrap-cell" data-value="{{ $row['title'] }}">
                                <div class="flex items-start gap-2">
                                    @if (! empty($row['weeks']))
                                        <button type="button" class="icon-btn icon-btn-sm group shrink-0" data-df-expand="{{ $row['asin'] }}" aria-expanded="false"
                                                @if ($loop->first) id="df-expand" @endif
                                                aria-label="{{ __('Units by price for :sku', ['sku' => $row['sku'] ?? $row['asin']]) }}">
                                            <x-icon name="chevron-down" size="sm" class="transition-transform group-aria-expanded:rotate-180" />
                                        </button>
                                    @endif
                                    <div class="min-w-0">
                                        <span class="text-sm" title="{{ $row['title'] }}">{{ Str::limit($row['title'], 70) }}</span>
                                        <div class="muted text-xs mono">{{ $row['sku'] ?? '—' }} · {{ $row['asin'] }}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="num">{{ number_format($row['units']) }}</td>
                            <td class="num font-semibold" data-value="{{ $row['asp'] ?? -1 }}">{{ $money($row['asp']) }}</td>
                            <td class="num text-sm" data-value="{{ $row['week_min'] ?? -1 }}">
                                @if ($row['week_min'] !== null)
                                    {{ $money($row['week_min']) }}–{{ $money($row['week_max']) }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="num" data-value="{{ $row['list_price'] ?? -1 }}">{{ $money($row['list_price']) }}</td>
                            <td class="num" data-value="{{ $row['low30'] ?? -1 }}">{{ $money($row['low30']) }}</td>
                            <td class="num" data-value="{{ $row['cost'] ?? -1 }}">{{ $money($row['cost']) }}</td>
                            <td class="num" data-value="{{ $row['target_margin'] ?? -1 }}">
                                {{ $pct($row['target_margin']) }}
                                @if ($row['margin_source'])
                                    @php $b = $sourceBadge[$row['margin_source']]; @endphp
                                    <div><x-status-badge :tone="$b['tone']" :icon="false" :title="$row['margin_basis'] ? trans_choice(':count ask or promotion|:count asks and promotions', $row['margin_basis'], ['count' => $row['margin_basis']]) : null">{{ $b['label'] }}</x-status-badge></div>
                                @endif
                            </td>
                            @foreach ($row['tiers'] as $t)
                                <td class="num" data-value="{{ $t['funding_per_unit'] ?? -1 }}">
                                    @if ($t['funding_per_unit'] !== null)
                                        <div class="font-semibold">{{ $money($t['funding_per_unit']) }}<span class="muted text-xs font-normal">/{{ __('unit') }}</span></div>
                                        <div class="text-xs">{{ $pct($t['pct_of_cost']) }} {{ __('of cost') }}</div>
                                        <div class="muted text-xs">{{ __('at') }} {{ $money($t['deal_price']) }}</div>
                                        <div class="muted text-xs df-event-total" data-funding="{{ $t['funding_per_unit'] }}"></div>
                                    @else
                                        <span class="muted">—</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        </x-card>

        {{-- Each product's week detail, opened under its row by deal-funding.js. --}}
        @foreach ($report['rows'] as $row)
            @continue(empty($row['weeks']))
            <template id="df-detail-{{ $row['asin'] }}">
                <div class="grid gap-6 lg:grid-cols-2">
                    <section class="flex min-w-0 flex-col gap-2">
                        <h3 class="font-semibold">{{ __('Units by price') }}</h3>
                        <div class="table-wrap">
                            <table class="table">
                                <caption class="sr-only">{{ __('Units by price for :asin', ['asin' => $row['asin']]) }}</caption>
                                <thead><tr><th scope="col">{{ __('Price') }}</th><th scope="col" class="num">{{ __('Units') }}</th><th scope="col" class="num">{{ __('Share') }}</th></tr></thead>
                                <tbody>
                                    @foreach ($row['price_bands'] as $band)
                                        <tr>
                                            <td>${{ $band['from'] }}.00–{{ $band['from'] }}.99</td>
                                            <td class="num">{{ number_format($band['units']) }}</td>
                                            <td class="num">{{ $pct($band['share']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </section>
                    <section class="flex min-w-0 flex-col gap-2">
                        <h3 class="font-semibold">{{ __('By week') }}</h3>
                        <div class="table-wrap">
                            <table class="table">
                                <caption class="sr-only">{{ __('Units and ASP by week for :asin', ['asin' => $row['asin']]) }}</caption>
                                <thead><tr><th scope="col">{{ __('Week') }}</th><th scope="col" class="num">{{ __('Units') }}</th><th scope="col" class="num">{{ __('ASP') }}</th></tr></thead>
                                <tbody>
                                    @foreach (array_reverse($row['weeks']) as $w)
                                        <tr>
                                            <td class="mono text-xs">{{ $w['start'] }} – {{ $w['end'] }}</td>
                                            <td class="num">{{ number_format($w['units']) }}</td>
                                            <td class="num">{{ $money($w['asp']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            </template>
        @endforeach
    @endif

    <x-card id="df-asks" :title="__('Logged funding asks')">
        <p class="muted text-sm">
            {{ __('Enter what Amazon actually asked for on past deals. Each one teaches the guide the margin Amazon protects on that product, which replaces the "No history" default above.') }}
        </p>

        <form method="post" action="{{ route('tools.deal-funding.asks.store', $query) }}" class="flex flex-col gap-3" id="df-ask-form">
            @csrf
            <div class="filter-bar">
                <div class="field grow">
                    <label for="ask-asin">{{ __('Product') }}</label>
                    <select name="asin" id="ask-asin" class="select" required @error('asin') aria-invalid="true" aria-describedby="ask-asin-error" @enderror>
                        <option value="">{{ __('Choose…') }}</option>
                        @foreach ($products as $p)
                            <option value="{{ $p->asin }}" @selected(old('asin') === $p->asin)>{{ $p->sku ?? $p->asin }} — {{ Str::limit($p->title, 50) }}</option>
                        @endforeach
                    </select>
                    @error('asin')<p class="field-error" id="ask-asin-error"><x-icon name="alert" size="sm" />{{ $message }}</p>@enderror
                </div>
                <x-form-field name="event_name" id="ask-event" :label="__('Event')" :value="old('event_name')" :placeholder="__('Prime Day 2026')" required maxlength="120" />
                <x-form-field name="event_date" id="ask-date" type="date" :label="__('Date')" :value="old('event_date')" required />
                <x-form-field name="deal_price" id="ask-deal" type="number" :label="__('Deal price')" :value="old('deal_price')" class="w-28" step="0.01" min="0.01" required />
                <x-form-field name="funding_per_unit" id="ask-funding" type="number" :label="__('Funding/unit')" :value="old('funding_per_unit')" class="w-28" step="0.01" min="0" required />
                <x-form-field name="cost_at_time" id="ask-cost" type="number" :label="__('Cost then')" :value="old('cost_at_time')" class="w-28" step="0.01" min="0.01" :placeholder="__('on file')" :hint="__('Blank uses the cost on file today')" />
            </div>
            <div class="filter-bar">
                <div class="field grow">
                    <label for="ask-notes">{{ __('Notes (optional)') }}</label>
                    <input type="text" name="notes" id="ask-notes" class="input" placeholder="{{ __('Deal type, who asked, anything unusual') }}" value="{{ old('notes') }}" maxlength="255">
                </div>
                <button type="submit" class="btn btn-primary">{{ __('Log ask') }}</button>
            </div>
        </form>

        <details class="card scope-card" id="df-import" @if ($errors->has('agreement') || $errors->has('event_end') || $errors->has('event_start')) open @endif>
            <summary class="card-body font-semibold">{{ __('Import a funding agreement') }}</summary>
            <div class="card-body pt-0 flex flex-col gap-3">
                <p class="muted text-sm m-0">
                    {{ __('Paste the product table from an Amazon MDF/Coop agreement (select it in the PDF and copy), or one "ASIN amount" per line. The deal price for each ASIN is the lowest Amazon.ca price Pricing Intelligence\'s price checks saw between the event dates; an ASIN is skipped if no clear price cut was seen (a short lightning deal can fall between checks) or it isn\'t in the catalog. Skipped ones are listed so you can add them by hand above.') }}
                </p>
                <form method="post" action="{{ route('tools.deal-funding.asks.import', $query) }}" class="flex flex-col gap-3" id="df-import-form">
                    @csrf
                    <div class="filter-bar">
                        <div class="field grow">
                            <label for="imp-event">{{ __('Event') }}</label>
                            <input type="text" name="event_name" id="imp-event" class="input" placeholder="{{ __('Prime Big Deal Days 2026') }}" value="{{ old('event_name') }}" required maxlength="120">
                        </div>
                        <x-form-field name="event_start" id="imp-start" type="date" :label="__('Deal days from')" :value="old('event_start')" required />
                        <x-form-field name="event_end" id="imp-end" type="date" :label="__('to')" :value="old('event_end')" required />
                    </div>
                    <div class="field">
                        <label for="imp-agreement">{{ __('Agreement') }}</label>
                        <textarea name="agreement" id="imp-agreement" rows="6" class="input textarea mono" placeholder="1 B075TGNPY7 BioSteel Electrolyte Hydration Mix, Mixed Berry, 20 Servings $6.52" required
                                  @error('agreement') aria-invalid="true" aria-describedby="imp-agreement-error" @enderror>{{ old('agreement') }}</textarea>
                        @error('agreement')<p class="field-error" id="imp-agreement-error"><x-icon name="alert" size="sm" />{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <button type="submit" class="btn btn-primary">{{ __('Import') }}</button>
                    </div>
                </form>
            </div>
        </details>

        @if (session('import_skipped'))
            <x-notice tone="warn" id="df-import-skipped" :title="__('Not imported:')">
                <ul class="m-0 mt-1 pl-4 list-disc">
                    @foreach (session('import_skipped') as $asin => $reason)
                        <li><span class="mono">{{ $asin }}</span> — {{ $reason }}</li>
                    @endforeach
                </ul>
            </x-notice>
        @endif

        @if ($asks->isEmpty())
            <x-empty-state :title="__('No asks logged yet')" icon="inbox">
                {{ __('Log one above, or import a funding agreement after the next event.') }}
            </x-empty-state>
        @else
            <x-data-table caption="Logged funding asks, newest first">
                <thead>
                    <tr>
                        <x-th sort>{{ __('Date') }}</x-th>
                        <x-th sort>{{ __('Event') }}</x-th>
                        <x-th sort>{{ __('Product') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Deal price') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Funding/unit') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('% of cost') }}</x-th>
                        <x-th sort type="number" class="num">{{ __('Implied margin') }}</x-th>
                        <x-th sort>{{ __('Logged by') }}</x-th>
                        <x-th><span class="sr-only">{{ __('Actions') }}</span></x-th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($asks as $ask)
                        @php
                            $ofCost = (float) $ask->cost_at_time > 0 ? (float) $ask->funding_per_unit / (float) $ask->cost_at_time : null;
                            $implied = DealFundingService::impliedMargin((float) $ask->cost_at_time, (float) $ask->deal_price, (float) $ask->funding_per_unit);
                        @endphp
                        <tr>
                            <td class="mono text-xs">{{ $ask->event_date->toDateString() }}</td>
                            <td>
                                {{ $ask->event_name }}
                                @if ($ask->notes)<div class="muted text-xs wrap-cell">{{ $ask->notes }}</div>@endif
                            </td>
                            <td class="text-sm">{{ $ask->product?->sku ?? $ask->asin }}</td>
                            <td class="num" data-value="{{ $ask->deal_price }}">{{ $money((float) $ask->deal_price) }}</td>
                            <td class="num" data-value="{{ $ask->funding_per_unit }}">{{ $money((float) $ask->funding_per_unit) }}</td>
                            <td class="num" data-value="{{ $ofCost ?? -1 }}">{{ $pct($ofCost) }}</td>
                            <td class="num" data-value="{{ $implied ?? -1 }}">{{ $pct($implied) }}</td>
                            <td class="text-sm">{{ $ask->createdByUser?->name ?? '—' }}</td>
                            <td>
                                <form method="post" action="{{ route('tools.deal-funding.asks.destroy', ['ask' => $ask] + $query) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-danger">{{ __('Remove') }}</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-data-table>
        @endif
    </x-card>

    @vite('resources/js/tools/deal-funding.js')
</x-layouts.app>
