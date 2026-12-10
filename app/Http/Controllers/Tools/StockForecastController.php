<?php

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\StockCin7Param;
use App\Models\StockForecast;
use App\Services\PurchaseOrders\Cin7StockService;
use App\Services\StockForecast\StockForecastService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Stock Forecast, ported from the old app. Since the decision of 2026-12-10
 * each row's verdict comes from the forecast engine (StockRisk), and the page
 * says which rows still use the 30-day average.
 */
class StockForecastController extends Controller
{
    public function index(StockForecastService $service): View
    {
        // Eloquent's max() aggregate bypasses model casting entirely and returns
        // the raw DB string, not a Carbon instance — parsed explicitly so the
        // view can treat $lastRunDate the same way it treats every other date here.
        $latestRunDateRaw = StockForecast::max('run_date');
        $latestRunDate = $latestRunDateRaw !== null ? Carbon::parse($latestRunDateRaw) : null;

        $rows = collect();
        $lastRunAt = null;
        if ($latestRunDate !== null) {
            $rows = StockForecast::where('run_date', $latestRunDate->toDateString())->get();
            $lastRunAt = $rows->max('created_at');

            // MySQL's ORDER BY FIELD(...) (what the legacy query used) isn't
            // portable to SQLite (tests run there) — sorted in PHP instead,
            // same risk-then-days ordering. A plain comparator via sort(),
            // not sortBy()'s array form — that form expects each entry to
            // already be a two-argument comparator (or a [comparator,
            // direction] pair), not a single-argument value extractor.
            $riskOrder = ['at_risk' => 0, 'no_inventory_data' => 1, 'no_sales_data' => 2, 'ok' => 3];
            $rows = $rows->sort(function ($a, $b) use ($riskOrder) {
                $riskComparison = ($riskOrder[$a->risk_status] ?? 99) <=> ($riskOrder[$b->risk_status] ?? 99);

                return $riskComparison !== 0
                    ? $riskComparison
                    : ($a->simple_days_of_stock ?? PHP_FLOAT_MAX) <=> ($b->simple_days_of_stock ?? PHP_FLOAT_MAX);
            })->values();
        }

        $counts = $rows->countBy('risk_status');
        $forecastRunId = $rows->firstWhere('basis', 'forecast')?->forecast_run_id;

        return view('tools.stock-forecast.index', [
            'lastRunDate' => $latestRunDate,
            'lastRunAt' => $lastRunAt,
            'salesWindow' => $latestRunDate ? $service->salesWindow($latestRunDate) : null,
            'rows' => $rows,
            'counts' => [
                'at_risk' => $counts['at_risk'] ?? 0,
                'ok' => $counts['ok'] ?? 0,
                'no_sales_data' => $counts['no_sales_data'] ?? 0,
                'no_inventory_data' => $counts['no_inventory_data'] ?? 0,
            ],
            'forecastRun' => $forecastRunId ? ForecastRun::find($forecastRunId) : null,
            // Products with a verdict that the 30-day average decided: the model had no forecast for them.
            'onAverage' => $rows->where('basis', '!=', 'forecast')->where('risk_status', '!=', 'no_inventory_data')->count(),
            'cin7Params' => StockCin7Param::current(),
            'productCount' => Product::active()->count(),
        ]);
    }

    /**
     * Purely live — no database write for eligible-stock numbers at all.
     * Per explicit prior user direction (preserved from the legacy tool):
     * inventory moves too fast for a stored number to stay trustworthy.
     * Batched (max 20/request, same shape as PO Checker's checkBatch) since
     * a full catalog run takes real per-call Cin7 latency, confirmed live
     * in the legacy tool at ~2m20s for ~100 products — too slow to block a
     * single request on.
     */
    public function queryInventoryBatch(Request $request, Cin7StockService $cin7): JsonResponse
    {
        $offset = max(0, $request->integer('offset', 0));
        $batchSize = min(20, max(1, $request->integer('batch', 10)));

        $latestRunDate = StockForecast::max('run_date');
        if ($latestRunDate === null) {
            return response()->json(['error' => 'No forecast data yet.']);
        }

        $total = StockForecast::where('run_date', $latestRunDate)->count();
        $batch = StockForecast::where('run_date', $latestRunDate)->orderBy('product_id')->skip($offset)->take($batchSize)->get();

        $minDaysToExpiry = StockCin7Param::current()?->min_days_to_expiry ?? 120;

        $results = [];
        $failed = 0;
        foreach ($batch as $row) {
            try {
                $result = $cin7->eligibleStockFor($row->sku, $row->asin, $minDaysToExpiry);
            } catch (\Throwable $e) {
                report($e);
                $result = ['eligible_stock' => null, 'ineligible_stock' => null, 'is_non_batch' => false, 'is_caddy' => false, 'earliest_eligible_expiry' => null, 'error' => $e->getMessage()];
            }
            if ($result['error'] !== null) {
                $failed++;
            }
            $results[] = array_merge(['product_id' => $row->product_id, 'asin' => $row->asin, 'sku' => $row->sku], $result);
        }

        $nextOffset = $offset + $batch->count();

        return response()->json([
            'results' => $results,
            'processed' => $batch->count(),
            'checked' => count($results) - $failed,
            'failed' => $failed,
            'nextOffset' => $nextOffset,
            'total' => $total,
            'done' => $nextOffset >= $total,
        ]);
    }

    public function updateCin7Params(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'min_days_to_expiry' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        StockCin7Param::create([
            'min_days_to_expiry' => $validated['min_days_to_expiry'],
            'effective_from' => now(),
            'reason' => $validated['reason'],
            'changed_by' => $request->user()->id,
        ]);

        return redirect()->route('tools.stock-forecast.index')->with('status', 'Cin7 expiry threshold updated.');
    }
}
