<?php

namespace App\Forecast\Engine;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * forecast:sync-demand-events (decision 2026-11-30: automatic, plus
 * optional manual entry). Writes demand_events from:
 * - Pricing Intelligence's price events: one per event, its depth kept; the
 *   forecast counts only those at least event_depth_pct deep (spec 9.1)
 * - the price monitor's coupon and deal badges on Amazon.ca: a week where
 *   at least half the successful checks showed one
 * - Deal Funding's asks: the week of each event date, known ahead, so the
 *   forecast may lift that week
 * - Amazon's promotion and coupon reports (spec 12.2, promotion actuals):
 *   each promotion or coupon on each ASIN, unless cancelled. Seen after the
 *   fact, like price events, so they keep a week out of the baseline but
 *   never lift a forecast
 *
 * Each source's events are replaced as a set, so a removed ask or a changed
 * event follows. Manual events are never touched. Confirmations survive.
 */
final class DemandEventSync
{
    /** @return array<string, int> source => events written */
    public function sync(): array
    {
        $asinByProduct = DB::table('products')->whereNotNull('asin')->pluck('asin', 'id');
        $rows = ['price_monitor' => [], 'deal_funding' => [], 'amazon_promotion' => [], 'amazon_coupon' => []];

        foreach (DB::table('price_events')->get(['id', 'product_id', 'first_new_observed_at', 'ended_at', 'last_observed_at', 'depth_pct', 'province_scope']) as $e) {
            $asin = $asinByProduct[$e->product_id] ?? null;
            if ($asin === null) {
                continue;
            }
            $rows['price_monitor']['price_event:'.$e->id] = [
                'asin' => $asin, 'event_type' => 'price_event', 'start_date' => substr((string) $e->first_new_observed_at, 0, 10),
                'end_date' => substr((string) ($e->ended_at ?? $e->last_observed_at), 0, 10), 'depth_pct' => $e->depth_pct,
                'note' => 'Price event #'.$e->id.' ('.$e->province_scope.')',
            ];
        }

        $badges = [];
        foreach (DB::table('price_observations')->where('status', 'ok')
            ->groupByRaw('product_id, DATE(observed_at)')
            ->selectRaw('product_id, DATE(observed_at) AS d, COUNT(*) AS n, SUM(CASE WHEN coupon_text IS NOT NULL THEN 1 ELSE 0 END) AS coupons, SUM(CASE WHEN deal_badge IS NOT NULL THEN 1 ELSE 0 END) AS deals')
            ->get() as $r) {
            $week = CarbonImmutable::parse((string) $r->d);
            $week = $week->isSunday() ? $week : $week->previous(CarbonImmutable::SUNDAY);
            $key = $r->product_id.'|'.$week->toDateString();
            $badges[$key]['n'] = ($badges[$key]['n'] ?? 0) + (int) $r->n;
            $badges[$key]['coupon'] = ($badges[$key]['coupon'] ?? 0) + (int) $r->coupons;
            $badges[$key]['deal'] = ($badges[$key]['deal'] ?? 0) + (int) $r->deals;
        }
        foreach ($badges as $key => $b) {
            [$productId, $weekStart] = explode('|', $key);
            $asin = $asinByProduct[$productId] ?? null;
            foreach (['coupon', 'deal'] as $type) {
                if ($asin !== null && $b[$type] > 0 && $b['n'] <= $b[$type] * 2) {
                    $rows['price_monitor']["badge:{$type}:{$productId}:{$weekStart}"] = [
                        'asin' => $asin, 'event_type' => $type, 'start_date' => $weekStart,
                        'end_date' => CarbonImmutable::parse($weekStart)->addDays(6)->toDateString(), 'depth_pct' => null,
                        'note' => ucfirst($type).' badge on Amazon.ca in '.$b[$type].' of '.$b['n'].' checks',
                    ];
                }
            }
        }

        foreach (DB::table('deal_funding_asks')->get(['id', 'asin', 'event_name', 'event_date']) as $ask) {
            $date = substr((string) $ask->event_date, 0, 10);
            $rows['deal_funding']['deal_funding:'.$ask->id] = [
                'asin' => $ask->asin, 'event_type' => str_contains(strtolower($ask->event_name), 'prime') ? 'prime_day' : 'deal',
                'start_date' => $date, 'end_date' => $date, 'depth_pct' => null, 'note' => mb_substr($ask->event_name, 0, 255),
            ];
        }

        foreach (DB::table('promotion_performance')->whereNotNull('start_at')->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'CANCELED'))
            ->get(['id', 'promotion_id', 'asin', 'promotion_name', 'type', 'start_at', 'end_at', 'units_sold']) as $p) {
            $name = (string) $p->promotion_name;
            $rows['amazon_promotion']['promotion:'.mb_substr($p->promotion_id, 0, 40).':'.$p->asin] = [
                'asin' => $p->asin, 'event_type' => self::promotionType((string) $p->type, $name),
                'start_date' => substr((string) $p->start_at, 0, 10), 'end_date' => substr((string) ($p->end_at ?? $p->start_at), 0, 10), 'depth_pct' => null,
                'note' => mb_substr('Amazon promotion'.($name !== '' ? ' "'.$name.'"' : '').($p->type ? ' ('.$p->type.')' : '').', '.$p->units_sold.' unit(s)', 0, 255),
            ];
        }
        foreach (DB::table('coupon_performance')->whereNotNull('start_at')->get(['coupon_id', 'asin', 'coupon_name', 'start_at', 'end_at', 'discount_type', 'discount_amount', 'redemptions']) as $c) {
            $rows['amazon_coupon']['coupon:'.mb_substr($c->coupon_id, 0, 40).':'.$c->asin] = [
                'asin' => $c->asin, 'event_type' => 'coupon',
                'start_date' => substr((string) $c->start_at, 0, 10), 'end_date' => substr((string) ($c->end_at ?? $c->start_at), 0, 10),
                'depth_pct' => $c->discount_type === 'PERCENT_OFF_LIST_PRICE' && $c->discount_amount !== null ? min(99.9, (float) $c->discount_amount) : null,
                'note' => mb_substr('Amazon coupon'.($c->coupon_name ? ' "'.$c->coupon_name.'"' : '').', '.(int) $c->redemptions.' redemption(s)', 0, 255),
            ];
        }

        $written = [];
        DB::transaction(function () use ($rows, &$written) {
            foreach ($rows as $source => $events) {
                $gone = DB::table('demand_events')->where('source', $source)->pluck('source_ref', 'id')->reject(fn ($ref) => isset($events[$ref]))->keys();
                foreach ($gone->chunk(500) as $ids) {
                    DB::table('demand_events')->whereIn('id', $ids->all())->delete();
                }
                foreach ($events as $ref => $values) {
                    DB::table('demand_events')->updateOrInsert(['source' => $source, 'source_ref' => $ref], $values + ['updated_at' => now()]);
                }
                DB::table('demand_events')->where('source', $source)->whereNull('created_at')->update(['created_at' => now()]);
                $written[$source] = count($events);
            }
        });

        return $written;
    }

    /** Amazon's promotion type as a demand event type. */
    public static function promotionType(string $type, string $name): string
    {
        return match (true) {
            str_contains(mb_strtolower($name), 'prime day') || str_contains(mb_strtolower($name), 'prime big deal') => 'prime_day',
            $type === 'COUPON' => 'coupon',
            $type === 'PROMO_CODE' => 'other',
            default => 'deal',
        };
    }
}
