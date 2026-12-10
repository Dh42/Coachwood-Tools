<?php

namespace Tests\Feature\Tools;

use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Lost Sales for the second Shopify store (decision D7): the same tool,
 * with every table row, setting, command and URL kept apart by store.
 * Every name and number here is made up.
 */
class CanadianProteinLostSalesTest extends TestCase
{
    use RefreshDatabase;

    private const CP = 'cp-test.myshopify.com';

    private const BS = 'bs-test.myshopify.com';

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'user']);
        config([
            'stockout.shopify.store' => self::BS,
            'stockout.shopify.access_token' => 'bs-token',
            'stockout.webhook_secret' => 'bs-secret',
            'stockout.stores.CP.shopify.store' => self::CP,
            'stockout.stores.CP.shopify.access_token' => 'cp-token',
            'stockout.stores.CP.webhook_secret' => 'cp-secret',
            'stockout.stores.CP.webhook_callback_url' => 'https://tools.example.test/webhooks/shopify/inventory-levels-update/cp',
        ]);
    }

    private function viewer(string $slug): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo(Tool::where('slug', $slug)->firstOrFail()->permissionName());

        return $user;
    }

    private function seedEstimate(string $store, string $title): void
    {
        DB::table('lost_sales_estimates')->insert([
            'store' => $store,
            'variant_availability_interval_id' => 1,
            'variant_id' => 'gid://shopify/ProductVariant/1',
            'sku' => 'MADE-UP',
            'product_title' => $title,
            'started_at' => '2026-01-10 00:00:00',
            'ended_at' => '2026-01-12 23:59:59',
            'days_out_of_stock' => 3,
            'baseline_units_per_day' => 5,
            'baseline_revenue_per_day' => 50,
            'baseline_window_days_used' => 3,
            'baseline_confidence' => 'normal',
            'gross_units_lost' => 15,
            'gross_revenue_lost' => 150,
            'model_version' => 'v1-trailing-baseline',
            'computed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function moveLostSales(): void
    {
        DB::table('tool_cutovers')->insert(['group' => 'lost-sales', 'cut_over_at' => now()]);
    }

    private function seedHistory(string $store, string $title): void
    {
        $stamps = ['ingested_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('inventory_history_daily')->insert(['store' => $store, 'product_title' => $title, 'day' => '2026-03-10', 'ending_inventory_units' => 0] + $stamps);
        foreach (['2026-03-07', '2026-03-08', '2026-03-09'] as $day) {
            DB::table('sales_history_daily')->insert(['store' => $store, 'product_title' => $title, 'day' => $day, 'net_items_sold' => 4, 'net_sales' => 40] + $stamps);
        }
    }

    public function test_each_stores_page_shows_only_its_own_estimates(): void
    {
        $this->seedEstimate('BS', 'Made-up Sports Mix');
        $this->seedEstimate('CP', 'Made-up Whey');

        $this->actingAs($this->viewer('canadian-protein-shopify-lost-sales'))
            ->get('/tools/canadian-protein-shopify-lost-sales')
            ->assertOk()
            ->assertSee('Canadian Protein Shopify Lost Sales')
            ->assertSee('Made-up Whey')
            ->assertDontSee('Made-up Sports Mix')
            ->assertDontSee('PET cover');

        $this->actingAs($this->viewer('biosteel-shopify-lost-sales'))
            ->get('/tools/biosteel-shopify-lost-sales')
            ->assertOk()
            ->assertSee('Made-up Sports Mix')
            ->assertDontSee('Made-up Whey');
    }

    public function test_a_store_with_no_estimates_says_so_even_when_the_other_has_some(): void
    {
        $this->seedEstimate('BS', 'Made-up Sports Mix');

        $this->actingAs($this->viewer('canadian-protein-shopify-lost-sales'))
            ->get('/tools/canadian-protein-shopify-lost-sales')
            ->assertOk()
            ->assertSee('No estimates yet')
            ->assertSee('stockout:estimate-lost-sales --store=CP');
    }

    public function test_access_to_one_stores_page_does_not_open_the_other(): void
    {
        $this->actingAs($this->viewer('biosteel-shopify-lost-sales'))
            ->get('/tools/canadian-protein-shopify-lost-sales')
            ->assertForbidden();
    }

    public function test_the_sweep_reads_the_named_store_and_marks_its_rows(): void
    {
        Http::fake([self::CP.'/*' => Http::response(['data' => ['productVariants' => [
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => ''],
            'edges' => [['node' => [
                'id' => 'gid://shopify/ProductVariant/1',
                'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/10', 'tracked' => true, 'inventoryLevels' => ['edges' => [['node' => [
                    'location' => ['id' => 'gid://shopify/Location/100'],
                    'quantities' => [['name' => 'available', 'quantity' => 5]],
                ]]]]],
            ]]],
        ]]])]);

        $this->artisan('stockout:snapshot-inventory', ['--store' => 'cp'])->assertExitCode(0);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), self::CP) && $request->hasHeader('X-Shopify-Access-Token', 'cp-token'));
        $this->assertDatabaseHas('inventory_snapshots', ['store' => 'CP', 'inventory_item_id' => 'gid://shopify/InventoryItem/10', 'quantity' => 5]);
        $this->assertDatabaseHas('inventory_item_variants', ['store' => 'CP', 'inventory_item_id' => 'gid://shopify/InventoryItem/10']);
        $this->assertDatabaseMissing('inventory_snapshots', ['store' => 'BS']);
    }

    public function test_an_unknown_store_is_refused_before_any_call(): void
    {
        Http::fake();

        $this->artisan('stockout:snapshot-inventory', ['--store' => 'XX'])
            ->expectsOutputToContain('Unknown Lost Sales store')
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_two_stores_can_hold_the_same_product_and_day(): void
    {
        $this->seedHistory('BS', 'Made-up Shaker');
        Http::fake([self::CP.'/*' => Http::response(['data' => ['shopifyqlQuery' => ['parseErrors' => [], 'tableData' => ['rows' => [
            ['day' => '2026-03-09', 'product_title' => 'Made-up Shaker', 'net_items_sold' => 9, 'net_sales' => 90],
        ]]]]])]);

        $this->artisan('stockout:import-shopifyql-sales-history', ['--store' => 'CP', '--since' => '2026-03-09', '--until' => '2026-03-09'])->assertExitCode(0);

        $this->assertSame(9, DB::table('sales_history_daily')->where(['store' => 'CP', 'product_title' => 'Made-up Shaker', 'day' => '2026-03-09'])->value('net_items_sold'));
        $this->assertSame(4, DB::table('sales_history_daily')->where(['store' => 'BS', 'product_title' => 'Made-up Shaker', 'day' => '2026-03-09'])->value('net_items_sold'));
    }

    public function test_intervals_and_estimates_for_another_store_wait_for_the_move(): void
    {
        Http::fake();

        foreach (['stockout:derive-intervals', 'stockout:estimate-lost-sales'] as $command) {
            $this->artisan($command, ['--store' => 'CP'])
                ->expectsOutputToContain('cutover:move lost-sales')
                ->assertExitCode(1);
        }

        Http::assertNothingSent();
    }

    public function test_after_the_move_a_stores_intervals_and_estimates_use_only_its_own_data(): void
    {
        $this->moveLostSales();
        $this->seedHistory('CP', 'Made-up Whey');
        $this->seedHistory('BS', 'Made-up Sports Mix');
        DB::table('variant_availability_intervals')->insert([
            'store' => 'BS', 'variant_id' => 'gid://shopify/ProductVariant/7', 'product_title' => 'Made-up Sports Mix',
            'started_at' => '2026-03-10 00:00:00', 'ended_at' => '2026-03-10 23:59:59', 'source' => 'reconstructed', 'confidence' => 'day_level_single_variant',
        ]);

        // Only the catalog is read: Canadian Protein has no RTD-to-PET rule.
        Http::fake([self::CP.'/*' => Http::response(['data' => ['products' => [
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => ''],
            'nodes' => [[
                'title' => 'Made-up Whey', 'status' => 'ACTIVE', 'productType' => 'Protein', 'onlineStoreUrl' => 'https://example.test/whey',
                'variants' => ['nodes' => [['id' => 'gid://shopify/ProductVariant/1', 'sku' => 'MADE-UP-1', 'inventoryPolicy' => 'DENY', 'inventoryItem' => ['tracked' => true]]]],
            ]],
        ]]])]);

        $this->artisan('stockout:derive-intervals', ['--store' => 'CP'])->assertExitCode(0);
        $this->artisan('stockout:estimate-lost-sales', ['--store' => 'CP'])->assertExitCode(0);

        Http::assertSentCount(1);
        $this->assertSame(1, DB::table('variant_availability_intervals')->where('store', 'CP')->count());
        $this->assertSame(1, DB::table('variant_availability_intervals')->where('store', 'BS')->count());
        $this->assertSame(['CP'], DB::table('lost_sales_estimates')->pluck('store')->all());
        $this->assertEquals(4, DB::table('lost_sales_estimates')->value('baseline_units_per_day'));
    }

    private function webhook(string $path, string $secret): TestResponse
    {
        $body = json_encode(['inventory_item_id' => 10, 'location_id' => 100, 'available' => 5, 'updated_at' => '2026-09-15T12:00:00-04:00']);

        return $this->call('POST', $path, [], [], [], [
            'HTTP_X-Shopify-Hmac-Sha256' => base64_encode(hash_hmac('sha256', $body, $secret, true)),
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    public function test_each_stores_webhook_is_checked_against_its_own_secret(): void
    {
        $this->webhook('/webhooks/shopify/inventory-levels-update/cp', 'bs-secret')->assertStatus(401);
        $this->assertDatabaseCount('inventory_snapshots', 0);

        $this->webhook('/webhooks/shopify/inventory-levels-update/cp', 'cp-secret')->assertOk();
        $this->webhook('/webhooks/shopify/inventory-levels-update', 'bs-secret')->assertOk();

        $this->assertSame(['CP', 'BS'], DB::table('inventory_snapshots')->orderBy('id')->pluck('store')->all());
    }

    public function test_registering_a_stores_webhook_uses_that_stores_url(): void
    {
        config(['tools.external_writes' => true]);
        Http::fake([self::CP.'/*' => Http::sequence()
            ->push(['data' => ['currentAppInstallation' => ['app' => ['title' => 'Made-up App']], 'webhookSubscriptions' => ['edges' => []]]])
            ->push(['data' => ['webhookSubscriptionCreate' => [
                'webhookSubscription' => ['id' => 'gid://shopify/WebhookSubscription/1', 'uri' => 'https://tools.example.test/webhooks/shopify/inventory-levels-update/cp'],
                'userErrors' => [],
            ]]]),
        ]);

        $this->artisan('stockout:register-webhook', ['--store' => 'CP'])->assertExitCode(0);

        Http::assertSent(fn (Request $request) => ($request['variables']['webhookSubscription']['uri'] ?? null) === 'https://tools.example.test/webhooks/shopify/inventory-levels-update/cp');
    }

    public function test_a_store_without_its_own_app_says_which_settings_are_missing(): void
    {
        config(['stockout.stores.CP.shopify.access_token' => null]);
        Http::fake();

        $this->artisan('stockout:snapshot-inventory', ['--store' => 'CP'])
            ->expectsOutputToContain('STOCKOUT_CP_SHOPIFY_CLIENT_ID')
            ->assertExitCode(1);
    }

    public function test_the_tool_is_registered_and_its_sweep_starts_switched_off(): void
    {
        $this->assertSame('Canadian Protein Shopify', Tool::where('slug', 'canadian-protein-shopify-lost-sales')->value('group'));
        $this->assertSame(0, (int) DB::table('scheduled_tasks')->where('command', 'stockout:snapshot-inventory --store=CP')->value('enabled'));
    }
}
