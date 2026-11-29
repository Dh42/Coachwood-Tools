<?php

namespace App\Services\AmazonSalesTracking;

use App\Models\ProductCatalogAttribute;
use Illuminate\Support\Carbon;

/**
 * Upserts `product_catalog_attributes` from parsed Vendor Central catalog
 * rows. Only that table — `products` itself is owned and upserted by
 * `PriceMonitorProductController::import()`, which calls this class right
 * after its own upsert in the same request. Originally this class also
 * upserted `products` on its own, fed by a second, separate parser+import
 * pipeline parallel to Price Monitor's existing one — reversed (2026-09-23)
 * once that turned into exactly the "catalog managed in several places"
 * problem it should never have created: two independent imports parsing
 * the same file, one via a web upload, one via an Artisan command nobody
 * but this tool knew to run. There is now exactly one parser
 * (`App\Services\PriceMonitor\VendorCentralCatalogImportParser`) and one
 * upload action; this class is the second half of that one action, not an
 * alternate entry point.
 */
class CatalogImportService
{
    public function syncCatalogAttributes(array $rows): void
    {
        $now = now();

        foreach ($rows as $row) {
            $this->upsertCatalogAttributes($row, $now);
        }
    }

    private function upsertCatalogAttributes(array $row, Carbon $now): void
    {
        $attributes = ProductCatalogAttribute::find($row['asin']);

        ProductCatalogAttribute::updateOrCreate(
            ['asin' => $row['asin']],
            [
                'is_parent' => $row['is_parent'],
                'brand' => $row['brand'],
                'product_type' => $row['product_type'],
                'status' => 'active',
                'first_seen_at' => $attributes?->first_seen_at ?? $now,
                'last_seen_at' => $now,
            ]
        );
    }
}
