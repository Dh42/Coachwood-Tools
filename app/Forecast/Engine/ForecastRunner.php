<?php

namespace App\Forecast\Engine;

use App\Models\ForecastBacktest;
use App\Models\ForecastParams;
use App\Models\ForecastRun;
use App\Services\Marketplace\MarketplaceForecastService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * forecast:run (spec 9.1): every demand model, fitted on the weeks up to
 * the last complete one, forecasts the next horizon_weeks for every active
 * ASIN. One forecast_runs row per model; the live model's is marked live,
 * the rest are shadow runs.
 *
 * - Every active ASIN gets a result row. With under min_history_weeks of
 *   history it gets Marketplace Forecast's new-product ramp if one is set,
 *   else `insufficient_history` and no numbers.
 * - Ranges come from the latest backtest's residuals by family and horizon
 *   (the portfolio's where a family has too few). Amazon's P70, P80 and P90
 *   are stored beside them. With no backtest yet, there is no range.
 * - B.1: when the last week ending before the reporting lag isn't complete,
 *   every run is written as `source_incomplete` with no numbers.
 */
final class ForecastRunner
{
    public function __construct(
        private readonly HistoryLoader $loader,
        private readonly AmazonVintages $vintages,
        private readonly MarketplaceForecastService $marketplace,
    ) {}

    /** @return list<ForecastRun> */
    public function run(?CarbonImmutable $today = null, bool $force = false): array
    {
        $today ??= CarbonImmutable::today();
        $p = ForecastParams::current();
        $h = $this->loader->load($today->subDays(Backtester::LAG_DAYS), $p->horizon_weeks);
        $T = $h->lastWeek();
        $expectedEnd = $today->subDays(Backtester::LAG_DAYS);
        $expectedEnd = $expectedEnd->isSaturday() ? $expectedEnd : $expectedEnd->previous(CarbonImmutable::SATURDAY);
        $origin = $expectedEnd->toDateString();

        $existing = ForecastRun::whereDate('origin_date', $origin)->where('status', 'ok')->pluck('model_key')->all();
        if (! $force && count(array_intersect($existing, DemandEngine::MODELS)) === count(DemandEngine::MODELS)) {
            return [];
        }

        $backtest = ForecastBacktest::latestOk();
        $alpha = $backtest?->damped_alpha ?? ($p->dampedAlphas()[0] ?? 0.2);
        $settings = fn (string $m) => ['model' => $m, 'label' => DemandEngine::LABELS[$m], 'damped_alpha' => $m === 'damped' ? $alpha : null,
            'blend_base_model' => $m === 'blend' ? $p->blend_base_model : null, 'blend_amazon_weight' => $m === 'blend' ? $p->blend_amazon_weight : null];

        if ($T < 0 || $h->weekEnd($T) !== $origin || ! $h->complete[$T]) {
            $message = sprintf('Amazon sales for the week ending %s are not complete in the ledger, so no forecast was saved. Data Reliability lists the days.', $origin);

            return DB::transaction(fn () => array_map(fn ($m) => $this->replace($m, $origin, [
                'is_live' => $m === $p->live_model_key, 'params_id' => $p->id, 'backtest_id' => $backtest?->id, 'status' => 'source_incomplete',
                'message' => $message, 'model_settings_json' => $settings($m),
            ]), DemandEngine::MODELS));
        }

        $originSunday = $h->weekStart($T + 1);
        $amazon = $this->vintages->at($originSunday, $h->asins, $p->horizon_weeks);
        $engine = new DemandEngine($p);
        $results = $engine->forecast($h, $T, $p->horizon_weeks, DemandEngine::MODELS, $amazon, ['damped_alpha' => $alpha]);
        // The live model leaves out large events nobody has confirmed (decision 2026-11-30).
        if ($p->live_model_key !== 'flat90') {
            $results[$p->live_model_key] = $engine->forecast($h, $T, $p->horizon_weeks, [$p->live_model_key], $amazon, ['damped_alpha' => $alpha, 'live' => true, 'reuse' => true])[$p->live_model_key];
        }
        $ranges = $this->ranges($backtest);
        $sources = [
            'sales_to' => $origin,
            'sales_request_max' => DB::table('amazon_asin_daily_facts')->max('sales_request_id'),
            'amazon_generation' => $this->vintages->generationAt($originSunday),
            'demand_events' => DB::table('demand_events')->count(),
            'availability_check' => $h->availabilityCheck,
            'backtest_id' => $backtest?->id,
        ];

        $this->baseWeeks = array_map(fn ($r) => $r['weeks'], $results[$p->blend_base_model] ?? $results['e13']);

        return DB::transaction(function () use ($results, $h, $T, $p, $origin, $backtest, $settings, $sources, $amazon, $ranges) {
            $runs = [];
            foreach (DemandEngine::MODELS as $m) {
                $run = $this->replace($m, $origin, [
                    'is_live' => $m === $p->live_model_key, 'params_id' => $p->id, 'backtest_id' => $backtest?->id, 'status' => 'ok',
                    'asin_count' => count($results[$m]), 'source_versions_json' => $sources, 'model_settings_json' => $settings($m),
                ]);
                $this->writeResults($run, $m, $results[$m], $h, $T, $p, $amazon, $ranges);
                $runs[] = $run;
            }

            return $runs;
        });
    }

    private function replace(string $model, string $origin, array $values): ForecastRun
    {
        ForecastRun::where('model_key', $model)->whereDate('origin_date', $origin)->delete();

        return ForecastRun::create(['model_key' => $model, 'origin_date' => $origin, 'created_at' => now()] + $values);
    }

    /**
     * @param  array<string, array{status: string, weeks: array<int, ?float>, factors: array<int, array{0: float, 1: bool}>, history: int, usable: int, source: ?string}>  $byAsin
     * @param  array<string, array<string, array{mean: ?float, p70: ?float, p80: ?float, p90: ?float}>>  $amazon
     * @param  array<string, array<string, array<int, array{0: ?float, 1: ?float}>>>  $ranges
     */
    private function writeResults(ForecastRun $run, string $model, array $byAsin, History $h, int $T, ForecastParams $p, array $amazon, array $ranges): void
    {
        $asinRows = [];
        $weekRows = [];
        foreach ($byAsin as $asin => $r) {
            $status = $r['status'];
            $notes = [];
            $weeks = $r['weeks'];
            if ($status === 'insufficient_history' && ($ramp = $this->marketplace->activeRamp($asin)) !== null) {
                $status = 'ramp';
                $weeks = $this->rampWeeks($ramp, $h, $T, $p->horizon_weeks);
            }
            if ($model === 'amazon_mean' && $status !== 'insufficient_history' && array_filter($weeks, fn ($v) => $v !== null) === []) {
                $status = 'no_amazon_forecast';
                $weeks = [];
            }
            if ($model === 'blend' && in_array($status, ['ok', 'low_confidence'], true) && in_array(null, $weeks, true)) {
                // No Amazon forecast for some weeks: the blend's internal model alone there.
                $notes[] = 'Amazon has no forecast for some weeks; the '.$p->blend_base_model.' model alone is used there';
                $base = $this->baseWeeks[$asin] ?? [];
                foreach ($weeks as $k => $v) {
                    $weeks[$k] = $v ?? ($base[$k] ?? null);
                }
            }
            $family = $h->family[$asin];
            $asinRows[] = [
                'run_id' => $run->id, 'asin' => $asin, 'family_group_id' => $family, 'status' => $status,
                'history_weeks' => $r['history'], 'usable_weeks' => $r['usable'], 'availability_source' => $r['source'],
                'notes_json' => $notes === [] ? null : json_encode($notes),
            ];
            foreach ($weeks as $k => $mean) {
                if ($mean === null) {
                    continue;
                }
                $weekStart = $h->weekStart($T + $k);
                [$q10, $q90] = $this->range($ranges, $model, $family, $k);
                $a = $amazon[$asin][$weekStart] ?? null;
                $weekRows[] = [
                    'run_id' => $run->id, 'asin' => $asin, 'week_start' => $weekStart, 'mean_units' => round($mean, 2),
                    'low_units' => $q10 === null ? null : round($mean * $q10, 2), 'high_units' => $q90 === null ? null : round($mean * $q90, 2),
                    'event_factor' => isset($r['factors'][$k]) ? round($r['factors'][$k][0], 3) : null,
                    'event_unconfirmed' => (bool) ($r['factors'][$k][1] ?? false),
                    'amazon_mean' => $a['mean'] ?? null, 'amazon_p70' => $a['p70'] ?? null, 'amazon_p80' => $a['p80'] ?? null, 'amazon_p90' => $a['p90'] ?? null,
                ];
            }
        }
        foreach (array_chunk($asinRows, 500) as $chunk) {
            DB::table('forecast_result_asins')->insert($chunk);
        }
        foreach (array_chunk($weekRows, 500) as $chunk) {
            DB::table('forecast_result_weeks')->insert($chunk);
        }
    }

    /** @var array<string, array<int, ?float>> the blend's base model's weeks, where Amazon has none */
    private array $baseWeeks = [];

    /** @return array<int, float> */
    private function rampWeeks(object $ramp, History $h, int $T, int $horizon): array
    {
        $out = [];
        for ($k = 1; $k <= $horizon; $k++) {
            $sum = 0.0;
            $any = false;
            for ($d = 0; $d < 7; $d++) {
                $day = gmdate('Y-m-d', ($h->firstDayNum + 7 * ($T + $k) + $d) * 86400);
                $monthly = $this->marketplace->rampMonthlyUnits($ramp, substr($day, 0, 7));
                if ($monthly !== null) {
                    $sum += $monthly / (int) gmdate('t', strtotime($day.' UTC'));
                    $any = true;
                }
            }
            if ($any) {
                $out[$k] = $sum;
            }
        }

        return $out;
    }

    /** @return array<string, array<string, array<int, array{0: ?float, 1: ?float}>>> model => scope => horizon => [q10, q90] */
    private function ranges(?ForecastBacktest $backtest): array
    {
        if ($backtest === null) {
            return [];
        }
        $out = [];
        foreach (DB::table('forecast_backtest_scores')->where('backtest_id', $backtest->id)->where('scope', '!=', 'top80')
            ->get(['model_key', 'scope', 'horizon_weeks', 'q10_ratio', 'q90_ratio']) as $s) {
            if ($s->q10_ratio !== null && $s->q90_ratio !== null) {
                $out[$s->model_key][$s->scope][(int) $s->horizon_weeks] = [(float) $s->q10_ratio, (float) $s->q90_ratio];
            }
        }

        return $out;
    }

    /** The range for week $k: the smallest scored horizon that covers it, the family's else the portfolio's. @return array{0: ?float, 1: ?float} */
    private function range(array $ranges, string $model, ?int $family, int $k): array
    {
        $H = collect(Backtester::HORIZONS)->first(fn ($H) => $H >= $k) ?? max(Backtester::HORIZONS);

        return $ranges[$model]['family:'.$family][$H] ?? $ranges[$model]['portfolio'][$H] ?? [null, null];
    }
}
