<?php

namespace App\Http\Controllers\Tools\PriceMonitor;

use App\Http\Controllers\Controller;
use App\Models\PriceObservation;
use App\Models\ScanRun;
use App\Services\PriceMonitor\Categorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TrendController extends Controller
{
    private const RANGE_OPTIONS = ['7' => '7 days', '30' => '30 days', '90' => '90 days', 'all' => 'All time'];

    public function index(Request $request): View
    {
        $range = $request->query('range', '30');
        if (! array_key_exists($range, self::RANGE_OPTIONS)) {
            $range = '30';
        }
        $sinceDate = $range === 'all' ? '2000-01-01' : now()->subDays((int) $range)->toDateString();

        $runs = ScanRun::where('run_date', '>=', $sinceDate)->where('status', 'complete')->orderBy('run_date')->get();

        // Phase 2: price_observations; a cell's status is the old evaluation (Categorizer::loadProductsForRun).
        $rows = PriceObservation::query()
            ->join('scan_runs', 'scan_runs.id', '=', 'price_observations.scan_run_id')
            ->join('products', 'products.id', '=', 'price_observations.product_id')
            ->where('scan_runs.run_date', '>=', $sinceDate)
            ->where('scan_runs.status', 'complete')
            ->orderBy('scan_runs.run_date')->orderBy('products.title')
            ->select('price_observations.*', 'products.asin', 'products.sku', 'products.title')
            ->get();

        $byRun = [];
        foreach ($rows as $row) {
            $runId = $row->scan_run_id;
            $asin = $row->asin;
            $byRun[$runId][$asin] ??= ['asin' => $asin, 'sku' => $row->sku, 'title' => $row->title, 'cells' => []];
            $byRun[$runId][$asin]['cells'][$row->province_code] = [
                'status' => $row->evaluation,
                'price' => $row->price !== null ? (float) $row->price : null,
                'seller' => $row->seller,
                'delivery_days' => $row->delivery_days,
                'over_cost_pct' => $row->over_cost_pct !== null ? (float) $row->over_cost_pct : null,
            ];
        }

        $categoryKeys = array_keys(Categorizer::TREND_CATEGORIES);
        $series = array_fill_keys($categoryKeys, []);

        foreach ($runs as $run) {
            $products = $byRun[$run->id] ?? [];
            $counts = array_fill_keys($categoryKeys, 0);
            foreach ($products as $p) {
                foreach (Categorizer::categoriesFor(Categorizer::computeFlags($p)) as $cat) {
                    $counts[$cat]++;
                }
            }
            foreach ($counts as $cat => $count) {
                $series[$cat][] = ['run_id' => $run->id, 'date' => $run->run_date->toDateString(), 'count' => $count];
            }
        }

        return view('tools.pricing-intelligence.trends', [
            'rangeOptions' => self::RANGE_OPTIONS,
            'range' => $range,
            'series' => $series,
            'categories' => Categorizer::TREND_CATEGORIES,
            'runs' => $runs,
            'dayCount' => $runs->count(),
        ]);
    }

    public function drilldown(Request $request): JsonResponse
    {
        $runId = $request->integer('run_id');
        $cat = (string) $request->query('cat', '');

        if ($runId <= 0 || ! array_key_exists($cat, Categorizer::TREND_CATEGORIES)) {
            return response()->json(['error' => 'Invalid request.'], 400);
        }

        $run = ScanRun::find($runId);
        if (! $run) {
            return response()->json(['error' => 'Run not found.'], 404);
        }

        $products = Categorizer::loadProductsForRun($run);
        $matches = [];
        foreach ($products as $p) {
            if (in_array($cat, Categorizer::categoriesFor(Categorizer::computeFlags($p)), true)) {
                $matches[] = ['asin' => $p['asin'], 'sku' => $p['sku'], 'title' => $p['title']];
            }
        }
        usort($matches, fn ($a, $b) => strcmp($a['title'], $b['title']));

        return response()->json([
            'date' => $run->run_date->toDateString(),
            'label' => Categorizer::TREND_CATEGORIES[$cat]['label'],
            'products' => $matches,
        ]);
    }
}
