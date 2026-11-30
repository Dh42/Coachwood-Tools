<?php

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Models\MktEolCandidate;
use App\Models\MktForecastAdjustment;
use App\Models\MktNewProductRamp;
use App\Models\PoBulkBuyScenario;
use App\Models\Product;
use App\Models\ProductCostChange;
use App\Models\ScanRun;
use App\Services\Geo\GeoSalesService;
use App\Services\Marketplace\MarketplaceForecastService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Marketplace Forecast ("Doug's Forecast"), ported from the old app onto
 * the new design (Phase 3, batch 4). One page with five link tabs.
 *
 * The Sales-In tab's rows expand in place (?ajax=1 loads _sales-in-detail);
 * adding or removing an adjustment or a ramp answers JSON with the
 * re-rendered detail and row (resources/js/tools/marketplace-forecast.js).
 * The other tabs' forms post and redirect back to their tab.
 *
 * Changed here:
 * - Viewing the page no longer saves the Sales-In run (B.1): the PO
 *   forecast command calls MarketplaceForecastService::persistSalesInRun().
 * - The Sales-In export has three columns per month, algorithmic, bulk and
 *   total (decision 2026-11-29). A suppressed or errored row leaves
 *   algorithmic blank and still gives its bulk, with total = bulk.
 */
class MarketplaceForecastController extends Controller
{
    public const TABS = ['sales_in', 'sales_out', 'bulk_buy', 'watchlist', 'eol'];

    public function __construct(
        protected MarketplaceForecastService $service,
        protected GeoSalesService $geoSales,
    ) {}

    public function index(Request $request): View|Response
    {
        $tab = $request->string('tab', 'sales_in')->value();
        if (! in_array($tab, self::TABS, true)) {
            $tab = 'sales_in';
        }

        if ($tab === 'sales_in' && $request->boolean('ajax') && $request->filled('asin')) {
            return response()->view('tools.marketplace-forecast._sales-in-detail', $this->salesInDetail((string) $request->string('asin')));
        }

        return view('tools.marketplace-forecast.index', array_merge(
            ['tab' => $tab, 'selectedAsin' => (string) $request->string('asin', '')],
            match ($tab) {
                'sales_in' => $this->salesInViewData(),
                'sales_out' => $this->salesOutViewData(),
                'bulk_buy' => $this->bulkBuyViewData((float) $request->float('discount', 10.0)),
                'watchlist' => $this->watchlistViewData(),
                'eol' => $this->eolViewData(),
            }
        ));
    }

    public function exportSalesIn(): Response
    {
        $salesIn = $this->service->computeSalesIn();
        $products = Product::all()->keyBy('asin');
        $latestPrices = $this->service->latestPrices();

        $handle = fopen('php://temp', 'w+');
        $head = ['BS SKU', 'AMZ SKU', 'ASIN', 'Title', 'Amazon Retail Price', 'Our Net Cost', 'COGS'];
        foreach ($salesIn['all_month_keys'] as $m) {
            $label = Carbon::parse($m.'-01')->format('M Y');
            array_push($head, "{$label} algorithmic", "{$label} bulk", "{$label} total");
        }
        fputcsv($handle, $head);

        foreach ($salesIn['rows'] as $row) {
            $p = $products->get($row['asin']);
            $line = [
                $row['sku'] ?? '', $row['sku'] ?? '', $row['asin'], $row['title'] ?? '',
                $latestPrices[$row['asin']]['price'] ?? '', $p?->cost ?? '', $p?->cogs ?? '',
            ];
            foreach ($salesIn['all_month_keys'] as $m) {
                $cell = $row['monthly'][$m] ?? null;
                $line[] = $row['withheld'] !== null ? '' : ($cell['approved'] ?? 0);
                $line[] = $cell['bulk'] ?? 0;
                $line[] = $cell['total'] ?? 0;
            }
            fputcsv($handle, $line);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="marketplace-forecast-sales-in-'.now()->format('Y-m-d').'.csv"',
        ]);
    }

    public function addAdjustment(Request $request): JsonResponse
    {
        $request->validate([
            'asin' => 'required|string|max:20', 'layer' => 'required|in:sales_in,sales_out',
            'period_start' => 'required|date', 'period_end' => 'required|date|after_or_equal:period_start',
            'adjustment_type' => 'required|in:pct,absolute', 'adjustment_value' => 'required|numeric',
            'reason_code' => ['required', 'in:'.implode(',', array_keys(MarketplaceForecastService::ADJUSTMENT_REASON_CODES))],
            'note' => 'nullable|string|max:255',
        ]);

        MktForecastAdjustment::create([
            'asin' => $request->input('asin'), 'layer' => $request->input('layer'),
            'period_start' => $request->input('period_start'), 'period_end' => $request->input('period_end'),
            'adjustment_type' => $request->input('adjustment_type'), 'adjustment_value' => $request->input('adjustment_value'),
            'reason_code' => $request->input('reason_code'), 'note' => $request->input('note'),
            'is_active' => true, 'created_by' => $request->user()->id,
        ]);

        return $this->salesInRowResponse((string) $request->input('asin'), __('Adjustment added.'));
    }

    public function deactivateAdjustment(Request $request, MktForecastAdjustment $adjustment): JsonResponse
    {
        $asin = $adjustment->asin;
        $adjustment->update(['is_active' => false]);

        return $this->salesInRowResponse($asin, __('Adjustment removed.'));
    }

    public function setRamp(Request $request): JsonResponse
    {
        $request->validate([
            'asin' => 'required|string|max:20', 'launch_month' => 'required|date', 'initial_monthly_units' => 'required|integer|min:1',
            'ramp_period_months' => 'nullable|integer|min:1|max:255', 'ramp_profile_source_asin' => 'nullable|string|max:20',
        ]);

        MktNewProductRamp::updateOrCreate(
            ['asin' => $request->input('asin')],
            [
                'launch_month' => Carbon::parse($request->input('launch_month'))->startOfMonth()->toDateString(),
                'initial_monthly_units' => $request->input('initial_monthly_units'),
                'ramp_profile_source_asin' => $request->input('ramp_profile_source_asin') ?: null,
                'ramp_period_months' => $request->input('ramp_period_months') ?: 3,
                'is_active' => true,
                'created_by' => $request->user()->id,
            ]
        );

        return $this->salesInRowResponse((string) $request->input('asin'), __('Ramp curve set.'));
    }

    public function removeRamp(Request $request, MktNewProductRamp $ramp): JsonResponse
    {
        $asin = $ramp->asin;
        $ramp->update(['is_active' => false]);

        return $this->salesInRowResponse($asin, __('Ramp curve removed.'));
    }

    public function addCostChange(Request $request): RedirectResponse
    {
        $request->validate([
            'asin' => 'required|string|max:20', 'old_cost' => 'nullable|numeric', 'new_cost' => 'required|numeric',
            'effective_date' => 'required|date', 'expected_demand_impact' => 'nullable|string|max:255',
        ]);

        ProductCostChange::create([
            'asin' => $request->input('asin'), 'old_cost' => $request->input('old_cost') ?: null,
            'new_cost' => $request->input('new_cost'), 'effective_date' => $request->input('effective_date'),
            'expected_demand_impact' => $request->input('expected_demand_impact'), 'is_active' => true,
            'created_by' => $request->user()->id,
        ]);

        return redirect()->route('tools.marketplace-forecast.index', ['tab' => 'watchlist'])->with('status', "Cost change logged for {$request->input('asin')}.");
    }

    public function deactivateCostChange(Request $request, ProductCostChange $costChange): RedirectResponse
    {
        $costChange->update(['is_active' => false]);

        return redirect()->route('tools.marketplace-forecast.index', ['tab' => 'watchlist'])->with('status', 'Cost change entry removed.');
    }

    public function deriveRampProfiles(): RedirectResponse
    {
        $count = $this->service->deriveBtrRampProfiles();

        return redirect()->route('tools.marketplace-forecast.index', ['tab' => 'bulk_buy'])->with('status', "Derived ramp-curve shapes for {$count} Born to Run launch(es).");
    }

    public function runEolDetection(): RedirectResponse
    {
        $count = $this->service->detectEolCandidates();

        return redirect()->route('tools.marketplace-forecast.index', ['tab' => 'eol'])->with('status', "Detection pass complete: {$count} signal(s) on file (new and refreshed pending ones).");
    }

    public function reviewEol(Request $request): RedirectResponse
    {
        $request->validate([
            'asin' => 'required|string|max:20', 'status' => 'required|in:confirmed_eol,dismissed',
            'successor_asin' => 'nullable|string|max:20', 'end_date' => 'nullable|date',
        ]);

        // Resolves every pending signal for this ASIN at once: the queue
        // groups signals by ASIN, and a partial resolve would leave the ASIN
        // reappearing with its other signals open.
        MktEolCandidate::where('asin', $request->input('asin'))->where('status', 'pending')->update([
            'status' => $request->input('status'),
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'successor_asin' => $request->input('successor_asin') ?: null,
            'end_date' => $request->input('end_date') ?: null,
        ]);

        return redirect()->route('tools.marketplace-forecast.index', ['tab' => 'eol'])->with('status', "{$request->input('asin')} reviewed.");
    }

    public function bulkBuyOptIn(Request $request): RedirectResponse
    {
        $request->validate(['asin' => 'required|string|max:20', 'expected_date' => 'required|date', 'expected_units' => 'required|integer|min:1']);

        // The same table PO Forecasting reads: a real opted-in bulk buy is a
        // shared business fact, not a modelling difference between the two.
        PoBulkBuyScenario::create([
            'asin' => $request->input('asin'), 'expected_date' => $request->input('expected_date'),
            'expected_units' => $request->input('expected_units'),
            'note' => $request->input('note') ?: 'Opted in via Marketplace Forecast bulk-buy screen',
            'is_active' => true, 'created_by' => $request->user()->id,
        ]);

        return redirect()->route('tools.marketplace-forecast.index', ['tab' => 'bulk_buy'])
            ->with('status', "Opted in: {$request->input('asin')}, {$request->input('expected_units')} units expected {$request->input('expected_date')}. It shows in Sales-In now, and in PO Forecasting after its next run.");
    }

    /** The re-rendered detail and row, and the month columns, so the page can tell when a ramp changed them. */
    private function salesInRowResponse(string $asin, string $message): JsonResponse
    {
        $detail = $this->salesInDetail($asin);
        $row = $detail['row'];

        return response()->json([
            'asin' => $asin,
            'message' => $message,
            'html' => view('tools.marketplace-forecast._sales-in-detail', $detail)->render(),
            'month_keys' => $detail['monthKeys'],
            'row_html' => $row === null ? null : view('tools.marketplace-forecast._sales-in-row', [
                'row' => $row,
                'monthKeys' => $detail['monthKeys'],
                'product' => Product::where('asin', $asin)->first(),
                'priceInfo' => $this->service->latestPrices()[$asin] ?? null,
                'expanded' => true,
            ])->render(),
        ]);
    }

    private function salesInDetail(string $asin): array
    {
        $salesIn = $this->service->computeSalesIn();
        $row = collect($salesIn['rows'])->firstWhere('asin', $asin);

        return [
            'asin' => $asin,
            'row' => $row,
            'monthKeys' => $salesIn['all_month_keys'],
            'adjustments' => $this->service->activeAdjustments('sales_in')->get($asin, collect()),
            'ramp' => $this->service->activeRamp($asin),
            'reasonCodes' => MarketplaceForecastService::ADJUSTMENT_REASON_CODES,
        ];
    }

    private function salesInViewData(): array
    {
        $salesIn = $this->service->computeSalesIn();
        $products = Product::all()->keyBy('asin');
        $latestPrices = $this->service->latestPrices();

        return compact('salesIn', 'products', 'latestPrices');
    }

    private function salesOutViewData(): array
    {
        $comparison = $this->service->salesOutComparison();
        $reconciliation = $this->service->catalogReconciliation($comparison['generation_date']);
        $flaggedCount = count(array_filter($comparison['rows'], fn ($r) => $r['flagged']));

        // Informational cross-check only: it doesn't feed the forecast.
        $seasonalityThisMonth = $this->geoSales->getCurrentMonthSeasonality();

        return compact('comparison', 'reconciliation', 'flaggedCount', 'seasonalityThisMonth');
    }

    private function bulkBuyViewData(float $offeredDiscount): array
    {
        $candidates = $this->service->bulkBuyCandidates($offeredDiscount);
        $poForecastRunAt = $this->service->latestLivePoRun()?->run_at;
        $btrRows = $this->service->bornToRunLaunches();
        $profileWeekCounts = DB::table('mkt_btr_ramp_profiles')
            ->selectRaw('source_asin, COUNT(*) as c')->groupBy('source_asin')->pluck('c', 'source_asin');

        return compact('candidates', 'offeredDiscount', 'btrRows', 'profileWeekCounts', 'poForecastRunAt');
    }

    private function watchlistViewData(): array
    {
        $rows = $this->service->costWatchlist();
        $overlapCount = count(array_filter($rows, fn ($r) => $r['overlap']));
        $latestScan = ScanRun::latest('id')->first();

        return compact('rows', 'overlapCount', 'latestScan');
    }

    private function eolViewData(): array
    {
        $products = Product::all()->keyBy('asin');
        $pending = MktEolCandidate::where('status', 'pending')->orderBy('asin')->orderBy('detection_signal')->get()->groupBy('asin');
        $reviewed = MktEolCandidate::with('reviewedByUser')->where('status', '!=', 'pending')->orderByDesc('reviewed_at')->limit(30)->get();

        return compact('products', 'pending', 'reviewed');
    }
}
