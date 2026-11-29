<?php

namespace Tests\Unit\Services\AmazonSalesTracking;

use App\Models\Product;
use App\Models\ProductCatalogAttribute;
use App\Services\AmazonSalesTracking\CatalogImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Only `product_catalog_attributes` is this class's job now — `products`
 * itself is upserted by PriceMonitorProductController::import() before
 * this runs (see CatalogImportService's own docblock for why the split).
 */
class CatalogImportServiceTest extends TestCase
{
    use RefreshDatabase;

    private function row(array $overrides = []): array
    {
        return array_replace([
            'asin' => 'B0REAL0001',
            'sku' => 'SKU-1',
            'title' => 'Real Product One',
            'product_type' => 'DRINK_FLAVORED',
            'is_parent' => false,
            'brand' => 'BioSteel',
            'flavor' => 'Grape',
        ], $overrides);
    }

    /** product_catalog_attributes.asin FKs to products.asin. */
    private function product(string $asin): Product
    {
        return Product::create(['asin' => $asin, 'sku' => 'SKU', 'title' => 'X', 'type' => 'X', 'active' => true]);
    }

    public function test_catalog_attributes_are_written(): void
    {
        $this->product('B0REAL0001');

        (new CatalogImportService)->syncCatalogAttributes([$this->row(['is_parent' => true])]);

        $attributes = ProductCatalogAttribute::find('B0REAL0001');
        $this->assertNotNull($attributes);
        $this->assertTrue($attributes->is_parent);
        $this->assertSame('BioSteel', $attributes->brand);
        $this->assertSame('active', $attributes->status);
    }

    public function test_first_seen_at_is_preserved_across_a_reimport_but_last_seen_at_advances(): void
    {
        $this->product('B0REAL0001');
        $service = new CatalogImportService;

        $service->syncCatalogAttributes([$this->row()]);
        $firstSeenAt = ProductCatalogAttribute::find('B0REAL0001')->first_seen_at;

        $this->travel(1)->day();
        $service->syncCatalogAttributes([$this->row()]);

        $attributes = ProductCatalogAttribute::find('B0REAL0001');
        $this->assertEquals($firstSeenAt, $attributes->first_seen_at);
        $this->assertTrue($attributes->last_seen_at->gt($firstSeenAt));
    }

    public function test_it_processes_every_row_given(): void
    {
        $this->product('B0REAL0001');
        $this->product('B0REAL0002');

        (new CatalogImportService)->syncCatalogAttributes([
            $this->row(),
            $this->row(['asin' => 'B0REAL0002']),
        ]);

        $this->assertSame(2, ProductCatalogAttribute::count());
    }
}
