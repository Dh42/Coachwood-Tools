<?php

namespace App\Services\Nrp;

use App\Models\NrpCostCurrent;
use App\Models\NrpDeductionRate;
use App\Models\NrpParams;
use App\Models\Product;
use App\Services\PurchaseOrders\PoClassificationService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Net Realized Price — what Amazon actually pays us per unit after PO cost
 * concessions (exact, from our own PO data) and contra-COGS deductions
 * (decomposed from Amazon's own reported figures).
 *
 * Ported from the old app. Its weekly Data Kiosk pull (runPull, ingestJsonl,
 * refreshCurrentTable, the backfill) is replaced by Phase 1's weekly costs:
 * NrpCostCurrent reads them through the `amazon_weekly_costs` view, under
 * the old column names. The calculations below are unchanged.
 */
class NrpService
{
    public function __construct(
        private PoClassificationService $classifier,
    ) {}

    /** @return array<string, NrpDeductionRate> keyed by rate_key, ordered by display_order */
    public function currentRates(): array
    {
        $latestIds = DB::table('nrp_deduction_rates')
            ->selectRaw('MAX(id) as id')
            ->groupBy('rate_key')
            ->pluck('id');

        return NrpDeductionRate::whereIn('id', $latestIds)->orderBy('display_order')->get()->keyBy('rate_key')->all();
    }

    public function currentParams(): NrpParams
    {
        $params = NrpParams::query()->orderByDesc('effective_from')->orderByDesc('id')->first();

        if (! $params) {
            throw new RuntimeException('No Net Realized Price parameters found — insert an initial row into nrp_params first.');
        }

        return $params;
    }

    /**
     * Applies the deduction rates to a gross shippedCogs figure. Rates
     * process in display_order; a 'running_remainder' rate computes
     * against whatever's left after every prior deduction, while a
     * 'gross' rate always computes against the original $shippedCogs but
     * still reduces the shared remainder for whichever rates come after
     * it. This makes "all gross" (parallel, sums to the flat rate total)
     * and "all running_remainder in order" (sequential) the two clean
     * extremes, with anything mixed in between behaving predictably.
     *
     * @param  array<string, NrpDeductionRate>  $rates
     */
    public function computeModeledFixed(float $shippedCogs, array $rates): array
    {
        $remainder = $shippedCogs;
        $breakdown = [];
        $total = 0.0;

        foreach ($rates as $rate) {
            $base = $rate->base_type === 'running_remainder' ? $remainder : $shippedCogs;
            $amount = $base * (float) $rate->rate_pct / 100;
            $breakdown[$rate->rate_key] = ['pct' => (float) $rate->rate_pct, 'base_type' => $rate->base_type, 'base_amount' => $base, 'amount' => $amount];
            $remainder -= $amount;
            $total += $amount;
        }

        return ['total' => $total, 'breakdown' => $breakdown, 'effective_pct' => $shippedCogs > 0 ? $total / $shippedCogs * 100 : null];
    }

    /**
     * Net realized price per ASIN over a period, from the weekly costs
     * (Amazon's own reported figures) decomposed via the rate boxes — all
     * ASINs in one query, not a per-ASIN loop (the N+1 pattern already
     * proven expensive porting Geo Sales Intelligence).
     */
    public function getResidualByAsin(string $periodStart, string $periodEnd): array
    {
        $rates = array_values($this->currentRates());
        $products = Product::all()->keyBy('asin');

        $rows = NrpCostCurrent::query()
            ->selectRaw('asin, SUM(shipped_units) as units, SUM(shipped_revenue) as revenue, SUM(shipped_cogs) as shipped_cogs, SUM(effective_contra_cogs) as effective_contra_cogs')
            ->where('period_start', '>=', $periodStart)->where('period_start', '<=', $periodEnd)
            ->groupBy('asin')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $shippedCogs = (float) $r->shipped_cogs;
            $units = (int) $r->units;
            $actualContraCogs = (float) $r->effective_contra_cogs;
            $modeled = $this->computeModeledFixed($shippedCogs, $rates);
            $residual = $actualContraCogs - $modeled['total'];
            $netRevenue = $shippedCogs - $actualContraCogs;
            $p = $products[$r->asin] ?? null;

            $out[] = [
                'asin' => $r->asin, 'sku' => $p?->sku, 'title' => $p?->title,
                'units' => $units, 'revenue' => (float) $r->revenue, 'shipped_cogs' => $shippedCogs,
                'modeled_fixed' => $modeled['total'], 'actual_contra_cogs' => $actualContraCogs, 'residual' => $residual,
                'net_revenue' => $netRevenue, 'net_per_unit' => $units > 0 ? $netRevenue / $units : null,
                // cost = what Amazon pays us (PPM's "our wholesale price");
                // our_cogs = what the product actually costs us to make.
                'cogs' => $p?->cost, 'our_cogs' => $p?->cogs,
            ];
        }
        usort($out, fn ($a, $b) => $b['units'] <=> $a['units']);

        return $out;
    }

    /**
     * Splits net realized price by PO buy type. The PO cost concession
     * side is exact (our own VcPoLine.cost, already net of whatever we
     * negotiated on that PO); contra-COGS only comes from Amazon at ASIN
     * grain, not per-PO, so it's allocated pro-rata across buy types by
     * unit share within each ASIN/period. Every returned row is honest
     * about which half is exact vs. allocated — never blend them without
     * saying so.
     *
     * Buy-type rollup reuses PoClassificationService's override
     * resolution rather than a third inline copy of it — legacy's own
     * comment admits it duplicated this logic here because "that page
     * computes it inline rather than exposing a function"; this port
     * consolidates it instead, the same way Marketplace Forecast's
     * bulk-buy candidate ranking and BTR derivation already do.
     */
    public function getBuyTypeSplit(string $periodStart, string $periodEnd): array
    {
        $paramVersionId = null;
        try {
            $paramVersionId = $this->classifier->currentParams()->id;
        } catch (\Throwable) {
            // No classification params configured yet — proceed with no
            // line_classification join; every PO falls back to 'algorithmic'
            // unless overridden.
        }

        // The has_bulk_buy expression must only reference the lc alias when
        // it's actually joined — with no classification params configured,
        // $paramVersionId is null, no join happens, and every PO falls back
        // to 'algorithmic' unless overridden.
        $hasBulkBuyExpr = $paramVersionId !== null
            ? "MAX(CASE WHEN lc.line_classification = 'bulk_buy' THEN 1 ELSE 0 END) as has_bulk_buy"
            : '0 as has_bulk_buy';

        $rows = DB::table('amazon_po_lines_latest as l')
            ->when($paramVersionId !== null, fn ($q) => $q->leftJoin('po_line_classification as lc', function ($j) use ($paramVersionId) {
                $j->on('lc.po_number', '=', 'l.po_number')->on('lc.asin', '=', 'l.asin')->where('lc.parameter_version_id', $paramVersionId);
            }))
            ->whereNotNull('l.cost')
            ->where('l.order_date', '>=', $periodStart)->where('l.order_date', '<=', $periodEnd)
            ->groupBy('l.po_number', 'l.asin')
            ->selectRaw("l.po_number, l.asin, SUM(l.requested_quantity) as po_units, SUM(l.cost * l.requested_quantity) as po_cost_total, {$hasBulkBuyExpr}")
            ->get();

        $overridesByPo = $this->classifier->activeOverridesMap();

        $byAsinType = [];
        foreach ($rows as $r) {
            $computed = $r->has_bulk_buy ? 'bulk_buy' : 'algorithmic';
            $type = array_key_exists($r->po_number, $overridesByPo) ? ($overridesByPo[$r->po_number] ?? $computed) : $computed;
            $asin = $r->asin;
            $byAsinType[$asin][$type]['units'] = ($byAsinType[$asin][$type]['units'] ?? 0) + (int) $r->po_units;
            $byAsinType[$asin][$type]['cost_total'] = ($byAsinType[$asin][$type]['cost_total'] ?? 0.0) + (float) $r->po_cost_total;
        }

        $asinActuals = NrpCostCurrent::query()
            ->selectRaw('asin, SUM(shipped_units) as units, SUM(shipped_cogs) as shipped_cogs, SUM(effective_contra_cogs) as effective_contra_cogs')
            ->where('period_start', '>=', $periodStart)->where('period_start', '<=', $periodEnd)
            ->groupBy('asin')->get()->keyBy('asin');

        $products = Product::all()->keyBy('asin');

        $byAsinRows = [];
        foreach ($byAsinType as $asin => $types) {
            $actual = $asinActuals[$asin] ?? null;
            if ($actual === null) {
                continue; // no shipped data this period for this ASIN — nothing to allocate against
            }
            $actualContraCogs = (float) $actual->effective_contra_cogs;
            $totalPoUnits = array_sum(array_column($types, 'units'));
            if ($totalPoUnits <= 0) {
                continue;
            }

            foreach ($types as $type => $t) {
                if ($t['units'] <= 0) {
                    continue;
                }
                $share = $t['units'] / $totalPoUnits;
                $allocatedContraCogs = $actualContraCogs * $share;
                $poUnitCost = $t['cost_total'] / $t['units'];
                $p = $products[$asin] ?? null;
                $byAsinRows[] = [
                    'asin' => $asin, 'sku' => $p?->sku, 'title' => $p?->title,
                    'buy_type' => $type, 'po_units' => $t['units'], 'po_cost_total' => $t['cost_total'], 'po_unit_cost' => $poUnitCost,
                    'allocated_contra_cogs' => $allocatedContraCogs, 'allocation_share' => $share,
                    'net_per_unit' => $poUnitCost - ($allocatedContraCogs / $t['units']),
                ];
            }
        }
        usort($byAsinRows, fn ($a, $b) => $b['po_units'] <=> $a['po_units']);

        $summary = [];
        foreach ($byAsinRows as $r) {
            $type = $r['buy_type'];
            $summary[$type]['po_units'] = ($summary[$type]['po_units'] ?? 0) + $r['po_units'];
            $summary[$type]['po_cost_total'] = ($summary[$type]['po_cost_total'] ?? 0.0) + $r['po_cost_total'];
            $summary[$type]['allocated_contra_cogs'] = ($summary[$type]['allocated_contra_cogs'] ?? 0.0) + $r['allocated_contra_cogs'];
        }
        foreach ($summary as $type => &$s) {
            $s['buy_type'] = $type;
            $s['po_unit_cost'] = $s['po_units'] > 0 ? $s['po_cost_total'] / $s['po_units'] : null;
            $s['net_per_unit'] = $s['po_units'] > 0 ? ($s['po_cost_total'] - $s['allocated_contra_cogs']) / $s['po_units'] : null;
        }
        unset($s);
        usort($summary, fn ($a, $b) => $b['po_units'] <=> $a['po_units']);

        return ['summary' => array_values($summary), 'by_asin' => $byAsinRows];
    }

    /**
     * Forward-modeling bulk buy scenario calculator — the one thing the
     * Data Kiosk can never do (it only reports what already happened), so
     * this is pure PHP math over the same rate boxes, no new data source.
     *
     * Models three real costs of a bulk buy, not just the headline
     * discount: (1) the discount itself in total dollars, (2) the
     * additional co-op liability from concentrating a large volume into
     * one purchase — compared against what a single normal-cadence PO's
     * co-op bill would be, since this is a liability-concentration
     * effect, not a permanent cost increase, and (3) pull-forward — how
     * many months of normal demand this buy covers, shown as a timing
     * disclosure (regular POs displaced afterward), not a fabricated
     * dollar figure.
     *
     * @param  array<string, NrpDeductionRate>  $rates
     */
    public function bulkBuyScenario(array $rates, float $unitCost, float $discountPct, int $bulkUnits, float $regularMonthlyVelocity, ?float $regularPoUnits = null): array
    {
        $regularPoUnits ??= $regularMonthlyVelocity;

        $costBulkPerUnit = $unitCost * (1 - $discountPct / 100);
        $modeledRegular = $this->computeModeledFixed($unitCost, $rates);
        $modeledBulk = $this->computeModeledFixed($costBulkPerUnit, $rates);
        $netRegularPerUnit = $unitCost - $modeledRegular['total'];
        $netBulkPerUnit = $costBulkPerUnit - $modeledBulk['total'];
        $pctBelowBaseCost = $unitCost > 0 ? ($unitCost - $netBulkPerUnit) / $unitCost * 100 : null;

        $totalBulkPoCost = $costBulkPerUnit * $bulkUnits;
        $totalRegularPoCost = $unitCost * $regularPoUnits;
        $coopBulk = $this->computeModeledFixed($totalBulkPoCost, $rates)['breakdown']['coop']['amount'] ?? 0.0;
        $coopRegular = $this->computeModeledFixed($totalRegularPoCost, $rates)['breakdown']['coop']['amount'] ?? 0.0;

        $monthsCovered = $regularMonthlyVelocity > 0 ? $bulkUnits / $regularMonthlyVelocity : null;
        $discountCostTotal = ($unitCost - $costBulkPerUnit) * $bulkUnits;

        return [
            'unit_cost' => $unitCost, 'discount_pct' => $discountPct, 'cost_bulk_per_unit' => $costBulkPerUnit,
            'net_regular_per_unit' => $netRegularPerUnit, 'net_bulk_per_unit' => $netBulkPerUnit, 'pct_below_base_cost' => $pctBelowBaseCost,
            'cost_1_discount_total' => $discountCostTotal,
            'cost_2_coop_on_bulk_po' => $coopBulk, 'cost_2_coop_on_regular_po' => $coopRegular, 'cost_2_coop_delta' => $coopBulk - $coopRegular,
            'cost_3_months_covered' => $monthsCovered,
            'cost_3_regular_pos_displaced' => $regularPoUnits > 0 && $monthsCovered !== null ? $bulkUnits / $regularPoUnits : null,
        ];
    }
}
