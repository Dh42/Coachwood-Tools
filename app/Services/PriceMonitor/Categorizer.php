<?php

namespace App\Services\PriceMonitor;

use App\Models\ScanRun;

/**
 * Shared product categorization logic — used by both the dashboard (today's
 * snapshot) and trends (historical, one day at a time). Keeping this in one
 * place means "what counts as a regional gap" can only ever mean one thing
 * across the whole tool. Ported verbatim from the legacy categorize.php.
 */
final class Categorizer
{
    public const DISCOUNT_THRESHOLD = 0.10; // 10%+ off list price -> "discounted"

    public const SLOW_SHIPPING_DAYS = 3; // delivery estimate further out than this -> flagged

    public const REGIONAL_GAP_DAYS = 4; // delivery-day spread across provinces this wide -> flagged as a gap on its own

    public const NEAR_COST_THRESHOLD_PCT = 10.0; // 0%-10% markup over cost -> "near cost" (thin margin, distinct from belowcost's <0%)

    /**
     * The 8 trend categories in display order, with their chart label and
     * accent color. The 5 "concerning" categories keep the exact colors
     * already shipped in the legacy tally row (validated together as a set);
     * the 3 calmer ones (ok/none/blocked) deliberately use plain ink rather
     * than inventing 3 more identity hues, since 8 categorical colors can
     * never be made pairwise colorblind-distinguishable in an all-pairs
     * context. Every chart also carries its own permanent text label, which
     * is what actually disambiguates it, not the color.
     */
    public const TREND_CATEGORIES = [
        'gap' => ['label' => 'Regional gaps', 'color' => '#a82f8a'],
        'belowcost' => ['label' => 'Below cost (any)', 'color' => '#c8341f'],
        'nearcost' => ['label' => 'Near cost (any)', 'color' => '#c26b1f'],
        'discounted' => ['label' => '10%+ off (any)', 'color' => '#a8890c'],
        'slow' => ['label' => 'Slow shipping (any)', 'color' => '#2f5fa8'],
        'thirdparty' => ['label' => 'Not sold by Amazon.ca (any)', 'color' => '#0e8a6a'],
        'ok' => ['label' => 'Acceptable range', 'color' => '#5c6370'],
        'none' => ['label' => 'Fully unavailable', 'color' => '#5c6370'],
        'blocked' => ['label' => 'Bot-checked (any)', 'color' => '#5c6370'],
    ];

    /**
     * Loads every observation for one run, grouped by product (keyed by
     * ASIN), in the same shape computeFlags()/categoriesFor() expect.
     *
     * Phase 2: reads price_observations, not the old price_checks. A cell's
     * `status` is the observation's `evaluation`, the old app's judgement
     * (ok, discounted, belowcost, nooffer, blocked, nodata), so every flag
     * below means exactly what it did in the old app.
     *
     * @return array<string, array{asin:string, sku:string, title:string, list:?float, cost:?float, cells: array<string, array>}>
     */
    public static function loadProductsForRun(ScanRun $run): array
    {
        $products = [];

        $rows = $run->observations()
            ->join('products', 'products.id', '=', 'price_observations.product_id')
            ->orderBy('products.title')
            ->select('price_observations.*', 'products.asin', 'products.sku', 'products.title', 'products.list_price', 'products.cost')
            ->get();

        foreach ($rows as $row) {
            $asin = $row->asin;
            if (! isset($products[$asin])) {
                $products[$asin] = [
                    'id' => (int) $row->product_id, // Phase 2: for the link to the product's timeline
                    'asin' => $asin,
                    'sku' => $row->sku,
                    'title' => $row->title,
                    'list' => $row->list_price !== null ? (float) $row->list_price : null,
                    'cost' => $row->cost !== null ? (float) $row->cost : null,
                    'cells' => [],
                ];
            }
            $products[$asin]['cells'][$row->province_code] = [
                'status' => $row->evaluation,
                'price' => $row->price !== null ? (float) $row->price : null,
                'seller' => $row->seller,
                'delivery_text' => $row->delivery_text,
                'delivery_days' => $row->delivery_days,
                'discount_pct' => $row->discount_pct !== null ? (float) $row->discount_pct : null,
                'over_cost_pct' => $row->over_cost_pct !== null ? (float) $row->over_cost_pct : null,
            ];
        }

        return $products;
    }

    /**
     * True when a cell's price sits at cost up to (but not past)
     * NEAR_COST_THRESHOLD_PCT over cost — thin margin, but not yet
     * "belowcost" (which is strictly negative over_cost_pct). Exposed as a
     * helper, not just inlined in computeFlags(), so the per-cell highlight
     * in dashboard.blade.php uses the exact same boundary rather than a
     * second copy of the threshold.
     */
    public static function isNearCost(?float $overCostPct): bool
    {
        return $overCostPct !== null && $overCostPct >= 0 && $overCostPct < self::NEAR_COST_THRESHOLD_PCT;
    }

    /**
     * Mirrors the legacy flagsFor(): per-product flags across whatever
     * provinces were checked. Bot-checked cells are excluded from the "known"
     * set — a bot check tells us nothing about real availability.
     */
    public static function computeFlags(array $product): array
    {
        $known = array_filter($product['cells'], fn ($c) => $c['status'] !== 'blocked');
        $priced = array_filter($known, fn ($c) => $c['price'] !== null);

        $allPriced = count($known) > 0 && count($priced) === count($known);
        $nonePriced = count($known) > 0 && count($priced) === 0;

        // Regional gap, two signals since Amazon never tells us warehouse-level
        // stock directly: (a) some provinces have no offer at all while others
        // do — a hard "not available here" signal, or (b) the delivery estimate
        // spread across provinces that ARE priced is wide enough that one
        // region is probably thin on stock even though it still has a buy box.
        $noOfferGap = count($priced) > 0 && count($priced) < count($known);
        $days = array_values(array_filter(array_map(fn ($c) => $c['delivery_days'], $priced), fn ($d) => $d !== null));
        $slowShipGap = count($days) >= 2 && (max($days) - min($days)) >= self::REGIONAL_GAP_DAYS;

        return [
            'anyBelowCost' => (bool) array_filter($known, fn ($c) => $c['status'] === 'belowcost'),
            'anyNearCost' => (bool) array_filter($known, fn ($c) => self::isNearCost($c['over_cost_pct'])),
            'anyDiscounted' => (bool) array_filter($known, fn ($c) => $c['status'] === 'discounted'),
            'allPriced' => $allPriced,
            'nonePriced' => $nonePriced,
            'gap' => $noOfferGap || $slowShipGap,
            'anySlowShipping' => (bool) array_filter($priced, fn ($c) => $c['delivery_days'] !== null && $c['delivery_days'] > self::SLOW_SHIPPING_DAYS),
            'anyThirdParty' => (bool) array_filter($priced, fn ($c) => $c['seller'] && $c['seller'] !== 'Amazon.ca'),
            'anyBlocked' => (bool) array_filter($product['cells'], fn ($c) => $c['status'] === 'blocked'),
        ];
    }

    public static function isFlagged(array $f): bool
    {
        return $f['anyBelowCost'] || $f['anyNearCost'] || $f['anyDiscounted'] || $f['gap'] || $f['anySlowShipping'] || $f['anyThirdParty'];
    }

    /**
     * Category keys a product belongs to — drives tally counts, each row's
     * data-cats attribute (click-to-filter), and the daily trend series.
     */
    public static function categoriesFor(array $f): array
    {
        $cats = [];
        if ($f['gap']) {
            $cats[] = 'gap';
        }
        if ($f['anyBelowCost']) {
            $cats[] = 'belowcost';
        }
        if ($f['anyNearCost']) {
            $cats[] = 'nearcost';
        }
        if ($f['anyDiscounted']) {
            $cats[] = 'discounted';
        }
        if ($f['anySlowShipping']) {
            $cats[] = 'slow';
        }
        if ($f['anyThirdParty']) {
            $cats[] = 'thirdparty';
        }
        if ($f['allPriced'] && ! $f['anyBelowCost'] && ! $f['anyNearCost'] && ! $f['anyDiscounted'] && ! $f['gap']) {
            $cats[] = 'ok';
        }
        if ($f['nonePriced']) {
            $cats[] = 'none';
        }
        if ($f['anyBlocked']) {
            $cats[] = 'blocked';
        }

        return $cats;
    }
}
