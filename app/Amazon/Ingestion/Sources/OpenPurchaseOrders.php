<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FactWriter;
use App\Amazon\Ingestion\FetchRequest;
use App\Amazon\Ingestion\Window;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Amazon's open purchase orders (New and Acknowledged) created in the last
 * 180 days, for Stock Forecast (Phase 3, batch 4). The old Stock Forecast
 * read them live from Vendor Orders each run.
 *
 * The daily PO snapshot (`purchase-orders`) re-reads only POs created in the
 * last 14 days, so an older PO's state there stops changing when Amazon
 * closes it. This pull replaces `amazon_open_po_lines` whole each time, so a
 * PO Amazon has closed drops out. Same parsing as the snapshot.
 */
class OpenPurchaseOrders extends PurchaseOrders
{
    public const OPEN_LOOKBACK_DAYS = 180;

    public const OPEN_STATES = ['New', 'Acknowledged'];

    public function key(): string
    {
        return 'open-purchase-orders';
    }

    public function family(): string
    {
        return 'open_purchase_orders';
    }

    public function windows(CarbonImmutable $today): array
    {
        return [new Window($today->startOfDay()->subDays(self::OPEN_LOOKBACK_DAYS), $today->startOfDay())];
    }

    public function maxWindowDays(): int
    {
        return self::OPEN_LOOKBACK_DAYS + 1;
    }

    public function request(Window $window): FetchRequest
    {
        return new FetchRequest('purchase_orders', [
            'createdAfter' => $window->from().'T00:00:00Z',
            'createdBefore' => $window->end->addDay()->format('Y-m-d').'T00:00:00Z',
            'states' => self::OPEN_STATES,
        ]);
    }

    public function publish(string $periodStart, string $periodEnd, array $rows, int $requestId, string $quality, FactWriter $writer): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $lines = array_map(fn (array $row) => ['asin' => $row['asin']] + $row['values'] + ['request_id' => $requestId, 'pulled_at' => $now], $rows);
        DB::table('amazon_open_po_lines')->delete();
        foreach (array_chunk($lines, 500) as $chunk) {
            DB::table('amazon_open_po_lines')->insert($chunk);
        }
    }
}
