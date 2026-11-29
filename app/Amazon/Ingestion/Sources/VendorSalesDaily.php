<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FactWriter;
use App\Amazon\Ingestion\Window;
use Carbon\CarbonImmutable;

/**
 * Daily sales per ASIN into `amazon_asin_daily_facts` (spec 7.2): the daily
 * pulls the old app made three times over and never stored (B.4). The last
 * 13 days ending 3 days ago, every day, so Amazon's restatements are picked
 * up (A.1: reports lag about 3 days; daily requests in windows of at most 13 days).
 */
class VendorSalesDaily extends ReportsApiSales
{
    public const LAG_DAYS = 3;

    public const WINDOW_DAYS = 13;

    public function key(): string
    {
        return 'vendor-sales-daily';
    }

    public function family(): string
    {
        return 'sales_daily';
    }

    public function grain(): string
    {
        return self::DAY;
    }

    public function maxWindowDays(): int
    {
        return self::WINDOW_DAYS;
    }

    public function windows(CarbonImmutable $today): array
    {
        $end = $today->startOfDay()->subDays(self::LAG_DAYS);

        return [new Window($end->subDays(self::WINDOW_DAYS - 1), $end)];
    }

    public function publish(string $periodStart, string $periodEnd, array $rows, int $requestId, string $quality, FactWriter $writer): void
    {
        DailyFacts::publishSales($periodStart, $rows, $requestId, $quality, $writer);
    }
}
