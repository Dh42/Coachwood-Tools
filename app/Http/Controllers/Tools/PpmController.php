<?php

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Models\PpmCostScenario;
use App\Models\PpmParams;
use App\Models\PpmWatchlistParams;
use App\Services\Ppm\PpmService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Net PPM Monitor — Amazon's own margin on our products (net PPM), tracked
 * as an early-warning system for reduced ordering, rejected cost increases,
 * and CRaP risk. THIS IS AMAZON'S MARGIN, NOT OURS — our margin is the Net
 * Realized Price tool. See PpmService's header for the confirmed netPPM
 * formula and the funding-lift decomposition this tool exists to surface.
 */
class PpmController extends Controller
{
    private const TABS = ['position', 'watchlist', 'correlation', 'readiness', 'quadrant', 'alerts', 'params'];

    private const RANGE_TABS = ['position', 'watchlist', 'quadrant', 'alerts'];

    public function __construct(protected PpmService $service) {}

    public function index(Request $request): View
    {
        $requestedTab = $request->string('tab', 'position')->value();
        $tab = in_array($requestedTab, self::TABS, true) ? $requestedTab : 'position';
        $rangeWeeks = in_array($request->integer('weeks', 13), [4, 13, 26, 52], true) ? $request->integer('weeks', 13) : 13;
        $periodEnd = now()->toDateString();
        $periodStart = now()->subWeeks($rangeWeeks)->toDateString();
        $priorEnd = now()->subWeeks($rangeWeeks)->subDay()->toDateString();
        $priorStart = now()->subWeeks($rangeWeeks * 2)->toDateString();

        $hasAnyData = DB::table('amazon_weekly_costs')->whereNotNull('net_ppm')->exists();
        $dataRange = $hasAnyData
            ? DB::table('amazon_weekly_costs')->whereNotNull('net_ppm')->selectRaw('MIN(period_start) as mn, MAX(period_end) as mx')->first()
            : null;

        $positionRows = $hasAnyData ? $this->service->getPositionByAsin($periodStart, $periodEnd, $priorStart, $priorEnd) : [];

        return view('tools.ppm.index', array_merge(
            [
                'tab' => $tab, 'rangeWeeks' => $rangeWeeks, 'hasAnyData' => $hasAnyData, 'dataRange' => $dataRange,
                'showRangePills' => in_array($tab, self::RANGE_TABS, true),
                'periodStart' => $periodStart, 'periodEnd' => $periodEnd,
            ],
            $hasAnyData ? match ($tab) {
                'position' => $this->positionViewData($positionRows),
                'watchlist' => $this->watchlistViewData($positionRows),
                'correlation' => $this->correlationViewData(),
                'readiness' => $this->readinessViewData($request),
                'quadrant' => $this->quadrantViewData($positionRows, $periodStart, $periodEnd),
                'alerts' => $this->alertsViewData($positionRows),
                'params' => $this->paramsViewData(),
            } : []
        ));
    }

    public function updateParams(Request $request): RedirectResponse
    {
        $request->validate([
            'ppm_warning_threshold_pct' => 'required|numeric',
            'ppm_critical_threshold_pct' => 'required|numeric',
            'decline_rate_threshold_pct' => 'required|numeric',
            'min_shipped_units_window' => 'required|integer|min:0',
            'reason' => 'required|string',
        ]);

        PpmParams::create([
            'effective_from' => now(), 'owner' => 'Marketplace',
            'ppm_warning_threshold_pct' => $request->input('ppm_warning_threshold_pct'),
            'ppm_critical_threshold_pct' => $request->input('ppm_critical_threshold_pct'),
            'unsupported_ppm_critical' => $request->boolean('unsupported_ppm_critical'),
            'decline_rate_threshold_pct' => $request->input('decline_rate_threshold_pct'),
            'min_shipped_units_window' => $request->input('min_shipped_units_window'),
            'reason' => $request->input('reason'), 'changed_by' => $request->user()->id,
        ]);

        return redirect()->route('tools.ppm-monitor.index', ['tab' => 'params'])->with('status', 'Parameters updated.');
    }

    /** The watchlist's ship-weight threshold (new here, spec 12.5), versioned like ppm_params. */
    public function updateWatchlistParams(Request $request): RedirectResponse
    {
        $request->validate([
            'heavy_grams_per_dollar' => 'required|numeric|gt:0',
            'watchlist_reason' => 'required|string',
        ]);

        PpmWatchlistParams::create([
            'effective_from' => now(), 'heavy_grams_per_dollar' => $request->input('heavy_grams_per_dollar'),
            'reason' => $request->input('watchlist_reason'), 'changed_by' => $request->user()->id,
        ]);

        return redirect()->route('tools.ppm-monitor.index', ['tab' => 'params'])->with('status', 'Watchlist settings updated.');
    }

    public function storeCostScenario(Request $request): RedirectResponse
    {
        $request->validate(['asin' => 'required|string', 'proposed_new_cost' => 'required|numeric']);

        PpmCostScenario::where('asin', $request->input('asin'))->where('is_active', true)->update(['is_active' => false]);
        PpmCostScenario::create([
            'asin' => $request->input('asin'), 'proposed_new_cost' => $request->input('proposed_new_cost'),
            'effective_from' => now(), 'is_active' => true,
            'reason' => $request->string('scenario_reason')->value() ?: null, 'changed_by' => $request->user()->id,
        ]);

        return redirect()->route('tools.ppm-monitor.index', ['tab' => 'readiness'])->with('status', 'Cost scenario added.');
    }

    public function destroyCostScenario(Request $request, PpmCostScenario $costScenario): RedirectResponse
    {
        $costScenario->update(['is_active' => false]);

        return redirect()->route('tools.ppm-monitor.index', ['tab' => 'readiness'])->with('status', 'Scenario removed.');
    }

    private function positionViewData(array $positionRows): array
    {
        return ['positionRows' => $positionRows];
    }

    private function watchlistViewData(array $positionRows): array
    {
        return ['watchRows' => $this->service->getCrapWatchlist($positionRows), 'watchlistParams' => PpmWatchlistParams::current()];
    }

    private function correlationViewData(): array
    {
        return ['correlation' => $this->service->testPoVolumeCorrelation()];
    }

    private function readinessViewData(Request $request): array
    {
        // Always trailing-13wk regardless of the page's range selector —
        // the readiness question ("does this ASIN have room right now") is
        // about the current state, not a variable window, same as legacy.
        $readinessPositionRows = $this->service->getPositionByAsin(
            now()->subWeeks(13)->toDateString(), now()->toDateString(),
            now()->subWeeks(26)->toDateString(), now()->subWeeks(13)->subDay()->toDateString(),
        );
        $positionByAsin = collect($readinessPositionRows)->keyBy('asin');
        $params = $this->service->currentParams();
        $readiness = $this->service->getCostIncreaseReadiness($readinessPositionRows, $params);

        $adhocResult = null;
        $checkAsin = $request->string('check_asin')->value();
        $checkCost = $request->string('check_cost')->value();
        if ($checkAsin !== '' && $checkCost !== '' && $positionByAsin->has($checkAsin)) {
            $adhocResult = $this->service->buildReadinessRow($positionByAsin->get($checkAsin), (float) $checkCost);
        }

        return [
            'readinessPositionRows' => $readinessPositionRows, 'readiness' => $readiness,
            'checkAsin' => $checkAsin, 'checkCost' => $checkCost, 'adhocResult' => $adhocResult,
        ];
    }

    private function quadrantViewData(array $positionRows, string $periodStart, string $periodEnd): array
    {
        return ['quadRows' => $this->service->getMarginQuadrant($positionRows, $periodStart, $periodEnd)];
    }

    private function alertsViewData(array $positionRows): array
    {
        return ['alerts' => $this->service->getAlerts($positionRows, $this->service->currentParams())];
    }

    private function paramsViewData(): array
    {
        return [
            'params' => $this->service->currentParams(),
            'history' => PpmParams::with('changedByUser')->orderByDesc('effective_from')->orderByDesc('id')->limit(10)->get(),
            'watchlistParams' => PpmWatchlistParams::current(),
            'watchlistHistory' => PpmWatchlistParams::with('changedByUser')->orderByDesc('effective_from')->orderByDesc('id')->limit(10)->get(),
        ];
    }
}
