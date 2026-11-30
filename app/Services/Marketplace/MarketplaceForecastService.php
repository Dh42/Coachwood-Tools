<?php

namespace App\Services\Marketplace;

use App\Models\MktBtrRampProfile;
use App\Models\MktEolCandidate;
use App\Models\MktForecastAdjustment;
use App\Models\MktForecastParams;
use App\Models\MktForecastRun;
use App\Models\MktNewProductRamp;
use App\Models\PoBulkBuyScenario;
use App\Models\PoForecastResult;
use App\Models\PoForecastRun;
use App\Models\Product;
use App\Models\ScanRun;
use App\Services\Ppm\CostWatchlist;
use App\Services\PurchaseOrders\PoClassificationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Marketplace Forecast ("Doug's Forecast"), ported from the old app (Phase 3,
 * batch 4). A separate forecast beside PO Forecasting, never replacing it: it
 * reads PO Forecasting's latest live run and the facts both tools share
 * (PO lines and their classification, bulk-buy scenarios, the price scan,
 * the product list) rather than copying them.
 *
 * Changed from the old app:
 * - Amazon's forecast is Phase 1's `amazon_forecast_vintages`, pulled daily
 *   with revision numbers: the latest generation, and for each ASIN and week
 *   its highest revision (B.1). The old capture (captureForecastSnapshot,
 *   mkt:snapshot) isn't ported.
 * - A forecast week that crosses a month end is split by day (B.1).
 * - Sales-In has explicit components per month: algorithmic (system, then
 *   approved after ramp and adjustments, as before), bulk and total. A month
 *   with only a bulk buy gets a cell (B.1; decision 2026-11-29, "Fixed, with
 *   the split shown").
 * - The Sales-In run is saved by persistSalesInRun(), called by the PO
 *   forecast command, not on page view (B.1).
 * - Shadow PO forecast runs (the corrected simulator) are ignored.
 * - Prices, third-party sellers and below-cost status come from
 *   `price_observations` (the old price_checks); the watchlist is
 *   App\Services\Ppm\CostWatchlist.
 *
 * Out of scope, as in the old app: a production layer and an accuracy
 * dashboard (batch 5).
 */
class MarketplaceForecastService
{
    /**
     * Deliberately excludes SKU transition/EOL (routes through
     * MktEolCandidate instead), OOS (handled by the stock forecast, not a
     * manual entry), and plain seasonality (a model gap to fix, not paper
     * over): anything derivable must not live in the override layer.
     */
    public const ADJUSTMENT_REASON_CODES = [
        'promotion' => 'Promotion (general)',
        'prime_day' => 'Prime Day',
        'pbdd' => 'Prime Big Deal Days',
        'bfcm' => 'Black Friday / Cyber Monday',
        'january_fitness' => 'January fitness surge',
        'price_increase' => 'Our cost increase',
        'new_launch' => 'New product launch',
        'supply_issue' => 'Supply issue',
        'other' => 'Other',
    ];

    /** Amazon's forecast rows this tool reads: the RETAIL program, as the old snapshots held. */
    private const SELLING_PROGRAM = 'RETAIL';

    /** @var array<string, Collection<int, MktBtrRampProfile>> source ASIN => profile, per instance */
    private array $rampProfiles = [];

    public function __construct(
        private PoClassificationService $classifier,
        private CostWatchlist $costWatchlist,
    ) {}

    public function currentParams(): MktForecastParams
    {
        $params = MktForecastParams::query()->orderByDesc('effective_from')->orderByDesc('id')->first();

        if (! $params) {
            throw new RuntimeException('No Marketplace Forecast parameters found — insert an initial row into mkt_forecast_params first.');
        }

        return $params;
    }

    // ---- Amazon's forecast ----

    /** The latest generation date of Amazon's forecast on file, or null if none. */
    public function getLatestAmazonGeneration(): ?string
    {
        $max = DB::table('amazon_forecast_vintages')->where('selling_program', self::SELLING_PROGRAM)->max('generation_date');

        return $max === null ? null : (string) $max;
    }

    /**
     * One generation of Amazon's forecast, one row per ASIN and target week:
     * the week's highest revision, so a correction Amazon published under the
     * same generation date replaces the first version (B.1).
     *
     * @return Collection<int, object{asin: string, target_week_start: string, target_week_end: ?string, mean_units: ?string, p70_units: ?string, p80_units: ?string, p90_units: ?string, pulled_at: string}>
     */
    public function amazonForecastWeeks(string $generationDate): Collection
    {
        $latest = DB::table('amazon_forecast_vintages')
            ->where('generation_date', $generationDate)->where('selling_program', self::SELLING_PROGRAM)
            ->groupBy('asin', 'target_week_start')
            ->selectRaw('asin, target_week_start, MAX(revision_number) AS max_revision');

        return DB::table('amazon_forecast_vintages as v')
            ->joinSub($latest, 'r', function ($join) {
                $join->on('r.asin', '=', 'v.asin')
                    ->on('r.target_week_start', '=', 'v.target_week_start')
                    ->on('r.max_revision', '=', 'v.revision_number');
            })
            ->where('v.generation_date', $generationDate)->where('v.selling_program', self::SELLING_PROGRAM)
            ->orderBy('v.asin')->orderBy('v.target_week_start')
            ->get(['v.asin', 'v.target_week_start', 'v.target_week_end', 'v.mean_units', 'v.p70_units', 'v.p80_units', 'v.p90_units', 'v.pulled_at']);
    }

    /** When the latest generation was last pulled (its newest revision), or null if none. */
    public function amazonForecastPulledAt(?string $generationDate): ?string
    {
        if ($generationDate === null) {
            return null;
        }
        $at = DB::table('amazon_forecast_vintages')->where('generation_date', $generationDate)
            ->where('selling_program', self::SELLING_PROGRAM)->max('pulled_at');

        return $at === null ? null : (string) $at;
    }

    /**
     * Amazon's mean forecast per ASIN and month. B.1: a week that crosses a
     * month end is split by day, each month getting the share of the week's
     * mean for its days (the old code gave the whole week to the month it
     * started in). A week with no mean is left out, not counted as zero.
     *
     * @return array<string, array<string, float>> asin => month key => mean units
     */
    public function getAmazonMonthlyMeanByAsin(string $generationDate): array
    {
        $byAsin = [];
        foreach ($this->amazonForecastWeeks($generationDate) as $week) {
            if ($week->mean_units === null) {
                continue;
            }
            $start = CarbonImmutable::parse(substr((string) $week->target_week_start, 0, 10));
            $end = $week->target_week_end ? CarbonImmutable::parse(substr((string) $week->target_week_end, 0, 10)) : $start->addDays(6);
            if ($end->lt($start)) {
                $end = $start;
            }
            $days = (int) $start->diffInDays($end) + 1;
            $perDay = (float) $week->mean_units / $days;
            for ($day = $start; $day->lte($end); $day = $day->addDay()) {
                $month = $day->format('Y-m');
                $byAsin[$week->asin][$month] = ($byAsin[$week->asin][$month] ?? 0) + $perDay;
            }
        }
        foreach ($byAsin as &$months) {
            ksort($months);
            $months = array_map(fn ($units) => round($units, 4), $months);
        }
        unset($months);

        return $byAsin;
    }

    /**
     * Our own trailing velocity (read from PO Forecasting's latest live run,
     * never re-fetched here) against Amazon's near-term forecast: its next 4
     * weeks of mean units, averaged to a weekly rate (the weekly rows, not
     * the monthly split, which would blur partial months). divergence_pct
     * above the threshold flags an ASIN worth a human look, not necessarily
     * wrong on either side. P70, P80 and P90 are averaged over the same weeks
     * and shown, never compared: Amazon biases them high on purpose.
     */
    public function salesOutComparison(float $flagThresholdPct = 30.0): array
    {
        $latestRun = $this->latestLivePoRun();
        $products = Product::all(['asin', 'sku', 'title'])->keyBy('asin');
        $ourVelocity = [];
        if ($latestRun) {
            foreach (PoForecastResult::where('run_id', $latestRun->id)->get(['asin', 'baseline_weekly_velocity']) as $r) {
                $ourVelocity[$r->asin] = (float) $r->baseline_weekly_velocity;
            }
        }

        $generationDate = $this->getLatestAmazonGeneration();
        $amazonWeeks = [];
        if ($generationDate) {
            foreach ($this->amazonForecastWeeks($generationDate) as $w) {
                if ($w->mean_units !== null) {
                    $amazonWeeks[$w->asin][] = $w;
                }
            }
        }
        $average = fn (array $weeks, string $field) => ($values = array_values(array_filter(array_map(fn ($w) => $w->{$field}, $weeks), fn ($v) => $v !== null))) === []
            ? null : array_sum(array_map('floatval', $values)) / count($values);
        $amazonNearTerm = [];
        foreach ($amazonWeeks as $asin => $weeks) {
            $first4 = array_slice($weeks, 0, 4);
            $amazonNearTerm[$asin] = [
                'mean' => $average($first4, 'mean_units'),
                'p70' => $average($first4, 'p70_units'),
                'p80' => $average($first4, 'p80_units'),
                'p90' => $average($first4, 'p90_units'),
            ];
        }

        $allAsins = array_unique(array_merge(array_keys($ourVelocity), array_keys($amazonNearTerm)));
        $comparison = [];
        foreach ($allAsins as $asin) {
            $ours = $ourVelocity[$asin] ?? null;
            $theirs = $amazonNearTerm[$asin]['mean'] ?? null;
            $divergencePct = null;
            if ($ours !== null && $theirs !== null && ($ours + $theirs) > 0) {
                $divergencePct = abs($ours - $theirs) / (($ours + $theirs) / 2) * 100;
            }
            $comparison[] = [
                'asin' => $asin,
                'sku' => isset($ourVelocity[$asin]) ? $products->get($asin)?->sku : null,
                'title' => isset($ourVelocity[$asin]) ? $products->get($asin)?->title : null,
                'our_velocity' => $ours,
                'amazon_velocity' => $theirs,
                'amazon_p70' => $amazonNearTerm[$asin]['p70'] ?? null,
                'amazon_p80' => $amazonNearTerm[$asin]['p80'] ?? null,
                'amazon_p90' => $amazonNearTerm[$asin]['p90'] ?? null,
                'divergence_pct' => $divergencePct,
                'flagged' => $divergencePct !== null && $divergencePct > $flagThresholdPct,
                'in_amazon_forecast' => isset($amazonNearTerm[$asin]),
                'in_our_tracking' => isset($ourVelocity[$asin]),
            ];
        }
        usort($comparison, fn ($a, $b) => ($b['divergence_pct'] ?? -1) <=> ($a['divergence_pct'] ?? -1));

        return [
            'generation_date' => $generationDate,
            'pulled_at' => $this->amazonForecastPulledAt($generationDate),
            'po_forecast_run_at' => $latestRun?->run_at,
            'rows' => $comparison,
        ];
    }

    /** Amazon forecasts ASINs we don't track as active, and vice versa: a hygiene report, not silently dropped from either side. */
    public function catalogReconciliation(?string $generationDate): array
    {
        $ourByAsin = Product::all()->keyBy('asin');
        $amazonAsins = $generationDate
            ? DB::table('amazon_forecast_vintages')->where('generation_date', $generationDate)
                ->where('selling_program', self::SELLING_PROGRAM)->distinct()->orderBy('asin')->pluck('asin')->all()
            : [];
        $amazonSet = array_flip($amazonAsins);

        $activeNotForecast = [];
        foreach ($ourByAsin as $asin => $p) {
            if ($p->active && ! isset($amazonSet[$asin])) {
                $activeNotForecast[] = $p;
            }
        }
        $forecastNotTracked = [];
        foreach ($amazonAsins as $asin) {
            if (! isset($ourByAsin[$asin])) {
                $forecastNotTracked[] = $asin;
            }
        }

        return ['active_not_forecast' => $activeNotForecast, 'forecast_not_tracked' => $forecastNotTracked];
    }

    // ---- Adjustments and ramps ----

    /** @return Collection<string, Collection<int, MktForecastAdjustment>> keyed by asin */
    public function activeAdjustments(string $layer): Collection
    {
        return MktForecastAdjustment::where('layer', $layer)->where('is_active', true)
            ->orderBy('asin')->orderBy('period_start')->get()->groupBy('asin');
    }

    /**
     * pct adjustments compound multiplicatively with each other, absolute
     * deltas add on top of that: "20% up, then also +50 units" rather than
     * either silently overwriting the other. $systemValue itself is never
     * changed; this always returns a fresh number.
     *
     * @param  Collection<int, MktForecastAdjustment>  $adjustmentsForAsin
     * @return array{approved: int, has_adjustment: bool, notes: list<string>}
     */
    public function applyAdjustments(float $systemValue, Collection $adjustmentsForAsin, string $monthKey): array
    {
        $monthStart = Carbon::parse($monthKey.'-01');
        $monthEnd = $monthStart->copy()->endOfMonth();
        $factor = 1.0;
        $delta = 0.0;
        $notes = [];

        foreach ($adjustmentsForAsin as $a) {
            if ($a->period_end->lt($monthStart) || $a->period_start->gt($monthEnd)) {
                continue;
            }
            if ($a->adjustment_type === 'pct') {
                $factor *= (1 + (float) $a->adjustment_value / 100);
            } else {
                $delta += (float) $a->adjustment_value;
            }
            $notes[] = (self::ADJUSTMENT_REASON_CODES[$a->reason_code] ?? $a->reason_code).($a->note ? " — {$a->note}" : '');
        }

        $approved = $systemValue * $factor + $delta;

        return ['approved' => (int) max(0, round($approved)), 'has_adjustment' => ! empty($notes), 'notes' => $notes];
    }

    public function activeRamp(string $asin): ?MktNewProductRamp
    {
        return MktNewProductRamp::where('asin', $asin)->where('is_active', true)->first();
    }

    /**
     * Uses the selected BTR analog's normalized week-by-week shape if one
     * has been picked; otherwise a simple linear ramp from
     * initial_monthly_units up to 2x that over ramp_period_months as a
     * placeholder.
     */
    public function rampMonthlyUnits(MktNewProductRamp $ramp, string $monthKey): ?int
    {
        $launchMonth = $ramp->launch_month->format('Y-m');
        if ($monthKey < $launchMonth) {
            return null;
        }

        $monthsSinceLaunch = ((int) substr($monthKey, 0, 4) - (int) substr($launchMonth, 0, 4)) * 12
            + ((int) substr($monthKey, 5, 2) - (int) substr($launchMonth, 5, 2));

        if ($ramp->ramp_profile_source_asin) {
            $profile = $this->rampProfiles[$ramp->ramp_profile_source_asin]
                ??= MktBtrRampProfile::where('source_asin', $ramp->ramp_profile_source_asin)->orderBy('week_number')->get();
            if ($profile->isNotEmpty()) {
                $weekStart = $monthsSinceLaunch * 4 + 1;
                $weekEnd = $weekStart + 3;
                $pctSum = 0;
                $pctCount = 0;
                foreach ($profile as $w) {
                    if ($w->week_number >= $weekStart && $w->week_number <= $weekEnd) {
                        $pctSum += (float) $w->units_pct_of_steady_state;
                        $pctCount++;
                    }
                }
                $lastPct = (float) $profile->last()->units_pct_of_steady_state;
                $pct = $pctCount > 0 ? $pctSum / $pctCount : $lastPct;
                $firstPct = (float) $profile->first()->units_pct_of_steady_state;
                $steadyStateMonthlyUnits = $ramp->initial_monthly_units / ($firstPct > 0 ? $firstPct / 100 : 1);

                return (int) round($steadyStateMonthlyUnits * $pct / 100);
            }
        }

        if ($monthsSinceLaunch >= $ramp->ramp_period_months) {
            return (int) round($ramp->initial_monthly_units * 2);
        }
        $frac = $ramp->ramp_period_months > 0 ? $monthsSinceLaunch / $ramp->ramp_period_months : 1;

        return (int) round($ramp->initial_monthly_units * (1 + $frac));
    }

    // ---- Sales-In ----

    /**
     * Sales-In ("Doug's Forecast"), one row per ASIN in PO Forecasting's
     * latest live run, one cell per month that has algorithmic units or a
     * bulk buy. Each cell:
     *
     * - system: the algorithmic units, read from PO Forecasting's run (never
     *   recomputed here), or the new-product ramp inside its window; null
     *   when the month has none
     * - approved: system after Marketplace adjustments; null when no system
     * - bulk: active bulk-buy scenarios expected that month (the same table
     *   PO Forecasting reads)
     * - total: approved + bulk. For a row PO Forecasting suppressed
     *   (overstock) or couldn't forecast (fetch error), the algorithmic part
     *   is withheld (`withheld` on the row) and total is the bulk alone: a
     *   booked bulk buy is a fact.
     *
     * Adjustments apply only to months with algorithmic units, as before.
     */
    public function computeSalesIn(): array
    {
        $latestRun = $this->latestLivePoRun();
        if (! $latestRun) {
            return ['po_forecast_run_id' => null, 'po_forecast_run_at' => null, 'rows' => [], 'all_month_keys' => [], 'horizon_days' => null];
        }
        $latestRun->load('parameterVersion');

        $products = Product::all(['asin', 'sku', 'title'])->keyBy('asin');
        $results = PoForecastResult::where('run_id', $latestRun->id)->orderByDesc('total_units_mid')->orderBy('asin')->get();

        $bulkByAsin = [];
        foreach (PoBulkBuyScenario::where('is_active', true)->get() as $s) {
            $month = $s->expected_date->format('Y-m');
            $bulkByAsin[$s->asin][$month] = ($bulkByAsin[$s->asin][$month] ?? 0) + (int) $s->expected_units;
        }

        $adjustments = $this->activeAdjustments('sales_in');
        $ramps = MktNewProductRamp::where('is_active', true)->get()->keyBy('asin');

        $allMonthKeys = [];
        $asinRows = [];
        foreach ($results as $r) {
            $monthly = $this->bucketEventsByMonth($r->algorithmic_events_json ?? []);

            $ramp = $ramps->get($r->asin);
            $rampEndMonth = null;
            if ($ramp) {
                $rampEndMonth = $ramp->launch_month->copy()->addMonthsNoOverflow($ramp->ramp_period_months)->format('Y-m');
                $m = $ramp->launch_month->format('Y-m');
                while ($m <= $rampEndMonth) {
                    $rampUnits = $this->rampMonthlyUnits($ramp, $m);
                    if ($rampUnits !== null) {
                        $monthly[$m] = $rampUnits;
                    }
                    $m = Carbon::parse($m.'-01')->addMonthNoOverflow()->format('Y-m');
                }
                ksort($monthly);
            }

            $withheld = $r->fetch_error ? 'fetch_error' : ($r->is_overstock_suppressed ? 'overstock_suppressed' : null);
            $bulkForAsin = $bulkByAsin[$r->asin] ?? [];
            $months = array_unique(array_merge(array_keys($monthly), array_keys($bulkForAsin)));
            sort($months);

            $adjustmentsForAsin = $adjustments->get($r->asin, collect());
            $cells = [];
            foreach ($months as $m) {
                $allMonthKeys[$m] = true;
                $bulk = (int) ($bulkForAsin[$m] ?? 0);
                $hasAlgorithmic = array_key_exists($m, $monthly);
                $applied = $hasAlgorithmic
                    ? $this->applyAdjustments((float) $monthly[$m], $adjustmentsForAsin, $m)
                    : ['approved' => null, 'has_adjustment' => false, 'notes' => []];
                $counted = $withheld === null ? ($applied['approved'] ?? 0) : 0;
                $cells[$m] = [
                    'system' => $hasAlgorithmic ? $monthly[$m] : null,
                    'approved' => $applied['approved'],
                    'has_algorithmic' => $hasAlgorithmic,
                    'has_adjustment' => $applied['has_adjustment'],
                    'notes' => $applied['notes'],
                    'is_ramp' => $hasAlgorithmic && $ramp !== null && $m >= $ramp->launch_month->format('Y-m') && $m <= $rampEndMonth,
                    'bulk' => $bulk,
                    'total' => $counted + $bulk,
                ];
            }

            $asinRows[] = [
                'asin' => $r->asin, 'sku' => $products->get($r->asin)?->sku, 'title' => $products->get($r->asin)?->title,
                'fetch_error' => $r->fetch_error, 'is_overstock_suppressed' => (bool) $r->is_overstock_suppressed,
                'withheld' => $withheld,
                'monthly' => $cells, 'is_ramping' => $ramp !== null,
            ];
        }
        ksort($allMonthKeys);

        return [
            'po_forecast_run_id' => $latestRun->id,
            'po_forecast_run_at' => $latestRun->run_at,
            'rows' => $asinRows,
            'all_month_keys' => array_keys($allMonthKeys),
            // Sales-In sets no horizon of its own; this is only for the
            // legend's Horizon note.
            'horizon_days' => $latestRun->parameterVersion?->horizon_days,
        ];
    }

    /**
     * Saves today's Sales-In into mkt_forecast_runs / mkt_forecast_results, at
     * most once a calendar day. Called by the PO forecast command after its
     * live run (B.1: the old app saved it only on days someone opened the
     * page). Returns the run saved, or null when today's run already exists
     * or there is nothing to save (no live PO forecast run, or no cells).
     * Throws when mkt_forecast_params is empty, as the old code did.
     *
     * One result row per ASIN and month cell (layer `sales_in`), so the run
     * can be traced back to its parts:
     * - system_value: the algorithmic units counted in the total, before
     *   adjustments (0 when the month has none or the row is withheld)
     * - adjustment_value: approved minus system when an adjustment applied,
     *   else null
     * - approved_value: the total, algorithmic approved + bulk, the figure
     *   the export's total column gives
     * - source_detail: the components, then the provenance, e.g.
     *   "algorithmic=120 bulk=500 total=620 | ramp+bulk_buy+adjustment(Prime Day)",
     *   or "algorithmic=withheld:overstock_suppressed bulk=500 total=500 | bulk_buy"
     *   (cut to the column's 255 characters)
     */
    public function persistSalesInRun(): ?MktForecastRun
    {
        if (MktForecastRun::whereDate('run_at', today())->exists()) {
            return null;
        }

        $salesIn = $this->computeSalesIn();
        $results = [];
        foreach ($salesIn['rows'] as $row) {
            foreach ($row['monthly'] as $month => $cell) {
                $results[] = $this->salesInResultRow($row, $month, $cell);
            }
        }
        if ($results === []) {
            return null;
        }

        $parameterVersionId = $this->currentParams()->id;

        return DB::transaction(function () use ($salesIn, $results, $parameterVersionId) {
            $run = MktForecastRun::create(['run_at' => now(), 'parameter_version_id' => $parameterVersionId, 'asin_count' => count($salesIn['rows'])]);
            foreach (array_chunk($results, 500) as $chunk) {
                DB::table('mkt_forecast_results')->insert(array_map(fn ($r) => ['run_id' => $run->id] + $r, $chunk));
            }

            return $run;
        });
    }

    /** @return array<string, mixed> one mkt_forecast_results row, without run_id */
    private function salesInResultRow(array $row, string $month, array $cell): array
    {
        $periodStart = Carbon::parse($month.'-01');
        $withheld = $row['withheld'];
        $counted = $withheld === null && $cell['has_algorithmic'];

        $provenance = [];
        if ($cell['has_algorithmic']) {
            $provenance[] = $cell['is_ramp'] ? 'ramp' : 'algorithmic';
        }
        if ($cell['bulk'] > 0) {
            $provenance[] = 'bulk_buy';
        }
        if ($cell['has_adjustment']) {
            $provenance[] = 'adjustment('.implode('; ', $cell['notes']).')';
        }
        $algorithmic = $withheld !== null ? 'withheld:'.$withheld : (string) ($cell['approved'] ?? 0);
        $detail = "algorithmic={$algorithmic} bulk={$cell['bulk']} total={$cell['total']}".($provenance ? ' | '.implode('+', $provenance) : '');

        return [
            'asin' => $row['asin'], 'layer' => 'sales_in',
            'period_start' => $periodStart->toDateString(), 'period_end' => $periodStart->copy()->endOfMonth()->toDateString(),
            'system_value' => $counted ? $cell['system'] : 0,
            'adjustment_value' => $counted && $cell['has_adjustment'] ? $cell['approved'] - $cell['system'] : null,
            'approved_value' => $cell['total'],
            'source_detail' => Str::limit($detail, 255, ''),
        ];
    }

    // ---- Price scan ----

    /** ASINs below cost per the price scan's latest run (CostWatchlist). */
    public function belowCostAsins(): array
    {
        return $this->costWatchlist->belowCostAsins();
    }

    /** Below cost against logged cost changes, overlap first (CostWatchlist). */
    public function costWatchlist(): array
    {
        return $this->costWatchlist->costWatchlist();
    }

    /** ASINs the price scan's latest run shows sold by a third party, not Amazon.ca itself. */
    public function thirdPartyAsins(): array
    {
        $latestRun = ScanRun::latest('id')->first();
        if (! $latestRun) {
            return [];
        }

        return DB::table('price_observations')->where('scan_run_id', $latestRun->id)
            ->whereNotNull('seller')->where('seller', '!=', 'Amazon.ca')
            ->join('products', 'products.id', '=', 'price_observations.product_id')
            ->distinct()->pluck('products.asin')->all();
    }

    /**
     * Amazon.ca's price per ASIN from the price scan's latest run (the first
     * province with a price), with the run's date.
     *
     * @return array<string, array{price: float, as_of: string}>
     */
    public function latestPrices(): array
    {
        $latestRun = ScanRun::latest('id')->first();
        if (! $latestRun) {
            return [];
        }

        $rows = DB::table('price_observations')->where('scan_run_id', $latestRun->id)->whereNotNull('price')
            ->join('products', 'products.id', '=', 'price_observations.product_id')
            ->orderBy('price_observations.id')
            ->get(['products.asin', 'price_observations.price']);

        $prices = [];
        foreach ($rows as $r) {
            $prices[$r->asin] ??= ['price' => (float) $r->price, 'as_of' => $latestRun->run_date->toDateString()];
        }

        return $prices;
    }

    // ---- End of life ----

    /**
     * Upserts by (asin, detection_signal): refreshes detail/detected_at on a
     * still-pending row, never touches one already confirmed/dismissed, so
     * re-running detection doesn't erase a human decision.
     * possible_successor is a plain title-similarity heuristic between an
     * inactive-looking ASIN and an active same-`type` product: speculative,
     * never applied automatically.
     */
    public function detectEolCandidates(): int
    {
        $params = $this->currentParams();
        $cutoffDate = now()->subWeeks($params->eol_no_po_weeks_threshold)->toDateString();

        $products = Product::where('active', true)->get();
        $lastPoByAsin = DB::table('amazon_po_lines')->selectRaw('asin, MAX(order_date) as last_order')->groupBy('asin')
            ->pluck('last_order', 'asin')->map(fn ($d) => $d === null ? null : substr((string) $d, 0, 10));

        $generationDate = $this->getLatestAmazonGeneration();
        $reconciliation = $this->catalogReconciliation($generationDate);
        $notForecastSet = array_flip(collect($reconciliation['active_not_forecast'])->pluck('asin')->all());
        $thirdPartySet = array_flip($this->thirdPartyAsins());

        $count = 0;
        $now = now();

        foreach ($products as $p) {
            $lastOrder = $lastPoByAsin[$p->asin] ?? null;
            if ($lastOrder === null || $lastOrder < $cutoffDate) {
                $this->upsertEolCandidate($p->asin, 'no_po_in_window', $lastOrder ? "Last PO order date: {$lastOrder}" : 'No PO history at all', $now);
                $count++;
            }
            if (isset($notForecastSet[$p->asin])) {
                $this->upsertEolCandidate($p->asin, 'no_amazon_forecast', "Not in Amazon's forecast as of generation {$generationDate}", $now);
                $count++;
            }
            if (isset($thirdPartySet[$p->asin])) {
                $this->upsertEolCandidate($p->asin, 'not_sold_flag', 'Price scan shows a third-party seller, not Amazon.ca, on the latest check', $now);
                $count++;
            }
        }

        // Only compare within the same `type`, and only flag a candidate
        // whose own last PO is stale against a same-type product still
        // actively ordered: a title match between two healthy products isn't
        // a transition signal.
        foreach ($products as $a) {
            $aLastOrder = $lastPoByAsin[$a->asin] ?? null;
            if ($aLastOrder !== null && $aLastOrder >= $cutoffDate) {
                continue;
            }
            foreach ($products as $b) {
                if ($a->asin === $b->asin || $a->type !== $b->type) {
                    continue;
                }
                $bLastOrder = $lastPoByAsin[$b->asin] ?? null;
                if ($bLastOrder === null || $bLastOrder < $cutoffDate) {
                    continue;
                }
                similar_text($a->title ?? '', $b->title ?? '', $pct);
                if ($pct >= 70.0) {
                    $this->upsertEolCandidate($a->asin, 'possible_successor', Str::limit("Possible successor: {$b->asin} ({$b->sku}) — {$b->title} (".round($pct).'% title match)', 255, ''), $now);
                    $count++;
                    break;
                }
            }
        }

        return $count;
    }

    private function upsertEolCandidate(string $asin, string $signal, string $detail, Carbon $now): void
    {
        $existing = MktEolCandidate::where('asin', $asin)->where('detection_signal', $signal)->first();
        if ($existing) {
            if ($existing->status === 'pending') {
                $existing->update(['detail' => $detail, 'detected_at' => $now]);
            }

            return;
        }
        MktEolCandidate::create(['asin' => $asin, 'detection_signal' => $signal, 'detail' => $detail, 'detected_at' => $now]);
    }

    // ---- Bulk buys and Born to Run ----

    /**
     * Pull-forward cost estimated per ASIN: average post-bulk-buy weekly
     * algorithmic volume (the 8 weeks after each of that ASIN's historical
     * bulk-buy order dates) against its overall average algorithmic volume.
     * ASINs with no bulk-buy history of their own fall back to a pooled
     * average across every ASIN that has one.
     */
    public function bulkBuyCandidates(float $offeredDiscountPct = 10.0): array
    {
        $classificationParams = $this->classifier->currentParams();
        $algoEvents = $this->algorithmicEventsByAsin($classificationParams->id);

        $bulkBuyDatesByAsin = [];
        $rows = DB::table('amazon_po_lines_latest as l')
            ->join('po_line_classification as lc', function ($j) use ($classificationParams) {
                $j->on('lc.po_number', '=', 'l.po_number')
                    ->on('lc.asin', '=', 'l.asin')
                    ->where('lc.parameter_version_id', $classificationParams->id);
            })
            ->leftJoinSub($this->classifier->latestOverridesQuery(), 'ov', 'ov.po_number', '=', 'l.po_number')
            ->selectRaw('l.asin, l.order_date')
            ->whereRaw("COALESCE(ov.override_type, lc.line_classification) = 'bulk_buy'")
            ->groupBy('l.asin', 'l.order_date')
            ->get();
        foreach ($rows as $r) {
            $bulkBuyDatesByAsin[$r->asin][] = substr((string) $r->order_date, 0, 10);
        }

        $suppressionByAsin = [];
        $pooledSuppressions = [];
        foreach ($bulkBuyDatesByAsin as $asin => $dates) {
            $events = $algoEvents[$asin] ?? [];
            if (count($events) < 4) {
                continue;
            }
            $postBatchUnitsList = [];
            foreach ($dates as $d) {
                $windowEnd = Carbon::parse($d)->addDays(56)->toDateString();
                $postBatchUnitsList[] = array_sum(array_map(fn ($e) => ($e['date'] > $d && $e['date'] <= $windowEnd) ? $e['units'] : 0, $events));
            }
            $avgPost = count($postBatchUnitsList) ? array_sum($postBatchUnitsList) / count($postBatchUnitsList) : 0;
            $avgAll = array_sum(array_column($events, 'units')) / max(1, count($events)) * (56 / 7);
            if ($avgAll > 0) {
                $suppressionPct = max(0, min(100, (1 - $avgPost / $avgAll) * 100));
                $suppressionByAsin[$asin] = $suppressionPct;
                $pooledSuppressions[] = $suppressionPct;
            }
        }
        $pooledAvgSuppression = count($pooledSuppressions) ? array_sum($pooledSuppressions) / count($pooledSuppressions) : 20.0;

        $latestRun = $this->latestLivePoRun();
        $forecastResults = [];
        if ($latestRun) {
            $products = Product::all(['asin', 'sku', 'title', 'cost', 'cogs'])->keyBy('asin');
            foreach (PoForecastResult::where('run_id', $latestRun->id)->get() as $r) {
                $p = $products->get($r->asin);
                $forecastResults[$r->asin] = [
                    'result' => $r, 'sku' => $p?->sku, 'title' => $p?->title, 'cost' => $p?->cost, 'cogs' => $p?->cogs,
                ];
            }
        }
        $overstockDays = $this->currentParams()->overstock_suppression_days;

        $today = now()->toDateString();
        $windowEnd = now()->addDays(84)->toDateString();

        $candidates = [];
        foreach ($forecastResults as $asin => $info) {
            $r = $info['result'];
            if ($r->fetch_error) {
                continue;
            }
            $weeklyVelocity = (float) $r->baseline_weekly_velocity;
            if ($weeklyVelocity <= 0) {
                continue;
            }
            $currentCoverageWeeks = $r->current_inventory_units !== null ? $r->current_inventory_units / $weeklyVelocity : null;

            $events = $r->algorithmic_events_json ?? [];
            $projectedNext12wk = array_sum(array_map(fn ($e) => ($e['date'] >= $today && $e['date'] <= $windowEnd) ? $e['units'] : 0, $events));

            $suppressionPct = $suppressionByAsin[$asin] ?? $pooledAvgSuppression;
            $pullForwardUnits = (int) round($projectedNext12wk * $suppressionPct / 100);

            $cost = $info['cost'] !== null ? (float) $info['cost'] : null;
            $cogs = $info['cogs'] !== null ? (float) $info['cogs'] : null;
            $discountedCost = $cost !== null ? $cost * (1 - $offeredDiscountPct / 100) : null;
            $marginNormal = ($cost !== null && $cogs !== null) ? $cost - $cogs : null;
            $marginDiscounted = ($discountedCost !== null && $cogs !== null) ? $discountedCost - $cogs : null;

            $candidates[] = [
                'asin' => $asin, 'sku' => $info['sku'], 'title' => $info['title'],
                'current_coverage_weeks' => $currentCoverageWeeks,
                'is_aged_risk' => $currentCoverageWeeks !== null && $currentCoverageWeeks * 7 > $overstockDays,
                'projected_algorithmic_units_12wk' => $projectedNext12wk,
                'pull_forward_units_estimate' => $pullForwardUnits,
                'suppression_pct_used' => round($suppressionPct, 1),
                'suppression_is_asin_specific' => isset($suppressionByAsin[$asin]),
                'cost' => $cost, 'discounted_cost' => $discountedCost, 'cogs' => $cogs,
                'margin_normal' => $marginNormal, 'margin_discounted' => $marginDiscounted,
                'margin_impact_pct' => ($marginNormal !== null && $marginNormal != 0 && $marginDiscounted !== null)
                    ? (($marginDiscounted - $marginNormal) / abs($marginNormal)) * 100 : null,
            ];
        }
        usort($candidates, fn ($a, $b) => $b['pull_forward_units_estimate'] <=> $a['pull_forward_units_estimate']);

        return $candidates;
    }

    /**
     * Every Born to Run launch: the ASINs on POs overridden as born_to_run,
     * with the first order date and how many such POs.
     *
     * @return Collection<int, object{asin: string, launch_date: string, po_count: int}>
     */
    public function bornToRunLaunches(): Collection
    {
        return DB::table('po_overrides as o')
            ->join('amazon_po_lines_latest as l', 'l.po_number', '=', 'o.po_number')
            ->where('o.override_type', 'born_to_run')
            ->selectRaw('l.asin, MIN(l.order_date) as launch_date, COUNT(DISTINCT o.po_number) as po_count')
            ->groupBy('l.asin')
            ->orderByDesc('launch_date')
            ->get()
            ->map(function ($launch) {
                $launch->launch_date = substr((string) $launch->launch_date, 0, 10);
                $launch->po_count = (int) $launch->po_count;

                return $launch;
            });
    }

    /**
     * Derives normalized ramp-curve shapes from real Born to Run launches'
     * PO order-quantity progression (already in the PO lines, no API calls),
     * not sales velocity. Only a launch with at least 3 distinct PO weeks
     * gets a profile: the old app found 1 of 43 qualified, an honest data
     * limit, not a bug. Idempotent per ASIN.
     */
    public function deriveBtrRampProfiles(): int
    {
        $derived = 0;

        foreach ($this->bornToRunLaunches() as $launch) {
            $asin = $launch->asin;
            // Born to run is a PO-level override, so every line of the PO
            // counts, as in the old app.
            $pos = DB::table('po_overrides as o')
                ->join('amazon_po_lines_latest as l', 'l.po_number', '=', 'o.po_number')
                ->where('o.override_type', 'born_to_run')->where('l.asin', $asin)
                ->orderBy('l.order_date')
                ->select('o.po_number', 'l.order_date', 'l.requested_quantity')
                ->get();

            $launchDate = Carbon::parse($launch->launch_date);
            $unitsByWeek = [];
            foreach ($pos as $po) {
                $weeksSince = (int) floor($launchDate->diffInDays(Carbon::parse(substr((string) $po->order_date, 0, 10))) / 7);
                $weekNumber = max(1, $weeksSince + 1);
                $unitsByWeek[$weekNumber] = ($unitsByWeek[$weekNumber] ?? 0) + (int) $po->requested_quantity;
            }
            if (count($unitsByWeek) < 3) {
                continue;
            }
            ksort($unitsByWeek);

            $lastWeeks = array_slice($unitsByWeek, -min(3, count($unitsByWeek)), null, true);
            $steadyState = array_sum($lastWeeks) / count($lastWeeks);
            if ($steadyState <= 0) {
                continue;
            }

            MktBtrRampProfile::where('source_asin', $asin)->delete();
            $label = "BTR launch {$asin} ({$launch->po_count} POs, from {$launch->launch_date})";
            $rows = [];
            foreach ($unitsByWeek as $week => $units) {
                $rows[] = ['source_asin' => $asin, 'label' => $label, 'week_number' => $week, 'units_pct_of_steady_state' => round($units / $steadyState * 100, 2)];
            }
            MktBtrRampProfile::insert($rows);
            $derived++;
        }

        return $derived;
    }

    // ---- PO Forecasting's data ----

    /** PO Forecasting's latest live run: shadow runs (the corrected simulator) are ignored. */
    public function latestLivePoRun(): ?PoForecastRun
    {
        return PoForecastRun::live()->orderByDesc('run_at')->orderByDesc('id')->first();
    }

    /**
     * The old PoForecastService::bucketEventsByMonth(): event units summed per
     * month key, in month order. Kept here so this tool doesn't depend on PO
     * Forecasting's service.
     *
     * @param  array<int, array{date: string, units: int|float}>  $events
     * @return array<string, int|float>
     */
    private function bucketEventsByMonth(array $events): array
    {
        $byMonth = [];
        foreach ($events as $event) {
            $monthKey = substr($event['date'], 0, 7);
            $byMonth[$monthKey] = ($byMonth[$monthKey] ?? 0) + $event['units'];
        }
        ksort($byMonth);

        return $byMonth;
    }

    /**
     * The old PoForecastService::getAlgorithmicEventsByAsin(): algorithmic
     * order units per ASIN and order date, overrides respected.
     *
     * @return array<string, list<array{date: string, units: float}>>
     */
    private function algorithmicEventsByAsin(int $classificationParamVersionId): array
    {
        $rows = DB::table('amazon_po_lines_latest as l')
            ->join('po_line_classification as lc', function ($j) use ($classificationParamVersionId) {
                $j->on('lc.po_number', '=', 'l.po_number')
                    ->on('lc.asin', '=', 'l.asin')
                    ->where('lc.parameter_version_id', $classificationParamVersionId);
            })
            ->leftJoinSub($this->classifier->latestOverridesQuery(), 'ov', 'ov.po_number', '=', 'l.po_number')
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
}
