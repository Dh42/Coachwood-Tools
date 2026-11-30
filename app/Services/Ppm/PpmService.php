<?php

namespace App\Services\Ppm;

use App\Models\PpmCostScenario;
use App\Models\PpmParams;
use App\Models\PpmWatchlistParams;
use App\Models\Product;
use App\Services\Nrp\NrpService;
use App\Services\PurchaseOrders\PoClassificationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Net PPM Monitor — Amazon's own margin on our products (their category
 * managers are measured on it, and it drives their ordering/deal/
 * cost-increase behaviour toward us) — it is NOT our margin. Our margin is
 * NrpService's job. Every method here keeps that distinction visible, not
 * just correct.
 *
 * No new Data Kiosk collector: netPPM/averageSellingPrice/salesDiscount/
 * averageSalesDiscount were added directly to NrpService's existing
 * manufacturingView pull. Here they are Phase 1's weekly costs, read through
 * the `amazon_weekly_costs` view (the old nrp_cost_current's columns); this
 * service owns no snapshot data of its own.
 *
 * netPPM's exact formula, reverse-derived live in the legacy build against
 * two real ASIN/weeks to 10+ decimal places (Amazon publishes no formula
 * doc for this field):
 *
 *   ASP = averageSellingPrice (== shipped revenue / shipped units, confirmed exact)
 *   ACU = shippedCogs / shipped units
 *   netPPM = (ASP − ACU + contraCogsPerUnit − averageSalesDiscount) / ASP
 *
 * Which decomposes cleanly into this tool's central metric:
 *   unsupported_ppm = netPPM − contraCogsPerUnit / ASP   (funding stripped out)
 *   funding_lift     = contraCogsPerUnit / ASP            (== netPPM − unsupported_ppm)
 *
 * Also confirmed in the legacy build: no browse-node or category-benchmark
 * field exists anywhere in Amazon's schema, and per an explicit prior user
 * decision, no internal same-productGroup average was built either — not a
 * real "vs. category norm" benchmark, judged not worth building alone.
 *
 * getAlgorithmicPoUnitsByAsin()/testPoVolumeCorrelation() respect
 * po_overrides (COALESCE(override, computed) = 'algorithmic'), NOT just the
 * raw computed classification — the legacy version of both read
 * po_line_classification directly and silently ignored every hand-corrected
 * PO type, the exact bug already caught once in PoForecastService
 * (getAlgorithmicEventsByAsin()) and fixed here by reusing the same
 * PoClassificationService::latestOverridesQuery() pattern instead of
 * re-deriving it a third time.
 */
class PpmService
{
    public function __construct(
        private PoClassificationService $classifier,
        private CostWatchlist $costWatchlist,
        private NrpService $nrp,
    ) {}

    public function currentParams(): PpmParams
    {
        $params = PpmParams::query()->orderByDesc('effective_from')->orderByDesc('id')->first();

        if (! $params) {
            throw new RuntimeException('No PPM Monitor parameters found — insert an initial row into ppm_params first.');
        }

        return $params;
    }

    /**
     * The confirmed formula, isolated as a pure function so the readiness
     * tab's "what if" modeling and the driver decomposition below can reuse
     * the exact same math instead of a second hand-rolled copy of it.
     */
    public function formula(?float $asp, ?float $acu, ?float $contraPerUnit, ?float $avgSalesDiscount): ?float
    {
        if ($asp === null || $asp <= 0 || $acu === null) {
            return null;
        }
        $contraPerUnit ??= 0.0;
        $avgSalesDiscount ??= 0.0;

        return ($asp - $acu + $contraPerUnit - $avgSalesDiscount) / $asp;
    }

    /**
     * Aggregates the weekly costs' dollar totals over a period and derives
     * ASP/ACU/netPPM/unsupported/lift from the SUMS, not from averaging the
     * per-week ratios — avoids the Simpson's-paradox-style distortion a
     * small high-PPM week would cause if weeks were weighted equally
     * instead of by volume. Same aggregate-then-derive approach
     * NrpService::getResidualByAsin() already uses for its own ratios.
     *
     * @param  array{units: int|float, revenue?: float, shipped_cogs?: float, effective_contra_cogs?: float, effective_sales_discount?: float}  $agg
     */
    public function computePositionRow(array $agg): array
    {
        $units = (int) $agg['units'];
        $revenue = (float) ($agg['revenue'] ?? 0);
        $shippedCogs = (float) ($agg['shipped_cogs'] ?? 0);
        $contraTotal = (float) ($agg['effective_contra_cogs'] ?? 0);
        $discountTotal = (float) ($agg['effective_sales_discount'] ?? 0);

        $asp = $units > 0 ? $revenue / $units : null;
        $acu = $units > 0 ? $shippedCogs / $units : null;
        $contraPerUnit = $units > 0 ? $contraTotal / $units : null;
        $avgDiscount = $units > 0 ? $discountTotal / $units : null;

        $netPpm = $this->formula($asp, $acu, $contraPerUnit, $avgDiscount);
        $unsupportedPpm = $netPpm !== null && $asp > 0 ? $netPpm - ($contraPerUnit / $asp) : null;
        $fundingLift = $netPpm !== null && $unsupportedPpm !== null ? $netPpm - $unsupportedPpm : null;

        return [
            'units' => $units, 'revenue' => $revenue, 'shipped_cogs' => $shippedCogs,
            'contra_per_unit' => $contraPerUnit, 'avg_sales_discount' => $avgDiscount,
            'asp' => $asp, 'acu' => $acu, 'net_ppm' => $netPpm,
            'unsupported_ppm' => $unsupportedPpm, 'funding_lift' => $fundingLift,
        ];
    }

    /**
     * Total algorithmic-classified PO units ordered per ASIN in a date
     * range — "regular POs," bulk_buy/review_queue excluded. Returns []
     * (not an error) when no classification parameters are configured at
     * all, matching the legacy fallback.
     */
    public function getAlgorithmicPoUnitsByAsin(string $periodStart, string $periodEnd): array
    {
        try {
            $paramVersionId = $this->classifier->currentParams()->id;
        } catch (Throwable) {
            return [];
        }

        return $this->algorithmicLinesQuery($paramVersionId)
            ->where('l.order_date', '>=', $periodStart)
            ->where('l.order_date', '<=', $periodEnd)
            ->groupBy('l.asin')
            ->selectRaw('l.asin as asin, SUM(l.requested_quantity) as units')
            ->get()
            ->pluck('units', 'asin')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    private function algorithmicLinesQuery(int $paramVersionId): Builder
    {
        return DB::table('amazon_po_lines_latest as l')
            ->join('po_line_classification as lc', function ($j) use ($paramVersionId) {
                $j->on('lc.po_number', '=', 'l.po_number')
                    ->on('lc.asin', '=', 'l.asin')
                    ->where('lc.parameter_version_id', $paramVersionId);
            })
            ->leftJoinSub($this->classifier->latestOverridesQuery(), 'ov', 'ov.po_number', '=', 'l.po_number')
            ->whereRaw("COALESCE(ov.override_type, lc.line_classification) = 'algorithmic'");
    }

    public function classifyRiskBand(?float $netPpm, ?float $unsupportedPpm, PpmParams $params): string
    {
        if ($netPpm === null) {
            return 'no_data';
        }
        if ($netPpm <= 0 || $netPpm * 100 <= (float) $params->ppm_critical_threshold_pct) {
            return 'critical';
        }
        if ($unsupportedPpm !== null && $unsupportedPpm < 0 && $params->unsupported_ppm_critical) {
            return 'critical';
        }
        if ($netPpm * 100 <= (float) $params->ppm_warning_threshold_pct) {
            return 'warning';
        }

        return 'ok';
    }

    /**
     * One-factor-at-a-time driver decomposition — holds three of the four
     * formula inputs at their prior value and swaps in the current value
     * for one at a time, so each driver's isolated contribution to the
     * netPPM delta can be named. Doesn't sum exactly to the total delta
     * (the formula is nonlinear in ASP), but each term is individually
     * honest and the largest one is a reliable "primary driver" call —
     * which is the only thing every PPM-movement alert actually needs to
     * state.
     */
    public function decomposeDrivers(array $prior, array $current): array
    {
        $base = $this->formula($prior['asp'], $prior['acu'], $prior['contra_per_unit'], $prior['avg_sales_discount']);
        if ($base === null) {
            return ['primary_driver' => null, 'primary_driver_label' => null, 'contributions' => []];
        }

        $contributions = [
            'amazon_retail_price' => $this->formula($current['asp'], $prior['acu'], $prior['contra_per_unit'], $prior['avg_sales_discount']),
            'our_cost' => $this->formula($prior['asp'], $current['acu'], $prior['contra_per_unit'], $prior['avg_sales_discount']),
            'funding' => $this->formula($prior['asp'], $prior['acu'], $current['contra_per_unit'], $prior['avg_sales_discount']),
            'amazon_promo' => $this->formula($prior['asp'], $prior['acu'], $prior['contra_per_unit'], $current['avg_sales_discount']),
        ];
        $deltas = [];
        foreach ($contributions as $key => $val) {
            if ($val !== null) {
                $deltas[$key] = $val - $base;
            }
        }
        if (empty($deltas)) {
            return ['primary_driver' => null, 'primary_driver_label' => null, 'contributions' => []];
        }

        uasort($deltas, fn ($a, $b) => abs($b) <=> abs($a));
        $primary = array_key_first($deltas);

        $labels = [
            'amazon_retail_price' => "Amazon's retail price",
            'our_cost' => 'Our cost',
            'funding' => 'Funding (contra-COGS)',
            'amazon_promo' => "Amazon's promo/sales discount",
        ];

        return [
            'primary_driver' => $primary,
            'primary_driver_label' => $labels[$primary] ?? $primary,
            'contributions' => $deltas,
        ];
    }

    /**
     * PPM position per ASIN — the base row every other view in this tool
     * builds on. Volume floor from ppm_params applies here: below it, the
     * row still shows units (never hidden) but net_ppm/derived percentages
     * are nulled out rather than displayed as if reliable.
     */
    public function getPositionByAsin(string $periodStart, string $periodEnd, string $priorStart, string $priorEnd): array
    {
        $params = $this->currentParams();
        $minUnits = (int) $params->min_shipped_units_window;

        $products = Product::all()->keyBy('asin');

        $select = 'asin, SUM(shipped_units) as units, SUM(shipped_revenue) as revenue, SUM(shipped_cogs) as shipped_cogs,
               SUM(effective_contra_cogs) as effective_contra_cogs, SUM(effective_sales_discount) as effective_sales_discount';

        $currentAgg = DB::table('amazon_weekly_costs')->selectRaw($select)
            ->where('period_start', '>=', $periodStart)->where('period_start', '<=', $periodEnd)
            ->groupBy('asin')->get()->keyBy('asin');

        $priorAgg = DB::table('amazon_weekly_costs')->selectRaw($select)
            ->where('period_start', '>=', $priorStart)->where('period_start', '<=', $priorEnd)
            ->groupBy('asin')->get()->keyBy('asin');

        $poUnits = $this->getAlgorithmicPoUnitsByAsin($periodStart, $periodEnd);

        $rows = [];
        foreach ($currentAgg as $asin => $agg) {
            $cur = $this->computePositionRow((array) $agg);
            $prior = $priorAgg->has($asin) ? $this->computePositionRow((array) $priorAgg->get($asin)) : null;
            $reliable = $cur['units'] >= $minUnits;

            $netPpmChangePts = ($prior !== null && $prior['net_ppm'] !== null && $cur['net_ppm'] !== null)
                ? ($cur['net_ppm'] - $prior['net_ppm']) * 100 : null;
            $declineRatePct = ($prior !== null && $prior['net_ppm'] !== null && $prior['net_ppm'] != 0.0 && $cur['net_ppm'] !== null)
                ? ($cur['net_ppm'] - $prior['net_ppm']) / abs($prior['net_ppm']) * 100 : null;

            $drivers = $prior !== null
                ? $this->decomposeDrivers($prior, $cur)
                : ['primary_driver' => null, 'primary_driver_label' => null, 'contributions' => []];

            $product = $products[$asin] ?? null;

            $rows[] = [
                'asin' => $asin, 'sku' => $product?->sku, 'title' => $product?->title,
                'units' => $cur['units'], 'reliable' => $reliable, 'min_units_floor' => $minUnits,
                'asp' => $cur['asp'], 'acu' => $cur['acu'],
                'net_ppm' => $reliable ? $cur['net_ppm'] : null,
                'unsupported_ppm' => $reliable ? $cur['unsupported_ppm'] : null,
                'funding_lift' => $reliable ? $cur['funding_lift'] : null,
                'prior_net_ppm' => $prior['net_ppm'] ?? null,
                'net_ppm_change_pts' => $reliable ? $netPpmChangePts : null,
                'decline_rate_pct' => $reliable ? $declineRatePct : null,
                'primary_driver' => $drivers['primary_driver'], 'primary_driver_label' => $drivers['primary_driver_label'],
                'algorithmic_po_units' => (int) ($poUnits[$asin] ?? 0),
                'risk_band' => $reliable ? $this->classifyRiskBand($cur['net_ppm'], $cur['unsupported_ppm'], $params) : 'insufficient_volume',
            ];
        }
        usort($rows, fn ($a, $b) => ($a['net_ppm'] ?? 999) <=> ($b['net_ppm'] ?? 999));

        return $rows;
    }

    /**
     * CRaP risk watchlist — reuses CostWatchlist::costWatchlist() (the old
     * MarketplaceForecastService's) rather than re-deriving below-cost or
     * cost-increase-in-flight state; this only adds the PPM-specific signals
     * (risk band, unsupported PPM, decline rate, zero algorithmic volume) on
     * top and merges by ASIN.
     *
     * Two signals are new here (spec 12.5; Lesley, 2026-11-29: they put a
     * product on the list, like the others):
     * - open_price_event: an all-provinces Amazon.ca price event still open
     * - heavy_for_price: ship weight per dollar of Amazon's price at or above
     *   ppm_watchlist_params.heavy_grams_per_dollar. Heavy ready-to-drink
     *   cases cost Amazon more to ship than stick packs for the same price.
     */
    public function getCrapWatchlist(array $positionRows): array
    {
        $costWatchlist = collect($this->costWatchlist->costWatchlist())->keyBy('asin');
        $asins = array_column($positionRows, 'asin');
        $openEvents = $this->openPriceEvents($asins);
        $shipWeights = $this->shipWeights($asins);
        $heavyThreshold = PpmWatchlistParams::current()->heavy_grams_per_dollar;
        // Found issue 43: the same decline setting as getAlerts(), not a fixed 20%.
        $declineThreshold = (float) (PpmParams::query()->orderByDesc('effective_from')->orderByDesc('id')->value('decline_rate_threshold_pct') ?? 20);

        $rows = [];
        foreach ($positionRows as $r) {
            $flags = [];
            if (in_array($r['risk_band'], ['warning', 'critical'], true)) {
                $flags[] = 'low_net_ppm';
            }
            if ($r['unsupported_ppm'] !== null && $r['unsupported_ppm'] < 0) {
                $flags[] = 'unsupported_negative';
            }
            if ($r['decline_rate_pct'] !== null && $r['decline_rate_pct'] <= 0 && abs($r['decline_rate_pct']) >= $declineThreshold) {
                $flags[] = 'declining_trend';
            }
            $cw = $costWatchlist->get($r['asin']);
            if ($cw['is_below_cost'] ?? false) {
                $flags[] = 'below_cost';
            }
            if ($cw['has_cost_increase'] ?? false) {
                $flags[] = 'cost_increase_in_flight';
            }
            if ($r['algorithmic_po_units'] === 0) {
                $flags[] = 'zero_algorithmic_pos';
            }
            $event = $openEvents[$r['asin']] ?? null;
            if ($event !== null) {
                $flags[] = 'open_price_event';
            }
            $gramsPerDollar = self::gramsPerDollar($shipWeights[$r['asin']] ?? null, $r['asp'] ?? null);
            if ($gramsPerDollar !== null && $gramsPerDollar >= $heavyThreshold) {
                $flags[] = 'heavy_for_price';
            }

            if (empty($flags)) {
                continue;
            }
            $rows[] = $r + [
                'flags' => $flags,
                'price_event' => $event,
                'ship_weight_g' => $shipWeights[$r['asin']] ?? null,
                'grams_per_dollar' => $gramsPerDollar,
                'below_cost_and_cost_increase_overlap' => $cw['overlap'] ?? false,
                'cost_change' => ($cw['has_cost_increase'] ?? false)
                    ? ['old_cost' => $cw['old_cost'], 'new_cost' => $cw['new_cost'], 'effective_date' => $cw['effective_date']]
                    : null,
            ];
        }
        usort($rows, fn ($a, $b) => count($b['flags']) <=> count($a['flags']));

        return $rows;
    }

    /** Ship weight per dollar of Amazon's selling price; null when either is unknown. */
    public static function gramsPerDollar(?float $shipWeightG, ?float $asp): ?float
    {
        if ($shipWeightG === null || $asp === null || $asp <= 0) {
            return null;
        }

        return $shipWeightG / $asp;
    }

    /**
     * The latest open all-provinces price event per ASIN (Pricing
     * Intelligence), as PO Checker shows it.
     *
     * @param  list<string>  $asins
     * @return array<string, object>
     */
    public function openPriceEvents(array $asins): array
    {
        if ($asins === []) {
            return [];
        }

        return DB::table('price_events')->join('products', 'products.id', '=', 'price_events.product_id')
            ->where('price_events.province_scope', 'ALL')->where('price_events.status', 'open')
            ->whereIn('products.asin', $asins)
            ->orderByDesc('price_events.first_new_observed_at')
            ->get(['products.asin', 'price_events.id', 'price_events.old_price', 'price_events.new_price', 'price_events.current_price', 'price_events.depth_pct', 'price_events.first_new_observed_at'])
            ->unique('asin')->keyBy('asin')->all();
    }

    /**
     * Current ship weight in grams per ASIN, from the unit specs (Catalog
     * Reconciliation).
     *
     * @param  list<string>  $asins
     * @return array<string, float>
     */
    public function shipWeights(array $asins): array
    {
        if ($asins === []) {
            return [];
        }

        return DB::table('product_unit_specs')->whereIn('asin', $asins)->whereNull('valid_to')->whereNotNull('ship_weight_g')
            ->orderBy('id')->pluck('ship_weight_g', 'asin')->map(fn ($g) => (float) $g)->all();
    }

    /** Pearson correlation coefficient over paired arrays; null if fewer than 3 pairs or no variance. */
    public function pearson(array $x, array $y): ?array
    {
        $n = count($x);
        if ($n < 3) {
            return null;
        }
        $meanX = array_sum($x) / $n;
        $meanY = array_sum($y) / $n;
        $sxy = 0.0;
        $sxx = 0.0;
        $syy = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $dx = $x[$i] - $meanX;
            $dy = $y[$i] - $meanY;
            $sxy += $dx * $dy;
            $sxx += $dx * $dx;
            $syy += $dy * $dy;
        }
        if ($sxx <= 0 || $syy <= 0) {
            return null;
        }

        return ['r' => $sxy / sqrt($sxx * $syy), 'n' => $n];
    }

    /**
     * Does declining PPM precede declining ALGORITHMIC (regular) PO volume,
     * and at what lag? Pools (asin, week) pairs across the whole catalog
     * rather than testing per-ASIN (too little history per ASIN alone to be
     * meaningful). Weeks with no PPM data or with an out-of-range target
     * week are simply excluded, not treated as zero.
     *
     * PO order dates are bucketed into Sunday-aligned week-starts in PHP
     * (Carbon::startOfWeek(Carbon::SUNDAY)), not MySQL DAYOFWEEK() —
     * confirmed against real production data already in this app
     * (geo_sales_current period_start values) that Amazon's own weekly
     * grain is Sunday-aligned, matching the weekly costs' period_start
     * convention this joins against. Computed in PHP so this runs
     * identically on MySQL (production) and SQLite (the test suite).
     */
    public function testPoVolumeCorrelation(array $lagWeeks = [0, 2, 4, 6, 8, 12]): array
    {
        $ppmRows = DB::table('amazon_weekly_costs')
            ->whereNotNull('net_ppm')->where('shipped_units', '>', 0)
            ->select('asin', 'period_start', 'net_ppm')->get();

        $ppmByAsinWeek = [];
        foreach ($ppmRows as $r) {
            $ppmByAsinWeek[$r->asin][(string) $r->period_start] = (float) $r->net_ppm;
        }

        try {
            $paramVersionId = $this->classifier->currentParams()->id;
        } catch (Throwable) {
            $paramVersionId = null;
        }

        $poByAsinWeek = [];
        $maxPoWeek = null;
        if ($paramVersionId !== null) {
            $lines = $this->algorithmicLinesQuery($paramVersionId)
                ->selectRaw('l.asin as asin, l.order_date as order_date, l.requested_quantity as requested_quantity')
                ->get();
            foreach ($lines as $line) {
                $weekStart = Carbon::parse($line->order_date)->startOfWeek(Carbon::SUNDAY)->toDateString();
                $poByAsinWeek[$line->asin][$weekStart] = ($poByAsinWeek[$line->asin][$weekStart] ?? 0) + (int) $line->requested_quantity;
                if ($maxPoWeek === null || $weekStart > $maxPoWeek) {
                    $maxPoWeek = $weekStart;
                }
            }
        }

        $results = [];
        foreach ($lagWeeks as $lag) {
            $ppmVals = [];
            $poVals = [];
            foreach ($ppmByAsinWeek as $asin => $weeks) {
                foreach ($weeks as $weekStart => $ppm) {
                    $targetWeek = Carbon::parse($weekStart)->addWeeks($lag)->toDateString();
                    if ($maxPoWeek !== null && $targetWeek > $maxPoWeek) {
                        continue; // don't treat "hasn't happened yet" as zero
                    }
                    $ppmVals[] = $ppm;
                    $poVals[] = $poByAsinWeek[$asin][$targetWeek] ?? 0;
                }
            }
            $corr = $this->pearson($ppmVals, $poVals);
            $results[] = ['lag_weeks' => $lag, 'r' => $corr['r'] ?? null, 'n' => $corr['n'] ?? count($ppmVals)];
        }

        $best = null;
        foreach ($results as $res) {
            if ($res['r'] === null) {
                continue;
            }
            if ($best === null || abs($res['r']) > abs($best['r'])) {
                $best = $res;
            }
        }

        $verdict = 'no_relationship';
        if ($best !== null && $best['n'] >= 30) {
            if ($best['r'] >= 0.3) {
                $verdict = 'notable_positive'; // low PPM level precedes/coincides with low PO volume
            } elseif ($best['r'] <= -0.3) {
                $verdict = 'notable_negative'; // unexpected direction — worth a closer look, not assumed
            } else {
                $verdict = 'weak_or_none';
            }
        }

        return ['by_lag' => $results, 'best' => $best, 'verdict' => $verdict];
    }

    /**
     * Cost-increase readiness — models the PPM impact of a proposed
     * shippedCogs increase, holding Amazon's retail price, current funding,
     * and current promo discount constant. That assumption is stated
     * plainly because it's the honest boundary of what this can model: it
     * answers "does this ASIN have room to absorb OUR cost going up," not
     * "what will Amazon actually do" (they may also move ASP or funding in
     * response).
     */
    public function getCostIncreaseReadiness(array $positionRows, PpmParams $params): array
    {
        $positionByAsin = collect($positionRows)->keyBy('asin');
        $scenarios = PpmCostScenario::where('is_active', true)->orderByDesc('effective_from')->get();

        $rows = [];
        foreach ($scenarios as $scenario) {
            $pos = $positionByAsin->get($scenario->asin);
            if ($pos === null || $pos['acu'] === null) {
                continue;
            }
            $rows[] = $this->buildReadinessRow($pos, (float) $scenario->proposed_new_cost, $scenario);
        }

        return [
            'rows' => $rows,
            'critical_threshold_pct' => (float) $params->ppm_critical_threshold_pct,
            'warning_threshold_pct' => (float) $params->ppm_warning_threshold_pct,
        ];
    }

    public function buildReadinessRow(array $pos, float $proposedNewCost, ?PpmCostScenario $scenario = null): array
    {
        // Recover contra-per-unit and avg-sales-discount from the position row's stored
        // net_ppm/unsupported_ppm/asp rather than re-querying — funding_lift = net_ppm - unsupported_ppm,
        // and contra_per_unit = funding_lift * asp; avg_sales_discount is folded back out of net_ppm itself.
        $asp = $pos['asp'];
        $currentAcu = $pos['acu'];
        $currentPpm = $pos['net_ppm'];
        if ($asp === null || $asp <= 0 || $currentAcu === null || $currentPpm === null) {
            return ['asin' => $pos['asin'], 'sku' => $pos['sku'], 'title' => $pos['title'], 'error' => 'insufficient_data'];
        }
        $contraPerUnit = ($pos['funding_lift'] ?? 0) * $asp;
        // avg_sales_discount solved from: currentPpm = (asp - currentAcu + contraPerUnit - discount)/asp
        $avgDiscount = $asp - $currentAcu + $contraPerUnit - ($currentPpm * $asp);

        $modeledPpm = $this->formula($asp, $proposedNewCost, $contraPerUnit, $avgDiscount);
        $costDeltaPerUnit = $proposedNewCost - $currentAcu;

        return [
            'asin' => $pos['asin'], 'sku' => $pos['sku'], 'title' => $pos['title'],
            'current_acu' => $currentAcu, 'proposed_acu' => $proposedNewCost, 'cost_delta_per_unit' => $costDeltaPerUnit,
            'current_ppm' => $currentPpm, 'modeled_ppm' => $modeledPpm,
            'modeled_ppm_change_pts' => $modeledPpm !== null ? ($modeledPpm - $currentPpm) * 100 : null,
            'risk_band' => $pos['risk_band'], 'scenario' => $scenario,
        ];
    }

    /**
     * Our margin vs. Amazon's margin, side by side. Reuses
     * NrpService::getResidualByAsin() for our side and this service's
     * position rows for theirs — neither tool produces this view alone.
     *
     * "Our healthy" = net_per_unit > 0, NOT net_per_unit > products.cost.
     * Confirmed in the legacy build: products.cost is the wholesale/PO
     * price we charge Amazon (it matches ACU — shippedCogs/unit — almost
     * exactly across the catalog), the same basis net_per_unit is already
     * derived FROM by subtracting contra-COGS. Comparing net_per_unit
     * against that same basis is close to a tautology — it fires as soon
     * as ANY contra-COGS deduction exists, which is virtually always, not
     * when something is actually wrong. net_per_unit > 0 is the honest
     * floor this data can support: it only fails when Amazon's deductions
     * exceed the ENTIRE wholesale price, a real and rare signal. No
     * separate landed-cost figure exists in this system to compare against
     * instead — consistent with NRP's own "no internal funding/cost table,
     * Amazon data only" design decision.
     */
    public function getMarginQuadrant(array $positionRows, string $periodStart, string $periodEnd): array
    {
        $ourRows = collect($this->nrp->getResidualByAsin($periodStart, $periodEnd))->keyBy('asin');
        $params = $this->currentParams();
        $warningFrac = (float) $params->ppm_warning_threshold_pct / 100;

        $rows = [];
        foreach ($positionRows as $pos) {
            $our = $ourRows->get($pos['asin']);
            if ($our === null || $pos['net_ppm'] === null || $our['net_per_unit'] === null) {
                continue;
            }
            $ourHealthy = $our['net_per_unit'] > 0;
            $theirHealthy = $pos['net_ppm'] >= $warningFrac;

            if ($ourHealthy && $theirHealthy) {
                $quadrant = 'both_healthy';
            } elseif ($ourHealthy && ! $theirHealthy) {
                $quadrant = 'ordering_risk';
            } elseif (! $ourHealthy && $theirHealthy) {
                $quadrant = 'cost_increase_candidate';
            } else {
                $quadrant = 'rationalization_candidate';
            }

            $rows[] = [
                'asin' => $pos['asin'], 'sku' => $pos['sku'], 'title' => $pos['title'],
                'our_net_per_unit' => $our['net_per_unit'],
                'our_wholesale_price' => $our['cogs'] !== null ? (float) $our['cogs'] : null, // context only, not the health test
                'their_net_ppm' => $pos['net_ppm'], 'their_risk_band' => $pos['risk_band'],
                'quadrant' => $quadrant,
            ];
        }

        return $rows;
    }

    /**
     * Alert conditions per ASIN, computed live from position rows — no
     * separate alert-history storage (the weekly data is already kept in
     * Phase 1's weekly costs).
     */
    public function getAlerts(array $positionRows, PpmParams $params): array
    {
        $alerts = [];
        foreach ($positionRows as $r) {
            if (! $r['reliable']) {
                continue; // volume floor — no alert fires below it, ever
            }
            $fired = [];
            if ($r['risk_band'] === 'critical') {
                $fired[] = ['type' => 'ppm_critical', 'detail' => 'Net PPM at or below critical threshold.'];
            } elseif ($r['risk_band'] === 'warning') {
                $fired[] = ['type' => 'ppm_warning', 'detail' => 'Net PPM at or below warning threshold.'];
            }
            if ($r['unsupported_ppm'] !== null && $r['unsupported_ppm'] < 0) {
                $fired[] = ['type' => 'unsupported_negative', 'detail' => 'Only profitable to Amazon because of our funding.'];
            }
            if ($r['decline_rate_pct'] !== null && $r['decline_rate_pct'] <= -1 * (float) $params->decline_rate_threshold_pct) {
                $fired[] = [
                    'type' => 'declining_trend',
                    'detail' => 'Net PPM down '.number_format(abs($r['decline_rate_pct']), 1).'% vs. prior window, driven by: '.($r['primary_driver_label'] ?? 'unknown'),
                ];
            }
            if (! empty($fired)) {
                $alerts[] = ['asin' => $r['asin'], 'sku' => $r['sku'], 'title' => $r['title'], 'fired' => $fired];
            }
        }

        return $alerts;
    }
}
