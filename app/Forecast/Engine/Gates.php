<?php

namespace App\Forecast\Engine;

use App\Models\ForecastBacktest;
use App\Models\ForecastParams;
use App\Models\ForecastRun;
use Illuminate\Support\Facades\DB;

/**
 * The gates a demand model must pass before an admin may switch it live
 * (spec 9.7, decision 2026-11-30). Every threshold is a forecast_params
 * column. Each gate compares the model with flat90 over the same ASINs and
 * origins (the backtest's benchmark columns). The PO layer is gated
 * separately (po()), and a better demand score never promotes it.
 */
final class Gates
{
    /**
     * @return array{applicable: bool, passes: bool, gates: list<array{key: string, label: string, rule: string, value: string, pass: ?bool}>}
     */
    public function demand(string $model, ?ForecastBacktest $backtest, ForecastParams $p): array
    {
        if ($model === 'flat90') {
            return ['applicable' => false, 'passes' => true, 'gates' => []];
        }
        $scores = $backtest === null ? collect() : DB::table('forecast_backtest_scores')->where('backtest_id', $backtest->id)->where('model_key', $model)->get()
            ->groupBy('scope')->map(fn ($rows) => $rows->keyBy('horizon_weeks'));
        $portfolio = $scores['portfolio'] ?? collect();
        $gated = collect(Backtester::GATED_HORIZONS)->map(fn ($H) => $portfolio[$H] ?? null);
        $haveAll = $gated->every(fn ($s) => $s !== null && $s->wape !== null && $s->benchmark_wape !== null);
        $pct = fn (?float $v) => $v === null ? '—' : number_format($v * 100, 1).'%';
        $gates = [];

        // Overall: mean WAPE over the four horizons.
        $mean = $haveAll ? $gated->avg(fn ($s) => (float) $s->wape) : null;
        $benchMean = $haveAll ? $gated->avg(fn ($s) => (float) $s->benchmark_wape) : null;
        $gain = $mean !== null && $benchMean > 0 ? 1 - $mean / $benchMean : null;
        $gates[] = ['key' => 'overall', 'label' => 'Overall', 'rule' => 'WAPE at least '.$p->gate_overall_pct.'% lower than flat90 across 4, 8, 13 and 17 weeks',
            'value' => $gain === null ? 'not scored yet' : $pct($gain).' lower', 'pass' => $gain === null ? null : $gain * 100 >= $p->gate_overall_pct];

        // Lead time: 17 weeks.
        $s17 = $portfolio[17] ?? null;
        $gain17 = $s17 && $s17->wape !== null && $s17->benchmark_wape > 0 ? 1 - $s17->wape / $s17->benchmark_wape : null;
        $underBetter = $s17 && $s17->under_error !== null && $s17->benchmark_under_error > 0
            && $s17->under_error <= $s17->benchmark_under_error * (1 - $p->gate_lead_time_pct / 100) && $s17->wape <= $s17->benchmark_wape;
        $gates[] = ['key' => 'lead_time', 'label' => 'Lead-time horizon', 'rule' => 'At 17 weeks, WAPE at least '.$p->gate_lead_time_pct.'% lower, or under-forecast error that much lower without worse WAPE',
            'value' => $gain17 === null ? 'not scored yet' : $pct($gain17).' lower'.($underBetter ? ', under-forecast clearly lower' : ''),
            'pass' => $gain17 === null ? null : ($gain17 * 100 >= $p->gate_lead_time_pct || $underBetter)];

        // No harm.
        $worst = $haveAll ? $gated->max(fn ($s) => $s->benchmark_wape > 0 ? $s->wape / $s->benchmark_wape - 1 : 0) : null;
        $gates[] = ['key' => 'no_harm', 'label' => 'No harm', 'rule' => 'No horizon more than '.$p->gate_no_harm_pct.'% worse than flat90',
            'value' => $worst === null ? 'not scored yet' : ($worst > 0 ? 'worst '.$pct($worst).' worse' : 'no horizon worse'), 'pass' => $worst === null ? null : $worst * 100 <= $p->gate_no_harm_pct];

        // Bias: portfolio at 13 and 17, each major family.
        $biases = collect([13, 17])->map(fn ($H) => $portfolio[$H]->bias ?? null);
        $portfolioOk = $biases->every(fn ($b) => $b !== null) ? $biases->every(fn ($b) => abs($b) * 100 <= $p->gate_bias_portfolio_pct) : null;
        $families = $backtest?->context_json['major_families'] ?? [];
        $familyFails = collect($families)->filter(function ($id) use ($scores, $p) {
            $f = $scores['family:'.$id] ?? collect();

            return collect([13, 17])->contains(fn ($H) => isset($f[$H]) && $f[$H]->bias !== null && abs($f[$H]->bias) * 100 > $p->gate_bias_family_pct);
        });
        $gates[] = ['key' => 'bias', 'label' => 'Bias', 'rule' => 'Portfolio bias within '.$p->gate_bias_portfolio_pct.'% at 13 and 17 weeks; each major family within '.$p->gate_bias_family_pct.'%',
            'value' => $portfolioOk === null ? 'not scored yet' : 'portfolio '.$biases->map($pct)->implode(' and ')
                .($families === [] ? '; no family is major' : '; '.$familyFails->count().' of '.count($families).' major families outside'),
            'pass' => $portfolioOk === null ? null : $portfolioOk && $familyFails->isEmpty()];

        // Big sellers.
        $top = $scores['top80'] ?? collect();
        $topScored = collect(Backtester::GATED_HORIZONS)->filter(fn ($H) => isset($top[$H]) && $top[$H]->benchmark_wape > 0);
        $topWorst = $topScored->isEmpty() ? null : $topScored->max(fn ($H) => $top[$H]->wape / $top[$H]->benchmark_wape - 1);
        $gates[] = ['key' => 'big_sellers', 'label' => 'Big sellers', 'rule' => 'On the ASINs making 80% of revenue, no horizon more than '.$p->gate_big_sellers_pct.'% worse',
            'value' => $topWorst === null ? 'not scored yet' : ($topWorst > 0 ? 'worst '.$pct($topWorst).' worse' : 'no horizon worse'), 'pass' => $topWorst === null ? null : $topWorst * 100 <= $p->gate_big_sellers_pct];

        // Stability: the last N weekly runs all clean.
        $runs = ForecastRun::where('model_key', $model)->orderByDesc('origin_date')->limit($p->gate_stability_runs)->get();
        $consecutive = $runs->count() === $p->gate_stability_runs && $runs->every(fn ($r) => $r->status === 'ok')
            && $runs->sliding(2)->every(fn ($pair) => (int) $pair->last()->origin_date->diffInDays($pair->first()->origin_date, true) === 7);
        $gates[] = ['key' => 'stability', 'label' => 'Stability', 'rule' => $p->gate_stability_runs.' consecutive weekly shadow runs with no data-quality or integrity failure',
            'value' => $runs->where('status', 'ok')->count().' of the last '.$runs->count().' run(s) clean', 'pass' => $consecutive];

        // Traceability.
        $latest = $runs->first();
        $traced = $latest !== null && $latest->params_id && $latest->origin_date && $latest->model_settings_json && $latest->source_versions_json;
        $gates[] = ['key' => 'traceability', 'label' => 'Traceability', 'rule' => 'Every result traces to model, training cutoff, parameters and source versions',
            'value' => $latest === null ? 'no run yet' : ($traced ? 'run #'.$latest->id.' traced' : 'run #'.$latest->id.' is missing a link'), 'pass' => $latest === null ? null : (bool) $traced];

        return ['applicable' => true, 'passes' => collect($gates)->every(fn ($g) => $g['pass'] === true), 'gates' => $gates];
    }

    /**
     * The PO gate: the corrected simulator's algorithmic unit error at least
     * gate_po_pct lower than the current one's, over the run days both ran.
     *
     * @return array{label: string, rule: string, value: string, pass: ?bool}
     */
    public function po(?ForecastBacktest $backtest, ForecastParams $p): array
    {
        $rows = $backtest === null ? collect() : DB::table('forecast_po_scores')->where('backtest_id', $backtest->id)->get()->groupBy('simulator');
        $corrected = ($rows['corrected@paired'] ?? collect())->keyBy('horizon_weeks');
        $current = ($rows['current@paired'] ?? collect())->keyBy('horizon_weeks');
        $pairs = $corrected->keys()->intersect($current->keys())->filter(fn ($H) => $corrected[$H]->unit_wape !== null && $current[$H]->unit_wape > 0);
        $gain = $pairs->isEmpty() ? null : 1 - $pairs->avg(fn ($H) => (float) $corrected[$H]->unit_wape) / $pairs->avg(fn ($H) => (float) $current[$H]->unit_wape);

        return ['label' => 'PO layer', 'rule' => 'Corrected simulator\'s algorithmic unit error at least '.$p->gate_po_pct.'% lower than the current one\'s, on the same run days',
            'value' => $gain === null ? 'not scored yet: needs shadow runs whose 4 weeks have passed' : number_format($gain * 100, 1).'% lower', 'pass' => $gain === null ? null : $gain * 100 >= $p->gate_po_pct];
    }
}
