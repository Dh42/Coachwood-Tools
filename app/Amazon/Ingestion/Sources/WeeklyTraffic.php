<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FactWriter;
use App\Amazon\Ingestion\Window;
use Carbon\CarbonImmutable;

/**
 * Weekly traffic per ASIN into `amazon_asin_weekly_metrics` (the old app's
 * vc_traffic_*), with the old query unchanged: glance views, lost featured
 * offer, and from productAvailability the out-of-stock rate and
 * sell-through. Fractions are stored as percentages, as the old tools read
 * them (the probe confirmed sourceableROOS is a 0-1 fraction, so the old
 * conversion stands, B.4).
 */
class WeeklyTraffic extends DataKioskSource
{
    public const WEEKS = 5;

    public function key(): string
    {
        return 'weekly-traffic';
    }

    public function family(): string
    {
        return 'weekly_traffic';
    }

    public function grain(): string
    {
        return self::WEEK;
    }

    public function unitsField(): ?string
    {
        return 'glance_views';
    }

    protected function currencyCode(): ?string
    {
        return null;
    }

    public function windows(CarbonImmutable $today): array
    {
        return [Window::lastWeeks($today, self::WEEKS)];
    }

    protected function metrics(): array
    {
        return [
            'traffic' => ['glanceViews', 'lostFeaturedOffer'],
            'productAvailability' => ['sourceableROOS', 'sellThroughRate'],
        ];
    }

    protected function values(array $m): array
    {
        $values = [];
        if (self::has($m, 'traffic')) {
            $values['glance_views'] = self::int($m['traffic']['glanceViews'] ?? null);
            $values['lost_featured_offer_pct'] = self::pct($m['traffic']['lostFeaturedOffer'] ?? null);
        }
        if (self::has($m, 'productAvailability')) {
            $values['sourceable_roos_pct'] = self::pct($m['productAvailability']['sourceableROOS'] ?? null);
            $values['sell_through_rate_pct'] = self::pct($m['productAvailability']['sellThroughRate'] ?? null);
        }

        return ['values' => $values, 'currency' => null];
    }

    public function publish(string $periodStart, string $periodEnd, array $rows, int $requestId, string $quality, FactWriter $writer): void
    {
        WeeklyMetrics::publish('traffic', $periodStart, $periodEnd, $rows, $requestId, $quality, $writer);
    }
}
