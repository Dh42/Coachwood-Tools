<?php

namespace App\Forecast\Engine;

use App\Models\ForecastParams;

/**
 * Layer 1, consumer demand (spec 9.1): fits every model at one origin, using
 * only weeks up to it, and forecasts weekly net ordered units per ASIN.
 * Pure: reads History only, so the backtest can refit at every origin.
 *
 * Steps, as the spec numbers them:
 * 1. A week a demand event covers (any deal, coupon or planned event, or a
 *    price event at least event_depth_pct deep) is left out of the baseline.
 * 2. Stock-outs: a week with availability a at or above availability_min
 *    becomes y / max(a, floor). A week below it is imputed from the nearest
 *    weeks within 4 that are, scaled by family seasonality, and is low
 *    confidence. [A] A week with no availability figure is kept as sold:
 *    Amazon's out-of-stock rate only reaches back about 8 weeks, so imputing
 *    every such week would leave nothing to impute from. An ASIN where most
 *    recent weeks have none is marked low confidence.
 *    An ASIN with fewer than min_instock_weeks usable weeks is shrunk toward
 *    its family's typical level.
 * 3. The models, behind one key each (MODELS).
 * 4. Family seasonality: 12 monthly factors per family, shrunk toward 1
 *    (S = exp(lambda log S_raw)) and normalised to average 1. Never per ASIN.
 * 5. Known events: a future week with a planned event is multiplied by its
 *    factor: the event's own when given, else the family's measured past
 *    lift shrunk toward 1.
 * 7. The damped trend and the seasonal-naive level ratio are capped.
 *
 * Missing weeks are never counted as zero.
 */
final class DemandEngine
{
    public const MODELS = ['flat90', 'b13', 'e13', 'damped', 'seasonal_naive', 'amazon_mean', 'blend'];

    public const LABELS = [
        'flat90' => 'Trailing 90 days (current)',
        'b13' => 'Mean of 13 weeks',
        'e13' => 'Weighted 13 weeks',
        'damped' => 'Damped trend',
        'seasonal_naive' => 'Same weeks last year',
        'amazon_mean' => 'Amazon\'s forecast',
        'blend' => 'Blend with Amazon',
    ];

    private const IMPUTE_REACH = 4;

    private const LIFT_REACH = 8;

    /** @var array<string, array<int, float>> ASIN => week => cleaned units */
    private array $clean = [];

    /** @var array<string, array<int, float>> ASIN => week => cleaned and deseasonalised */
    private array $deseason = [];

    /** @var array<string, array{usable: int, imputed: int, unknown: int, recent: int, sources: array<string, int>}> */
    private array $stats = [];

    /** @var array<string, array<int, float>> family key => month => factor */
    private array $season = [];

    /** @var array<string, float> family key => median deseasonalised 13-week level */
    private array $familyLevel = [];

    /** @var array<string, float> family key => event lift */
    private array $lift = [];

    public function __construct(private readonly ForecastParams $p) {}

    /**
     * @param  list<string>  $models
     * @param  array<string, array<string, array{mean: ?float, p70: ?float, p80: ?float, p90: ?float}>>  $amazon  ASIN => week start => Amazon's forecast at this origin
     * @param  array{damped_alpha?: float, planned_only?: bool, live?: bool, reuse?: bool}  $opts  reuse: the same History and origin as the last call, so the cleaning isn't done again
     * @return array<string, array<string, array{status: string, weeks: array<int, ?float>, factors: array<int, array{0: float, 1: bool}>, history: int, usable: int, source: ?string}>> model => ASIN => result; weeks keyed 1..$horizon
     */
    public function forecast(History $h, int $T, int $horizon, array $models, array $amazon = [], array $opts = []): array
    {
        if (! ($opts['reuse'] ?? false)) {
            $this->prepare($h, $T);
        }
        $alpha = $opts['damped_alpha'] ?? ($this->p->dampedAlphas()[0] ?? 0.2);
        $out = [];
        foreach ($h->asins as $asin) {
            $first = $h->firstSaleWeek[$asin] ?? null;
            $history = $first === null || $first > $T ? 0 : $T - $first + 1;
            $st = $this->stats[$asin] ?? ['usable' => 0, 'imputed' => 0, 'unknown' => 0, 'recent' => 0, 'sources' => []];
            arsort($st['sources']);
            $base = ['history' => $history, 'usable' => $st['usable'], 'source' => self::sourceLabel($st['sources'])];
            if ($history < $this->p->min_history_weeks) {
                foreach ($models as $m) {
                    $out[$m][$asin] = $base + ['status' => 'insufficient_history', 'weeks' => [], 'factors' => []];
                }

                continue;
            }
            $lowConfidence = $st['recent'] > 0 && ($st['unknown'] > $st['recent'] / 2 || $st['imputed'] > $st['recent'] / 4);
            $factors = $this->eventFactors($h, $asin, $T, $horizon, $opts['planned_only'] ?? false, $opts['live'] ?? false);
            $weeks = $this->models($h, $asin, $T, $horizon, $models, $amazon[$asin] ?? [], $factors, $alpha);
            foreach ($models as $m) {
                $out[$m][$asin] = $base + ['status' => $lowConfidence ? 'low_confidence' : 'ok', 'weeks' => $weeks[$m], 'factors' => $factors];
            }
        }

        return $out;
    }

    /** @param  array<string, int>  $sources */
    private static function sourceLabel(array $sources): ?string
    {
        return match (count($sources)) {
            0 => 'none',
            1 => array_key_first($sources),
            default => 'mixed',
        };
    }

    /**
     * @param  list<string>  $models
     * @param  array<string, array{mean: ?float}>  $amazon
     * @param  array<int, array{0: float, 1: bool}>  $factors
     * @return array<string, array<int, ?float>>
     */
    private function models(History $h, string $asin, int $T, int $horizon, array $models, array $amazon, array $factors, float $alpha): array
    {
        $d = $this->deseason[$asin] ?? [];
        $fam = $this->familyKey($h, $asin);
        $recent = self::lastValues($d, $T, 13, 26);
        $shrink = function (?float $own) use ($asin, $fam): ?float {
            $w = min(1.0, $this->stats[$asin]['usable'] / max(1, $this->p->min_instock_weeks));
            $f = $this->familyLevel[$fam] ?? $this->familyLevel['*'] ?? null;

            return $own === null || $w >= 1.0 || $f === null ? $own : $w * $own + (1 - $w) * $f;
        };
        $b13 = $recent === [] ? null : $shrink(array_sum($recent) / count($recent));
        $e13 = null;
        if ($recent !== []) {
            $num = $den = 0.0;
            foreach ($recent as $k => $v) {
                $w = $this->p->e13_decay ** $k;
                $num += $w * $v;
                $den += $w;
            }
            $e13 = $shrink($num / $den);
        }
        [$dampedLevel, $trend] = $this->damped($d, $T, $alpha);
        $dampedLevel = $shrink($dampedLevel);

        $season = fn (int $i) => $this->season[$fam][$h->month($i)] ?? $this->season['*'][$h->month($i)] ?? 1.0;
        $out = array_fill_keys($models, []);
        [$flatUnits, $flatDays] = $h->trailingDays($asin, $T, 90);
        $flat = $flatDays > 0 ? $flatUnits / $flatDays * 7 : null;
        $naiveRatio = $this->naiveRatio($asin, $T);
        $phiSum = 0.0;
        for ($k = 1; $k <= $horizon; $k++) {
            $i = $T + $k;
            $s = $season($i);
            $event = $factors[$k][0] ?? 1.0;
            $phiSum += $this->p->damped_phi ** $k;
            $values = [
                'flat90' => $flat,
                'b13' => $b13 === null ? null : $b13 * $s * $event,
                'e13' => $e13 === null ? null : $e13 * $s * $event,
                'damped' => $dampedLevel === null ? null : $dampedLevel * $this->cap($dampedLevel > 0 ? 1 + $phiSum * $trend / $dampedLevel : 1.0) * $s * $event,
                'amazon_mean' => isset($amazon[$h->weekStart($i)]['mean']) ? (float) $amazon[$h->weekStart($i)]['mean'] : null,
            ];
            $lastYear = $this->clean[$asin][$i - 52] ?? self::neighbourMean($this->clean[$asin] ?? [], $i - 52, $T);
            $values['seasonal_naive'] = $lastYear !== null && ($h->firstSaleWeek[$asin] ?? PHP_INT_MAX) <= $i - 52
                ? $lastYear * $naiveRatio * $event
                : $values['b13'];
            $base = $values[$this->p->blend_base_model] ?? $values['e13'];
            $values['blend'] = $values['amazon_mean'] === null || $base === null ? null
                : (1 - $this->p->blend_amazon_weight) * $base + $this->p->blend_amazon_weight * $values['amazon_mean'];
            foreach ($models as $m) {
                $out[$m][$k] = $values[$m] === null ? null : max(0.0, $values[$m]);
            }
        }

        return $out;
    }

    /** Damped-trend exponential smoothing over the weeks with a value. @param array<int, float> $d @return array{0: ?float, 1: float} level, trend */
    private function damped(array $d, int $T, float $alpha): array
    {
        $level = null;
        $trend = 0.0;
        $phi = $this->p->damped_phi;
        $beta = $this->p->damped_beta;
        foreach ($d as $i => $x) {
            if ($i > $T) {
                break;
            }
            if ($level === null) {
                $level = $x;

                continue;
            }
            $prev = $level;
            $level = $alpha * $x + (1 - $alpha) * ($level + $phi * $trend);
            $trend = $beta * ($level - $prev) + (1 - $beta) * $phi * $trend;
        }

        return [$level, $trend];
    }

    private function cap(float $multiplier): float
    {
        return max($this->p->trend_cap_low, min($this->p->trend_cap_high, $multiplier));
    }

    /** Recent level against the same weeks a year earlier, capped (step 7). */
    private function naiveRatio(string $asin, int $T): float
    {
        $c = $this->clean[$asin] ?? [];
        $now = $then = [];
        for ($i = $T - 12; $i <= $T; $i++) {
            if (isset($c[$i])) {
                $now[] = $c[$i];
            }
            if (isset($c[$i - 52])) {
                $then[] = $c[$i - 52];
            }
        }
        if ($now === [] || $then === [] || array_sum($then) <= 0) {
            return 1.0;
        }

        return $this->cap((array_sum($now) / count($now)) / (array_sum($then) / count($then)));
    }

    /** @param array<int, float> $c */
    private static function neighbourMean(array $c, int $i, int $T): ?float
    {
        $v = array_values(array_filter([$c[$i - 1] ?? null, $i + 1 <= $T ? ($c[$i + 1] ?? null) : null], fn ($x) => $x !== null));

        return $v === [] ? null : array_sum($v) / count($v);
    }

    /** The last $n values at or before $T, newest first, looking back $reach weeks. @param array<int, float> $d @return list<float> */
    private static function lastValues(array $d, int $T, int $n, int $reach): array
    {
        $out = [];
        for ($i = $T; $i > $T - $reach && count($out) < $n; $i--) {
            if (isset($d[$i])) {
                $out[] = $d[$i];
            }
        }

        return $out;
    }

    /**
     * Step 5: the factor for each future week, and whether it comes from a
     * large event nobody has confirmed. A live run leaves such an event out
     * (decision 2026-11-30). @return array<int, array{0: float, 1: bool}>
     */
    private function eventFactors(History $h, string $asin, int $T, int $horizon, bool $plannedOnly, bool $live): array
    {
        $out = [];
        $fam = $this->familyKey($h, $asin);
        for ($k = 1; $k <= $horizon; $k++) {
            $factor = 1.0;
            $unconfirmed = false;
            foreach ($h->events[$asin][$T + $k] ?? [] as $e) {
                if (($plannedOnly && ! $e['planned']) || ! $this->counts($e)) {
                    continue;
                }
                $f = $e['multiplier'] ?? $this->lift[$fam] ?? $this->lift['*'] ?? 1.0;
                if ($f >= $this->p->large_event_factor && ! $e['confirmed']) {
                    $unconfirmed = true;
                    if ($live) {
                        continue;
                    }
                }
                $factor = max($factor, $f);
            }
            if ($factor !== 1.0 || $unconfirmed) {
                $out[$k] = [$factor, $unconfirmed];
            }
        }

        return $out;
    }

    /** @param array{type: string, depth: ?float} $e */
    private function counts(array $e): bool
    {
        return $e['type'] !== 'price_event' || ($e['depth'] ?? 0) >= $this->p->event_depth_pct;
    }

    private function familyKey(History $h, string $asin): string
    {
        return $h->family[$asin] === null ? '*' : (string) $h->family[$asin];
    }

    /** Steps 1, 2 and 4 at origin $T. */
    private function prepare(History $h, int $T): void
    {
        $this->clean = $this->deseason = $this->stats = $this->season = $this->familyLevel = $this->lift = [];
        $amin = $this->p->availability_min;
        $floor = $this->p->availability_floor;
        $toImpute = [];
        $eventWeeks = [];
        foreach ($h->asins as $asin) {
            $first = $h->firstSaleWeek[$asin] ?? null;
            $st = ['usable' => 0, 'imputed' => 0, 'unknown' => 0, 'recent' => 0, 'sources' => []];
            if ($first !== null) {
                for ($i = $first; $i <= $T; $i++) {
                    $y = $h->units[$asin][$i] ?? null;
                    if ($y === null) {
                        continue;
                    }
                    $recent = $i > $T - 26;
                    $st['recent'] += $recent ? 1 : 0;
                    if ($this->excluded($h, $asin, $i)) {
                        $eventWeeks[$asin][$i] = $y;

                        continue;
                    }
                    $a = $h->availability[$asin][$i] ?? null;
                    if ($a === null) {
                        $this->clean[$asin][$i] = (float) max(0, $y);
                        $st['usable']++;
                        $st['unknown'] += $recent ? 1 : 0;
                    } elseif ($a[0] >= $amin) {
                        $this->clean[$asin][$i] = max(0, $y) / max($a[0], $floor);
                        $st['usable']++;
                        $st['sources'][$a[1]] = ($st['sources'][$a[1]] ?? 0) + 1;
                    } else {
                        $toImpute[$asin][$i] = $y;
                        $st['imputed'] += $recent ? 1 : 0;
                        $st['sources'][$a[1]] = ($st['sources'][$a[1]] ?? 0) + 1;
                    }
                }
            }
            $this->stats[$asin] = $st;
        }

        $this->seasonality($h, $T);
        $season = fn (string $asin, int $i) => $this->season[$this->familyKey($h, $asin)][$h->month($i)] ?? $this->season['*'][$h->month($i)] ?? 1.0;

        // Step 2: weeks short of stock, from the nearest usable weeks.
        $imputed = [];
        foreach ($toImpute as $asin => $weeks) {
            foreach ($weeks as $i => $y) {
                $near = [];
                for ($j = max(0, $i - self::IMPUTE_REACH); $j <= min($T, $i + self::IMPUTE_REACH); $j++) {
                    if ($j !== $i && isset($this->clean[$asin][$j]) && ! isset($toImpute[$asin][$j])) {
                        $near[] = $this->clean[$asin][$j] / $season($asin, $j);
                    }
                }
                $imputed[$asin][$i] = $near === [] ? (float) max(0, $y) : array_sum($near) / count($near) * $season($asin, $i);
            }
        }
        foreach ($imputed as $asin => $weeks) {
            foreach ($weeks as $i => $v) {
                $this->clean[$asin][$i] = $v;
            }
            ksort($this->clean[$asin]);
        }
        foreach ($this->clean as $asin => $weeks) {
            foreach ($weeks as $i => $v) {
                $this->deseason[$asin][$i] = $v / $season($asin, $i);
            }
        }

        // Typical level per family, for ASINs with few usable weeks.
        $levels = [];
        foreach ($h->asins as $asin) {
            if ($this->stats[$asin]['usable'] >= $this->p->min_instock_weeks) {
                $recent = self::lastValues($this->deseason[$asin] ?? [], $T, 13, 26);
                if ($recent !== []) {
                    $levels[$this->familyKey($h, $asin)][] = $levels['*'][] = array_sum($recent) / count($recent);
                }
            }
        }
        foreach ($levels as $key => $values) {
            sort($values);
            $this->familyLevel[$key] = $values[intdiv(count($values), 2)];
        }

        // Step 5: each family's measured lift in past event weeks, shrunk toward 1.
        $logs = [];
        foreach ($eventWeeks as $asin => $weeks) {
            foreach ($weeks as $i => $y) {
                $near = [];
                for ($j = max(0, $i - self::LIFT_REACH); $j <= min($T, $i + self::LIFT_REACH); $j++) {
                    if (isset($this->clean[$asin][$j])) {
                        $near[] = $this->clean[$asin][$j];
                    }
                }
                $base = $near === [] ? 0 : array_sum($near) / count($near);
                if ($base > 0 && $y > 0) {
                    $logs[$this->familyKey($h, $asin)][] = $logs['*'][] = log($y / $base);
                }
            }
        }
        foreach ($logs as $key => $values) {
            if (count($values) >= 3) {
                $this->lift[$key] = exp($this->p->seasonal_shrink * array_sum($values) / count($values));
            }
        }
    }

    private function excluded(History $h, string $asin, int $i): bool
    {
        foreach ($h->events[$asin][$i] ?? [] as $e) {
            if ($this->counts($e)) {
                return true;
            }
        }

        return false;
    }

    /** Step 4, from usable weeks up to $T: per family, and '*' over every ASIN. */
    private function seasonality(History $h, int $T): void
    {
        $logs = [];
        foreach ($h->asins as $asin) {
            $c = array_filter($this->clean[$asin] ?? [], fn ($i) => $i <= $T, ARRAY_FILTER_USE_KEY);
            if (count($c) < 26) {
                continue;
            }
            $mean = array_sum($c) / count($c);
            if ($mean <= 0) {
                continue;
            }
            $byMonth = [];
            foreach ($c as $i => $v) {
                $byMonth[$h->month($i)][] = $v;
            }
            foreach ($byMonth as $m => $values) {
                $monthMean = array_sum($values) / count($values);
                if ($monthMean > 0) {
                    $logs[$this->familyKey($h, $asin)][$m][] = $logs['*'][$m][] = log($monthMean / $mean);
                }
            }
        }
        foreach ($logs as $key => $months) {
            $factors = [];
            for ($m = 1; $m <= 12; $m++) {
                $raw = isset($months[$m]) ? array_sum($months[$m]) / count($months[$m]) : 0.0;
                $factors[$m] = exp($this->p->seasonal_shrink * $raw);
            }
            $avg = array_sum($factors) / 12;
            $this->season[$key] = array_map(fn ($f) => $f / $avg, $factors);
        }
    }
}
