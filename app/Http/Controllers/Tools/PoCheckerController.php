<?php

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Models\PoImport;
use App\Models\PoImportForecast;
use App\Models\PoImportLine;
use App\Models\PoSkuCheck;
use App\Services\PurchaseOrders\Cin7StockService;
use App\Services\PurchaseOrders\PoAcceptedXlsExporter;
use App\Services\PurchaseOrders\PoCin7CsvExporter;
use App\Services\PurchaseOrders\PoForecastTemplateExporter;
use App\Services\PurchaseOrders\PoForecastXlsxExporter;
use App\Services\PurchaseOrders\PoForecastXlsxParser;
use App\Services\PurchaseOrders\PoXlsParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Upload -> Cin7 stock check -> review/edit -> autosave -> export. Unlike
 * the legacy tool (a raw file + JSON sidecar reloaded and re-parsed every
 * time), every upload's structured lines live in po_import_lines from the
 * moment of upload — reopening a past import ("Recent Sessions") is just
 * reading its current rows, no re-parse-and-overlay needed. A "Re-check
 * Cin7 Stock" action re-runs the eligibility check on demand instead, for
 * when stock levels have moved since the original check.
 */
class PoCheckerController extends Controller
{
    public function __construct(
        protected PoXlsParser $parser,
        protected Cin7StockService $cin7,
        protected PoForecastXlsxParser $forecastParser,
    ) {}

    public function index(Request $request): View
    {
        $recentImports = PoImport::with('uploader')->orderByDesc('imported_at')->limit(10)->get();

        $selectedImport = null;
        $lines = collect();
        if ($request->filled('import')) {
            $selectedImport = PoImport::find($request->integer('import'));
            if ($selectedImport) {
                $lines = $selectedImport->lines()->orderBy('amazon_sku')->orderBy('line_index')->get()->groupBy('amazon_sku');
            }
        }

        return view('tools.po-checker.index', [
            'recentImports' => $recentImports,
            'selectedImport' => $selectedImport,
            'lines' => $lines,
            'priceEvents' => $selectedImport ? $this->priceEvents($lines->flatten()->pluck('asin')->filter()->unique()->all(), $selectedImport->imported_at) : [],
        ]);
    }

    public function upload(Request $request): RedirectResponse
    {
        $request->validate([
            'po_file' => ['required', 'file', 'extensions:xls,xlsx'],
            'is_bulk' => ['nullable', 'boolean'],
            'forecast_file' => ['nullable', 'file', 'extensions:xls,xlsx'],
            'forecast_date' => ['nullable', 'date'],
        ]);

        $isBulk = $request->boolean('is_bulk');
        $file = $request->file('po_file');
        $grouped = $this->parser->parseGroupedBySku($file->getRealPath());

        if (empty($grouped)) {
            return redirect()->route('tools.po-checker.index')->with('error', 'No PO lines found in that file — check it\'s a real POItemExport export.');
        }

        $forecastFile = $request->file('forecast_file');
        $forecastByAsin = $forecastFile ? $this->forecastParser->parse($forecastFile->getRealPath()) : [];

        // One transaction so a failed line insert doesn't leave an empty
        // import behind in the "recent imports" list.
        $import = DB::transaction(function () use ($request, $file, $isBulk, $forecastFile, $forecastByAsin, $grouped) {
            $import = PoImport::create([
                'uploaded_by' => $request->user()->id,
                'imported_at' => now(),
                'original_filename' => $file->getClientOriginalName(),
                'is_bulk' => $isBulk,
                'xls_blob' => file_get_contents($file->getRealPath()),
                'forecast_date' => $request->input('forecast_date') ?: ($forecastFile ? now() : null),
                'forecast_filename' => $forecastFile?->getClientOriginalName(),
                'forecast_xls_blob' => $forecastFile ? file_get_contents($forecastFile->getRealPath()) : null,
            ]);

            if (! empty($forecastByAsin)) {
                $forecastRows = [];
                foreach ($forecastByAsin as $asin => $data) {
                    $forecastRows[] = [
                        'import_id' => $import->id, 'asin' => $asin,
                        'new_fcst' => $data['new_fcst'], 'existing_sum' => $data['existing_sum'], 'notes' => $data['notes'],
                    ];
                }
                PoImportForecast::insert($forecastRows);
            }

            $rows = [];
            foreach ($grouped as $amazonSku => $skuLines) {
                foreach ($skuLines as $index => $line) {
                    $isCaddy = in_array($line['asin'], Cin7StockService::CADDY_ASINS, true);
                    $rows[] = [
                        'import_id' => $import->id,
                        'line_index' => $index,
                        'po_number' => $line['po'] ?: null,
                        'amazon_sku' => $amazonSku,
                        'cin7_sku' => null,
                        'asin' => $line['asin'] ?: null,
                        'product_name' => $line['product'] ?: null,
                        'ship_to_location' => $line['ship_to'] ?: null,
                        'window_start' => $line['window_start'],
                        'window_end' => $line['window_end'],
                        // Bulk POs are pre-agreed — every line auto-accepts in
                        // full immediately, never Cin7-checked (matches legacy
                        // exactly: bulk and standard results must have the same
                        // shape, but bulk always "can fill" by definition).
                        'requested_qty' => $line['qty'],
                        'accepted_qty' => $isBulk ? $line['qty'] : 0,
                        'cost' => $line['cost'],
                        'is_caddy' => $isCaddy,
                    ];
                }
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                PoImportLine::insert($chunk);
            }

            return $import;
        });

        return redirect()->route('tools.po-checker.index', ['import' => $import->id])
            ->with('status', $isBulk
                ? 'Bulk PO uploaded — every line accepted in full, no stock check needed.'
                : 'PO uploaded — click "Check Cin7 Stock" to compute accepted quantities.');
    }

    /** AJAX — checks a batch of distinct SKUs against Cin7, same chunked-progress pattern as the listings audits. */
    /**
     * Each SKU's Cin7 call is isolated (try/catch per SKU, not around the
     * whole loop) — a real production incident: one slow/failing Cin7
     * lookup (a network timeout, an unrecognized SKU, whatever) used to
     * 500 the entire batch response, and the frontend had no error
     * handling at all, so the progress bar just froze mid-batch with the
     * button stuck disabled — looked exactly like a hang, silently, every
     * time any single SKU in a batch failed. A failed SKU's card is left
     * showing its last-known state (never silently zeroed) and reported
     * back in `failed` so the UI can flag it for a manual retry via that
     * card's own refresh button, instead of losing the rest of the batch.
     */
    public function checkBatch(Request $request): JsonResponse
    {
        $import = PoImport::findOrFail($request->integer('import_id'));
        $offset = $request->integer('offset', 0);
        $batchSize = min(10, max(1, $request->integer('batch', 5)));

        $skus = $import->lines()->orderBy('amazon_sku')->distinct()->pluck('amazon_sku');
        $total = $skus->count();
        $batchSkus = $skus->slice($offset, $batchSize);

        $failed = [];
        foreach ($batchSkus as $sku) {
            try {
                $this->checkOneSku($import, $sku);
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $sku;
            }
        }

        $nextOffset = $offset + $batchSkus->count();
        $rows = $import->lines()->whereIn('amazon_sku', $batchSkus)->orderBy('line_index')->get()->groupBy('amazon_sku');
        $events = $this->priceEvents($rows->flatten()->pluck('asin')->filter()->unique()->all(), $import->imported_at);

        return response()->json([
            'processed' => $batchSkus->count(),
            'nextOffset' => $nextOffset,
            'total' => $total,
            'done' => $nextOffset >= $total,
            'failed' => $failed,
            // (string) cast is load-bearing, not defensive filler: groupBy('amazon_sku')
            // uses the column value as the array key, and PHP silently casts a
            // numeric-string key like "2052548" (a real Amazon SKU) to an actual
            // int — response()->json() then serializes it as a JSON number, and
            // the frontend's sku.toLowerCase() throws on a number. Confirmed live
            // against a real upload; SKU-A/SKU-B-style test fixtures never hit this.
            'skus' => $rows->map(fn ($lines, $sku) => [
                'sku' => (string) $sku,
                'html' => view('tools.po-checker._sku-card', ['sku' => (string) $sku, 'lines' => $lines, 'priceEvent' => $events[$lines->first()->asin] ?? null])->render(),
            ])->values(),
        ]);
    }

    /** AJAX — re-checks one SKU against a (possibly new) Cin7 SKU override. */
    public function refreshSku(Request $request): JsonResponse
    {
        $import = PoImport::findOrFail($request->integer('import_id'));
        $sku = (string) $request->input('amazon_sku');
        $cin7Sku = trim((string) $request->input('cin7_sku', ''));

        $import->lines()->where('amazon_sku', $sku)->update(['cin7_sku' => $cin7Sku ?: null]);

        try {
            $this->checkOneSku($import, $sku);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Cin7 check failed: '.$e->getMessage()], 502);
        }

        $lines = $import->lines()->where('amazon_sku', $sku)->orderBy('line_index')->get();
        $events = $this->priceEvents($lines->pluck('asin')->filter()->unique()->all(), $import->imported_at);

        return response()->json([
            'html' => view('tools.po-checker._sku-card', ['sku' => $sku, 'lines' => $lines, 'priceEvent' => $events[$lines->first()?->asin] ?? null])->render(),
        ]);
    }

    /**
     * Spec 12.5: a PO that follows a price event shows that event. For each
     * ASIN, its latest all-provinces Amazon.ca price drop that was still
     * open when the PO was uploaded or had opened in the 30 days before.
     *
     * @param  list<string>  $asins
     * @return array<string, object> asin => price_events row with asin
     */
    private function priceEvents(array $asins, $asOf): array
    {
        if ($asins === []) {
            return [];
        }
        $asOf = Carbon::parse($asOf ?? now());

        return DB::table('price_events')->join('products', 'products.id', '=', 'price_events.product_id')
            ->where('price_events.province_scope', 'ALL')->whereIn('products.asin', $asins)
            ->where('price_events.first_new_observed_at', '<=', $asOf)
            ->where(fn ($q) => $q->whereNull('price_events.ended_at')->orWhere('price_events.ended_at', '>=', $asOf)
                ->orWhere('price_events.first_new_observed_at', '>=', $asOf->copy()->subDays(30)))
            ->orderByDesc('price_events.first_new_observed_at')
            ->get(['price_events.*', 'products.asin'])
            ->unique('asin')->keyBy('asin')->all();
    }

    private function checkOneSku(PoImport $import, string $amazonSku): void
    {
        $lines = $import->lines()->where('amazon_sku', $amazonSku)->orderBy('line_index')->get();
        if ($lines->isEmpty()) {
            return;
        }

        $cin7Sku = $lines->first()->cin7_sku ?: $amazonSku;
        $poAsins = $lines->pluck('asin')->filter()->all();
        $lineInputs = $lines->map(fn ($l) => ['requested_qty' => $l->requested_qty])->all();

        $result = $this->cin7->checkEligibility($cin7Sku, $poAsins, $lineInputs);

        foreach ($lines as $i => $line) {
            $line->update(['accepted_qty' => $result['accepted_qtys'][$i] ?? 0]);
        }

        // checkEligibility() computes the full batch/eligibility picture
        // (can_fill, eligible_stock, batches with expiry/available/ok per
        // row) — this used to be thrown away after only accepted_qty was
        // extracted from it, which is why the SKU card had nothing to
        // render beyond the accepted/requested counts. Upserted, not
        // versioned — this is "current known state," not an edit history.
        PoSkuCheck::updateOrCreate(
            ['import_id' => $import->id, 'amazon_sku' => $amazonSku],
            [
                'eligible_stock' => $result['eligible_stock'],
                'can_fill' => $result['can_fill'],
                'is_non_batch' => $result['is_non_batch'],
                'batches' => collect($result['batches'])->map(fn ($b) => [
                    'batch' => $b['batch'], 'expiry' => $b['expiry']->toDateString(), 'available' => $b['available'], 'ok' => $b['ok'],
                ])->all(),
                'checked_at' => now(),
            ]
        );
    }

    /** Autosave — fires on every accepted-qty/SKU-override edit, no explicit save button. */
    public function saveChanges(Request $request): JsonResponse
    {
        $import = PoImport::findOrFail($request->integer('import_id'));

        // The review page posts these as JSON-encoded strings (one big
        // nested object per save, not per-field bracket notation), so they
        // need an explicit decode rather than Laravel's automatic array
        // parsing.
        $accepted = json_decode((string) $request->input('accepted', '{}'), true) ?: [];
        $skuOverride = json_decode((string) $request->input('sku_override', '{}'), true) ?: [];

        DB::transaction(function () use ($accepted, $skuOverride, $import) {
            // json_decode(..., true) coerces purely-numeric string keys (e.g. "2052548")
            // back into PHP ints, so $sku must be re-cast to string before use in a
            // where() — an int compared against the amazon_sku column makes MySQL try to
            // numerically coerce every scanned amazon_sku value, which throws a
            // "Truncated incorrect DECIMAL value" error on any non-numeric SKU in the
            // same import and silently rolls back the whole save.
            foreach ($accepted as $sku => $byIndex) {
                foreach ($byIndex as $index => $qty) {
                    $import->lines()->where('amazon_sku', (string) $sku)->where('line_index', (int) $index)
                        ->update(['accepted_qty' => max(0, (int) $qty)]);
                }
            }
            foreach ($skuOverride as $sku => $cin7Sku) {
                $cin7Sku = trim((string) $cin7Sku);
                $import->lines()->where('amazon_sku', (string) $sku)->update(['cin7_sku' => $cin7Sku ?: null]);
            }
        });

        return response()->json(['status' => 'saved']);
    }

    /** Not tied to any import — a blank starting point for staff who don't already have a forecast file in the right shape. */
    public function downloadForecastTemplate(PoForecastTemplateExporter $exporter): Response
    {
        return response($exporter->export(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="Forecast_template.xlsx"',
        ]);
    }

    public function exportAcceptedXls(Request $request, PoAcceptedXlsExporter $exporter): Response
    {
        $import = PoImport::findOrFail($request->route('import'));

        $tempPath = tempnam(sys_get_temp_dir(), 'po_orig_').'.xls';
        file_put_contents($tempPath, $import->xls_blob);

        $acceptedBySkuAndIndex = $import->lines()->orderBy('line_index')->get()
            ->groupBy('amazon_sku')
            ->map(fn ($lines) => $lines->pluck('accepted_qty', 'line_index')->all())
            ->all();

        $content = $exporter->export($tempPath, $acceptedBySkuAndIndex);
        @unlink($tempPath);

        $filename = 'POItemExport_accepted_'.now()->format('Y-m-d').'.xls';

        return response($content, 200, [
            'Content-Type' => 'application/vnd.ms-excel',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public function exportCin7Csv(Request $request, PoCin7CsvExporter $exporter): Response
    {
        $import = PoImport::findOrFail($request->route('import'));
        $lines = $import->lines()->orderBy('amazon_sku')->orderBy('line_index')->get();

        $csv = $exporter->export($lines, $import->is_bulk);
        $filename = 'cin7_import_'.now()->format('Y-m-d').'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public function exportUpdatedForecast(Request $request, PoForecastXlsxExporter $exporter): Response
    {
        $import = PoImport::findOrFail($request->route('import'));
        if ($import->forecast_xls_blob === null) {
            abort(404, 'No forecast file was uploaded with this PO.');
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'po_forecast_orig_').'.xlsx';
        file_put_contents($tempPath, $import->forecast_xls_blob);

        $acceptedByAsin = $import->lines()->get()
            ->groupBy('asin')
            ->map(fn ($lines) => $lines->sum('accepted_qty'))
            ->filter()
            ->all();

        $dateHeader = ($import->forecast_date ?? now())->format('n/j/y');
        $content = $exporter->export($tempPath, $acceptedByAsin, $dateHeader);
        @unlink($tempPath);

        $filename = 'Forecast_updated_'.now()->format('Y-m-d').'.xlsx';

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
