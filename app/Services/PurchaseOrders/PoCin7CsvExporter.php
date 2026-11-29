<?php

namespace App\Services\PurchaseOrders;

use App\Models\PoImportLine;
use App\Models\WarehouseLocation;
use Illuminate\Support\Collection;

/**
 * Builds the Cin7-ready import CSV for one upload's accepted lines. Unlike
 * the legacy tool (which re-parsed the original .xls file at export time,
 * since it never persisted structured line data anywhere else), this reads
 * directly from po_import_lines — that data is already there and already
 * reflects every edit/autosave, so there's nothing to re-derive.
 */
class PoCin7CsvExporter
{
    private const HEADERS = [
        'Order Ref', 'Customer PO No', 'Company', 'First Name', 'Last Name',
        'Delivery Company', 'Delivery First Name', 'Delivery Last Name',
        'Delivery Address 1', 'Delivery Address 2', 'Delivery City', 'Delivery State', 'Delivery Postal Code', 'Delivery Country',
        'Item Code', 'Item Qty', 'Item Price',
    ];

    /** @return string CSV content, ready to stream */
    public function export(Collection $lines, bool $isBulk): string
    {
        $headers = self::HEADERS;
        $headers[] = 'ETD';

        $handle = fopen('php://temp', 'w+');
        fputcsv($handle, $headers);

        foreach ($lines as $line) {
            /** @var PoImportLine $line */
            if ($line->accepted_qty <= 0) {
                continue;
            }

            $customer = WarehouseLocation::resolveShipTo((string) $line->ship_to_location, $isBulk);
            $isCaddy = (bool) $line->is_caddy;
            $itemQty = $isCaddy ? $line->accepted_qty / Cin7StockService::CADDY_SIZE : $line->accepted_qty;
            $itemPrice = $isCaddy ? (float) $line->cost * Cin7StockService::CADDY_SIZE : (float) $line->cost;
            $itemCode = $line->cin7_sku ?: $line->amazon_sku;

            $row = [
                $line->po_number, $line->po_number,
                $customer->company ?? '', $customer->first_name ?? '', $customer->last_name ?? '',
                $customer->company ?? '', $customer->first_name ?? '', $customer->last_name ?? '',
                $customer->address1 ?? '', $customer->address2 ?? '', $customer->city ?? '',
                $customer->province ?? '', $customer->postal_code ?? '', $customer->country ?? '',
                $itemCode, $itemQty, $itemPrice,
            ];
            // Bulk-buy POs are pre-agreed to a single ship date, keyed off
            // window_start; a regular PO's window is a real multi-day
            // range, so its ETD is the last day it can still ship — window_end.
            $etdDate = $isBulk ? $line->window_start : $line->window_end;
            $row[] = $etdDate ? $etdDate->format('j M Y').' 12:00 AM' : '';

            fputcsv($handle, $row);
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
