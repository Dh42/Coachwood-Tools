<?php

namespace App\Incidents\Rules;

use App\Incidents\Context;
use App\Incidents\Signal;
use App\Models\ForecastRun;
use App\Models\PoForecastRun;
use App\Services\Ppm\PpmService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * PO shortfall (spec 11.1): over the last po_shortfall_weeks complete weeks,
 * Amazon's algorithmic POs are under po_shortfall_po_pct of the PO forecast
 * made before them, while shoppers bought at least po_shortfall_demand_pct
 * of the demand forecast made then. Amazon is selling but not reordering.
 * Money: the missing units × contribution (weighted) and × cost (gross).
 *
 * Weeks are Sunday to Saturday, ending at the last Saturday whose sales are
 * in (3 days' lag). Both forecasts are the live runs from before the window.
 */
final class PoShortfallRule implements Rule
{
    public function __construct(private readonly PpmService $ppm) {}

    public function key(): string
    {
        return 'po_shortfall';
    }

    public function label(): string
    {
        return 'PO shortfall';
    }

    public function version(): string
    {
        return 'po_shortfall@1';
    }

    public function needsCompleteSales(): bool
    {
        return true;
    }

    public function evaluate(Context $context): array
    {
        $p = $context->params;
        $end = $context->today->subDays(3);
        $end = $end->isSaturday() ? $end : $end->previous(CarbonImmutable::SATURDAY);
        $start = $end->subWeeks($p->po_shortfall_weeks)->addDay();
        $from = $start->toDateString();
        $to = $end->toDateString();

        $poRun = PoForecastRun::live()->where('run_at', '<', $start->startOfDay())->orderByDesc('run_at')->orderByDesc('id')->first();
        $demandRun = ForecastRun::where('is_live', true)->where('status', 'ok')->whereDate('origin_date', '<', $from)->orderByDesc('origin_date')->orderByDesc('id')->first();
        if ($poRun === null || $demandRun === null) {
            return [];
        }

        $poExpected = [];
        foreach (DB::table('po_forecast_results')->where('run_id', $poRun->id)->get(['asin', 'algorithmic_events_json']) as $r) {
            $poExpected[$r->asin] = (float) collect(json_decode((string) $r->algorithmic_events_json, true) ?: [])
                ->filter(fn ($e) => substr((string) $e['date'], 0, 10) >= $from && substr((string) $e['date'], 0, 10) <= $to)->sum('units');
        }
        $demandExpected = DB::table('forecast_result_weeks')->where('run_id', $demandRun->id)->where('week_start', '>=', $from)->where('week_start', '<=', $to)
            ->groupBy('asin')->selectRaw('asin, SUM(mean_units) AS units, COUNT(*) AS weeks')->get()->keyBy('asin');
        $sold = DB::table('amazon_asin_daily_facts')->whereBetween('fact_date', [$from, $to])->where('selling_program', 'RETAIL')
            ->where('distributor_view', 'MANUFACTURING')->whereNotNull('sales_observed_at')->groupBy('asin')->selectRaw('asin, SUM(ordered_units) AS units')->pluck('units', 'asin');
        $ordered = $this->ppm->getAlgorithmicPoUnitsByAsin($from, $to);

        $signals = [];
        foreach ($poExpected as $asin => $expected) {
            $demand = $demandExpected[$asin] ?? null;
            if ($expected <= 0 || $context->product($asin) === null || $demand === null || (int) $demand->weeks < $p->po_shortfall_weeks || (float) $demand->units <= 0) {
                continue;
            }
            $poActual = (int) ($ordered[$asin] ?? 0);
            $soldUnits = (float) ($sold[$asin] ?? 0);
            if ($poActual >= $expected * $p->po_shortfall_po_pct / 100 || $soldUnits < (float) $demand->units * $p->po_shortfall_demand_pct / 100) {
                continue;
            }
            $missing = round($expected - $poActual, 1);
            $signals[] = new Signal(
                type: $this->key(), key: 'po_shortfall:'.$asin.':'.$from, asin: $asin,
                summary: sprintf('Amazon ordered %s units in %d weeks against %s forecast (%d%%), while shoppers bought %d%% of the demand forecast.',
                    number_format($poActual), $p->po_shortfall_weeks, number_format($expected), (int) round($poActual / $expected * 100), (int) round($soldUnits / (float) $demand->units * 100)),
                evidence: [
                    'window' => [$from, $to], 'po_run_id' => $poRun->id, 'po_forecast_units' => $expected, 'po_units' => $poActual,
                    'demand_run_id' => $demandRun->id, 'demand_forecast_units' => round((float) $demand->units, 1), 'sold_units' => $soldUnits,
                    'missing_units' => $missing, 'contribution' => $context->contribution($asin),
                ],
                weightedExposure: $context->contributionOf($asin, $missing),
                grossAtRisk: $context->wholesaleValue($asin, $missing),
                urgency: 0.5, quality: $context->quality($asin), irreversibility: 0.5,
                sourceTable: 'amazon_po_lines',
            );
        }

        return $signals;
    }
}
