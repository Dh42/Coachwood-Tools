<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FactWriter;
use App\Amazon\Ingestion\FetchRequest;
use App\Amazon\Ingestion\Source;
use App\Amazon\Ingestion\Window;
use App\Models\Product;
use Carbon\CarbonImmutable;

/**
 * Weekly Subscribe & Save metrics per ASIN from Replenishment
 * listOfferMetrics into `amazon_asin_weekly_metrics` (the old app's
 * vc_replenishment_*). Same call as the old VcReplenishmentService: one date
 * inside each week, PERFORMANCE, weekly, the active products 20 at a time
 * (A.1: 20 ASINs a call at 1 request a second). Values stored as Amazon
 * sends them, as the old app does. Active subscriptions are a point-in-time
 * count: never summed across weeks.
 */
class WeeklySubscriptions extends Source
{
    public const WEEKS = 5;

    public function key(): string
    {
        return 'weekly-subscriptions';
    }

    public function family(): string
    {
        return 'weekly_subscriptions';
    }

    public function system(): string
    {
        return 'replenishment';
    }

    public function grain(): string
    {
        return self::WEEK;
    }

    public function unitsField(): ?string
    {
        return 'subscription_units';
    }

    public function windows(CarbonImmutable $today): array
    {
        return [Window::lastWeeks($today, self::WEEKS)];
    }

    public function request(Window $window): FetchRequest
    {
        return new FetchRequest('replenishment', [
            'asins' => Product::active()->orderBy('asin')->pluck('asin')->unique()->values()->all(),
            // A day inside each week; Amazon answers with the week it falls in.
            'dates' => array_map(fn (array $week) => CarbonImmutable::parse($week[0])->addDays(3)->format('Y-m-d'), $window->weeks()),
        ]);
    }

    public function parse(string $content): array
    {
        $rows = [];
        foreach (json_decode($content, true)['offers'] ?? [] as $offer) {
            $rows[] = [
                'asin' => $offer['asin'] ?? null,
                'period_start' => self::date($offer['timeInterval']['startDate'] ?? null),
                'period_end' => self::date($offer['timeInterval']['endDate'] ?? null),
                'currency' => $offer['currencyCode'] ?? null,
                'values' => [
                    'active_subscriptions' => self::int($offer['activeSubscriptions'] ?? null),
                    'subscription_units' => self::int($offer['shippedSubscriptionUnits'] ?? null),
                    'subscription_revenue' => self::num($offer['totalSubscriptionsRevenue'] ?? null),
                    'subscription_revenue_penetration_pct' => self::num($offer['revenuePenetration'] ?? null),
                    'subscription_not_delivered_oos_pct' => self::num($offer['notDeliveredDueToOOS'] ?? null),
                    'subscription_oos_lost_revenue' => self::num($offer['lostRevenueDueToOOS'] ?? null),
                ],
            ];
        }

        return $rows;
    }

    public function publish(string $periodStart, string $periodEnd, array $rows, int $requestId, string $quality, FactWriter $writer): void
    {
        WeeklyMetrics::publish('subscriptions', $periodStart, $periodEnd, $rows, $requestId, $quality, $writer);
    }
}
