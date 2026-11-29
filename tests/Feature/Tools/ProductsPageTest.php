<?php

namespace Tests\Feature\Tools;

use App\Cutover\Cutover;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Support\LegacyProductGroups;
use Tests\TestCase;

/**
 * Products (`/tools/products`; decision 2026-11-29: product editing moves
 * here). The first five tests are the old PriceMonitorTest's products-page
 * tests, changed only in their route names. Every value is made up.
 */
class ProductsPageTest extends TestCase
{
    use RefreshDatabase;

    private function userWithAccess(): User
    {
        $user = User::factory()->create()->assignRole('user');
        $user->givePermissionTo('tool.products');

        return $user;
    }

    public function test_admin_can_add_edit_and_deactivate_a_product(): void
    {
        Cutover::markMoved('products');
        $admin = $this->userWithAccess();

        $this->actingAs($admin)->post(route('tools.products.store'), [
            'asin' => 'b000000099', 'sku' => 'SKU-99', 'title' => 'New Product', 'type' => 'DRINK_FLAVORED',
            'list_price' => 19.99, 'cost' => 12, 'case_pack' => 6,
        ])->assertRedirect(route('tools.products.index'));

        $product = Product::where('asin', 'B000000099')->firstOrFail();
        $this->assertSame('New Product', $product->title);
        $this->assertSame(6, $product->currentCasePack());

        $this->actingAs($admin)->put(route('tools.products.update', $product), [
            'asin' => $product->asin, 'sku' => $product->sku, 'title' => 'Renamed Product', 'type' => $product->type,
        ])->assertRedirect();
        $this->assertSame('Renamed Product', $product->fresh()->title);

        $this->actingAs($admin)->patch(route('tools.products.toggle-active', $product))->assertRedirect();
        $this->assertFalse($product->fresh()->active);
    }

    public function test_a_product_with_no_sku_cannot_be_reactivated(): void
    {
        Cutover::markMoved('products');
        $product = Product::create(['asin' => 'B0NOSKU001', 'sku' => null, 'title' => 'No SKU', 'type' => 'DRINK_FLAVORED', 'active' => false]);

        $this->actingAs($this->userWithAccess())
            ->patch(route('tools.products.toggle-active', $product))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertFalse((bool) $product->fresh()->active);
    }

    public function test_an_active_product_with_no_sku_can_still_be_deactivated(): void
    {
        Cutover::markMoved('products');
        $product = Product::create(['asin' => 'B0NOSKU002', 'sku' => null, 'title' => 'No SKU', 'type' => 'DRINK_FLAVORED', 'active' => true]);

        $this->actingAs($this->userWithAccess())->patch(route('tools.products.toggle-active', $product))->assertRedirect();

        $this->assertFalse((bool) $product->fresh()->active);
    }

    public function test_product_type_is_normalized_to_amazons_upper_snake_case_on_save(): void
    {
        Cutover::markMoved('products');

        $this->actingAs($this->userWithAccess())->post(route('tools.products.store'), [
            'asin' => 'B000000098', 'sku' => 'SKU-98', 'title' => 'Typo Type Product',
            'type' => ' protein supplement powder ',
        ])->assertRedirect(route('tools.products.index'));

        $this->assertSame('PROTEIN_SUPPLEMENT_POWDER', Product::where('asin', 'B000000098')->value('type'));
    }

    public function test_duplicate_asin_fails_validation_instead_of_erroring(): void
    {
        Cutover::markMoved('products');
        Product::create(['asin' => 'B000000001', 'sku' => 'SKU-1', 'title' => 'Existing', 'type' => 'DRINK_FLAVORED', 'active' => true]);

        $response = $this->actingAs($this->userWithAccess())->post(route('tools.products.store'), [
            'asin' => 'B000000001', 'sku' => 'SKU-2', 'title' => 'Duplicate', 'type' => 'DRINK_FLAVORED',
        ]);

        $response->assertSessionHasErrors('asin');
        $this->assertSame(1, Product::where('asin', 'B000000001')->count());
    }

    public function test_before_the_move_the_page_is_read_only_and_changes_are_refused(): void
    {
        $product = Product::create(['asin' => 'B000000001', 'sku' => 'SKU-1', 'title' => 'Made-up Mix', 'type' => 'DRINK_FLAVORED', 'active' => true]);
        $user = $this->userWithAccess();

        $this->actingAs($user)->get('/tools/products')->assertOk()->assertSee('Read-only for now')->assertSee('Made-up Mix')->assertDontSee('Add a product');
        $this->actingAs($user)->get(route('tools.products.edit', $product))->assertOk()->assertSee('Read-only for now');

        $this->actingAs($user)->put(route('tools.products.update', $product), ['asin' => 'B000000001', 'sku' => 'SKU-1', 'title' => 'Renamed', 'type' => 'X'])
            ->assertRedirect(route('tools.products.index'))->assertSessionHas('error');
        $this->actingAs($user)->patch(route('tools.products.toggle-active', $product))->assertSessionHas('error');
        $this->assertSame(['Made-up Mix', true], [$product->fresh()->title, $product->fresh()->active]);

        $this->actingAs(User::factory()->create()->assignRole('user'))->get('/tools/products')->assertForbidden();
        $this->actingAs($user)->get('/tools/price-monitor/products')->assertRedirect('/tools/products');
    }

    public function test_after_the_move_the_page_offers_add_and_import_and_prefills_an_asin(): void
    {
        Cutover::markMoved('products');

        $this->actingAs($this->userWithAccess())->get('/tools/products?asin=b0madeup09')->assertOk()
            ->assertSee('Add a product')->assertSee('Import a Vendor Central export')->assertSee('value="B0MADEUP09"', false)->assertDontSee('Read-only for now');
    }

    public function test_the_products_import_stops_copying_the_product_tables_once_the_group_moves_and_compare_checks_them(): void
    {
        $legacy = Schema::connection('legacy');
        foreach (['products', 'sc_products'] as $table) {
            $legacy->dropIfExists($table);
        }
        $legacy->create('products', function (Blueprint $t) {
            $t->id();
            $t->string('asin')->unique();
            $t->string('sku')->nullable();
            $t->string('title');
            $t->string('type');
            $t->decimal('list_price', 10, 2)->nullable();
            $t->decimal('cost', 10, 2)->nullable();
            $t->decimal('cogs', 10, 2)->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        $legacy->create('sc_products', function (Blueprint $t) {
            $t->id();
            $t->string('asin');
            $t->string('sku')->unique();
            $t->string('title');
            $t->string('status')->default('Active');
            $t->dateTime('synced_at');
            $t->timestamp('created_at')->nullable();
        });
        LegacyProductGroups::create();
        $old = DB::connection('legacy');
        $old->table('products')->insert(['id' => 40, 'asin' => 'B0MADEUP01', 'sku' => 'SKU-1', 'title' => 'Made-up Bar', 'type' => 'FOOD', 'active' => true]);
        $old->table('product_case_pack_history')->insert(['id' => 3, 'asin' => 'B0MADEUP01', 'case_pack' => 12, 'effective_from' => '2026-10-01', 'created_at' => '2026-10-01 09:00:00']);
        $old->table('product_catalog_attributes')->insert(['asin' => 'B0MADEUP01', 'brand' => 'Made-up', 'status' => 'active']);
        $old->table('product_catalog_attributes')->insert(['asin' => 'B0NOTHERE1', 'brand' => 'Made-up', 'status' => 'active']);

        $this->artisan('legacy:import-products')->assertSuccessful();
        $this->assertSame(12, Product::where('asin', 'B0MADEUP01')->sole()->currentCasePack());
        $this->assertSame(['B0MADEUP01'], DB::table('product_catalog_attributes')->pluck('asin')->all(), 'An ASIN not in products is skipped.');
        $old->table('product_catalog_attributes')->where('asin', 'B0NOTHERE1')->delete();
        $this->artisan('compare:products')->expectsOutputToContain('Everything matches.')->assertSuccessful();

        Cutover::markMoved('products');
        Product::where('asin', 'B0MADEUP01')->update(['title' => 'Renamed here']);
        $old->table('products')->insert(['id' => 41, 'asin' => 'B0MADEUP02', 'sku' => 'SKU-2', 'title' => 'Added in the old app', 'type' => 'FOOD', 'active' => true]);

        $this->artisan('legacy:import-products')->expectsOutputToContain('The product tables are skipped')->assertSuccessful();
        $this->assertSame(['Renamed here'], Product::pluck('title')->all(), 'This app owns the list now.');
        $this->artisan('compare:products')->assertFailed();
    }

    public function test_the_cogs_import_waits_for_the_move(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mrp_').'.xlsx';
        $sheet = new Spreadsheet;
        $sheet->getActiveSheet()->setTitle('FG Pipeline');
        IOFactory::createWriter($sheet, 'Xlsx')->save($path);

        $this->artisan('products:import-mrp-cogs', ['file' => $path])->expectsOutputToContain('cutover:move products')->assertFailed();
    }
}
