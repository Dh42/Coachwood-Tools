<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FactWriter;
use App\Amazon\Ingestion\FetchRequest;
use App\Amazon\Ingestion\Source;
use App\Amazon\Ingestion\Window;
use Carbon\CarbonImmutable;

/**
 * Daily inventory per ASIN from GET_VENDOR_INVENTORY_REPORT, manufacturing
 * view (the probe found the sourcing view leaves the out-of-stock rates
 * empty). A trailing 7-day window, every day stored: one day on its own is
 * fragile (A.1: 117 ASINs one day, none the next). A day Amazon leaves out
 * of the window is `missing`, never zero.
 *
 * Rates are stored as Amazon sends them, 0-1 fractions (probe 2026-11-26);
 * receiveFillRate can exceed 1 and sellThroughRate can be negative.
 */
class VendorInventoryDaily extends Source
{
    public const WINDOW_DAYS = 7;

    private const FIELDS = [
        'sellable_on_hand_units' => 'sellableOnHandInventoryUnits',
        'unsellable_on_hand_units' => 'unsellableOnHandInventoryUnits',
        'open_po_units' => 'openPurchaseOrderUnits',
        'aged_90_day_units' => 'aged90PlusDaysSellableInventoryUnits',
        'unhealthy_units' => 'unhealthyInventoryUnits',
        'net_received_units' => 'netReceivedInventoryUnits',
        'unfilled_customer_ordered_units' => 'unfilledCustomerOrderedUnits',
    ];

    private const RATES = [
        'procurable_oos_rate' => 'procurableProductOutOfStockRate',
        'sourceable_oos_rate' => 'sourceableProductOutOfStockRate',
        'sell_through_rate' => 'sellThroughRate',
        'receive_fill_rate' => 'receiveFillRate',
        'vendor_confirmation_rate' => 'vendorConfirmationRate',
        'vendor_lead_time_days' => 'averageVendorLeadTimeDays',
    ];

    public function key(): string
    {
        return 'vendor-inventory-daily';
    }

    public function family(): string
    {
        return 'inventory_daily';
    }

    public function system(): string
    {
        return 'reports_api';
    }

    public function grain(): string
    {
        return self::DAY;
    }

    public function reportType(): ?string
    {
        return 'GET_VENDOR_INVENTORY_REPORT';
    }

    public function capabilityKey(): ?string
    {
        return 'report.inventory_manufacturing';
    }

    public function unitsField(): ?string
    {
        return 'sellable_on_hand_units';
    }

    public function maxWindowDays(): int
    {
        return self::WINDOW_DAYS;
    }

    public function windows(CarbonImmutable $today): array
    {
        $end = $today->startOfDay()->subDays(VendorSalesDaily::LAG_DAYS);

        return [new Window($end->subDays(self::WINDOW_DAYS - 1), $end)];
    }

    public function request(Window $window): FetchRequest
    {
        return new FetchRequest('report', [
            'reportType' => 'GET_VENDOR_INVENTORY_REPORT',
            'body' => [
                'reportOptions' => ['reportPeriod' => 'DAY', 'sellingProgram' => 'RETAIL', 'distributorView' => 'MANUFACTURING'],
                'dataStartTime' => $window->from().'T00:00:00Z',
                'dataEndTime' => $window->to().'T23:59:59Z',
            ],
        ]);
    }

    public function parse(string $content): array
    {
        $rows = [];
        foreach (json_decode($content, true)['inventoryByAsin'] ?? [] as $row) {
            $values = [];
            foreach (self::FIELDS as $column => $field) {
                $values[$column] = self::int($row[$field] ?? null);
            }
            foreach (self::RATES as $column => $field) {
                $values[$column] = self::num($row[$field] ?? null);
            }
            $rows[] = [
                'asin' => $row['asin'] ?? null,
                'period_start' => self::date($row['startDate'] ?? null),
                'period_end' => self::date($row['endDate'] ?? null),
                'currency' => $row['sellableOnHandInventoryCost']['currencyCode'] ?? null,
                'values' => $values,
            ];
        }

        return $rows;
    }

    public function publish(string $periodStart, string $periodEnd, array $rows, int $requestId, string $quality, FactWriter $writer): void
    {
        DailyFacts::publishInventory($periodStart, $rows, $requestId, $quality, $writer);
    }
}
