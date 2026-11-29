{{--
    PO Checker, ported from the old app onto the new design: upload a
    Vendor Central POItemExport, check every SKU against Cin7 stock, adjust
    accepted quantities (autosaved), and export. Behaviour is in
    resources/js/tools/po-checker.js; page data is in #po-checker-config.
--}}
@php
    use App\View\Icons;

    $tourSteps = [
        ['element' => '#po-upload-card', 'intro' => __('Upload a Vendor Central POItemExport (.xls or .xlsx). Tick "Bulk buy PO" for a pre-agreed order: it skips the Cin7 stock check and accepts every line in full. The optional forecast spreadsheet turns on the over-forecast check.')],
        ['element' => '#po-instructions-card', 'intro' => __("Before uploading, delete the vendor code GQ8J9 products from Cin7. They're Canadian Protein's, a different brand sharing this Cin7 account, and leaving them in throws off stock numbers without any visible sign. If you don't have a forecast spreadsheet in the right shape, download the blank template here.")],
        ['element' => '#po-recent-sessions', 'intro' => __('Every upload is saved. Click a previous one to reopen it as it was, with its Cin7 checks and accepted-quantity edits.')],
        ['element' => '#check-stock-btn', 'intro' => __("Checks every SKU in this PO against live Cin7 stock (batches, expiry and eligible units) and fills in the accepted quantities from the result. Bulk buy POs don't have it, as every line is accepted in full. If a SKU's accepted total would go over its forecast, a list of them appears above the SKUs.")],
        ['element' => '#po-download-links', 'intro' => __("Download the accepted PO as .xls, a Cin7 import .csv, or, when a forecast file was uploaded, the forecast spreadsheet with this PO's quantities added.")],
        ['element' => '#sku-cards', 'intro' => __("One card per SKU: its Cin7 status, batches by expiry, and an accepted quantity per PO line that saves as you type. A SKU that's fully covered by eligible stock and not over forecast starts collapsed; click Details to open it, or to set an internal supply cap.")],
    ];

    $pageConfig = $selectedImport ? [
        'importId' => $selectedImport->id,
        'checkBatchUrl' => route('tools.po-checker.check-batch'),
        'refreshSkuUrl' => route('tools.po-checker.refresh-sku'),
        'saveUrl' => route('tools.po-checker.save'),
        'icons' => ['good' => Icons::path('check'), 'bad' => Icons::path('alert')],
        't' => [
            'overForecast' => __('Over forecast'),
            'forecastOk' => __('Forecast OK'),
            'overRow' => __(':sku: :total of :forecast (over by :over)'),
            'tsvHeader' => [__('SKU'), __('Product'), __('Forecast'), __('Already ordered'), __('This PO adds'), __('Total this month'), __('Over by')],
            'copied' => __('Copied. Paste it into a spreadsheet.'),
            'copyFailed' => __("Couldn't copy. Select the list and copy it instead."),
            'saved' => __('Saved.'),
            'saveFailed' => __('Save failed. It will try again on the next change.'),
            'checkSomeFailed' => __(':n SKU(s) could not be checked: :skus. Use Re-check on each card to try again.'),
            'checkFailed' => __('The stock check stopped: :message SKUs already checked are saved; click Check Cin7 stock to finish.'),
            'refreshFailed' => __("Couldn't re-check :sku. :message"),
            'httpError' => __('The server returned HTTP :status.'),
        ],
    ] : null;

    $skuCount = $lines->count();
    $lineCount = $lines->flatten()->count();
    $requestedUnits = $lines->flatten()->sum('requested_qty');
@endphp
<x-layouts.app :title="__('PO Checker')" :breadcrumb="__('Amazon · Purchase orders')" :flash-inline="true">
    <x-slot:subtitle>{{ __('Upload an Amazon Vendor Central POItemExport, check every SKU against Cin7 stock, adjust the accepted quantities, and export the results.') }}</x-slot:subtitle>
    <x-slot:actions>
        <x-tour-button id="po-tour-btn" :steps="$tourSteps" />
    </x-slot:actions>

    <x-flash-notices />

    <div class="grid items-start gap-6 lg:grid-cols-[minmax(18rem,1fr)_minmax(0,2.5fr)]">
        <div class="flex min-w-0 flex-col gap-6">
            <x-card id="po-upload-card" :title="__('Upload a PO')">
                <form method="post" action="{{ route('tools.po-checker.upload') }}" enctype="multipart/form-data" class="form-stack">
                    @csrf
                    <x-form-field name="po_file" type="file" :label="__('POItemExport (.xls or .xlsx)')" accept=".xls,.xlsx" required />
                    <label class="check">
                        <input type="checkbox" name="is_bulk" value="1" @checked(old('is_bulk'))>
                        <span>{{ __('Bulk buy PO: pre-agreed, so skip the Cin7 stock check and accept every line in full.') }}</span>
                    </label>
                    <x-form-field name="forecast_file" type="file" :label="__('Forecast spreadsheet (optional)')" accept=".xls,.xlsx"
                                  :hint="__('Your own forecast file. It turns on the over-forecast check.')" />
                    <x-form-field name="forecast_date" type="date" :label="__('Forecast date')" :value="old('forecast_date', now()->toDateString())" />
                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary"><x-icon name="file" size="sm" />{{ __('Upload') }}</button>
                    </div>
                </form>
            </x-card>

            <x-card id="po-instructions-card" :title="__('Before you upload')">
                <x-notice tone="warn" :title="__('Clear the previous PO lines from Cin7 first.')">
                    {{ __('Delete all products with vendor code GQ8J9 (Canadian Protein, a different brand sharing this Cin7 account) before uploading.') }}
                </x-notice>
                <p class="text-sm">{{ __('The optional forecast file must be an .xlsx with its columns in this order:') }}</p>
                <dl class="scope-list scope-list-flush scope-list-compact" aria-label="{{ __('Forecast spreadsheet columns') }}">
                    <dt>{{ __('A: SKU') }}</dt><dd>{{ __('Internal SKU code') }}</dd>
                    <dt>{{ __('B: ASIN') }}</dt><dd>{{ __('Amazon ASIN, used to match PO lines') }}</dd>
                    <dt>{{ __('C: FCST') }}</dt><dd>{{ __('Current forecast limit; PO quantities are checked against it') }}</dd>
                    <dt>{{ __('D onwards') }}</dt><dd>{{ __('One column per weekly order date (6/1/26, 6/8/26 …): quantities already sent this month') }}</dd>
                </dl>
                <div class="flex flex-col items-start gap-1">
                    <a href="{{ route('tools.po-checker.forecast-template') }}" class="btn btn-sm"><x-icon name="download" size="sm" />{{ __('Blank forecast template (.xlsx)') }}</a>
                    <p class="field-hint">{{ __('It has just these headers. The weekly order-date columns are added the first time you export an updated forecast.') }}</p>
                </div>
            </x-card>

            <x-card id="po-recent-sessions" :title="__('Recent uploads')">
                @if ($recentImports->isEmpty())
                    <x-empty-state :title="__('No uploads yet')" icon="inbox">{{ __('Uploaded POs are listed here.') }}</x-empty-state>
                @else
                    <ul class="-mx-2 flex flex-col">
                        @foreach ($recentImports as $import)
                            @php $isCurrent = $selectedImport?->id === $import->id; @endphp
                            <li>
                                <a href="{{ route('tools.po-checker.index', ['import' => $import->id]) }}"
                                   class="flex flex-col gap-0.5 rounded-lg px-2 py-2 text-(--text) hover:bg-(--surface-2) aria-[current=page]:bg-(--accent-soft)"
                                   @if ($isCurrent) aria-current="page" @endif>
                                    <span class="flex items-center justify-between gap-2">
                                        <span class="truncate font-medium" title="{{ $import->original_filename }}">{{ $import->original_filename }}</span>
                                        @if ($import->is_bulk)<x-status-badge tone="info" :icon="false">{{ __('Bulk') }}</x-status-badge>@endif
                                    </span>
                                    <span class="muted text-xs">{{ $import->imported_at->format('Y-m-d H:i') }} · {{ $import->uploader?->name ?? __('unknown') }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        </div>

        <div class="flex min-w-0 flex-col gap-6 {{ $selectedImport ? 'order-first lg:order-none' : '' }}">
            @if ($selectedImport)
                <x-card id="po-session" :title="$selectedImport->original_filename">
                    <x-slot:actions>
                        @unless ($selectedImport->is_bulk)
                            <button type="button" class="btn btn-sm btn-primary" id="check-stock-btn"><x-icon name="check" size="sm" />{{ __('Check Cin7 stock') }}</button>
                        @endunless
                    </x-slot:actions>

                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <p class="muted text-sm">
                            {{ __('Uploaded :time by :name.', ['time' => $selectedImport->imported_at->format('Y-m-d H:i'), 'name' => $selectedImport->uploader?->name ?? __('unknown')]) }}
                            {{ trans_choice(':skus SKU, :lines PO line(s), :units units requested.|:skus SKUs, :lines PO line(s), :units units requested.', $skuCount, ['skus' => $skuCount, 'lines' => $lineCount, 'units' => number_format($requestedUnits)]) }}
                            @if ($selectedImport->forecast_filename)
                                {{ __('Forecast: :file.', ['file' => $selectedImport->forecast_filename]) }}
                            @endif
                        </p>
                        <div class="flex items-center gap-2">
                            @if ($selectedImport->is_bulk)
                                <x-status-badge tone="info" :title="__('Every line accepted in full, no stock check')">{{ __('Bulk buy') }}</x-status-badge>
                            @endif
                            <span class="label" id="autosave-indicator" aria-live="polite" hidden>{{ __('Saved.') }}</span>
                        </div>
                    </div>

                    <div id="po-download-links" class="flex flex-wrap gap-2">
                        <a class="btn btn-sm" href="{{ route('tools.po-checker.export.accepted-xls', $selectedImport) }}"><x-icon name="download" size="sm" />{{ __('Accepted PO (.xls)') }}</a>
                        <a class="btn btn-sm" href="{{ route('tools.po-checker.export.cin7-csv', $selectedImport) }}"><x-icon name="csv" size="sm" />{{ __('Cin7 import (.csv)') }}</a>
                        @if ($selectedImport->forecast_xls_blob)
                            <a class="btn btn-sm" href="{{ route('tools.po-checker.export.updated-forecast', $selectedImport) }}"><x-icon name="download" size="sm" />{{ __('Updated forecast (.xlsx)') }}</a>
                        @else
                            <span class="btn btn-sm" aria-disabled="true" title="{{ __('Upload a forecast file with the PO to turn this on') }}"><x-icon name="download" size="sm" />{{ __('Updated forecast (.xlsx)') }}</span>
                        @endif
                    </div>

                    <div class="listing-progress-group" aria-live="polite">
                        <div class="listing-progress" id="check-progress-wrap" hidden>
                            <div class="flex justify-between text-sm"><span>{{ __('Checking Cin7 stock…') }}</span><span id="check-progress-count"></span></div>
                            <progress id="check-progress-bar" max="100" value="0" aria-label="{{ __('Stock check progress') }}"></progress>
                        </div>
                    </div>

                    <x-notice tone="warn" id="check-result-notice" hidden><span id="check-result-text"></span></x-notice>

                    <x-notice tone="bad" id="over-forecast-banner" :title="__('Over forecast.')" hidden>
                        <span>{{ __("Accepting these would put this month's total over the forecast:") }}</span>
                        <ul class="mt-1 list-disc pl-5" id="over-forecast-list"></ul>
                        <button type="button" class="btn btn-sm mt-2" id="copy-over-forecast-btn"><x-icon name="copy" size="sm" />{{ __('Copy for a spreadsheet') }}</button>
                    </x-notice>
                </x-card>

                <div id="sku-cards" class="flex flex-col gap-3">
                    @forelse ($lines as $sku => $skuLines)
                        @include('tools.po-checker._sku-card', ['sku' => (string) $sku, 'lines' => $skuLines, 'priceEvent' => $priceEvents[$skuLines->first()->asin ?? ''] ?? null])
                    @empty
                        <x-card>
                            <x-empty-state :title="__('No lines in this upload')" icon="inbox">{{ __('The file had no PO lines to check.') }}</x-empty-state>
                        </x-card>
                    @endforelse
                </div>

                <script type="application/json" id="po-checker-config">@json($pageConfig)</script>
                @vite('resources/js/tools/po-checker.js')
            @else
                <x-card>
                    <x-empty-state :title="__('No PO open')" icon="inbox">{{ __('Upload a PO, or pick one from Recent uploads, to check it against Cin7 stock.') }}</x-empty-state>
                </x-card>
            @endif
        </div>
    </div>
</x-layouts.app>
