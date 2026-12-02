<?php

namespace App\Services\DealFunding;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Unit-weighted Amazon.ca selling price per product, and a per-SKU funding
 * guide for 15/20/25%-off deals.
 *
 * Selling price comes from Phase 1's weekly costs (the `amazon_weekly_costs`
 * view, the old app's `nrp_cost_current`) — shipped units and shipped revenue at the price
 * Amazon charged the customer. ASP over a window is total revenue ÷ total
 * units, so a high-volume week at a low price weighs more than a quiet week
 * at full price. Weekly is the finest grain stored, so a week where Amazon
 * changed price mid-week shows as a blend of the two.
 *
 * Funding model: Amazon asks for enough funding to keep its own margin on
 * the deal at a target it's protecting. With C = what Amazon pays us per
 * unit, P = deal price and m = that target margin:
 *
 *     funding per unit = C − P × (1 − m)
 *
 * m is the unknown. Each logged past ask back-solves to the m Amazon was
 * protecting at the time (impliedMargin()); the guide uses the median of a
 * SKU's own recent asks, else the median across its product type.
 *
 * Promotion actuals (spec 12.2) count as asks too: each promotion on an ASIN
 * in Amazon's promotion report with funding spent and units sold gives the
 * funding per unit (amount spent ÷ units) and the deal price (revenue ÷
 * units) Amazon actually ran, against what Amazon paid us per unit that week
 * (weekly costs, else the product's cost). See promotionAsks().
 *
 * With no asks to learn from, m defaults to Amazon's current margin at the
 * window's ASP (Amazon keeps its margin %), never below DEFAULT_MARGIN_FLOOR.
 * Checked against the real Oct 2026 Prime Big Deal Days agreement (34 ASINs
 * with a sale price seen by Price Monitor): median error −0%, 22/34 within
 * 25% of the actual ask. With ASP as the reference, that works out to
 * funding ≈ % off ASP × our cost. Asks look non-linear when the discount is
 * measured against list or the pre-sale price instead of what Amazon had
 * actually been selling at; measured that way the same model was off by a
 * median $3.51. The floor covers products Amazon had been selling at or
 * below cost, where it asked for more than "keep the current margin" would
 * (it won't run a deal at a loss). A first version defaulted to "we fund
 * the whole cut from ASP" instead; that ran a median 10% high on the same
 * agreement, worst on high-margin products.
 */
class DealFundingService
{
    public const TIERS = [15, 20, 25];

    public const WINDOWS = [30, 60, 90];

    public const REFERENCES = [
        'asp' => '90-day ASP',
        'median' => 'Median weekly price',
        'list' => 'List price',
        'low30' => '30-day Amazon.ca low',
    ];

    /** Lowest margin the no-history default assumes Amazon will accept on a deal — see the class docblock. */
    public const DEFAULT_MARGIN_FLOOR = 0.05;

    /** How many of a SKU's most recent asks feed its calibrated margin. */
    private const ASKS_PER_SKU = 5;

    public static function fundingPerUnit(float $cost, float $dealPrice, float $targetMargin): float
    {
        return max(0.0, $cost - $dealPrice * (1 - $targetMargin));
    }

    /** The margin Amazon was protecting on a past ask — the inverse of fundingPerUnit(). */
    public static function impliedMargin(float $cost, float $dealPrice, float $fundingPerUnit): ?float
    {
        if ($dealPrice <= 0) {
            return null;
        }

        return 1 - ($cost - $fundingPerUnit) / $dealPrice;
    }

    /**
     * @return array{rows: list<array>, unsold_count: int, window: ?array{start: string, end: string, weeks: int}}
     */
    public function report(int $days = 90, string $reference = 'asp'): array
    {
        $latestEnd = DB::table('amazon_weekly_costs')->max('period_end');
        if ($latestEnd === null) {
            return ['rows' => [], 'unsold_count' => 0, 'window' => null];
        }

        // Anchored on the newest week actually pulled, not today — Data
        // Kiosk lags about a week. Rounded to whole weeks, since that's the
        // stored grain: 90 days → 13 weeks, 60 → 9, 30 → 4.
        $windowEnd = Carbon::parse($latestEnd);
        $windowStart = $windowEnd->copy()->subDays((int) round($days / 7) * 7 - 1);

        $weekly = DB::table('amazon_weekly_costs')
            ->where('period_start', '>=', $windowStart->toDateString())
            ->where('period_end', '<=', $windowEnd->toDateString())
            ->orderBy('period_start')
            ->get(['asin', 'period_start', 'period_end', 'shipped_units', 'shipped_revenue'])
            ->groupBy('asin');

        $weekCount = $weekly->flatten(1)->pluck('period_start')->unique()->count();

        $products = DB::table('products')->where('active', true)->get(['id', 'asin', 'sku', 'title', 'type', 'list_price', 'cost']);
        $low30 = $this->thirtyDayLows();
        $asksByAsin = DB::table('deal_funding_asks')->get()->concat($this->promotionAsks($products->pluck('cost', 'asin')))
            ->sortByDesc(fn ($a) => $a->event_date.'|'.str_pad((string) $a->id, 10, '0', STR_PAD_LEFT))->values()->groupBy('asin');
        $typeByAsin = $products->pluck('type', 'asin');
        $typeMargins = $this->typeMargins($asksByAsin, $typeByAsin);

        $rows = [];
        foreach ($products as $product) {
            if (! $weekly->has($product->asin)) {
                continue;
            }
            $rows[] = $this->buildRow($product, $weekly->get($product->asin, collect()), $low30[$product->id] ?? null, $asksByAsin->get($product->asin, collect()), $typeMargins[$product->type] ?? null, $reference, max($weekCount, 1) * 7);
        }

        usort($rows, fn ($a, $b) => $b['revenue'] <=> $a['revenue'] ?: strcmp($a['title'], $b['title']));

        return [
            'rows' => $rows,
            'unsold_count' => $products->count() - count($rows),
            'window' => $weekCount > 0
                ? ['start' => $weekly->flatten(1)->min('period_start'), 'end' => $weekly->flatten(1)->max('period_end'), 'weeks' => $weekCount]
                : null,
        ];
    }

    private function buildRow(object $product, Collection $weeks, ?float $low30, Collection $asks, ?array $typeMargin, string $reference, int $daysCovered): array
    {
        $units = (int) $weeks->sum('shipped_units');
        $revenue = (float) $weeks->sum('shipped_revenue');
        $asp = $units > 0 ? $revenue / $units : null;
        $cost = $product->cost !== null ? (float) $product->cost : null;

        $weekRows = $weeks->filter(fn ($w) => $w->shipped_units > 0)->map(fn ($w) => [
            'start' => $w->period_start,
            'end' => $w->period_end,
            'units' => (int) $w->shipped_units,
            'asp' => (float) $w->shipped_revenue / $w->shipped_units,
        ])->values();

        $currentMargin = ($asp !== null && $cost !== null && $asp > 0) ? 1 - $cost / $asp : null;
        [$targetMargin, $marginSource, $marginBasis] = $this->targetMargin($asks, $typeMargin, $currentMargin);

        $referencePrice = match ($reference) {
            'median' => $this->weightedMedian($weekRows),
            'list' => $product->list_price !== null ? (float) $product->list_price : null,
            'low30' => $low30,
            default => $asp,
        };

        $tiers = [];
        foreach (self::TIERS as $pct) {
            $deal = $referencePrice !== null ? round($referencePrice * (1 - $pct / 100), 2) : null;
            $funding = ($deal !== null && $cost !== null && $targetMargin !== null)
                ? round(self::fundingPerUnit($cost, $deal, $targetMargin), 2)
                : null;

            $tiers[$pct] = [
                'deal_price' => $deal,
                'funding_per_unit' => $funding,
                'pct_of_cost' => ($funding !== null && $cost > 0) ? $funding / $cost : null,
            ];
        }

        return [
            'asin' => $product->asin,
            'sku' => $product->sku,
            'title' => $product->title,
            'type' => $product->type,
            'list_price' => $product->list_price !== null ? (float) $product->list_price : null,
            'cost' => $cost,
            'units' => $units,
            'revenue' => $revenue,
            'asp' => $asp,
            'avg_daily_units' => $units / $daysCovered,
            'week_min' => $weekRows->min('asp'),
            'week_max' => $weekRows->max('asp'),
            'weeks' => $weekRows->all(),
            'price_bands' => $this->priceBands($weekRows, $units),
            'low30' => $low30,
            'current_margin' => $currentMargin,
            'target_margin' => $targetMargin,
            'margin_source' => $marginSource,
            'margin_basis' => $marginBasis,
            'reference_price' => $referencePrice,
            'tiers' => $tiers,
        ];
    }

    /**
     * Promotions Amazon ran with our funding, shaped like logged asks:
     * deal price = revenue ÷ units, funding = amount spent ÷ units, cost =
     * what Amazon paid us per unit in the week the promotion started.
     *
     * @param  Collection<string, mixed>  $costByAsin  products.cost, the fallback
     * @return Collection<int, object>
     */
    public function promotionAsks(Collection $costByAsin): Collection
    {
        $promotions = DB::table('promotion_performance')
            ->where('units_sold', '>', 0)->where('amount_spent', '>', 0)->where('revenue', '>', 0)->whereNotNull('start_at')
            ->whereNotIn('type', ['COUPON', 'PROMO_CODE'])
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'CANCELED'))
            ->get(['id', 'asin', 'promotion_name', 'start_at', 'units_sold', 'revenue', 'amount_spent']);
        if ($promotions->isEmpty()) {
            return collect();
        }
        $weekly = DB::table('amazon_weekly_costs')->whereIn('asin', $promotions->pluck('asin')->unique()->all())->where('shipped_units', '>', 0)
            ->where('period_end', '>=', substr((string) $promotions->min('start_at'), 0, 10))
            ->get(['asin', 'period_start', 'period_end', 'shipped_units', 'shipped_cogs'])->groupBy('asin');

        return $promotions->map(function ($p) use ($weekly, $costByAsin) {
            $day = substr((string) $p->start_at, 0, 10);
            $week = $weekly->get($p->asin, collect())->first(fn ($w) => $w->period_start <= $day && $w->period_end >= $day);
            $cost = $week !== null ? (float) $week->shipped_cogs / (int) $week->shipped_units : ($costByAsin[$p->asin] ?? null);

            return $cost === null ? null : (object) [
                'id' => 'promotion-'.$p->id, 'asin' => $p->asin, 'event_name' => (string) $p->promotion_name, 'event_date' => $day,
                'deal_price' => round((float) $p->revenue / (int) $p->units_sold, 2), 'funding_per_unit' => round((float) $p->amount_spent / (int) $p->units_sold, 2),
                'cost_at_time' => round((float) $cost, 2), 'source' => 'promotion',
            ];
        })->filter()->values();
    }

    /** @return array{0: ?float, 1: ?string, 2: ?int} margin, source ('sku'|'type'|'default'), number of asks it's based on */
    private function targetMargin(Collection $asks, ?array $typeMargin, ?float $currentMargin): array
    {
        $own = $asks->take(self::ASKS_PER_SKU)
            ->map(fn ($a) => self::impliedMargin((float) $a->cost_at_time, (float) $a->deal_price, (float) $a->funding_per_unit))
            ->filter(fn ($m) => $m !== null)
            ->values();

        if ($own->isNotEmpty()) {
            return [$own->median(), 'sku', $own->count()];
        }
        if ($typeMargin !== null) {
            return [$typeMargin['margin'], 'type', $typeMargin['count']];
        }
        if ($currentMargin !== null) {
            return [max($currentMargin, self::DEFAULT_MARGIN_FLOOR), 'default', null];
        }

        return [null, null, null];
    }

    /** @return array<string, array{margin: float, count: int}> median implied margin per product type, over every logged ask */
    private function typeMargins(Collection $asksByAsin, Collection $typeByAsin): array
    {
        $byType = [];
        foreach ($asksByAsin as $asin => $asks) {
            $type = $typeByAsin[$asin] ?? null;
            if ($type === null) {
                continue;
            }
            foreach ($asks as $a) {
                $m = self::impliedMargin((float) $a->cost_at_time, (float) $a->deal_price, (float) $a->funding_per_unit);
                if ($m !== null) {
                    $byType[$type][] = $m;
                }
            }
        }

        return collect($byType)->map(fn ($ms) => ['margin' => collect($ms)->median(), 'count' => count($ms)])->all();
    }

    /** Lowest Amazon.ca-sold price per product over the last 30 days, from Price Monitor's scrapes (`price_observations`, the old price_checks). */
    private function thirtyDayLows(): array
    {
        return DB::table('price_observations')
            ->where('seller', 'Amazon.ca')
            ->whereNotNull('price')
            ->where('observed_at', '>=', now()->subDays(30))
            ->groupBy('product_id')
            ->selectRaw('product_id, MIN(price) as low')
            ->pluck('low', 'product_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /** The weekly price at which half of the window's units had sold — closest stored proxy for a median price paid. */
    private function weightedMedian(Collection $weekRows): ?float
    {
        $total = $weekRows->sum('units');
        if ($total === 0) {
            return null;
        }

        $running = 0;
        foreach ($weekRows->sortBy('asp') as $w) {
            $running += $w['units'];
            if ($running * 2 >= $total) {
                return $w['asp'];
            }
        }

        return null;
    }

    /** Units grouped into whole-dollar price bands, highest price first. */
    private function priceBands(Collection $weekRows, int $totalUnits): array
    {
        return $weekRows
            ->groupBy(fn ($w) => (int) floor($w['asp']))
            ->map(fn ($ws, $floor) => [
                'from' => (int) $floor,
                'units' => $ws->sum('units'),
                'share' => $totalUnits > 0 ? $ws->sum('units') / $totalUnits : 0,
            ])
            ->sortByDesc('from')
            ->values()
            ->all();
    }
}
