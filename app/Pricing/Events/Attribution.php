<?php

namespace App\Pricing\Events;

use App\Pricing\Retail\RetailPriceStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What a price event may have matched (spec 10.8; Phase 2 plan step 7, and
 * step 6 for a2: docs/phase-2-step-6-plan.md). It proposes candidates with
 * their evidence and never claims to know Amazon's reason: the pages say
 * "consistent with", never "caused by". No probabilities.
 *
 * Checked in the spec's order, keeping every one that qualifies:
 * 1. promotion: a deal badge, coupon or promotion line on Amazon's own page
 *    in the 24 hours either side of the first new price; and
 *    funded_promotion: a promotion or coupon from Amazon's reports running
 *    across the change, or a Deal Funding ask dated within a day of it
 * 2. other_seller: another seller at or below Amazon's new price (price plus
 *    shipping) in the 48 hours before the first new price, from the offers
 *    API or as the page's buy-box seller
 * 3. retailer_price: a verified exact match's shopper price within the larger
 *    of $0.50 or 2% of Amazon's new price, seen before the first new price
 *    and no more than retailer_window_hours (72) before it
 * 4. retailer_pack: the same through a verified equivalent-pack match, the
 *    retailer price divided by the pack ratio. Always weak (spec: per-unit
 *    similarity only)
 * 5. aged_inventory: Amazon's latest daily inventory in the look-back before
 *    the change has aged 90+ day units at or above the minimum and the share
 *    of sellable on hand [A]; "not checked" when there is no figure
 * Otherwise: unknown.
 *
 * Strength (spec 10.8). A candidate competes only with candidates of another
 * kind (promotion, other seller, retailer, aged inventory): two sightings of
 * the same promotion, or of the same seller, don't mark each other down.
 * - promotion, funded_promotion: strong alone, moderate with a competitor
 * - other_seller: strong when seen before the change, within 24 hours, at a
 *   close price, with no competitor; moderate when seen between the last old
 *   and first new price or with a competitor; weak when older or well below
 * - retailer_price: as other_seller, and strong also needs the retailer's
 *   price to have been seen changing to it (a price that has stood for months
 *   is moderate at best)
 * - aged_inventory: moderate alone, weak with a competitor; never strong, as
 *   it isn't a price anyone offered
 */
final class Attribution
{
    public const VERSION = 'a2';

    private const RANK = ['strong' => 3, 'moderate' => 2, 'weak' => 1];

    private const KIND = [
        'promotion' => 'promotion', 'funded_promotion' => 'promotion', 'other_seller' => 'other_seller',
        'retailer_price' => 'retailer', 'retailer_pack' => 'retailer', 'aged_inventory' => 'aged_inventory',
    ];

    /**
     * @param  object  $event  a price_events row
     * @return array{classification: string, candidates: list<array<string, mixed>>, version: string}
     */
    public static function for(object $event, ?PriceEventParams $params = null): array
    {
        $params ??= PriceEventParams::current();
        $first = CarbonImmutable::parse($event->first_new_observed_at);
        $lastOld = CarbonImmutable::parse($event->last_old_observed_at);
        $newPrice = (float) $event->new_price;
        $tolerance = max(0.50, $newPrice * 0.02);
        $asin = DB::table('products')->where('id', $event->product_id)->value('asin');

        $candidates = [
            ...self::pagePromotion($event, $first),
            ...self::fundedPromotions($asin, $first, $lastOld),
            ...self::otherSellers($event, $first, $lastOld, $newPrice, $tolerance),
            ...self::retailerPrices($event, $first, $lastOld, $newPrice, $tolerance, $params),
        ];
        [$aged, $agedStatus] = self::agedInventory($asin, $first, $params);
        $candidates = [...$candidates, ...$aged];

        $kinds = collect($candidates)->map(fn ($c) => self::KIND[$c['type']])->unique();
        $candidates = array_map(function (array $c) use ($kinds) {
            $competing = $kinds->contains(fn ($k) => $k !== self::KIND[$c['type']]);
            $c['strength'] = match ($c['type']) {
                'promotion', 'funded_promotion' => $competing ? 'moderate' : 'strong',
                'aged_inventory' => $competing ? 'weak' : 'moderate',
                'retailer_pack' => 'weak',
                default => match (true) {
                    ! $c['close_price'] || $c['age_hours'] > 24 => 'weak',
                    $c['timing'] === 'overlapping' || $competing => 'moderate',
                    $c['type'] === 'retailer_price' && ! $c['changed'] => 'moderate',
                    default => 'strong',
                },
            };

            return $c;
        }, $candidates);

        if ($agedStatus !== null) {
            $candidates[] = ['type' => 'aged_inventory', 'strength' => null, 'status' => 'not_checked', 'note' => $agedStatus];
        }

        $best = collect($candidates)->pluck('strength')->filter()->sortByDesc(fn ($s) => self::RANK[$s])->first();

        return ['classification' => $best ?? 'unknown', 'candidates' => $candidates, 'version' => self::VERSION];
    }

    /** @return list<array<string, mixed>> */
    private static function pagePromotion(object $event, CarbonImmutable $first): array
    {
        $promo = DB::table('price_observations')
            ->where('product_id', $event->product_id)
            ->whereBetween('observed_at', [$first->subDay()->format('Y-m-d H:i:s'), $first->addDay()->format('Y-m-d H:i:s')])
            ->where(fn ($q) => $q->whereNotNull('deal_badge')->orWhereNotNull('coupon_text')->orWhereNotNull('promo_text'))
            ->orderBy('observed_at')->first(['observed_at', 'deal_badge', 'coupon_text', 'promo_text', 'province_code']);

        return $promo === null ? [] : [[
            'type' => 'promotion',
            'observed_at' => (string) $promo->observed_at,
            'evidence' => array_filter(['deal_badge' => $promo->deal_badge, 'coupon' => $promo->coupon_text, 'promotion' => $promo->promo_text, 'province' => $promo->province_code]),
            'timing' => 'same_page',
        ]];
    }

    /**
     * Amazon's promotion and coupon reports, and Deal Funding's asks.
     *
     * @return list<array<string, mixed>>
     */
    private static function fundedPromotions(?string $asin, CarbonImmutable $first, CarbonImmutable $lastOld): array
    {
        if ($asin === null) {
            return [];
        }
        $at = $first->format('Y-m-d H:i:s');
        $from = $lastOld->format('Y-m-d H:i:s');
        $running = fn ($q) => $q->where('asin', $asin)->where('start_at', '<=', $at)
            ->where(fn ($w) => $w->whereNull('end_at')->orWhere('end_at', '>=', $from));
        $out = [];

        $promotion = DB::table('promotion_performance')->where($running)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['CANCELED', 'CANCELLED']))
            ->orderByDesc('start_at')->first(['promotion_id', 'promotion_name', 'type', 'start_at', 'end_at', 'amount_spent']);
        if ($promotion !== null) {
            $out[] = ['type' => 'funded_promotion', 'observed_at' => (string) $promotion->start_at, 'timing' => 'running', 'evidence' => array_filter([
                'source' => 'promotion report', 'name' => $promotion->promotion_name, 'promotion_type' => $promotion->type,
                'from' => substr((string) $promotion->start_at, 0, 10), 'to' => $promotion->end_at ? substr((string) $promotion->end_at, 0, 10) : null,
                'funded' => $promotion->amount_spent !== null && (float) $promotion->amount_spent > 0,
            ], fn ($v) => $v !== null)];
        }

        $coupon = DB::table('coupon_performance')->where($running)
            ->orderByDesc('start_at')->first(['coupon_id', 'coupon_name', 'discount_type', 'discount_amount', 'start_at', 'end_at']);
        if ($coupon !== null) {
            $out[] = ['type' => 'funded_promotion', 'observed_at' => (string) $coupon->start_at, 'timing' => 'running', 'evidence' => array_filter([
                'source' => 'coupon report', 'name' => $coupon->coupon_name, 'discount' => $coupon->discount_amount === null ? null
                    : ($coupon->discount_type === 'PERCENTAGE' || str_contains((string) $coupon->discount_type, 'PERCENT') ? rtrim(rtrim((string) $coupon->discount_amount, '0'), '.').'%' : '$'.number_format((float) $coupon->discount_amount, 2)),
                'from' => substr((string) $coupon->start_at, 0, 10), 'to' => $coupon->end_at ? substr((string) $coupon->end_at, 0, 10) : null,
            ], fn ($v) => $v !== null)];
        }

        $ask = DB::table('deal_funding_asks')->where('asin', $asin)
            ->whereBetween('event_date', [$lastOld->subDay()->toDateString(), $first->addDay()->toDateString()])
            ->orderByDesc('event_date')->first(['event_name', 'event_date', 'deal_price', 'funding_per_unit']);
        if ($ask !== null) {
            $out[] = ['type' => 'funded_promotion', 'observed_at' => (string) $ask->event_date, 'timing' => 'running', 'evidence' => [
                'source' => 'Deal Funding', 'name' => $ask->event_name, 'from' => substr((string) $ask->event_date, 0, 10),
                'deal_price' => (float) $ask->deal_price, 'funding_per_unit' => (float) $ask->funding_per_unit,
            ]];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function otherSellers(object $event, CarbonImmutable $first, CarbonImmutable $lastOld, float $newPrice, float $tolerance): array
    {
        $windowStart = $first->subHours(48)->format('Y-m-d H:i:s');
        $offer = DB::table('offer_observations')
            ->where('product_id', $event->product_id)->where('is_amazon', false)->whereNotNull('seller_id')
            ->whereBetween('observed_at', [$windowStart, $first->format('Y-m-d H:i:s')])
            ->whereRaw('price + coalesce(shipping, 0) <= ?', [$newPrice + 0.005])
            ->orderByDesc('observed_at')->first(['seller_id', 'price', 'shipping', 'observed_at', 'is_buy_box_winner']);
        $page = DB::table('price_observations')
            ->where('product_id', $event->product_id)->where('status', 'ok')->whereNotNull('seller')->where('seller', '!=', PriceEventSync::AMAZON)
            ->whereBetween('observed_at', [$windowStart, $first->format('Y-m-d H:i:s')])
            ->where('price', '<=', $newPrice + 0.005)
            ->orderByDesc('observed_at')->first(['seller', 'price', 'observed_at', 'province_code']);

        $out = [];
        foreach (array_filter([$offer, $page]) as $seen) {
            $at = CarbonImmutable::parse($seen->observed_at);
            $total = (float) $seen->price + (float) ($seen->shipping ?? 0);
            $out[] = [
                'type' => 'other_seller',
                'observed_at' => (string) $seen->observed_at,
                'evidence' => isset($seen->seller_id)
                    ? ['source' => 'offers API', 'seller_id' => $seen->seller_id, 'price' => $total, 'buy_box' => (bool) $seen->is_buy_box_winner]
                    : ['source' => 'page buy box', 'seller' => $seen->seller, 'price' => $total, 'province' => $seen->province_code],
                'timing' => $at->lessThanOrEqualTo($lastOld) ? 'before' : 'overlapping',
                'close_price' => $newPrice - $total <= $tolerance,
                'age_hours' => round($at->diffInMinutes($first, true) / 60, 1),
            ];
        }

        return $out;
    }

    /**
     * Verified exact and equivalent-pack matches only (spec 10.5): a related
     * match is context, never evidence. One candidate per listing, from the
     * latest price state seen in the window.
     *
     * @return list<array<string, mixed>>
     */
    private static function retailerPrices(object $event, CarbonImmutable $first, CarbonImmutable $lastOld, float $newPrice, float $tolerance, PriceEventParams $params): array
    {
        $day = $first->toDateString();
        $matches = DB::table('retailer_product_matches')
            ->join('retailer_listings', 'retailer_listings.id', '=', 'retailer_product_matches.retailer_listing_id')
            ->where('retailer_product_matches.product_id', $event->product_id)
            ->where('retailer_product_matches.match_status', 'verified')
            ->whereIn('retailer_product_matches.equivalence_type', ['exact', 'equivalent_pack'])
            ->where(fn ($q) => $q->whereNull('retailer_product_matches.valid_from')->orWhere('retailer_product_matches.valid_from', '<=', $day))
            ->where(fn ($q) => $q->whereNull('retailer_product_matches.valid_to')->orWhere('retailer_product_matches.valid_to', '>=', $day))
            ->get(['retailer_product_matches.retailer_listing_id', 'retailer_product_matches.equivalence_type', 'retailer_product_matches.pack_ratio',
                'retailer_listings.retailer', 'retailer_listings.channel', 'retailer_listings.title', 'retailer_listings.url']);
        if ($matches->isEmpty()) {
            return [];
        }

        $windowStart = $first->subHours($params->retailerWindowHours)->format('Y-m-d H:i:s');
        $at = $first->format('Y-m-d H:i:s');
        $out = [];
        foreach ($matches as $match) {
            $pack = $match->equivalence_type === 'equivalent_pack';
            $ratio = (float) $match->pack_ratio;
            if ($pack && $ratio <= 0) {
                continue;
            }

            // The latest state seen in the window: it started before the first
            // new price, and was still seen no more than the window before it.
            $state = DB::table('retailer_price_observations')->where('retailer_listing_id', $match->retailer_listing_id)
                ->where('observed_at', '<=', $at)->where('last_seen_at', '>=', $windowStart)
                ->orderByDesc('observed_at')->orderByDesc('id')->first();
            if ($state === null) {
                continue;
            }

            $seenAt = CarbonImmutable::parse(min((string) $state->last_seen_at, $at));
            $shopper = RetailPriceStore::effectivePrice($state, $seenAt);
            if ($shopper === null) {
                continue;
            }
            $comparable = $pack ? round($shopper / $ratio, 2) : $shopper;
            if (abs($comparable - $newPrice) > $tolerance) {
                continue;
            }

            $previous = DB::table('retailer_price_observations')->where('retailer_listing_id', $match->retailer_listing_id)
                ->where('observed_at', '<', $state->observed_at)->orderByDesc('observed_at')->orderByDesc('id')->first();
            $changed = $previous !== null && ($before = RetailPriceStore::effectivePrice($previous, CarbonImmutable::parse($previous->last_seen_at))) !== null
                && abs($before - $shopper) >= 0.005;
            $since = CarbonImmutable::parse($state->observed_at);

            $out[] = [
                'type' => $pack ? 'retailer_pack' : 'retailer_price',
                'observed_at' => (string) $state->last_seen_at,
                'evidence' => array_filter([
                    'retailer' => $match->retailer, 'channel' => $match->channel, 'title' => $match->title,
                    'price' => $shopper, 'per_amazon_pack' => $pack ? $comparable : null, 'pack_ratio' => $pack ? $ratio : null,
                    'url' => $state->evidence_url ?? $match->url, 'since' => (string) $state->observed_at, 'observation_id' => (int) $state->id,
                ], fn ($v) => $v !== null),
                // Before: the retailer's price was there by Amazon's last old price.
                'timing' => $since->lessThanOrEqualTo($lastOld) ? 'before' : 'overlapping',
                'close_price' => true,
                'changed' => $changed,
                'age_hours' => round($seenAt->diffInMinutes($first, true) / 60, 1),
            ];
        }

        return $out;
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: ?string} the candidate, and why it wasn't checked
     */
    private static function agedInventory(?string $asin, CarbonImmutable $first, PriceEventParams $params): array
    {
        if ($asin === null) {
            return [[], 'No product ASIN'];
        }
        $fact = DB::table('amazon_asin_daily_facts')->where('asin', $asin)
            ->whereBetween('fact_date', [$first->subDays($params->agedLookbackDays)->toDateString(), $first->toDateString()])
            ->whereNotNull('aged_90_day_units')->whereNotNull('sellable_on_hand_units')
            ->orderByDesc('fact_date')->first(['fact_date', 'aged_90_day_units', 'sellable_on_hand_units']);
        if ($fact === null) {
            return [[], 'No Amazon inventory figure in the '.$params->agedLookbackDays.' days before'];
        }

        $aged = (int) $fact->aged_90_day_units;
        $onHand = (int) $fact->sellable_on_hand_units;
        $share = $onHand > 0 ? round($aged / $onHand * 100, 1) : null;
        if ($aged < $params->agedMinUnits || $share === null || $share < $params->agedSharePct) {
            return [[], null];
        }

        return [[[
            'type' => 'aged_inventory',
            'observed_at' => (string) $fact->fact_date,
            'timing' => 'before',
            'evidence' => ['source' => 'Amazon daily inventory', 'date' => substr((string) $fact->fact_date, 0, 10), 'aged_90_day_units' => $aged, 'sellable_on_hand_units' => $onHand, 'aged_share_pct' => $share],
        ]], null];
    }
}
