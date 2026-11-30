<?php

namespace App\Forecast\Engine;

use App\Services\PurchaseOrders\PoClassificationService;
use App\Services\PurchaseOrders\PoForecastService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The PO layer, scored separately (spec 9.6, 9.7). Every saved PO forecast
 * run, live or shadow, is checked against the algorithmic reorders Amazon
 * then placed (PO Classification, overrides respected), once the whole
 * horizon is past:
 * - unit WAPE: sum|predicted - actual units| / sum actual units, per ASIN
 * - PO count error: sum|predicted - actual reorder events| / sum actual events
 * - timing: the share of actual reorder events with a predicted one within 7 days
 *
 * Against a naive predictor that orders every week the 13-week average of
 * the reorders before the run. `<simulator>@paired` is a simulator over only
 * the run days the other one also ran, so the PO gate compares like with like.
 */
final class PoScorer
{
    public const HORIZONS = [4, 8, 13];

    /** PO lines are re-read for 14 days, so a later window could still change. */
    public const SETTLE_DAYS = 14;

    public function __construct(
        private readonly PoForecastService $forecast,
        private readonly PoClassificationService $classifier,
    ) {}

    /** @return list<array<string, mixed>> */
    public function score(CarbonImmutable $today): array
    {
        $params = DB::table('po_classification_params')->exists() ? $this->classifier->currentParams() : null;
        if ($params === null) {
            return [];
        }
        $actual = $this->forecast->getAlgorithmicEventsByAsin($params->id);
        $settled = $today->subDays(self::SETTLE_DAYS)->toDateString();

        // The latest run per simulator per day.
        $runs = DB::table('po_forecast_runs')->where('asin_count', '>', 0)->orderBy('run_at')->orderBy('id')->get(['id', 'run_at', 'simulator']);
        $byDay = [];
        foreach ($runs as $r) {
            $byDay[substr((string) $r->run_at, 0, 10)][$r->simulator ?? 'current'] = $r->id;
        }

        $acc = [];
        foreach ($byDay as $day => $sims) {
            $both = count($sims) > 1;
            foreach ($sims as $simulator => $runId) {
                $predicted = [];
                foreach (DB::table('po_forecast_results')->where('run_id', $runId)->get(['asin', 'algorithmic_events_json']) as $row) {
                    $events = is_string($row->algorithmic_events_json) ? json_decode($row->algorithmic_events_json, true) : $row->algorithmic_events_json;
                    $predicted[$row->asin] = is_array($events) ? $events : [];
                }
                foreach (self::HORIZONS as $H) {
                    $end = CarbonImmutable::parse($day)->addDays(7 * $H)->toDateString();
                    if ($end > $settled) {
                        continue;
                    }
                    $keys = [$simulator];
                    if ($both) {
                        $keys[] = $simulator.'@paired';
                    }
                    foreach ($predicted as $asin => $events) {
                        $this->add($acc, $keys, $H, $asin, $runId, self::within($events, $day, $end), self::within($actual[$asin] ?? [], $day, $end));
                    }
                    if ($simulator === 'current') {
                        foreach (array_keys($predicted) as $asin) {
                            $this->add($acc, ['naive'], $H, $asin, $runId, $this->naive($actual[$asin] ?? [], $day, $H), self::within($actual[$asin] ?? [], $day, $end));
                        }
                    }
                }
            }
        }

        $rows = [];
        foreach ($acc as $simulator => $byH) {
            foreach ($byH as $H => $a) {
                $rows[] = [
                    'simulator' => $simulator, 'horizon_weeks' => $H, 'runs' => count($a['runs']), 'asins' => count($a['asins']), 'actual_units' => round($a['units'], 2),
                    'unit_wape' => $a['units'] > 0 ? round($a['abs'] / $a['units'], 6) : null,
                    'count_error' => $a['events'] > 0 ? round($a['count_abs'] / $a['events'], 6) : null,
                    'timing_hit_share' => $a['events'] > 0 ? round($a['hits'] / $a['events'], 6) : null,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  list<string>  $keys
     * @param  list<array{date: string, units: float|int}>  $predicted
     * @param  list<array{date: string, units: float|int}>  $actual
     */
    private function add(array &$acc, array $keys, int $H, string $asin, int $runId, array $predicted, array $actual): void
    {
        $p = array_sum(array_column($predicted, 'units'));
        $a = array_sum(array_column($actual, 'units'));
        $hits = 0;
        foreach ($actual as $event) {
            foreach ($predicted as $guess) {
                if (abs(strtotime($guess['date'].' UTC') - strtotime($event['date'].' UTC')) <= 7 * 86400) {
                    $hits++;
                    break;
                }
            }
        }
        foreach ($keys as $key) {
            $x = &$acc[$key][$H];
            $x ??= ['runs' => [], 'asins' => [], 'units' => 0.0, 'abs' => 0.0, 'events' => 0, 'count_abs' => 0, 'hits' => 0];
            $x['units'] += $a;
            $x['abs'] += abs($p - $a);
            $x['events'] += count($actual);
            $x['count_abs'] += abs(count($predicted) - count($actual));
            $x['hits'] += $hits;
            $x['asins'][$asin] = true;
            $x['runs'][$runId] = true;
            unset($x);
        }
    }

    /**
     * Events after $from up to and including $to.
     *
     * @param  list<array{date: string, units: float|int}>  $events
     * @return list<array{date: string, units: float|int}>
     */
    private static function within(array $events, string $from, string $to): array
    {
        return array_values(array_filter($events, fn ($e) => $e['date'] > $from && $e['date'] <= $to));
    }

    /**
     * An order every week of the 13-week average before the run.
     *
     * @param  list<array{date: string, units: float|int}>  $actual
     * @return list<array{date: string, units: float}>
     */
    private function naive(array $actual, string $day, int $H): array
    {
        $since = CarbonImmutable::parse($day)->subWeeks(13)->toDateString();
        $weekly = array_sum(array_column(array_filter($actual, fn ($e) => $e['date'] > $since && $e['date'] <= $day), 'units')) / 13;
        if ($weekly <= 0) {
            return [];
        }
        $out = [];
        for ($k = 1; $k <= $H; $k++) {
            $out[] = ['date' => CarbonImmutable::parse($day)->addWeeks($k)->toDateString(), 'units' => $weekly];
        }

        return $out;
    }
}
