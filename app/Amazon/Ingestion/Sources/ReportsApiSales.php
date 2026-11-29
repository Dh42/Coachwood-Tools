<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FetchRequest;
use App\Amazon\Ingestion\Source;
use App\Amazon\Ingestion\Window;

/**
 * GET_VENDOR_SALES_REPORT, read the way the old app's VendorSalesSyncService
 * reads it: manufacturing view, retail program (A.1: SOURCING never returns
 * ordered units), rows under `salesByAsin`. Values Amazon leaves out stay
 * null; units are signed.
 */
abstract class ReportsApiSales extends Source
{
    public function system(): string
    {
        return 'reports_api';
    }

    public function reportType(): ?string
    {
        return 'GET_VENDOR_SALES_REPORT';
    }

    public function unitsField(): ?string
    {
        return 'ordered_units';
    }

    public function request(Window $window): FetchRequest
    {
        return new FetchRequest('report', [
            'reportType' => 'GET_VENDOR_SALES_REPORT',
            'body' => [
                'reportOptions' => ['reportPeriod' => $this->grain(), 'sellingProgram' => 'RETAIL', 'distributorView' => 'MANUFACTURING'],
                'dataStartTime' => $window->from().'T00:00:00Z',
                'dataEndTime' => $window->to().'T23:59:59Z',
            ],
        ]);
    }

    public function parse(string $content): array
    {
        $rows = [];
        foreach (json_decode($content, true)['salesByAsin'] ?? [] as $row) {
            $rows[] = [
                'asin' => $row['asin'] ?? null,
                'period_start' => self::date($row['startDate'] ?? null),
                'period_end' => self::date($row['endDate'] ?? null),
                'currency' => $row['shippedRevenue']['currencyCode'] ?? $row['orderedRevenue']['currencyCode'] ?? $row['shippedCogs']['currencyCode'] ?? null,
                'values' => [
                    'ordered_units' => self::int($row['orderedUnits'] ?? null),
                    'ordered_revenue' => self::num($row['orderedRevenue']['amount'] ?? null),
                    'shipped_units' => self::int($row['shippedUnits'] ?? null),
                    'shipped_revenue' => self::num($row['shippedRevenue']['amount'] ?? null),
                    'shipped_cogs' => self::num($row['shippedCogs']['amount'] ?? null),
                    'customer_returns' => self::int($row['customerReturns'] ?? null),
                ],
            ];
        }

        return $rows;
    }
}
