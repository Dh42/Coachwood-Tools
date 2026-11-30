<?php

namespace App\Forecast\Engine;

use App\Amazon\Ingestion\Coverage;
use App\Amazon\Ingestion\Source;
use App\Models\DemandEvent;
use App\Models\ForecastParams;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Loads History from this app's tables (spec 9.1):
 * - weekly net ordered units per ASIN from the daily facts, RETAIL in the
 *   MANUFACTURING view, Sunday to Saturday; a week with a day the ledger
 *   doesn't hold as usable is unknown, never zero
 * - availability per week: the price monitor's share of Amazon.ca checks
 *   that found an offer where it has enough checks, else Amazon's weekly
 *   out-of-stock rate (a 0-1 fraction, verified in the probe), with the
 *   source kept; where both exist they're compared, not assumed equal
 * - families (the catalog family dimension), demand events, revenue
 */
final class HistoryLoader
{
    /** Checks a week needs before the price monitor's availability is used. */
    public const MIN_MONITOR_CHECKS = 5;

    public function load(CarbonImmutable $lastDay, ?int $futureWeeks = null): History
    {
        $futureWeeks ??= ForecastParams::current()->horizon_weeks;
        $first = DB::table('amazon_asin_daily_facts')->where('selling_program', 'RETAIL')->where('distributor_view', 'MANUFACTURING')
            ->whereNotNull('sales_observed_at')->min('fact_date');
        $lastSat = $lastDay->isSaturday() ? $lastDay : $lastDay->previous(CarbonImmutable::SATURDAY);
        if ($first === null) {
            return new History(History::dayNum($lastSat->subDays(6)->toDateString()));
        }
        $firstDay = CarbonImmutable::parse(substr((string) $first, 0, 10));
        $firstSun = $firstDay->isSunday() ? $firstDay : $firstDay->previous(CarbonImmutable::SUNDAY);
        $h = new History(History::dayNum($firstSun->toDateString()));
        if ($firstSun->gt($lastSat)) {
            return $h;
        }

        $nWeeks = intdiv(History::dayNum($lastSat->toDateString()) - $h->firstDayNum + 1, 7);
        $nDays = 7 * $nWeeks;
        for ($i = 0; $i < $nWeeks; $i++) {
            $h->weeks[] = $h->weekStart($i);
        }

        // Usable days, from the ledger.
        $blocking = array_flip(array_keys(Coverage::blocking('sales_daily', Source::DAY, $firstSun, $lastSat)));
        $usable = [];
        $h->usablePrefix = [0];
        for ($d = 0; $d < $nDays; $d++) {
            $usable[$d] = ! isset($blocking[gmdate('Y-m-d', ($h->firstDayNum + $d) * 86400)]);
            $h->usablePrefix[$d + 1] = $h->usablePrefix[$d] + ($usable[$d] ? 1 : 0);
        }
        for ($i = 0; $i < $nWeeks; $i++) {
            $h->complete[$i] = $h->usablePrefix[7 * $i + 7] - $h->usablePrefix[7 * $i] === 7;
        }

        $h->asins = Product::active()->orderBy('asin')->pluck('asin')->filter()->unique()->values()->all();
        $wanted = array_flip($h->asins);

        // Daily units, summed into days and weeks.
        $daily = [];
        $revenueFrom = $nDays - 7 * 52;
        foreach (DB::table('amazon_asin_daily_facts')->whereBetween('fact_date', [$firstSun->toDateString(), $lastSat->toDateString()])
            ->where('selling_program', 'RETAIL')->where('distributor_view', 'MANUFACTURING')->whereNotNull('sales_observed_at')
            ->select(['asin', 'fact_date', 'ordered_units', 'ordered_revenue'])->cursor() as $r) {
            if (! isset($wanted[$r->asin])) {
                continue;
            }
            $d = History::dayNum((string) $r->fact_date) - $h->firstDayNum;
            if ($d < 0 || $d >= $nDays || ! $usable[$d]) {
                continue;
            }
            $daily[$r->asin][$d] = ($daily[$r->asin][$d] ?? 0) + (int) $r->ordered_units;
            if ($d >= $revenueFrom) {
                $h->revenue[$r->asin] = ($h->revenue[$r->asin] ?? 0) + (float) $r->ordered_revenue;
            }
        }
        foreach ($h->asins as $asin) {
            $prefix = [0];
            $weekly = array_fill(0, $nWeeks, 0);
            $byDay = $daily[$asin] ?? [];
            for ($d = 0; $d < $nDays; $d++) {
                $u = $byDay[$d] ?? 0;
                $prefix[$d + 1] = $prefix[$d] + $u;
                $weekly[intdiv($d, 7)] += $u;
            }
            $h->dailyPrefix[$asin] = $prefix;
            foreach ($weekly as $i => $u) {
                $h->units[$asin][$i] = $h->complete[$i] ? $u : null;
                if ($u > 0 && ! isset($h->firstSaleWeek[$asin])) {
                    $h->firstSaleWeek[$asin] = $i;
                }
            }
        }
        unset($daily);

        $this->availability($h, $firstSun, $lastSat, $wanted);
        $this->families($h);
        $this->events($h, $firstSun, $nWeeks + $futureWeeks + 1);

        return $h;
    }

    /** @param  array<string, int>  $wanted */
    private function availability(History $h, CarbonImmutable $from, CarbonImmutable $to, array $wanted): void
    {
        $roos = [];
        foreach (DB::table('amazon_asin_weekly_metrics')->whereBetween('week_start', [$from->toDateString(), $to->toDateString()])
            ->whereNotNull('traffic_observed_at')->whereNotNull('sourceable_roos_pct')
            ->groupBy('asin', 'week_start')->selectRaw('asin, week_start, AVG(sourceable_roos_pct) AS pct')->get() as $r) {
            if (isset($wanted[$r->asin])) {
                $roos[$r->asin][$h->weekOf((string) $r->week_start)] = max(0.0, min(1.0, 1 - (float) $r->pct / 100));
            }
        }

        $productAsin = DB::table('products')->whereIn('asin', array_keys($wanted))->pluck('asin', 'id');
        $monitor = [];
        foreach (DB::table('price_observations')->whereIn('product_id', $productAsin->keys())
            ->whereBetween('observed_at', [$from->toDateString().' 00:00:00', $to->toDateString().' 23:59:59'])
            ->whereIn('status', ['ok', 'no_offer', 'unavailable'])
            ->groupByRaw('product_id, DATE(observed_at)')
            ->selectRaw("product_id, DATE(observed_at) AS d, SUM(CASE WHEN status = 'ok' THEN 1 ELSE 0 END) AS ok, COUNT(*) AS n")->get() as $r) {
            $asin = $productAsin[$r->product_id] ?? null;
            if ($asin === null) {
                continue;
            }
            $i = $h->weekOf((string) $r->d);
            $monitor[$asin][$i][0] = ($monitor[$asin][$i][0] ?? 0) + (int) $r->ok;
            $monitor[$asin][$i][1] = ($monitor[$asin][$i][1] ?? 0) + (int) $r->n;
        }

        $pairs = [];
        foreach ($h->asins as $asin) {
            foreach (array_keys(($roos[$asin] ?? []) + ($monitor[$asin] ?? [])) as $i) {
                $m = $monitor[$asin][$i] ?? null;
                $fromMonitor = $m !== null && $m[1] >= self::MIN_MONITOR_CHECKS ? $m[0] / $m[1] : null;
                $fromRoos = $roos[$asin][$i] ?? null;
                if ($fromMonitor !== null && $fromRoos !== null) {
                    $pairs[] = [$fromMonitor, $fromRoos];
                }
                if ($fromMonitor !== null) {
                    $h->availability[$asin][$i] = [$fromMonitor, 'price_monitor'];
                } elseif ($fromRoos !== null) {
                    $h->availability[$asin][$i] = [$fromRoos, 'amazon_roos'];
                }
            }
        }
        $h->availabilityCheck = self::compare($pairs);
    }

    /** @param  list<array{0: float, 1: float}>  $pairs @return array{pairs: int, mean_abs_diff: ?float, correlation: ?float} */
    public static function compare(array $pairs): array
    {
        $n = count($pairs);
        if ($n === 0) {
            return ['pairs' => 0, 'mean_abs_diff' => null, 'correlation' => null];
        }
        $mx = array_sum(array_column($pairs, 0)) / $n;
        $my = array_sum(array_column($pairs, 1)) / $n;
        $sxy = $sxx = $syy = $abs = 0.0;
        foreach ($pairs as [$x, $y]) {
            $sxy += ($x - $mx) * ($y - $my);
            $sxx += ($x - $mx) ** 2;
            $syy += ($y - $my) ** 2;
            $abs += abs($x - $y);
        }

        return ['pairs' => $n, 'mean_abs_diff' => round($abs / $n, 4), 'correlation' => $sxx > 0 && $syy > 0 ? round($sxy / sqrt($sxx * $syy), 4) : null];
    }

    private function families(History $h): void
    {
        $dimension = DB::table('product_group_dimensions')->where('slug', config('catalog.family_dimension'))->value('id');
        $members = $dimension === null ? collect() : DB::table('product_group_members')
            ->join('product_groups', 'product_groups.id', '=', 'product_group_members.group_id')
            ->where('product_groups.dimension_id', $dimension)->orderBy('product_groups.id')
            ->get(['product_group_members.asin', 'product_groups.id', 'product_groups.name']);
        foreach ($members as $m) {
            $h->familyNames[(int) $m->id] = $m->name;
            $h->family[$m->asin] ??= (int) $m->id;
        }
        foreach ($h->asins as $asin) {
            $h->family[$asin] ??= null;
        }
    }

    private function events(History $h, CarbonImmutable $from, int $weeksAhead): void
    {
        $byFamily = [];
        foreach ($h->asins as $asin) {
            if ($h->family[$asin] !== null) {
                $byFamily[$h->family[$asin]][] = $asin;
            }
        }
        $active = array_flip($h->asins);
        foreach (DemandEvent::query()->where('end_date', '>=', $from->toDateString())->orderBy('id')->get() as $e) {
            $asins = $e->asin !== null ? (isset($active[$e->asin]) ? [$e->asin] : []) : ($byFamily[$e->family_group_id] ?? []);
            $event = [
                'id' => $e->id, 'type' => $e->event_type, 'depth' => $e->depth_pct, 'multiplier' => $e->expected_multiplier,
                'confirmed' => $e->confirmed_at !== null, 'planned' => in_array($e->source, DemandEvent::PLANNED_SOURCES, true),
            ];
            $last = min($h->weekOf($e->end_date->toDateString()), $weeksAhead);
            for ($i = max(0, $h->weekOf($e->start_date->toDateString())); $i <= $last; $i++) {
                foreach ($asins as $asin) {
                    $h->events[$asin][$i][] = $event;
                }
            }
        }
    }
}
