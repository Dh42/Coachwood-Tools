<?php

namespace App\Forecast\Engine;

use App\Models\ForecastBacktest;
use App\Models\ForecastParams;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The backtest harness (spec 9.6).
 *
 * 1. An origin every Sunday once 52 weeks of history are behind it.
 * 2. At each origin every model is refitted on the weeks up to it only.
 *    Only planned events (Deal Funding, manual) count as known ahead.
 * 3. Totals over 4, 8, 13 and 17 weeks ahead are scored; 26 as a diagnostic.
 * 4. A horizon is scored only when every week of it is complete.
 * 5. Past versions of the data weren't saved, so the result is labelled a
 *    retrospective reconstruction.
 * 6. Amazon's forecast, and the blend, are scored only from Amazon's first
 *    stored generation, and against flat90 over the same ASINs and origins.
 *
 * WAPE = sum|F - A| / sum|A|, bias = sum(F - A) / sum|A|, under-forecast
 * error = sum max(A - F, 0) / sum|A|. By scope: the portfolio, the ASINs
 * making the top 80% of revenue, and each family. The 10th and 90th
 * percentiles of A / F give the forecast ranges by family and horizon.
 * The damped model's alpha is the one with the lowest WAPE.
 */
final class Backtester
{
    public const HORIZONS = [4, 8, 13, 17, 26];

    public const GATED_HORIZONS = [4, 8, 13, 17];

    public const LAG_DAYS = 3;

    public function __construct(
        private readonly HistoryLoader $loader,
        private readonly AmazonVintages $vintages,
        private readonly PoScorer $poScorer,
    ) {}

    public function run(?CarbonImmutable $today = null): ForecastBacktest
    {
        $today ??= CarbonImmutable::today();
        $started = hrtime(true);
        $p = ForecastParams::current();
        $backtest = ForecastBacktest::create(['params_id' => $p->id, 'status' => 'running', 'created_at' => now()]);

        try {
            $h = $this->loader->load($today->subDays(self::LAG_DAYS), 0);
            $result = $this->score($h, $p);
            $backtest->fill([
                'status' => 'ok', 'origin_from' => $result['from'], 'origin_to' => $result['to'], 'origin_count' => $result['origins'],
                'asin_count' => $result['asins'], 'damped_alpha' => $result['alpha'],
                'message' => $result['origins'] === 0 ? 'Not enough complete history for an origin with 52 weeks behind it.' : null,
                'context_json' => ['availability_check' => $h->availabilityCheck, 'major_families' => $this->majorFamilies($h, $p), 'top80' => count($this->top80($h))],
            ]);
            DB::transaction(function () use ($backtest, $result, $today) {
                $backtest->save();
                foreach (array_chunk(array_map(fn ($r) => $r + ['backtest_id' => $backtest->id], $result['scores']), 500) as $chunk) {
                    DB::table('forecast_backtest_scores')->insert($chunk);
                }
                foreach ($this->poScorer->score($today) as $row) {
                    DB::table('forecast_po_scores')->insert($row + ['backtest_id' => $backtest->id]);
                }
            });
        } catch (Throwable $e) {
            $backtest->fill(['status' => 'failed', 'message' => mb_substr($e->getMessage(), 0, 500)])->save();
            throw $e;
        } finally {
            $backtest->forceFill(['duration_ms' => (int) ((hrtime(true) - $started) / 1e6)])->save();
        }

        return $backtest->refresh();
    }

    /**
     * @return array{from: ?string, to: ?string, origins: int, asins: int, alpha: ?float, scores: list<array<string, mixed>>}
     */
    public function score(History $h, ForecastParams $p): array
    {
        $engine = new DemandEngine($p);
        $alphas = $p->dampedAlphas() ?: [0.2];
        $models = array_values(array_diff(DemandEngine::MODELS, ['damped']));
        $top80 = $this->top80($h);
        $last = $h->lastWeek();
        $firstOrigin = max(0, $p->backtest_min_history_weeks - 1);
        $firstAmazon = DB::table('amazon_forecast_vintages')->min('generation_date');

        // acc[model][H][scope] = [pairs, |F-A|, F-A, under, A, bench |F-A|, bench F-A, bench under]; ratios[model][H][scope] = list of A/F.
        $acc = [];
        $ratios = [];
        $origins = 0;
        $from = $to = null;
        $scored = [];
        for ($T = $firstOrigin; $T <= $last - min(self::HORIZONS); $T++) {
            if (! $h->complete[$T]) {
                continue;
            }
            $originDate = $h->weekStart($T + 1);
            $amazon = $firstAmazon !== null && $originDate >= substr((string) $firstAmazon, 0, 10)
                ? $this->vintages->at($originDate, $h->asins, max(self::HORIZONS)) : [];
            $maxH = max(self::HORIZONS);
            $fc = $engine->forecast($h, $T, $maxH, $models, $amazon, ['planned_only' => true, 'damped_alpha' => $alphas[0]]);
            foreach ($alphas as $alpha) {
                $fc['damped@'.$alpha] = $engine->forecast($h, $T, $maxH, ['damped'], [], ['planned_only' => true, 'damped_alpha' => $alpha, 'reuse' => true])['damped'];
            }

            $any = false;
            foreach ($fc['flat90'] as $asin => $flat) {
                if ($flat['status'] === 'insufficient_history') {
                    continue;
                }
                $scopes = ['portfolio'];
                if (isset($top80[$asin])) {
                    $scopes[] = 'top80';
                }
                if ($h->family[$asin] !== null) {
                    $scopes[] = 'family:'.$h->family[$asin];
                }
                foreach (self::HORIZONS as $H) {
                    $actual = $this->actual($h, $asin, $T, $H);
                    if ($actual === null) {
                        continue;
                    }
                    $bench = self::total($flat['weeks'], $H);
                    if ($bench === null) {
                        continue;
                    }
                    foreach ($fc as $model => $byAsin) {
                        $f = self::total($byAsin[$asin]['weeks'] ?? [], $H);
                        if ($f === null) {
                            continue;
                        }
                        $any = true;
                        $scored[$asin] = true;
                        foreach ($scopes as $scope) {
                            $a = &$acc[$model][$H][$scope];
                            $a ??= array_fill(0, 8, 0.0);
                            $a[0]++;
                            $a[1] += abs($f - $actual);
                            $a[2] += $f - $actual;
                            $a[3] += max($actual - $f, 0);
                            $a[4] += abs($actual);
                            $a[5] += abs($bench - $actual);
                            $a[6] += $bench - $actual;
                            $a[7] += max($actual - $bench, 0);
                            unset($a);
                            if ($scope !== 'top80' && $f > 0) {
                                $ratios[$model][$H][$scope][] = $actual / $f;
                            }
                        }
                    }
                }
            }
            if ($any) {
                $origins++;
                $from ??= $h->weekEnd($T);
                $to = $h->weekEnd($T);
            }
        }

        // The damped alpha with the lowest WAPE over the gated horizons.
        $alpha = null;
        $best = INF;
        foreach ($alphas as $candidate) {
            $w = self::meanWape($acc['damped@'.$candidate] ?? []);
            if ($w !== null && $w < $best) {
                [$best, $alpha] = [$w, $candidate];
            }
        }
        if ($alpha !== null) {
            $acc['damped'] = $acc['damped@'.$alpha];
            $ratios['damped'] = $ratios['damped@'.$alpha] ?? [];
        }

        $scores = [];
        foreach ($acc as $model => $byH) {
            if (str_contains($model, '@')) {
                continue;
            }
            foreach ($byH as $H => $byScope) {
                foreach ($byScope as $scope => $a) {
                    $q = $ratios[$model][$H][$scope] ?? [];
                    sort($q);
                    $scores[] = [
                        'model_key' => $model, 'horizon_weeks' => $H, 'scope' => $scope, 'pairs' => (int) $a[0], 'actual_units' => round($a[4], 2),
                        'wape' => self::ratio($a[1], $a[4]), 'bias' => self::ratio($a[2], $a[4]), 'under_error' => self::ratio($a[3], $a[4]),
                        'benchmark_wape' => self::ratio($a[5], $a[4]), 'benchmark_bias' => self::ratio($a[6], $a[4]), 'benchmark_under_error' => self::ratio($a[7], $a[4]),
                        'q10_ratio' => self::quantile($q, 0.1), 'q90_ratio' => self::quantile($q, 0.9),
                    ];
                }
            }
        }

        return ['from' => $from, 'to' => $to, 'origins' => $origins, 'asins' => count($scored), 'alpha' => $alpha, 'scores' => $scores];
    }

    /** Units actually ordered in the $H weeks after $T, or null when a week isn't complete yet. */
    private function actual(History $h, string $asin, int $T, int $H): ?float
    {
        if ($T + $H > $h->lastWeek()) {
            return null;
        }
        $sum = 0;
        for ($i = $T + 1; $i <= $T + $H; $i++) {
            $u = $h->units[$asin][$i] ?? null;
            if ($u === null) {
                return null;
            }
            $sum += $u;
        }

        return (float) $sum;
    }

    /** @param array<int, ?float> $weeks */
    private static function total(array $weeks, int $H): ?float
    {
        $sum = 0.0;
        for ($k = 1; $k <= $H; $k++) {
            if (! isset($weeks[$k])) {
                return null;
            }
            $sum += $weeks[$k];
        }

        return $sum;
    }

    /** @param array<int, array<string, list<float>>> $byH */
    private static function meanWape(array $byH): ?float
    {
        $w = [];
        foreach (self::GATED_HORIZONS as $H) {
            $a = $byH[$H]['portfolio'] ?? null;
            if ($a !== null && $a[4] > 0) {
                $w[] = $a[1] / $a[4];
            }
        }

        return $w === [] ? null : array_sum($w) / count($w);
    }

    private static function ratio(float $num, float $den): ?float
    {
        return $den > 0 ? round($num / $den, 6) : null;
    }

    /** @param list<float> $sorted */
    private static function quantile(array $sorted, float $q): ?float
    {
        $n = count($sorted);
        if ($n < 5) {
            return null;
        }
        $pos = $q * ($n - 1);
        $lo = (int) floor($pos);

        return round($sorted[$lo] + ($sorted[min($n - 1, $lo + 1)] - $sorted[$lo]) * ($pos - $lo), 4);
    }

    /** The ASINs making the top 80% of the last 52 weeks' revenue. @return array<string, true> */
    public function top80(History $h): array
    {
        $revenue = array_filter($h->revenue, fn ($r) => $r > 0);
        arsort($revenue);
        $total = array_sum($revenue);
        $out = [];
        $running = 0.0;
        foreach ($revenue as $asin => $r) {
            if ($total <= 0 || $running >= 0.8 * $total) {
                break;
            }
            $out[$asin] = true;
            $running += $r;
        }

        return $out;
    }

    /** Families with at least major_family_revenue_pct of revenue (the bias gate). @return list<int> */
    private function majorFamilies(History $h, ForecastParams $p): array
    {
        $total = array_sum($h->revenue);
        $byFamily = [];
        foreach ($h->revenue as $asin => $r) {
            if (($h->family[$asin] ?? null) !== null) {
                $byFamily[$h->family[$asin]] = ($byFamily[$h->family[$asin]] ?? 0) + $r;
            }
        }

        return $total <= 0 ? [] : array_values(array_keys(array_filter($byFamily, fn ($r) => $r / $total * 100 >= $p->major_family_revenue_pct)));
    }
}
