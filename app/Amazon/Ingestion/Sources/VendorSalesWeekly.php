<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FactWriter;
use App\Amazon\Ingestion\Window;
use Carbon\CarbonImmutable;

/**
 * Amazon's own weekly sales report into `amazon_sales_period_reports`, so
 * the weekly rollups of daily facts can be reconciled against it once the
 * old app stops pulling it (spec 7.2 note). Six whole Sunday-to-Saturday
 * weeks (A.1: weekly allows at most 7 periods and looks back 49 days).
 */
class VendorSalesWeekly extends ReportsApiSales
{
    public const WEEKS = 6;

    public function key(): string
    {
        return 'vendor-sales-weekly';
    }

    public function family(): string
    {
        return 'sales_weekly_report';
    }

    public function grain(): string
    {
        return self::WEEK;
    }

    public function maxWindowDays(): int
    {
        return 7 * self::WEEKS;
    }

    public function windows(CarbonImmutable $today): array
    {
        return [Window::lastWeeks($today, self::WEEKS)];
    }

    public function publish(string $periodStart, string $periodEnd, array $rows, int $requestId, string $quality, FactWriter $writer): void
    {
        $values = array_map(fn (array $v) => $v + ['period_end' => $periodEnd, 'currency' => 'CAD'], DailyFacts::byAsin($rows));
        $writer->upsert('amazon_sales_period_reports', [
            'marketplace_id' => self::marketplace(), 'period_type' => 'week', 'period_start' => $periodStart,
            'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING',
        ], $values, ['request' => 'request_id', 'quality' => null, 'observed' => 'observed_at'], $requestId, null);
    }
}
