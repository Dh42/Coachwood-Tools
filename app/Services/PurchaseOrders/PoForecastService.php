<?php

namespace App\Services\PurchaseOrders;

use App\Forecast\ForecastInputs;
use App\Models\ForecastParams;
use App\Models\ForecastRun;
use App\Models\PoBulkBuyScenario;
use App\Models\PoCoverageTarget;
use App\Models\PoForecastParams;
use App\Models\PoForecastRun;
use App\Models\PoHolidayCalendar;
use App\Models\PoVelocityModifier;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Demand/PO forecast engine — predicts WHEN and roughly how many units
 * Amazon's algorithmic replenishment will next order per ASIN, over a
 * horizon (default 90 days), built on top of the classified PO history.
 * Bulk buys are NOT forecast statistically — they're negotiated/
 * discretionary events, entered manually via PoBulkBuyScenario and
 * layered on top additively. Ported line-for-line from the old app's
 * PoForecastService (itself from the legacy vc_po_forecast_lib.php); every
 * threshold and the weekly-not-daily trigger cadence below are load-bearing
 * business rules already verified against real production data.
 *
 * Changed in the port (Phase 3, batch 4):
 * - Sales and inventory come from this app's daily facts (ForecastInputs),
 *   not fresh SP-API report pulls.
 * - B.1: a run with sales days missing from the velocity window, or with no
 *   inventory at all, is refused (PoForecastBlocked) and writes nothing.
 * - B.1: every active product gets a result row, even with no sales and no
 *   algorithmic history ('no sales velocity').
 * - compute() works everything out and writes nothing; run() saves it.
 * - Two simulators: `current` (the old app's, unchanged) and `corrected`
 *   (spec 9.3 changes 1, 2, 3 and 9), which runs in shadow until Lesley
 *   switches `po_forecast_params.simulator` (decision 2026-11-29).
 *
 * The coverage target is inferred from classified-PO cadence/size rather
 * than from 2 years of daily inventory history.
 */
class PoForecastService
{
    public const SIMULATORS = ['current', 'corrected'];

    public function __construct(
        private ForecastInputs $inputs,
        private PoClassificationService $classifier,
    ) {}

    public function currentParams(): PoForecastParams
    {
        $params = PoForecastParams::query()
            ->where('effective_from', '<=', now())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        if (! $params) {
            throw new RuntimeException('No forecast parameters found — insert an initial row into po_forecast_params first.');
        }

        return $params;
    }

    /**
     * The current simulator's velocity, as the old app worked it out: the
     * window runs from $windowDays ago to yesterday and the total is divided
     * by the full window, unreported days included.
     *
     * @return array<string, float> weekly units per ASIN
     */
    public function fetchWeeklyVelocity(int $windowDays, CarbonImmutable $today): array
    {
        $units = $this->inputs->orderedUnits($today->subDays($windowDays), $today->subDay());

        return array_map(fn (int $total) => $total / $windowDays * 7, $units);
    }

    /**
     * Spec 9.3 change 9 (corrected simulator): the window ends where the
     * reporting lag starts (the last day is today − lag − 1, as the current
     * window's last day is today − 1) and the total is divided by the days
     * actually in it.
     *
     * @return array<string, float> weekly units per ASIN
     */
    public function fetchCorrectedWeeklyVelocity(int $windowDays, int $lagDays, CarbonImmutable $today): array
    {
        $days = max(1, $windowDays - $lagDays);
        $units = $this->inputs->orderedUnits($today->subDays($windowDays), $today->subDays($lagDays + 1));

        return array_map(fn (int $total) => $total / $days * 7, $units);
    }

    /**
     * The freshest sellable on-hand units per ASIN in the week ending three
     * days ago (Amazon's reporting lag), as the old app took the freshest
     * row of a 7-day inventory report.
     *
     * @return array<string, array{units: int, asOf: string}>
     */
    public function fetchCurrentInventory(CarbonImmutable $today): array
    {
        return $this->inputs->inventory($today->subDays(10), $today->subDays(3));
    }

    /**
     * Per-ASIN algorithmic reorder events: one row per DISTINCT order date,
     * same-day PO lines summed together first — Amazon splits one logical
     * reorder across destination FCs into several same-day POs, and
     * naively averaging per-line without this grouping distorts cadence by
     * 4-5x.
     *
     * Respects PoOverride, not just the computed line_classification — a
     * PO overridden to bulk_buy/born_to_run/manual_order is excluded here
     * even if the deterministic rule computed it as algorithmic.
     *
     * @return array<string, array<int, array{date: string, units: float}>>
     */
    public function getAlgorithmicEventsByAsin(int $classificationParamVersionId): array
    {
        $latestOverride = $this->classifier->latestOverridesQuery();

        $rows = DB::table('amazon_po_lines_latest as l')
            ->join('po_line_classification as lc', function ($j) use ($classificationParamVersionId) {
                $j->on('lc.po_number', '=', 'l.po_number')
                    ->on('lc.asin', '=', 'l.asin')
                    ->where('lc.parameter_version_id', $classificationParamVersionId);
            })
            ->leftJoinSub($latestOverride, 'ov', 'ov.po_number', '=', 'l.po_number')
            ->selectRaw('l.asin as asin, l.order_date as order_date, SUM(l.requested_quantity) as day_units')
            ->whereRaw("COALESCE(ov.override_type, lc.line_classification) = 'algorithmic'")
            ->groupBy('l.asin', 'l.order_date')
            ->orderBy('l.asin')
            ->orderBy('l.order_date')
            ->get();

        $byAsin = [];
        foreach ($rows as $r) {
            $byAsin[$r->asin][] = ['date' => substr((string) $r->order_date, 0, 10), 'units' => (float) $r->day_units];
        }

        return $byAsin;
    }

    /**
     * coverage_weeks = avg_units_per_reorder_event / weekly_velocity —
     * "how many weeks of sales does one typical top-up order represent."
     * Sanity-clamped to [0.25, 12] weeks and requires $minEvents reorder
     * events; outside that band the inference is unreliable and
     * inferred_weeks is null, so the engine falls back to the global default.
     *
     * Pure: returns the inference; saveCoverageTargetInference() stores it.
     *
     * @param  array<string, array<int, array{date: string, units: float}>>  $algoEventsByAsin
     * @param  array<string, float>  $weeklyVelocityByAsin
     * @return array<string, array{inferred_weeks: ?float, inferred_from_events: int}>
     */
    public function inferCoverageTargets(array $algoEventsByAsin, array $weeklyVelocityByAsin, int $minEvents): array
    {
        $out = [];
        foreach ($algoEventsByAsin as $asin => $events) {
            $eventCount = count($events);
            $velocity = $weeklyVelocityByAsin[$asin] ?? 0.0;

            $inferredWeeks = null;
            if ($eventCount >= $minEvents && $velocity > 0) {
                $avgUnitsPerEvent = array_sum(array_column($events, 'units')) / $eventCount;
                $weeks = $avgUnitsPerEvent / $velocity;
                if ($weeks >= 0.25 && $weeks <= 12) {
                    $inferredWeeks = round($weeks, 2);
                }
            }

            $out[(string) $asin] = ['inferred_weeks' => $inferredWeeks, 'inferred_from_events' => $eventCount];
        }

        return $out;
    }

    /** @param  array<string, array{inferred_weeks: ?float, inferred_from_events: int}>  $inference */
    public function saveCoverageTargetInference(array $inference): int
    {
        $now = now();
        foreach ($inference as $asin => $values) {
            PoCoverageTarget::updateOrCreate(['asin' => $asin], $values + ['computed_at' => $now]);
        }

        return count($inference);
    }

    /**
     * override > inferred > default. The inference from this computation
     * wins over the stored one; an ASIN with no algorithmic events keeps its
     * stored inference, as the old app (which saved, then read back) did.
     *
     * @param  ?array{inferred_weeks: ?float, inferred_from_events: int}  $inferred
     * @return array{weeks: float, source: string}
     */
    public function resolveCoverageTarget(?PoCoverageTarget $target, ?array $inferred, float $default): array
    {
        if ($target?->override_weeks !== null) {
            return ['weeks' => (float) $target->override_weeks, 'source' => 'override'];
        }

        $inferredWeeks = $inferred !== null ? $inferred['inferred_weeks'] : $target?->inferred_weeks;
        if ($inferredWeeks !== null) {
            return ['weeks' => (float) $inferredWeeks, 'source' => 'inferred'];
        }

        return ['weeks' => $default, 'source' => 'default'];
    }

    /** @return array{days: int, source: string} the overstock-suppression threshold for one ASIN — per-ASIN override if set, else the global default. */
    public function resolveOverstockThreshold(?PoCoverageTarget $target, int $default): array
    {
        if ($target && $target->overstock_override_days !== null) {
            return ['days' => (int) $target->overstock_override_days, 'source' => 'override'];
        }

        return ['days' => $default, 'source' => 'default'];
    }

    /** Active modifiers for one ASIN, oldest-created first — so effectiveVelocity()'s "last match wins" picks the most recently created one when two overlap. */
    public function getActiveVelocityModifiers(string $asin): Collection
    {
        return PoVelocityModifier::where('asin', $asin)->where('is_active', true)
            ->orderBy('created_at')->orderBy('id')->get();
    }

    /** @param  Collection<int, PoVelocityModifier>  $modifiers  ordered oldest-created-first; the last one covering $date wins on overlap. */
    public function effectiveVelocity(float $baseWeeklyVelocity, Collection $modifiers, string $date): float
    {
        $applied = null;
        foreach ($modifiers as $modifier) {
            $from = $modifier->effective_from->format('Y-m-d');
            $to = $modifier->effective_to?->format('Y-m-d');
            if ($date >= $from && ($to === null || $date <= $to)) {
                $applied = $modifier;
            }
        }

        if ($applied === null) {
            return $baseWeeklyVelocity;
        }

        return $baseWeeklyVelocity * (1 + ((float) $applied->adjustment_pct / 100));
    }

    /**
     * The current simulator, unchanged from the old app. Simulates forward
     * $horizonDays day-by-day for one ASIN: depletes inventory at the
     * (velocity-modifier-adjusted) weekly rate, credits bulk-buy units on
     * their exact date, but only EVALUATES whether to trigger a predicted
     * reorder on the actual replenishment weekday (holiday-aware) — never
     * continuously every day. Evaluating daily produced ~365 nonsensical
     * daily micro-reorders per ASIN instead of the real ~weekly cadence.
     *
     * Overstock suppression: if the STARTING coverage already exceeds
     * $overstockSuppressionDays, no reorders are predicted at all,
     * regardless of the math — a deliberately blunt override.
     *
     * @param  array<int, array{date: string, units: int}>  $bulkBuyEvents
     * @param  array<string, mixed>  $holidays
     * @param  Collection<int, PoVelocityModifier>  $velocityModifiers
     * @return array<int, array{date: string, units: int}>
     */
    public function simulateAlgorithmicForecast(
        float $currentInventory,
        float $weeklyVelocity,
        float $coverageTargetWeeks,
        array $bulkBuyEvents,
        CarbonInterface $today,
        int $horizonDays,
        int $overstockSuppressionDays,
        string $replenishmentWeekday,
        array $holidays,
        Collection $velocityModifiers,
    ): array {
        if ($weeklyVelocity <= 0) {
            return [];
        }

        $todayStr = $today->format('Y-m-d');
        $startingVelocity = $this->effectiveVelocity($weeklyVelocity, $velocityModifiers, $todayStr);
        // Found issue 47: a -100% modifier makes the velocity zero, and the old
        // code divided by it and stopped the whole run. With no velocity there
        // is no coverage to measure, so the starting check is skipped and no
        // order is predicted on those days.
        if ($startingVelocity > 0 && $currentInventory / ($startingVelocity / 7) > $overstockSuppressionDays) {
            return [];
        }

        $bulkByDate = [];
        foreach ($bulkBuyEvents as $event) {
            $bulkByDate[$event['date']] = ($bulkByDate[$event['date']] ?? 0) + $event['units'];
        }

        $balance = $currentInventory;
        $events = [];
        $start = Carbon::parse($todayStr);

        for ($offset = 1; $offset <= $horizonDays; $offset++) {
            $day = $start->copy()->addDays($offset);
            $date = $day->format('Y-m-d');
            $effectiveVelocity = $this->effectiveVelocity($weeklyVelocity, $velocityModifiers, $date);
            $balance -= $effectiveVelocity / 7;
            if (isset($bulkByDate[$date])) {
                $balance += $bulkByDate[$date];
            }

            if ($effectiveVelocity <= 0 || ! $this->classifier->isReplenishmentDay($day, $replenishmentWeekday, $holidays)) {
                continue;
            }

            $projectedCoverageWeeks = $balance / $effectiveVelocity;
            if ($projectedCoverageWeeks < $coverageTargetWeeks) {
                $targetUnits = $coverageTargetWeeks * $effectiveVelocity;
                $orderUnits = max(0, $targetUnits - $balance);
                if ($orderUnits > 0) {
                    $events[] = ['date' => $date, 'units' => (int) round($orderUnits)];
                    $balance += $orderUnits;
                }
            }
        }

        return $events;
    }

    /**
     * The corrected simulator (spec 9.3 changes 1, 2 and 3), in shadow until
     * switched on. The same day-by-day walk, replenishment-weekday cadence,
     * coverage target and velocity modifiers as the current one, except:
     *
     * 1. It decides on inventory position (on hand plus everything on order),
     *    not on-hand alone. Open POs arriving today or later are on order
     *    and reach on-hand on their arrival date.
     * 2. A predicted order (and a bulk buy, on its expected date) joins the
     *    position at once and reaches on-hand $leadTimeDays later. Sales
     *    can't take on-hand below zero: demand while out of stock is lost,
     *    which is where the lead time changes the answer.
     * 3. The overstock check runs at every reorder date against the
     *    position's coverage, instead of once at the start for the whole
     *    horizon.
     *
     * No case-pack rounding.
     *
     * @param  array<int, array{date: string, units: int}>  $openPoArrivals
     * @param  array<int, array{date: string, units: int}>  $bulkBuyEvents
     * @param  array<string, mixed>  $holidays
     * @param  Collection<int, PoVelocityModifier>  $velocityModifiers
     * @return array<int, array{date: string, units: int}>
     */
    public function simulateCorrectedForecast(
        float $currentInventory,
        array $openPoArrivals,
        float $weeklyVelocity,
        float $coverageTargetWeeks,
        array $bulkBuyEvents,
        CarbonInterface $today,
        int $horizonDays,
        int $overstockSuppressionDays,
        int $leadTimeDays,
        string $replenishmentWeekday,
        array $holidays,
        Collection $velocityModifiers,
        ?array $weeklyDemand = null,
        int $casePack = 1,
    ): array {
        if ($weeklyVelocity <= 0) {
            return [];
        }

        $todayStr = $today->format('Y-m-d');
        $start = Carbon::parse($todayStr);
        $onHand = $currentInventory;
        $position = $currentInventory;
        $incoming = [];
        // Units ordered on $date reach on-hand $leadTimeDays later (at once with no lead time).
        $schedule = function (string $date, float $units) use (&$onHand, &$incoming, $leadTimeDays) {
            if ($leadTimeDays <= 0) {
                $onHand += $units;

                return;
            }
            $due = Carbon::parse($date)->addDays($leadTimeDays)->format('Y-m-d');
            $incoming[$due] = ($incoming[$due] ?? 0) + $units;
        };
        foreach ($openPoArrivals as $arrival) {
            if ($arrival['date'] < $todayStr) {
                continue;
            }
            $position += $arrival['units'];
            if ($arrival['date'] === $todayStr) {
                $onHand += $arrival['units'];
            } else {
                $incoming[$arrival['date']] = ($incoming[$arrival['date']] ?? 0) + $arrival['units'];
            }
        }

        $bulkByDate = [];
        foreach ($bulkBuyEvents as $event) {
            $bulkByDate[$event['date']] = ($bulkByDate[$event['date']] ?? 0) + $event['units'];
        }

        $events = [];
        for ($offset = 1; $offset <= $horizonDays; $offset++) {
            $day = $start->copy()->addDays($offset);
            $date = $day->format('Y-m-d');
            // Change 4: the live demand model's forecast for the week, where there is one.
            $base = $weeklyDemand === null ? $weeklyVelocity
                : ($weeklyDemand[$day->copy()->subDays($day->dayOfWeek)->format('Y-m-d')] ?? $weeklyVelocity);
            $effectiveVelocity = $this->effectiveVelocity($base, $velocityModifiers, $date);

            if (isset($incoming[$date])) {
                $onHand += $incoming[$date];
                unset($incoming[$date]);
            }
            if (isset($bulkByDate[$date])) {
                $position += $bulkByDate[$date];
                $schedule($date, $bulkByDate[$date]);
            }

            $sold = min(max(0.0, $onHand), max(0.0, $effectiveVelocity / 7));
            $onHand -= $sold;
            $position -= $sold;

            if ($effectiveVelocity <= 0 || ! $this->classifier->isReplenishmentDay($day, $replenishmentWeekday, $holidays)) {
                continue;
            }

            if ($position / ($effectiveVelocity / 7) > $overstockSuppressionDays) {
                continue;
            }

            if ($position / $effectiveVelocity < $coverageTargetWeeks) {
                $orderUnits = max(0, $coverageTargetWeeks * $effectiveVelocity - $position);
                // Change 5: rounded up to the case pack.
                if ($orderUnits > 0 && $casePack > 1) {
                    $orderUnits = ceil($orderUnits / $casePack) * $casePack;
                }
                if ($orderUnits > 0) {
                    $events[] = ['date' => $date, 'units' => (int) round($orderUnits)];
                    $position += $orderUnits;
                    $schedule($date, $orderUnits);
                }
            }
        }

        return $events;
    }

    /**
     * Spec 9.3 change 4: the live demand model's latest run, weekly units per
     * ASIN, for the corrected simulator. Null while flat90 is live (the flat
     * velocity is then the demand) or before the live model has a clean run.
     *
     * @return array<string, array<string, float>>|null ASIN => week start => units
     */
    public function liveDemand(): ?array
    {
        $model = ForecastParams::current()->live_model_key;
        if ($model === 'flat90') {
            return null;
        }
        $run = ForecastRun::where('model_key', $model)->where('status', 'ok')->orderByDesc('origin_date')->orderByDesc('id')->first();
        if ($run === null) {
            return null;
        }
        $out = [];
        foreach (DB::table('forecast_result_weeks')->where('run_id', $run->id)->get(['asin', 'week_start', 'mean_units']) as $w) {
            $out[$w->asin][substr((string) $w->week_start, 0, 10)] = (float) $w->mean_units;
        }

        return $out;
    }

    /**
     * Works out a forecast for every ASIN with $simulator as of $today and
     * writes nothing: not a run, not a result, not the coverage-target
     * inference. compare:forecast calls this.
     *
     * @throws PoForecastBlocked when sales days are missing from the velocity window or there is no inventory
     */
    public function compute(string $simulator, CarbonImmutable $today): PoForecastComputation
    {
        if (! in_array($simulator, self::SIMULATORS, true)) {
            throw new InvalidArgumentException("Unknown PO forecast simulator: {$simulator}");
        }

        $today = $today->startOfDay();
        $corrected = $simulator === 'corrected';
        $params = $this->currentParams();
        $classificationParams = $this->classifier->currentParams();
        $replenishmentWeekday = $classificationParams->replenishment_weekday;
        $holidays = PoHolidayCalendar::pluck('holiday_date')->map(fn ($d) => $d->format('Y-m-d'))->flip()->all();

        $windowDays = (int) $params->velocity_window_days;
        $lagDays = (int) $params->reporting_lag_days;

        // B.1: missing data blocks the run. The last $lagDays days aren't
        // reported yet, so they aren't checked.
        $missing = $this->inputs->missingSalesDays($today->subDays($windowDays), $today->subDays($lagDays + 1));
        if ($missing !== []) {
            throw new PoForecastBlocked(sprintf(
                'Amazon sales are missing for %d day(s) of the %d-day velocity window, so no forecast was saved. Data Reliability lists the days.',
                count($missing), $windowDays,
            ));
        }

        $inventory = $this->fetchCurrentInventory($today);
        if ($inventory === []) {
            throw new PoForecastBlocked('There is no Amazon inventory for the week ending three days ago, so no forecast was saved.');
        }

        $weeklyVelocity = $corrected
            ? $this->fetchCorrectedWeeklyVelocity($windowDays, $lagDays, $today)
            : $this->fetchWeeklyVelocity($windowDays, $today);

        $algoEvents = $this->getAlgorithmicEventsByAsin($classificationParams->id);
        $inference = $this->inferCoverageTargets($algoEvents, $weeklyVelocity, (int) $params->min_events_for_inference);
        $targets = PoCoverageTarget::all()->keyBy('asin');
        $modifiersByAsin = PoVelocityModifier::where('is_active', true)
            ->orderBy('created_at')->orderBy('id')->get()->groupBy('asin');

        $bulkByAsin = [];
        foreach (PoBulkBuyScenario::where('is_active', true)->get() as $scenario) {
            $bulkByAsin[$scenario->asin][] = ['date' => $scenario->expected_date->format('Y-m-d'), 'units' => (int) $scenario->expected_units];
        }

        $openPos = [];
        $leadTimes = [];
        $demand = null;
        $casePacks = [];
        if ($corrected) {
            $todayStr = $today->toDateString();
            foreach ($this->inputs->openOrderArrivals((int) $params->open_po_arrival_days) as $asin => $arrivals) {
                $openPos[$asin] = array_values(array_filter($arrivals, fn (array $a) => $a['date'] >= $todayStr));
            }
            $leadTimes = $this->inputs->vendorLeadTimeDays($today->subDays(28), $today);
            $demand = $this->liveDemand();
            $casePacks = DB::table('product_case_pack_history')->where('effective_from', '<=', $today->toDateString())
                ->orderBy('effective_from')->orderBy('id')->pluck('case_pack', 'asin')->map(fn ($c) => (int) $c)->all();
        }

        $rangeWidthFrac = (float) $params->range_width_pct / 100;
        $horizonDays = (int) $params->horizon_days;
        $overstockDays = (int) $params->overstock_suppression_days;
        $defaultWeeks = (float) $params->default_coverage_weeks;
        $defaultLeadTime = (int) $params->default_lead_time_days;
        $horizonEnd = $today->addDays($horizonDays)->toDateString();

        $activeAsins = Product::active()->whereNotNull('asin')->where('asin', '!=', '')->pluck('asin')->all();
        $allAsins = array_values(array_unique(array_map('strval', array_merge(array_keys($weeklyVelocity), array_keys($algoEvents), $activeAsins))));

        $rows = [];
        foreach ($allAsins as $asin) {
            $velocity = $weeklyVelocity[$asin] ?? 0.0;
            $inv = $inventory[$asin]['units'] ?? null;
            $target = $targets->get($asin);
            $coverage = $this->resolveCoverageTarget($target, $inference[$asin] ?? null, $defaultWeeks);
            $overstock = $this->resolveOverstockThreshold($target, $overstockDays);
            $modifiers = $modifiersByAsin->get($asin, collect());
            $bulkEvents = $bulkByAsin[$asin] ?? [];

            $openPoUnits = null;
            $leadTime = null;
            if ($corrected) {
                $openPoUnits = (int) array_sum(array_column($openPos[$asin] ?? [], 'units'));
                $leadTime = (int) round($leadTimes[$asin] ?? $defaultLeadTime);
            }

            $row = [
                'asin' => $asin, 'baseline_weekly_velocity' => $velocity, 'current_inventory_units' => $inv,
                'open_po_units' => $openPoUnits, 'lead_time_days' => $leadTime,
                'coverage_weeks_used' => $coverage['weeks'], 'coverage_source' => $coverage['source'],
                'algorithmic_events_json' => [], 'bulk_buy_units_in_horizon' => 0,
                'total_units_low' => 0, 'total_units_mid' => 0, 'total_units_high' => 0,
                'is_overstock_suppressed' => false, 'fetch_error' => null,
            ];

            if ($velocity <= 0 || $inv === null) {
                $row['fetch_error'] = $velocity <= 0 ? 'no sales velocity' : 'no inventory data';
                $rows[$asin] = $row;

                continue;
            }

            $todayEffectiveVelocity = $this->effectiveVelocity($velocity, $modifiers, $today->toDateString());
            if ($corrected) {
                $events = $this->simulateCorrectedForecast($inv, $openPos[$asin] ?? [], $velocity, $coverage['weeks'], $bulkEvents, $today, $horizonDays, $overstock['days'], $leadTime, $replenishmentWeekday, $holidays, $modifiers,
                    $demand === null ? null : ($demand[$asin] ?? null), max(1, $casePacks[$asin] ?? 1));
                $startingUnits = $inv + $openPoUnits;
            } else {
                $events = $this->simulateAlgorithmicForecast($inv, $velocity, $coverage['weeks'], $bulkEvents, $today, $horizonDays, $overstock['days'], $replenishmentWeekday, $holidays, $modifiers);
                $startingUnits = $inv;
            }
            $isSuppressed = empty($events) && $todayEffectiveVelocity > 0 && ($startingUnits / ($todayEffectiveVelocity / 7)) > $overstock['days'];

            $mid = array_sum(array_column($events, 'units'));
            $row['algorithmic_events_json'] = $events;
            $row['bulk_buy_units_in_horizon'] = array_sum(array_map(fn ($e) => $e['date'] <= $horizonEnd ? $e['units'] : 0, $bulkEvents));
            $row['total_units_low'] = (int) round($mid * (1 - $rangeWidthFrac));
            $row['total_units_mid'] = $mid;
            $row['total_units_high'] = (int) round($mid * (1 + $rangeWidthFrac));
            $row['is_overstock_suppressed'] = $isSuppressed;
            $rows[$asin] = $row;
        }

        return new PoForecastComputation($simulator, $today, $params, $rows, $inference);
    }

    /**
     * Computes and saves one run. The coverage-target inference is saved
     * only for the live run, so a shadow run never changes what the live
     * simulator reads.
     *
     * @throws PoForecastBlocked
     */
    public function run(string $simulator, bool $shadow = false, ?CarbonImmutable $today = null): PoForecastRun
    {
        $computation = $this->compute($simulator, $today ?? CarbonImmutable::today());

        return DB::transaction(function () use ($computation, $shadow) {
            if (! $shadow) {
                $this->saveCoverageTargetInference($computation->inference);
            }

            $run = PoForecastRun::create([
                'parameter_version_id' => $computation->params->id, 'run_at' => now(), 'asin_count' => 0,
                'simulator' => $computation->simulator, 'is_shadow' => $shadow,
            ]);

            $rows = [];
            foreach ($computation->rows as $row) {
                // A raw insert bypasses PoForecastResult's array cast, so the
                // events are encoded here, once.
                $row['algorithmic_events_json'] = json_encode($row['algorithmic_events_json']);
                $rows[] = ['run_id' => $run->id] + $row;
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('po_forecast_results')->insert($chunk);
            }

            $run->update(['asin_count' => $computation->asinCount()]);

            return $run->fresh();
        });
    }

    /**
     * Re-aggregates already-computed events by real calendar month (not
     * rolling 30-day windows from the run date) — this is how staff
     * actually plan ("3 months at a time, by month").
     *
     * @param  array<int, array{date: string, units: int}>  $events
     * @return array<string, int> month key ('YYYY-MM') => total units
     */
    public function bucketEventsByMonth(array $events): array
    {
        $byMonth = [];
        foreach ($events as $event) {
            $monthKey = substr($event['date'], 0, 7);
            $byMonth[$monthKey] = ($byMonth[$monthKey] ?? 0) + $event['units'];
        }
        ksort($byMonth);

        return $byMonth;
    }
}
