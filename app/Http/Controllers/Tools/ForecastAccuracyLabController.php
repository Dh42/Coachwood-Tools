<?php

namespace App\Http\Controllers\Tools;

use App\Forecast\Engine\Backtester;
use App\Forecast\Engine\DemandEngine;
use App\Forecast\Engine\Gates;
use App\Forecast\Engine\PoScorer;
use App\Forecast\Engine\StockRisk;
use App\Forecast\Engine\SupplyExport;
use App\Http\Controllers\Controller;
use App\Models\DemandEvent;
use App\Models\ForecastBacktest;
use App\Models\ForecastParams;
use App\Models\ForecastRun;
use App\Models\Product;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Forecast Accuracy Lab (Phase 3, batch 5; spec 9.6, 9.7, 9.5): the
 * backtest scores by model, horizon and family; the gates and the live
 * model (an admin switches it, decision 2026-11-30); each model's latest
 * forecast per ASIN; stock risk on the live model (spec 9.4, Stock Forecast's verdict);
 * demand events; the supply export.
 */
class ForecastAccuracyLabController extends Controller
{
    public const TABS = ['scores', 'gates', 'forecasts', 'stock', 'events', 'supply'];

    public function __construct(private readonly Gates $gates, private readonly SupplyExport $supply, private readonly StockRisk $stockRisk) {}

    public function index(Request $request): View
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'scores';
        $params = ForecastParams::current();
        $backtest = ForecastBacktest::latestOk();
        $lastBacktest = ForecastBacktest::orderByDesc('id')->first();
        $latestRuns = ForecastRun::query()->whereIn('id', ForecastRun::query()->selectRaw('MAX(id)')->groupBy('model_key'))->get()->keyBy('model_key');
        $data = compact('tab', 'params', 'backtest', 'lastBacktest', 'latestRuns');

        return view('tools.forecast-accuracy-lab.index', $data + match ($tab) {
            'scores' => $this->scores($request, $backtest),
            'gates' => $this->gatesTab($backtest, $params),
            'forecasts' => $this->forecasts($request, $latestRuns),
            'stock' => ['risk' => $this->stockRisk->build()],
            'events' => $this->events($params),
            'supply' => ['export' => $this->supply->build()],
        });
    }

    /** @return array<string, mixed> */
    private function scores(Request $request, ?ForecastBacktest $backtest): array
    {
        $families = $backtest === null ? collect() : DB::table('forecast_backtest_scores')->where('backtest_id', $backtest->id)->where('scope', 'like', 'family:%')
            ->distinct()->pluck('scope')->map(fn ($s) => (int) substr($s, 7));
        $familyNames = DB::table('product_groups')->whereIn('id', $families)->orderBy('name')->pluck('name', 'id');
        $scopes = ['portfolio' => __('All ASINs'), 'top80' => __('80% of revenue')] + $familyNames->mapWithKeys(fn ($n, $id) => ['family:'.$id => $n])->all();
        $scope = array_key_exists((string) $request->query('scope'), $scopes) ? (string) $request->query('scope') : 'portfolio';
        $rows = $backtest === null ? collect() : DB::table('forecast_backtest_scores')->where('backtest_id', $backtest->id)->where('scope', $scope)->get();

        return [
            'scopes' => $scopes, 'scope' => $scope,
            'scores' => $rows->groupBy('model_key')->map(fn ($r) => $r->keyBy('horizon_weeks')),
            'poScores' => $backtest === null ? collect() : DB::table('forecast_po_scores')->where('backtest_id', $backtest->id)->get()->groupBy('simulator')->map(fn ($r) => $r->keyBy('horizon_weeks')),
            'horizons' => Backtester::HORIZONS, 'poHorizons' => PoScorer::HORIZONS,
        ];
    }

    /** @return array<string, mixed> */
    private function gatesTab(?ForecastBacktest $backtest, ForecastParams $params): array
    {
        $byModel = [];
        foreach (DemandEngine::MODELS as $model) {
            $byModel[$model] = $this->gates->demand($model, $backtest, $params);
        }

        return ['gateResults' => $byModel, 'poGate' => $this->gates->po($backtest, $params)];
    }

    /** @return array<string, mixed> */
    private function forecasts(Request $request, $latestRuns): array
    {
        $asins = Product::active()->orderBy('asin')->get(['asin', 'sku', 'title']);
        $asin = $asins->firstWhere('asin', (string) $request->query('asin'))?->asin ?? $asins->first()?->asin;
        $okRuns = $latestRuns->filter(fn ($r) => $r->status === 'ok');
        $weeks = $asin === null ? collect() : DB::table('forecast_result_weeks')->whereIn('run_id', $okRuns->pluck('id'))->where('asin', $asin)->orderBy('week_start')->get()
            ->groupBy(fn ($w) => substr((string) $w->week_start, 0, 10));
        $statuses = $asin === null ? collect() : DB::table('forecast_result_asins')->whereIn('run_id', $okRuns->pluck('id'))->where('asin', $asin)->get()->keyBy('run_id');
        $statusCounts = DB::table('forecast_result_asins')->whereIn('run_id', $okRuns->pluck('id'))->groupBy('run_id', 'status')
            ->selectRaw('run_id, status, COUNT(*) AS n')->get()->groupBy('run_id');

        return ['asins' => $asins, 'asin' => $asin, 'weeks' => $weeks, 'asinStatuses' => $statuses, 'statusCounts' => $statusCounts, 'runIds' => $okRuns->pluck('id', 'model_key')];
    }

    /** @return array<string, mixed> */
    private function events(ForecastParams $params): array
    {
        $since = now()->subWeeks(26)->toDateString();

        return [
            'events' => DemandEvent::with(['confirmer', 'creator'])->where('end_date', '>=', $since)->orderByDesc('start_date')->orderByDesc('id')->limit(500)->get(),
            'eventFamilies' => DB::table('product_groups')->join('product_group_dimensions', 'product_group_dimensions.id', '=', 'product_groups.dimension_id')
                ->where('product_group_dimensions.slug', config('catalog.family_dimension'))->orderBy('product_groups.name')->pluck('product_groups.name', 'product_groups.id'),
            'eventAsins' => Product::active()->orderBy('asin')->get(['asin', 'sku']),
            'needsConfirming' => $params->live_model_key !== 'flat90',
        ];
    }

    public function setLiveModel(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasRole('admin'), 403);
        $data = $request->validate([
            'model' => ['required', Rule::in(DemandEngine::MODELS)],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $params = ForecastParams::current();
        $back = redirect()->route('tools.forecast-accuracy-lab.index', ['tab' => 'gates']);
        if ($params->live_model_key === $data['model']) {
            return $back->with('status', __('That model is already live. Nothing changed.'));
        }
        if ($data['model'] !== 'flat90' && ! $this->gates->demand($data['model'], ForecastBacktest::latestOk(), $params)['passes']) {
            return $back->withErrors(['model' => __('That model hasn\'t passed every gate, so it can\'t go live.')]);
        }
        $params->revise(['live_model_key' => $data['model']], $data['reason'], $request->user()->id);

        return $back->with('status', __(':m is live from the next forecast run.', ['m' => DemandEngine::LABELS[$data['model']]]));
    }

    public function storeEvent(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'target' => ['required', 'string', 'max:40'],
            'event_type' => ['required', Rule::in(DemandEvent::TYPES)],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'expected_multiplier' => ['nullable', 'numeric', 'min:0.1', 'max:10'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        [$kind, $value] = array_pad(explode(':', $data['target'], 2), 2, null);
        $asin = $kind === 'asin' && Product::where('asin', $value)->exists() ? $value : null;
        $family = $kind === 'family' && DB::table('product_groups')->where('id', (int) $value)->exists() ? (int) $value : null;
        if ($asin === null && $family === null) {
            return back()->withErrors(['target' => __('Choose a product or a family.')])->withInput();
        }
        DemandEvent::create([
            'asin' => $asin, 'family_group_id' => $family, 'event_type' => $data['event_type'], 'start_date' => $data['start_date'], 'end_date' => $data['end_date'],
            'expected_multiplier' => $data['expected_multiplier'] ?? null, 'note' => $data['note'] ?? null, 'source' => 'manual', 'created_by' => $request->user()->id,
        ]);

        return redirect()->route('tools.forecast-accuracy-lab.index', ['tab' => 'events'])->with('status', __('Event added. The next forecast run uses it.'));
    }

    public function destroyEvent(DemandEvent $event): RedirectResponse
    {
        abort_unless($event->source === 'manual', 403);
        $event->delete();

        return redirect()->route('tools.forecast-accuracy-lab.index', ['tab' => 'events'])->with('status', __('Event removed.'));
    }

    public function confirmEvent(Request $request, DemandEvent $event): RedirectResponse
    {
        abort_unless(in_array($event->source, DemandEvent::PLANNED_SOURCES, true), 403);
        $event->forceFill(['confirmed_at' => now(), 'confirmed_by' => $request->user()->id])->save();

        return redirect()->route('tools.forecast-accuracy-lab.index', ['tab' => 'events'])->with('status', __('Event confirmed.'));
    }

    public function exportSupply(string $format): Response
    {
        abort_unless(in_array($format, ['csv', 'xlsx'], true), 404);
        $export = $this->supply->build();
        abort_if($export === null, 404);
        $name = 'amazon-supply-'.now()->format('Y-m-d').'.'.$format;

        return $format === 'csv'
            ? response($this->supply->csv($export), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'"'])
            : response($this->supply->xlsx($export), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }
}
