<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FactWriter;
use App\Amazon\Ingestion\FetchRequest;
use App\Amazon\Ingestion\Source;
use App\Amazon\Ingestion\Window;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Purchase order lines from Vendor Orders into `amazon_po_lines`, appended
 * as a snapshot (the old po:snapshot: New, Acknowledged and Closed POs
 * created in the last 14 days). `amazon_po_lines_latest` is each line's
 * newest snapshot.
 *
 * B.2: the API returns no accepted, ASN, received or cancelled quantity, so
 * they stay null (the old app wrote 0). A.2: a quantity in cases converts to
 * units with the line's unit size; the API has no product title.
 */
class PurchaseOrders extends Source
{
    public const LOOKBACK_DAYS = 14;

    public const STATES = ['New', 'Acknowledged', 'Closed'];

    public function key(): string
    {
        return 'purchase-orders';
    }

    public function family(): string
    {
        return 'purchase_orders';
    }

    public function system(): string
    {
        return 'vendor_orders';
    }

    public function grain(): string
    {
        return self::SNAPSHOT;
    }

    public function capabilityKey(): ?string
    {
        return 'api.vendor_orders_by_code';
    }

    public function windows(CarbonImmutable $today): array
    {
        return [new Window($today->startOfDay()->subDays(self::LOOKBACK_DAYS), $today->startOfDay())];
    }

    public function request(Window $window): FetchRequest
    {
        return new FetchRequest('purchase_orders', [
            'createdAfter' => $window->from().'T00:00:00Z',
            'createdBefore' => $window->end->addDay()->format('Y-m-d').'T00:00:00Z',
            'states' => self::STATES,
        ]);
    }

    public function parse(string $content): array
    {
        $rows = [];
        foreach (json_decode($content, true)['orders'] ?? [] as $order) {
            $details = $order['orderDetails'] ?? [];
            $poNumber = $order['purchaseOrderNumber'] ?? null;
            $orderDate = self::date($details['purchaseOrderDate'] ?? null);
            if ($poNumber === null || $orderDate === null) {
                continue;
            }
            [$windowStart, $windowEnd] = self::shipWindow($details['shipWindow'] ?? null);

            foreach ($details['items'] ?? [] as $item) {
                $amount = (float) ($item['orderedQuantity']['amount'] ?? 0);
                $size = (float) ($item['orderedQuantity']['unitSize'] ?? 1);
                $units = ($item['orderedQuantity']['unitOfMeasure'] ?? 'Eaches') === 'Cases' ? $amount * $size : $amount;
                $rows[] = [
                    'asin' => $item['amazonProductIdentifier'] ?? null,
                    'currency' => $item['netCost']['currencyCode'] ?? null,
                    'values' => [
                        'po_number' => $poNumber,
                        'sku' => $item['vendorProductIdentifier'] ?? null,
                        'status' => $order['_state'] ?? ($order['purchaseOrderState'] ?? null),
                        'order_date' => $orderDate,
                        'window_start' => $windowStart,
                        'window_end' => $windowEnd,
                        'ship_to_location' => $details['shipToParty']['partyId'] ?? null,
                        'requested_quantity' => (int) round($units),
                        'cost' => self::num($item['netCost']['amount'] ?? null),
                        'currency' => $item['netCost']['currencyCode'] ?? null,
                    ],
                ];
            }
        }

        return $rows;
    }

    public function publish(string $periodStart, string $periodEnd, array $rows, int $requestId, string $quality, FactWriter $writer): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $lines = array_map(fn (array $row) => ['source' => 'api', 'asin' => $row['asin']] + $row['values'] + [
            'request_id' => $requestId, 'pulled_at' => $now, 'created_at' => $now,
        ], $rows);
        foreach (array_chunk($lines, 500) as $chunk) {
            DB::table('amazon_po_lines')->insert($chunk);
        }
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function shipWindow(?string $window): array
    {
        if ($window === null || ! str_contains($window, '--')) {
            return [null, null];
        }
        [$start, $end] = explode('--', $window, 2);

        return [self::date($start), self::date($end)];
    }
}
