<?php

namespace Tests\Feature\Tools;

use App\Cutover\Cutover;
use App\Models\Product;
use App\Models\ProductCatalogAttribute;
use App\Models\ProductGroupMember;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Vendor Central catalog import, ported from the old Price Monitor
 * products page to Products (decision 2026-11-29). Changed only in its
 * route names and tool, and the products group is marked moved.
 */
class PriceMonitorProductImportTest extends TestCase
{
    use RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);

        $this->tool = Tool::where('slug', 'products')->firstOrFail();
        Cutover::markMoved('products');
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    /** Same real-shape fixture convention as VendorCentralCatalogImportParserTest. */
    protected function buildCatalogFile(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Template-DRINK_FLAVORED');
        $sheet->fromArray(['settings=feedType=5100&labelRow=3&attributeRow=4&dataRow=7&flavor=vendor'], null, 'A1');
        $sheet->fromArray(['Vendor SKU', 'Product Type', 'Item Name', 'Merchant Suggested ASIN', 'List Price', 'Cost Price', 'Parentage Level', 'Brand', 'Flavor'], null, 'A3');
        $sheet->fromArray(['vendor_sku#1.value', 'product_type#1.value', 'item_name#1.value', 'merchant_suggested_asin#1.value', 'list_price#1.value', 'cost_price#1.value', 'parentage_level#1.value', 'brand#1.value', 'flavor#1.value'], null, 'A4');
        $sheet->fromArray(['REQUIRED', 'REQUIRED', 'REQUIRED', 'OPTIONAL', 'OPTIONAL', 'OPTIONAL', 'OPTIONAL', 'OPTIONAL', 'OPTIONAL'], null, 'A5');
        $sheet->fromArray(['ABC123', 'DRINK_FLAVORED', 'Example Product', 'B0EXAMPLE1', 39.99, 24.00, '', 'BioSteel', 'Example'], null, 'A6');
        $sheet->fromArray($rows, null, 'A7');

        $path = tempnam(sys_get_temp_dir(), 'vc_import_feature_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);

        return new UploadedFile($path, 'export.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $file = $this->buildCatalogFile([['SKU-1', 'DRINK_FLAVORED', 'Real Product', 'B0REAL0001', 39.99, 24.00]]);

        $this->actingAs($user)->post(route('tools.products.import'), ['catalog_file' => $file])->assertForbidden();
    }

    public function test_import_creates_a_new_product_as_active_with_no_cogs(): void
    {
        $file = $this->buildCatalogFile([['SKU-1', 'DRINK_FLAVORED', 'Real Product', 'B0REAL0001', 39.99, 24.00]]);

        $response = $this->actingAs($this->userWithAccess())->post(route('tools.products.import'), ['catalog_file' => $file]);

        $response->assertRedirect(route('tools.products.index'));
        $this->assertStringContainsString('1 new product(s) added', session('status'));

        $product = Product::firstWhere('asin', 'B0REAL0001');
        $this->assertNotNull($product);
        $this->assertSame('SKU-1', $product->sku);
        $this->assertSame('Real Product', $product->title);
        $this->assertSame('DRINK_FLAVORED', $product->type);
        $this->assertSame('39.99', $product->list_price);
        $this->assertSame('24.00', $product->cost);
        $this->assertTrue($product->active);
        $this->assertNull($product->cogs);
    }

    public function test_import_updates_a_matched_product_without_touching_active_or_cogs(): void
    {
        $existing = Product::create([
            'asin' => 'B0REAL0001', 'sku' => 'OLD-SKU', 'title' => 'Old Title', 'type' => 'OLD_TYPE',
            'list_price' => 1.00, 'cost' => 1.00, 'cogs' => 12.34, 'active' => false,
        ]);

        $file = $this->buildCatalogFile([['SKU-1', 'DRINK_FLAVORED', 'Refreshed Title', 'B0REAL0001', 39.99, 24.00]]);

        $response = $this->actingAs($this->userWithAccess())->post(route('tools.products.import'), ['catalog_file' => $file]);

        $response->assertRedirect();
        $this->assertStringContainsString('1 updated', session('status'));

        $existing->refresh();
        $this->assertSame('SKU-1', $existing->sku);
        $this->assertSame('Refreshed Title', $existing->title);
        $this->assertSame('DRINK_FLAVORED', $existing->type);
        $this->assertSame('39.99', $existing->list_price);
        $this->assertSame('24.00', $existing->cost);
        // Not in this export, and never touched by this import:
        $this->assertFalse((bool) $existing->active);
        $this->assertEqualsWithDelta(12.34, (float) $existing->cogs, 1e-9);
    }

    public function test_a_blank_sku_in_the_file_never_erases_a_matched_products_existing_sku(): void
    {
        // Real bug (2026-09-25): this nulled an active product's SKU, and
        // stock-forecast:run then failed on stock_forecast.sku NOT NULL.
        $existing = Product::create([
            'asin' => 'B0REAL0001', 'sku' => 'KEEP-ME', 'title' => 'Old Title', 'type' => 'OLD_TYPE',
            'list_price' => 1.00, 'cost' => 1.00, 'active' => true,
        ]);

        $file = $this->buildCatalogFile([['', 'DRINK_FLAVORED', 'Refreshed Title', 'B0REAL0001', 39.99, 24.00]]);

        $this->actingAs($this->userWithAccess())->post(route('tools.products.import'), ['catalog_file' => $file])->assertRedirect();

        $existing->refresh();
        $this->assertSame('KEEP-ME', $existing->sku);
        $this->assertSame('Refreshed Title', $existing->title);
        $this->assertTrue((bool) $existing->active);
    }

    public function test_import_never_touches_products_absent_from_the_file(): void
    {
        $untouched = Product::create(['asin' => 'B0UNTOUCHED', 'sku' => 'X', 'title' => 'X', 'type' => 'X', 'active' => true]);

        $file = $this->buildCatalogFile([['SKU-1', 'DRINK_FLAVORED', 'Real Product', 'B0REAL0001', 39.99, 24.00]]);
        $this->actingAs($this->userWithAccess())->post(route('tools.products.import'), ['catalog_file' => $file]);

        $untouched->refresh();
        $this->assertSame('X', $untouched->title);
        $this->assertTrue($untouched->active);
    }

    public function test_a_file_with_no_real_rows_flashes_an_error_and_creates_nothing(): void
    {
        $file = $this->buildCatalogFile([]); // only the example row, no real data

        $response = $this->actingAs($this->userWithAccess())->post(route('tools.products.import'), ['catalog_file' => $file]);

        $response->assertRedirect();
        $this->assertStringContainsString('No product rows found', session('error'));
        $this->assertSame(0, Product::count());
    }

    /**
     * The whole point of merging the two import pipelines (2026-09-23): a
     * SKU-less row (mostly variation parents — real Vendor Central rows
     * never had a SKU requirement) used to be silently dropped entirely by
     * this same parser. It's now kept, created inactive (no real Amazon
     * listing for the Listing Editor/Image Audit to work with), and also
     * gets a product_catalog_attributes row from the same single upload.
     */
    public function test_a_row_with_no_sku_is_kept_created_inactive_and_gets_catalog_attributes(): void
    {
        $file = $this->buildCatalogFile([['', 'DRINK_FLAVORED', 'A Variation Parent', 'B0REAL0002', null, null, 'Parent', 'BioSteel', '']]);

        $response = $this->actingAs($this->userWithAccess())->post(route('tools.products.import'), ['catalog_file' => $file]);

        $response->assertRedirect();
        $product = Product::firstWhere('asin', 'B0REAL0002');
        $this->assertNotNull($product);
        $this->assertNull($product->sku);
        $this->assertFalse($product->active);

        $attributes = ProductCatalogAttribute::find('B0REAL0002');
        $this->assertNotNull($attributes);
        $this->assertTrue($attributes->is_parent);
    }

    public function test_importing_a_resolvable_product_seeds_its_group_membership_from_the_same_upload(): void
    {
        $file = $this->buildCatalogFile([['001-315G', 'DRINK_FLAVORED', 'BioSteel Electrolyte Hydration Mix, Grape, 45 Servings', 'B0REAL0005', 39.99, 24.00, '', 'BioSteel', 'Grape']]);

        $this->actingAs($this->userWithAccess())->post(route('tools.products.import'), ['catalog_file' => $file]);

        $this->assertTrue(
            ProductGroupMember::where('asin', 'B0REAL0005')
                ->whereHas('group', fn ($q) => $q->where('name', 'Hydration Mix'))
                ->exists()
        );
    }
}
