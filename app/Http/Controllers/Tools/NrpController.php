<?php

namespace App\Http\Controllers\Tools;

use App\Deductions\DeductionStats;
use App\Http\Controllers\Controller;
use App\Models\NrpDeductionRate;
use App\Models\NrpParams;
use App\Models\Product;
use App\Services\Nrp\NrpService;
use App\Services\Ppm\CostWatchlist;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Net Realized Price — what Amazon actually pays us per unit after PO cost
 * concessions (exact, from our own PO data) and contra-COGS deductions
 * (decomposed from Amazon's own reported figures). No internal funding
 * table — built entirely on Amazon Data Kiosk data + our own PO history.
 */
class NrpController extends Controller
{
    public function __construct(
        protected NrpService $service,
        protected CostWatchlist $costWatchlist,
    ) {}

    public function index(Request $request): View
    {
        $tab = $request->string('tab', 'overview')->value();
        $tab = in_array($tab, ['overview', 'buy_type', 'bulk_calc'], true) ? $tab : 'overview';
        [$periodStart, $periodEnd] = $this->dateRange($request);

        $hasAnyData = DB::table('amazon_weekly_costs')->exists();
        $dataRange = $hasAnyData ? DB::table('amazon_weekly_costs')->selectRaw('MIN(period_start) as mn, MAX(period_end) as mx')->first() : null;

        return view('tools.nrp.index', array_merge(
            ['tab' => $tab, 'start' => $periodStart, 'end' => $periodEnd, 'hasAnyData' => $hasAnyData, 'dataRange' => $dataRange],
            match ($tab) {
                'overview' => $this->overviewViewData($periodStart, $periodEnd),
                'buy_type' => $this->buyTypeViewData($periodStart, $periodEnd),
                'bulk_calc' => $this->bulkCalcViewData($request),
            }
        ));
    }

    /**
     * The From/To calendar range (start/end). Amazon reports in whole weeks
     * (Sun–Sat), so a week counts when its start date falls in the range.
     * Default is the last 13 weeks; the old ?weeks=N links still work.
     * Swapped if entered backwards, ignored if not a real date.
     *
     * @return array{0: string, 1: string}
     */
    private function dateRange(Request $request): array
    {
        $parse = function (?string $value): ?Carbon {
            if ($value === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return null;
            }
            try {
                $date = Carbon::createFromFormat('!Y-m-d', $value);
            } catch (\Throwable) {
                return null;
            }

            // createFromFormat rolls 2026-02-30 over to March; reject it instead.
            return $date->toDateString() === $value ? $date : null;
        };

        $end = $parse($request->query('end')) ?? now()->startOfDay();
        $weeks = in_array($request->integer('weeks'), [4, 13, 26, 52], true) ? $request->integer('weeks') : 13;
        $start = $parse($request->query('start')) ?? $end->copy()->subWeeks($weeks);
        if ($start->gt($end)) {
            [$start, $end] = [$end, $start];
        }

        return [$start->toDateString(), $end->toDateString()];
    }

    /**
     * CSV of one of the page's tables for the same From/To range:
     * table=asins (Overview), buy_type_summary or buy_type_detail.
     * Numbers are unformatted (no $ or thousands separators) so they
     * stay numeric in a spreadsheet.
     */
    public function exportCsv(Request $request): Response
    {
        [$start, $end] = $this->dateRange($request);
        $table = $request->string('table')->value();
        $table = in_array($table, ['asins', 'buy_type_summary', 'buy_type_detail'], true) ? $table : 'asins';
        $num = fn (?float $v, int $decimals = 2) => $v === null ? '' : number_format($v, $decimals, '.', '');
        $buyTypeLabels = ['bulk_buy' => 'Bulk buy', 'born_to_run' => 'Born to run', 'algorithmic' => 'Algorithmic'];

        $handle = fopen('php://temp', 'w+');
        // escape: '' = plain RFC 4180 quoting (and no PHP 8.4 deprecation notice).
        $put = fn (array $row) => fputcsv($handle, $row, escape: '');

        if ($table === 'asins') {
            $overview = $this->overviewViewData($start, $end);
            $put(['SKU', 'ASIN', 'Title', 'Units', 'Shipped COGS', 'Actual contra-COGS', 'Modeled fixed', 'Residual', 'Net revenue', 'Amazon cost', 'Net/unit', 'Our COGS', 'Below our COGS', 'Price Monitor below cost']);
            foreach ($overview['asinRows'] as $r) {
                $put([
                    $r['sku'] ?? '', $r['asin'], $r['title'] ?? '', $r['units'],
                    $num($r['shipped_cogs']), $num($r['actual_contra_cogs']), $num($r['modeled_fixed']), $num($r['residual']),
                    $num($r['net_revenue']), $r['cogs'] === null ? '' : $num((float) $r['cogs']), $num($r['net_per_unit']), $r['our_cogs'] === null ? '' : $num((float) $r['our_cogs']),
                    isset($overview['nrpBelowCogsAsins'][$r['asin']]) ? 'Yes' : 'No',
                    isset($overview['priceMonitorBelowCost'][$r['asin']]) ? 'Yes' : 'No',
                ]);
            }
        } else {
            $split = $this->service->getBuyTypeSplit($start, $end);
            if ($table === 'buy_type_summary') {
                $put(['Buy type', 'PO units', 'PO cost (exact)', 'PO unit cost', 'Contra-COGS (allocated)', 'Net/unit']);
                foreach ($split['summary'] as $s) {
                    $put([
                        $buyTypeLabels[$s['buy_type']] ?? ucfirst($s['buy_type']), $s['po_units'], $num($s['po_cost_total']),
                        $num($s['po_unit_cost']), $num($s['allocated_contra_cogs']), $num($s['net_per_unit']),
                    ]);
                }
            } else {
                $put(['SKU', 'ASIN', 'Title', 'Buy type', 'PO units', 'PO unit cost', 'Allocation share', 'Allocated contra-COGS', 'Net/unit']);
                foreach ($split['by_asin'] as $r) {
                    $put([
                        $r['sku'] ?? '', $r['asin'], $r['title'] ?? '', $buyTypeLabels[$r['buy_type']] ?? ucfirst($r['buy_type']), $r['po_units'],
                        $num($r['po_unit_cost']), $num($r['allocation_share'], 4), $num($r['allocated_contra_cogs']), $num($r['net_per_unit']),
                    ]);
                }
            }
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        $name = 'net-realized-price-'.str_replace('_', '-', $table)."-{$start}-to-{$end}.csv";

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    /** Inline "Our COGS" edit from the Overview table — products.cogs only, no SKU needed. */
    public function updateCogs(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate(['cogs' => ['nullable', 'numeric', 'min:0', 'max:99999999']]);
        $product->update(['cogs' => $validated['cogs'] ?? null]);

        return response()->json(['asin' => $product->asin, 'cogs' => $product->cogs]);
    }

    public function updateRates(Request $request): RedirectResponse
    {
        $request->validate(['reason' => 'required|string']);

        $keys = ['freight', 'damage', 'marketing', 'coop', 'early_pay'];
        $rows = [];
        $now = now();
        foreach ($keys as $i => $key) {
            $request->validate(["rate_{$key}" => 'required|numeric', "base_{$key}" => 'required|in:gross,running_remainder']);
            $rows[] = [
                'rate_key' => $key, 'rate_pct' => $request->input("rate_{$key}"), 'base_type' => $request->input("base_{$key}"),
                'display_order' => $i, 'effective_from' => $now, 'reason' => $request->input('reason'), 'changed_by' => $request->user()->id,
            ];
        }
        NrpDeductionRate::insert($rows);

        return redirect()->route('tools.net-realized-price.index')->with('status', 'Deduction rates updated.');
    }

    public function updateParams(Request $request): RedirectResponse
    {
        $request->validate([
            'unit_basis' => 'required|in:requested,accepted,received',
            'variance_threshold_pct' => 'required|numeric',
            'params_reason' => 'required|string',
        ]);

        NrpParams::create([
            'effective_from' => now(), 'owner' => 'Marketplace', 'unit_basis' => $request->input('unit_basis'),
            'lump_sum_allocation_method' => 'pro_rata_units', 'variance_threshold_pct' => $request->input('variance_threshold_pct'),
            'below_cogs_alert_enabled' => $request->boolean('below_cogs_alert_enabled'),
            'reason' => $request->input('params_reason'), 'changed_by' => $request->user()->id,
        ]);

        return redirect()->route('tools.net-realized-price.index')->with('status', 'Parameters updated.');
    }

    private function overviewViewData(string $start, string $end): array
    {
        $rates = $this->service->currentRates();
        $params = $this->service->currentParams();
        $asinRows = $this->service->getResidualByAsin($start, $end);

        $totals = ['units' => 0, 'cogs' => 0.0, 'modeled' => 0.0, 'actual' => 0.0];
        foreach ($asinRows as $r) {
            $totals['units'] += $r['units'];
            $totals['cogs'] += $r['shipped_cogs'];
            $totals['modeled'] += $r['modeled_fixed'];
            $totals['actual'] += $r['actual_contra_cogs'];
        }
        $totalResidual = $totals['actual'] - $totals['modeled'];
        $totalResidualPct = $totals['cogs'] > 0 ? $totalResidual / $totals['cogs'] * 100 : null;

        // Below-COGS cross-reference: NRP's own per-period calc vs. Price
        // Monitor's latest scrape, reused via CostWatchlist (the old MarketplaceForecastService's),
        // not recomputed. The two can legitimately disagree — NRP is a
        // period average, Price Monitor is a live-price snapshot.
        $priceMonitorBelowCost = array_flip($this->costWatchlist->belowCostAsins());
        $nrpBelowCogsAsins = [];
        foreach ($asinRows as $r) {
            if ($r['our_cogs'] !== null && $r['net_per_unit'] !== null && $r['net_per_unit'] < (float) $r['our_cogs']) {
                $nrpBelowCogsAsins[$r['asin']] = true;
            }
        }
        $overlapCount = count(array_intersect_key($nrpBelowCogsAsins, $priceMonitorBelowCost));

        return [
            'rates' => $rates, 'params' => $params, 'asinRows' => $asinRows, 'totals' => $totals,
            'totalResidual' => $totalResidual, 'totalResidualPct' => $totalResidualPct,
            'nrpBelowCogsAsins' => $nrpBelowCogsAsins, 'priceMonitorBelowCost' => $priceMonitorBelowCost, 'overlapCount' => $overlapCount,
            // Spec 12.5: actual deduction rates beside the rate boxes, from the Deductions Tracker.
            'actualRates' => app(DeductionStats::class)->actualNrpRates(),
        ];
    }

    private function buyTypeViewData(string $start, string $end): array
    {
        $split = $this->service->getBuyTypeSplit($start, $end);

        return ['summary' => $split['summary'], 'byAsin' => $split['by_asin']];
    }

    private function bulkCalcViewData(Request $request): array
    {
        $products = Product::where('active', true)->orderBy('title')->get(['asin', 'sku', 'title', 'cost']);

        $asin = (string) $request->string('calc_asin', '');
        $unitCost = (string) $request->string('calc_unit_cost', '');
        $discountPct = (string) $request->string('calc_discount_pct', '30');
        $bulkUnits = (string) $request->string('calc_bulk_units', '');
        $velocity = (string) $request->string('calc_velocity', '');

        if ($asin !== '' && $unitCost === '') {
            $product = $products->firstWhere('asin', $asin);
            if ($product && $product->cost !== null) {
                $unitCost = (string) $product->cost;
            }
        }

        $result = null;
        if ($unitCost !== '' && $discountPct !== '' && $bulkUnits !== '' && $velocity !== '') {
            $result = $this->service->bulkBuyScenario($this->service->currentRates(), (float) $unitCost, (float) $discountPct, (int) $bulkUnits, (float) $velocity);
        }

        return compact('products', 'asin', 'unitCost', 'discountPct', 'bulkUnits', 'velocity', 'result');
    }
}
