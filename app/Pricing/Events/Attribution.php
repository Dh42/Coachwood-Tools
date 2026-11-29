<?php

namespace App\Pricing\Events;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What a price event may have matched (spec 10.8; Phase 2 plan, step 7).
 * It proposes candidates with their evidence and never claims to know
 * Amazon's reason: the pages say "consistent with", never "caused by".
 *
 * Phase 2 checks, in this order, keeping every one that qualifies:
 * 1. promotion: a deal badge, coupon or promotion line on Amazon's own page
 *    in the 24 hours either side of the first new price (scans by this app
 *    only; the old app's scans didn't read them)
 * 2. other_seller: another seller at or below Amazon's new price (price plus
 *    shipping) in the 48 hours before the first new price, from the offers
 *    API or as the page's buy-box seller
 * 3. retailer prices: after Phase 2 (decision 2026-11-29), so not checked
 * 4. aged inventory: needs Phase 1's inventory facts, so "not checked"
 * Otherwise: unknown.
 *
 * Strength, no numbers (spec 10.8):
 * - strong: the only candidate, seen within 24 hours, before Amazon's change
 *   (or on the same page, for a promotion), at a close price: within the
 *   larger of $0.50 or 2% of Amazon's new price
 * - moderate: right price, but seen between the last old and first new
 *   price (so which came first is unknown), or other candidates qualify
 * - weak: seen more than 24 hours before, or well below Amazon's price
 */
final class Attribution
{
    public const VERSION = 'a1';

    private const RANK = ['strong' => 3, 'moderate' => 2, 'weak' => 1];

    /**
     * @param  object  $event  a price_events row
     * @return array{classification: string, candidates: list<array<string, mixed>>}
     */
    public static function for(object $event): array
    {
        $first = CarbonImmutable::parse($event->first_new_observed_at);
        $lastOld = CarbonImmutable::parse($event->last_old_observed_at);
        $newPrice = (float) $event->new_price;
        $tolerance = max(0.50, $newPrice * 0.02);
        $candidates = [];

        $promo = DB::table('price_observations')
            ->where('product_id', $event->product_id)
            ->whereBetween('observed_at', [$first->subDay()->format('Y-m-d H:i:s'), $first->addDay()->format('Y-m-d H:i:s')])
            ->where(fn ($q) => $q->whereNotNull('deal_badge')->orWhereNotNull('coupon_text')->orWhereNotNull('promo_text'))
            ->orderBy('observed_at')->first(['observed_at', 'deal_badge', 'coupon_text', 'promo_text', 'province_code']);
        if ($promo !== null) {
            $candidates[] = [
                'type' => 'promotion',
                'observed_at' => (string) $promo->observed_at,
                'evidence' => array_filter(['deal_badge' => $promo->deal_badge, 'coupon' => $promo->coupon_text, 'promotion' => $promo->promo_text, 'province' => $promo->province_code]),
                'timing' => 'same_page',
            ];
        }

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

        foreach (array_filter([$offer, $page]) as $seen) {
            $at = CarbonImmutable::parse($seen->observed_at);
            $total = (float) $seen->price + (float) ($seen->shipping ?? 0);
            $candidates[] = [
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

        $several = count($candidates) > 1;
        $candidates = array_map(function (array $c) use ($several) {
            $c['strength'] = match (true) {
                $c['type'] === 'promotion' => $several ? 'moderate' : 'strong',
                ! $c['close_price'] || $c['age_hours'] > 24 => 'weak',
                $c['timing'] === 'overlapping' || $several => 'moderate',
                default => 'strong',
            };

            return $c;
        }, $candidates);

        $candidates[] = ['type' => 'retailer_price', 'strength' => null, 'status' => 'not_checked', 'note' => 'Retailer prices come after Phase 2'];
        $candidates[] = ['type' => 'aged_inventory', 'strength' => null, 'status' => 'not_checked', 'note' => 'Needs Phase 1 inventory facts'];

        $best = collect($candidates)->pluck('strength')->filter()->sortByDesc(fn ($s) => self::RANK[$s])->first();

        return ['classification' => $best ?? 'unknown', 'candidates' => $candidates];
    }
}
