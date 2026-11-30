<?php

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Models\PoBulkBuyScenario;
use App\Models\PoCoverageTarget;
use App\Models\PoForecastParams;
use App\Models\PoForecastResult;
use App\Models\PoForecastRun;
use App\Models\PoMonthOverride;
use App\Models\PoVelocityModifier;
use App\Models\Product;
use App\Services\PurchaseOrders\PoForecastService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Review/edit UI over the daily computed demand forecast (po:forecast-run,
 * see PoForecastService). No "run forecast" trigger here on purpose; the
 * Scheduler admin page's "Run Now" is the equivalent action. Every edit
 * re-renders just the edited ASIN's detail partial (JSON), as in the old app.
 *
 * The forecast tab reads live runs only. The Shadow tab compares the latest
 * live run with the latest shadow run (the other simulator, decision
 * 2026-11-29), and switches which simulator is live.
 */
class PoForecastController extends Controller
{
    public function __construct(protected PoForecastService $forecastService) {}

    public function index(Request $request): View|Response
    {
        $run = $this->latestLiveRun();

        if ($request->boolean('ajax') && $request->filled('asin') && $run) {
            return response()->view('tools.po-forecasting._asin-detail', $this->asinDetail($run, (string) $request->string('asin')));
        }

        $tab = $request->query('tab') === 'shadow' ? 'shadow' : 'forecast';
        $shared = ['run' => $run, 'tab' => $tab, 'params' => $this->currentParamsOrNull()];

        if ($tab === 'shadow') {
            return view('tools.po-forecasting.index', $shared + $this->shadowComparison($run));
        }

        if (! $run) {
            return view('tools.po-forecasting.index', $shared);
        }

        $run->load('results');
        $monthKeys = $this->monthKeysForHorizon($run);
        $skuByAsin = Product::pluck('sku', 'asin');
        $rangeWidthFrac = (float) $run->parameterVersion->range_width_pct / 100;

        $matrix = $this->buildMatrix($run, $monthKeys, $rangeWidthFrac, $skuByAsin);
        $rollup = $this->buildRollup($run, $monthKeys, $rangeWidthFrac);

        return view('tools.po-forecasting.index', $shared + [
            'monthKeys' => $monthKeys,
            'matrix' => $matrix,
            'rollup' => $rollup,
            'statusCounts' => [
                'all' => count($matrix),
                'forecasted' => count(array_filter($matrix, fn ($r) => $r['status'] === 'forecasted')),
                'overstock_suppressed' => count(array_filter($matrix, fn ($r) => $r['status'] === 'overstock_suppressed')),
                'no_data' => count(array_filter($matrix, fn ($r) => $r['status'] === 'no_data')),
            ],
        ]);
    }

    public function export(): Response
    {
        $run = $this->latestLiveRun();
        if (! $run) {
            return response('No forecast run yet.', 404);
        }

        $run->load('results');
        $monthKeys = $this->monthKeysForHorizon($run);
        $skuByAsin = Product::pluck('sku', 'asin');
        $matrix = $this->buildMatrix($run, $monthKeys, (float) $run->parameterVersion->range_width_pct / 100, $skuByAsin);

        $handle = fopen('php://temp', 'w+');
        fputcsv($handle, ['SKU', 'ASIN', 'Velocity/wk', 'Coverage (wks)', 'Coverage source', 'Note', ...$monthKeys]);
        foreach ($matrix as $row) {
            if ($row['status'] !== 'forecasted') {
                fputcsv($handle, [$row['sku'], $row['asin'], '', '', '', ucwords(str_replace('_', ' ', $row['status'])), ...array_fill(0, count($monthKeys), '')]);

                continue;
            }
            fputcsv($handle, [
                $row['sku'], $row['asin'], round($row['velocity'], 1), $row['coverage_weeks'], $row['coverage_source'], '',
                ...array_map(fn ($mk) => $row['months'][$mk]['mid'], $monthKeys),
            ]);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="forecast_matrix_'.now()->format('Y-m-d').'.csv"',
        ]);
    }

    public function coverageOverride(Request $request): JsonResponse
    {
        $request->validate(['asin' => 'required|string|max:20', 'weeks' => 'nullable|numeric|min:0', 'reason' => 'nullable|string|max:255']);
        $asin = (string) $request->input('asin');
        $weeks = $request->filled('weeks') ? (float) $request->input('weeks') : null;

        PoCoverageTarget::updateOrCreate(['asin' => $asin], [
            'override_weeks' => $weeks,
            'override_reason' => $request->input('reason'),
            'override_by' => $request->user()->id,
            'override_at' => now(),
        ]);

        return $this->rowResponse($asin);
    }

    public function overstockOverride(Request $request): JsonResponse
    {
        $request->validate(['asin' => 'required|string|max:20', 'days' => 'nullable|integer|min:0', 'reason' => 'nullable|string|max:255']);
        $asin = (string) $request->input('asin');
        $days = $request->filled('days') ? (int) $request->input('days') : null;

        PoCoverageTarget::updateOrCreate(['asin' => $asin], [
            'overstock_override_days' => $days,
            'overstock_override_reason' => $request->input('reason'),
            'overstock_override_by' => $request->user()->id,
            'overstock_override_at' => now(),
        ]);

        return $this->rowResponse($asin);
    }

    public function addVelocityModifier(Request $request): JsonResponse
    {
        $request->validate(['asin' => 'required|string|max:20', 'adjustment_pct' => 'required|numeric', 'effective_from' => 'required|date', 'effective_to' => 'nullable|date', 'reason' => 'nullable|string|max:255']);

        PoVelocityModifier::create([
            'asin' => $request->input('asin'),
            'adjustment_pct' => $request->input('adjustment_pct'),
            'effective_from' => $request->input('effective_from'),
            'effective_to' => $request->input('effective_to') ?: null,
            'reason' => $request->input('reason'),
            'is_active' => true,
            'created_by' => $request->user()->id,
        ]);

        return $this->rowResponse((string) $request->input('asin'));
    }

    public function removeVelocityModifier(Request $request, PoVelocityModifier $velocityModifier): JsonResponse
    {
        $asin = $velocityModifier->asin;
        $velocityModifier->update(['is_active' => false]);

        return $this->rowResponse($asin);
    }

    public function addMonthOverride(Request $request): JsonResponse
    {
        $request->validate(['asin' => 'required|string|max:20', 'month_key' => 'required|string|date_format:Y-m', 'override_units' => 'required|integer|min:0', 'reason' => 'nullable|string|max:255']);

        PoMonthOverride::where('asin', $request->input('asin'))->where('month_key', $request->input('month_key'))->update(['is_active' => false]);
        PoMonthOverride::create([
            'asin' => $request->input('asin'),
            'month_key' => $request->input('month_key'),
            'override_units' => $request->input('override_units'),
            'reason' => $request->input('reason'),
            'is_active' => true,
            'created_by' => $request->user()->id,
        ]);

        return $this->rowResponse((string) $request->input('asin'));
    }

    public function clearMonthOverride(Request $request, PoMonthOverride $monthOverride): JsonResponse
    {
        $asin = $monthOverride->asin;
        $monthOverride->update(['is_active' => false]);

        return $this->rowResponse($asin);
    }

    public function addBulkBuyScenario(Request $request): JsonResponse
    {
        $request->validate(['asin' => 'required|string|max:20', 'expected_date' => 'required|date', 'expected_units' => 'required|integer|min:1', 'discount_pct' => 'nullable|numeric', 'note' => 'nullable|string|max:255']);

        PoBulkBuyScenario::create([
            'asin' => $request->input('asin'),
            'expected_date' => $request->input('expected_date'),
            'expected_units' => $request->input('expected_units'),
            'discount_pct' => $request->input('discount_pct') ?: null,
            'note' => $request->input('note'),
            'is_active' => true,
            'created_by' => $request->user()->id,
        ]);

        return $this->rowResponse((string) $request->input('asin'));
    }

    public function removeBulkBuyScenario(Request $request, PoBulkBuyScenario $bulkBuyScenario): JsonResponse
    {
        $asin = $bulkBuyScenario->asin;
        $bulkBuyScenario->update(['is_active' => false]);

        return $this->rowResponse($asin);
    }

    /**
     * Switches which simulator po:forecast-run treats as live: a new
     * po_forecast_params version copying the current values, with a reason.
     * The other simulator keeps running in shadow.
     */
    public function setSimulator(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'simulator' => ['required', 'in:'.implode(',', PoForecastService::SIMULATORS)],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $current = $this->forecastService->currentParams();
        if ($current->simulator === $data['simulator']) {
            return redirect()->route('tools.po-forecasting.index', ['tab' => 'shadow'])
                ->with('status', __('The :s simulator is already live. Nothing changed.', ['s' => $data['simulator']]));
        }

        PoForecastParams::create([
            'horizon_days' => $current->horizon_days,
            'overstock_suppression_days' => $current->overstock_suppression_days,
            'velocity_window_days' => $current->velocity_window_days,
            'range_width_pct' => $current->range_width_pct,
            'default_coverage_weeks' => $current->default_coverage_weeks,
            'min_events_for_inference' => $current->min_events_for_inference,
            'simulator' => $data['simulator'],
            'default_lead_time_days' => $current->default_lead_time_days,
            'reporting_lag_days' => $current->reporting_lag_days,
            'open_po_arrival_days' => $current->open_po_arrival_days,
            'reason' => $data['reason'],
            'changed_by' => $request->user()->id,
            'effective_from' => now(),
        ]);

        return redirect()->route('tools.po-forecasting.index', ['tab' => 'shadow'])
            ->with('status', __('The :s simulator is live from the next forecast run.', ['s' => $data['simulator']]));
    }

    private function latestLiveRun(): ?PoForecastRun
    {
        return PoForecastRun::live()->with('parameterVersion')->orderByDesc('run_at')->orderByDesc('id')->first();
    }

    private function currentParamsOrNull(): ?PoForecastParams
    {
        return PoForecastParams::query()->where('effective_from', '<=', now())
            ->orderByDesc('effective_from')->orderByDesc('id')->first();
    }

    private function rowResponse(string $asin): JsonResponse
    {
        $run = PoForecastRun::live()->with('parameterVersion')->orderByDesc('run_at')->orderByDesc('id')->firstOrFail();

        return response()->json(['asin' => $asin, 'html' => view('tools.po-forecasting._asin-detail', $this->asinDetail($run, $asin))->render()]);
    }

    private function asinDetail(PoForecastRun $run, string $asin): array
    {
        $result = PoForecastResult::where('run_id', $run->id)->where('asin', $asin)->first();
        $events = $result?->algorithmic_events_json ?? [];

        return [
            'asin' => $asin,
            'sku' => Product::where('asin', $asin)->value('sku'),
            'result' => $result,
            'coverageTarget' => PoCoverageTarget::find($asin),
            'velocityModifiers' => PoVelocityModifier::where('asin', $asin)->where('is_active', true)->orderByDesc('created_at')->get(),
            'monthOverrides' => PoMonthOverride::where('asin', $asin)->where('is_active', true)->orderBy('month_key')->get(),
            'bulkScenarios' => PoBulkBuyScenario::where('asin', $asin)->where('is_active', true)->orderBy('expected_date')->get(),
            'byMonth' => $this->forecastService->bucketEventsByMonth($events),
            'events' => $events,
            'rangeWidthFrac' => (float) $run->parameterVersion->range_width_pct / 100,
        ];
    }

    /** @return array<int, string> real calendar-month keys ('YYYY-MM') spanning today through the run's horizon. */
    private function monthKeysForHorizon(PoForecastRun $run): array
    {
        $horizonDays = $run->parameterVersion->horizon_days;
        $start = now()->startOfMonth();
        $end = now()->addDays($horizonDays);

        $keys = [];
        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            $keys[] = $cursor->format('Y-m');
            $cursor->addMonthNoOverflow();
        }

        return $keys;
    }

    /**
     * @param  array<int, string>  $monthKeys
     * @param  Collection<string, string>  $skuByAsin
     * @return array<int, array<string, mixed>>
     */
    private function buildMatrix(PoForecastRun $run, array $monthKeys, float $rangeWidthFrac, Collection $skuByAsin): array
    {
        $monthOverridesByAsin = PoMonthOverride::where('is_active', true)->get()->groupBy('asin');
        $bulkByAsin = PoBulkBuyScenario::where('is_active', true)->get()->groupBy('asin');

        $rows = [];
        foreach ($run->results as $result) {
            $byMonth = $this->forecastService->bucketEventsByMonth($result->algorithmic_events_json ?? []);
            $overridesForAsin = $monthOverridesByAsin->get($result->asin, collect())->keyBy('month_key');
            $bulkMonthsForAsin = $bulkByAsin->get($result->asin, collect())->map(fn ($s) => $s->expected_date->format('Y-m'))->flip();

            $months = [];
            foreach ($monthKeys as $mk) {
                $override = $overridesForAsin->get($mk);
                $mid = $override ? $override->override_units : ($byMonth[$mk] ?? 0);
                $months[$mk] = [
                    'mid' => $mid,
                    'low' => $override ? $mid : (int) round($mid * (1 - $rangeWidthFrac)),
                    'high' => $override ? $mid : (int) round($mid * (1 + $rangeWidthFrac)),
                    'has_bulk' => $bulkMonthsForAsin->has($mk),
                    'is_overridden' => (bool) $override,
                ];
            }

            $status = $result->fetch_error !== null ? 'no_data' : ($result->is_overstock_suppressed ? 'overstock_suppressed' : 'forecasted');

            $rows[] = [
                'asin' => $result->asin,
                'sku' => $skuByAsin[$result->asin] ?? null,
                'velocity' => (float) $result->baseline_weekly_velocity,
                'inventory' => $result->current_inventory_units,
                'coverage_weeks' => $result->coverage_weeks_used,
                'coverage_source' => $result->coverage_source,
                'status' => $status,
                'fetch_error' => $result->fetch_error,
                'total_units_mid' => $result->total_units_mid ?? 0,
                'total_units_low' => $result->total_units_low ?? 0,
                'total_units_high' => $result->total_units_high ?? 0,
                'months' => $months,
            ];
        }

        usort($rows, fn ($a, $b) => $b['total_units_mid'] <=> $a['total_units_mid']);

        return $rows;
    }

    /**
     * Company-wide monthly rollup: algorithmic (range) | most likely | known bulk-buy | combined.
     *
     * @param  array<int, string>  $monthKeys
     */
    private function buildRollup(PoForecastRun $run, array $monthKeys, float $rangeWidthFrac): array
    {
        $algoMidByMonth = array_fill_keys($monthKeys, 0);
        foreach ($run->results as $result) {
            foreach ($this->forecastService->bucketEventsByMonth($result->algorithmic_events_json ?? []) as $mk => $units) {
                if (isset($algoMidByMonth[$mk])) {
                    $algoMidByMonth[$mk] += $units;
                }
            }
        }

        $bulkByMonth = array_fill_keys($monthKeys, 0);
        foreach (PoBulkBuyScenario::where('is_active', true)->get() as $scenario) {
            $mk = $scenario->expected_date->format('Y-m');
            if (isset($bulkByMonth[$mk])) {
                $bulkByMonth[$mk] += $scenario->expected_units;
            }
        }

        $rollup = [];
        foreach ($monthKeys as $mk) {
            $mid = $algoMidByMonth[$mk];
            $rollup[] = [
                'month' => $mk,
                'algo_low' => (int) round($mid * (1 - $rangeWidthFrac)),
                'algo_mid' => $mid,
                'algo_high' => (int) round($mid * (1 + $rangeWidthFrac)),
                'bulk' => $bulkByMonth[$mk],
                'combined' => $mid + $bulkByMonth[$mk],
            ];
        }

        return $rollup;
    }

    /**
     * The Shadow tab: the latest live run beside the latest shadow run, per
     * ASIN and in total. Open PO units and lead time come from whichever of
     * the two used the corrected simulator.
     *
     * @return array<string, mixed>
     */
    private function shadowComparison(?PoForecastRun $live): array
    {
        $shadow = PoForecastRun::shadow()->with('parameterVersion')->orderByDesc('run_at')->orderByDesc('id')->first();
        $base = ['shadowRun' => $shadow, 'comparison' => [], 'totals' => null];
        if (! $live || ! $shadow) {
            return $base;
        }

        $liveResults = $live->results()->get()->keyBy('asin');
        $shadowResults = $shadow->results()->get()->keyBy('asin');
        $corrected = $shadow->simulator === 'corrected' ? $shadowResults : ($live->simulator === 'corrected' ? $liveResults : collect());
        $skuByAsin = Product::pluck('sku', 'asin');
        $firstDate = fn (?PoForecastResult $r) => $r ? ($r->algorithmic_events_json[0]['date'] ?? null) : null;

        $rows = [];
        foreach ($liveResults->keys()->merge($shadowResults->keys())->unique() as $asin) {
            $l = $liveResults->get($asin);
            $s = $shadowResults->get($asin);
            $c = $corrected->get($asin);
            $liveMid = $l && $l->fetch_error === null ? (int) $l->total_units_mid : null;
            $shadowMid = $s && $s->fetch_error === null ? (int) $s->total_units_mid : null;
            $rows[] = [
                'asin' => $asin,
                'sku' => $skuByAsin[$asin] ?? null,
                'live_mid' => $liveMid,
                'shadow_mid' => $shadowMid,
                'live_first' => $firstDate($l),
                'shadow_first' => $firstDate($s),
                'open_po_units' => $c?->open_po_units,
                'lead_time_days' => $c?->lead_time_days,
                'difference' => $liveMid !== null && $shadowMid !== null ? $shadowMid - $liveMid : null,
                'note' => $l?->fetch_error ?? $s?->fetch_error,
            ];
        }
        usort($rows, fn ($a, $b) => abs($b['difference'] ?? 0) <=> abs($a['difference'] ?? 0) ?: strcmp($a['asin'], $b['asin']));

        $compared = array_filter($rows, fn ($r) => $r['difference'] !== null);
        $liveTotal = array_sum(array_column($compared, 'live_mid'));
        $shadowTotal = array_sum(array_column($compared, 'shadow_mid'));

        return [
            'shadowRun' => $shadow,
            'comparison' => $rows,
            'totals' => [
                'asins' => count($compared),
                'live_mid' => $liveTotal,
                'shadow_mid' => $shadowTotal,
                'difference' => $shadowTotal - $liveTotal,
                'difference_pct' => $liveTotal > 0 ? ($shadowTotal - $liveTotal) / $liveTotal * 100 : null,
                'changed' => count(array_filter($compared, fn ($r) => $r['difference'] !== 0)),
                'first_date_changed' => count(array_filter($compared, fn ($r) => $r['live_first'] !== $r['shadow_first'])),
                'open_po_units' => (int) $corrected->sum('open_po_units'),
            ],
        ];
    }
}
