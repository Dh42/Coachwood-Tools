<?php

namespace Tests\Feature\Tools;

use App\Models\Product;
use App\Models\ScanRun;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Support\PriceChecks;
use Tests\TestCase;

/**
 * Ported from the old app's PriceMonitorTest (Phase 2 plan, step 3), on the
 * renamed tool (Pricing Intelligence) and the new table. Its five products
 * page tests moved with the products page to ProductsPageTest (decision 2026-11-29).
 */
class PriceMonitorTest extends TestCase
{
    use PriceChecks, RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);

        $this->tool = Tool::where('slug', 'pricing-intelligence')->firstOrFail();
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.pricing-intelligence.index'))->assertForbidden();
        $this->actingAs($user)->get(route('tools.pricing-intelligence.trends.index'))->assertForbidden();
    }

    public function test_admins_can_access_without_the_permission_checkbox(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)->get(route('tools.pricing-intelligence.index'))->assertOk();
    }

    public function test_dashboard_shows_an_empty_state_with_no_scan_yet(): void
    {
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.pricing-intelligence.index'));

        $response->assertOk();
        $response->assertSee('No scan has run yet');
    }

    public function test_dashboard_shows_tally_and_flagged_rows_by_default(): void
    {
        $product = Product::create(['asin' => 'B000000001', 'sku' => 'SKU-1', 'title' => 'Flagged Product', 'type' => 'DRINK_FLAVORED', 'list_price' => 20, 'cost' => 10, 'active' => true]);
        $run = ScanRun::create(['run_date' => today(), 'status' => 'complete', 'total_items' => 1, 'done_items' => 1]);

        $this->priceCheck([
            'scan_run_id' => $run->id, 'product_id' => $product->id, 'province_code' => 'ON',
            'checked_at' => now(), 'price' => 5.00, 'blocked' => false, 'status' => 'belowcost',
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.pricing-intelligence.index'));

        $response->assertOk();
        $response->assertSee('Flagged Product');
        $response->assertSee('B000000001');
    }

    public function test_csv_export_contains_the_expected_header_and_rows(): void
    {
        $product = Product::create(['asin' => 'B000000001', 'sku' => 'SKU-1', 'title' => 'Export Product', 'type' => 'DRINK_FLAVORED', 'list_price' => 20, 'cost' => 10, 'active' => true]);
        $run = ScanRun::create(['run_date' => today(), 'status' => 'complete', 'total_items' => 1, 'done_items' => 1]);

        $this->priceCheck([
            'scan_run_id' => $run->id, 'product_id' => $product->id, 'province_code' => 'ON',
            'checked_at' => now(), 'price' => 5.00, 'seller' => 'Amazon.ca', 'blocked' => false, 'status' => 'belowcost',
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.pricing-intelligence.export', ['export' => 'all']));

        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString('ASIN,SKU,Title', $content);
        $this->assertStringContainsString('B000000001', $content);
    }

    public function test_trends_page_renders_with_no_data_yet(): void
    {
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.pricing-intelligence.trends.index'));

        $response->assertOk();
        $response->assertSee('day(s) of completed scan data');
    }

    public function test_drilldown_returns_matching_products_for_a_category(): void
    {
        $product = Product::create(['asin' => 'B000000001', 'sku' => 'SKU-1', 'title' => 'Gap Product', 'type' => 'DRINK_FLAVORED', 'list_price' => 20, 'cost' => 10, 'active' => true]);
        $run = ScanRun::create(['run_date' => today(), 'status' => 'complete', 'total_items' => 2, 'done_items' => 2]);

        $this->priceCheck(['scan_run_id' => $run->id, 'product_id' => $product->id, 'province_code' => 'ON', 'checked_at' => now(), 'price' => 20.00, 'seller' => 'Amazon.ca', 'blocked' => false, 'status' => 'ok']);
        $this->priceCheck(['scan_run_id' => $run->id, 'product_id' => $product->id, 'province_code' => 'BC', 'checked_at' => now(), 'price' => null, 'blocked' => false, 'status' => 'nooffer']);

        $response = $this->actingAs($this->userWithAccess())
            ->get(route('tools.pricing-intelligence.trends.drilldown', ['run_id' => $run->id, 'cat' => 'gap']));

        $response->assertOk();
        $response->assertJsonFragment(['asin' => 'B000000001']);
    }

    public function test_drilldown_rejects_an_unknown_category(): void
    {
        $run = ScanRun::create(['run_date' => today(), 'status' => 'complete', 'total_items' => 0, 'done_items' => 0]);

        $response = $this->actingAs($this->userWithAccess())
            ->get(route('tools.pricing-intelligence.trends.drilldown', ['run_id' => $run->id, 'cat' => 'not-a-real-category']));

        $response->assertStatus(400);
    }

    public function test_the_old_urls_redirect_keeping_the_query(): void
    {
        $this->get('/tools/price-monitor?date=2026-11-01')->assertStatus(301)->assertRedirect('/tools/pricing-intelligence?date=2026-11-01');
        $this->get('/tools/price-monitor/trends?range=90')->assertRedirect('/tools/pricing-intelligence/trends?range=90');
        $this->get('/tools/price-monitor/alert-settings')->assertRedirect('/tools/pricing-intelligence/alert-settings');
        // The products page moved to Products (decision 2026-11-29).
        $this->get('/tools/price-monitor/products')->assertRedirect('/tools/products');
    }

    public function test_the_dashboard_says_which_app_scanned_and_links_to_the_old_products_page(): void
    {
        $product = Product::create(['asin' => 'B000000001', 'sku' => 'SKU-1', 'title' => 'Copied Product', 'type' => 'DRINK_FLAVORED', 'list_price' => 20, 'cost' => 10, 'active' => true]);
        $run = ScanRun::create(['run_date' => today(), 'status' => 'complete', 'source' => 'old_app', 'total_items' => 1, 'done_items' => 1, 'completed_at' => now()]);
        $this->priceCheck(['scan_run_id' => $run->id, 'product_id' => $product->id, 'province_code' => 'ON', 'price' => 19.00, 'seller' => 'Amazon.ca', 'status' => 'ok']);

        $this->actingAs($this->userWithAccess())->get(route('tools.pricing-intelligence.index'))
            ->assertOk()
            ->assertSee('Scanned by the old app')
            ->assertSee(config('pricing.old_products_url'), false)
            ->assertSee('data-tour="pm-tour-btn-steps"', false);
    }
}
