<?php

namespace Tests\Feature\Tools\AmazonSalesTracking;

use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\ProductGroupDimension;
use App\Models\ProductGroupMember;
use App\Models\Tool;
use App\Models\User;
use App\Services\AmazonSalesTracking\SalesAggregationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\Support\SalesRollupRows;
use Tests\TestCase;

class ReportControllerTest extends TestCase
{
    use RefreshDatabase, SalesRollupRows;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'amazon-sales-tracking')->firstOrFail();
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    private function seedGroupWithSales(): ProductGroup
    {
        $dimension = ProductGroupDimension::create(['slug' => 'flavour', 'name' => 'Flavour', 'sort_order' => 1]);
        $group = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'grape', 'name' => 'Grape', 'sort_order' => 1]);
        $product = Product::create(['asin' => 'B0GRAPE001', 'sku' => 'SKU-1', 'title' => 'Grape Product', 'type' => 'DRINK_FLAVORED', 'active' => true]);
        ProductGroupMember::create(['group_id' => $group->id, 'asin' => $product->asin, 'assigned_by' => 'seed']);

        foreach ([['2026-08-16', 100], ['2026-08-23', 120]] as [$start, $units]) {
            $this->salesRow([
                'asin' => $product->asin, 'marketplace_id' => 'A2EUQ1WTGCTBG2', 'selling_program' => 'RETAIL',
                'distributor_view' => 'MANUFACTURING', 'period_type' => 'week',
                'period_start' => $start, 'period_end' => Carbon::parse($start)->addDays(6)->toDateString(),
                'ordered_units' => $units, 'ordered_revenue' => $units * 10, 'shipped_units' => $units,
                'shipped_cogs' => $units * 4, 'shipped_revenue' => $units * 9, 'customer_returns' => 0,
                'currency' => 'CAD', 'pulled_at' => now(),
            ]);
        }

        return $group;
    }

    public function test_a_period_with_unknown_cogs_is_a_gap_in_the_trend_not_zero(): void
    {
        $group = $this->seedGroupWithSales();
        DB::table('amazon_sales_rollups')->where('period_start', '2026-08-16')->update(['shipped_cogs' => null]);

        $series = app(SalesAggregationService::class)->groupSeries($group->id, 'shipped_cogs', 'week');

        $this->assertSame(['2026-08-23' => 480.0], $series);
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.amazon-sales-tracking.index'))->assertForbidden();
    }

    public function test_default_tab_is_movers(): void
    {
        $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.index'))
            ->assertOk()
            ->assertSee('Movers');
    }

    public function test_an_invalid_tab_falls_back_to_movers_rather_than_erroring(): void
    {
        $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.index', ['tab' => 'not-a-real-tab']))
            ->assertOk();
    }

    public function test_movers_ranks_by_contribution_to_change_not_percent(): void
    {
        // Group A: small base (2 -> 8, a 300% jump but tiny absolute delta).
        // Group B: large base (1000 -> 1100, only 10% but a much bigger absolute delta).
        $dimension = ProductGroupDimension::create(['slug' => 'flavour', 'name' => 'Flavour', 'sort_order' => 1]);
        $groupA = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'tiny', 'name' => 'Tiny Jumper', 'sort_order' => 1]);
        $groupB = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'big', 'name' => 'Big Mover', 'sort_order' => 2]);
        $productA = Product::create(['asin' => 'B0TINY0001', 'sku' => 'A', 'title' => 'A', 'type' => 'X', 'active' => true]);
        $productB = Product::create(['asin' => 'B0BIG00001', 'sku' => 'B', 'title' => 'B', 'type' => 'X', 'active' => true]);
        ProductGroupMember::create(['group_id' => $groupA->id, 'asin' => $productA->asin, 'assigned_by' => 'seed']);
        ProductGroupMember::create(['group_id' => $groupB->id, 'asin' => $productB->asin, 'assigned_by' => 'seed']);

        foreach ([['2026-08-16', $productA->asin, 2], ['2026-08-23', $productA->asin, 8], ['2026-08-16', $productB->asin, 1000], ['2026-08-23', $productB->asin, 1100]] as [$start, $asin, $units]) {
            $this->salesRow([
                'asin' => $asin, 'marketplace_id' => 'A2EUQ1WTGCTBG2', 'selling_program' => 'RETAIL',
                'distributor_view' => 'MANUFACTURING', 'period_type' => 'week',
                'period_start' => $start, 'period_end' => Carbon::parse($start)->addDays(6)->toDateString(),
                'ordered_units' => $units, 'ordered_revenue' => $units, 'shipped_units' => $units,
                'shipped_cogs' => $units, 'shipped_revenue' => $units, 'customer_returns' => 0,
                'currency' => 'CAD', 'pulled_at' => now(),
            ]);
        }

        $response = $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.index', ['tab' => 'movers']));

        $response->assertOk();
        // "Big Mover" (delta 100) must render before "Tiny Jumper" (delta 6) in the response body.
        $body = $response->getContent();
        $this->assertLessThan(strpos($body, 'Tiny Jumper'), strpos($body, 'Big Mover'));
    }

    public function test_trend_tab_with_no_group_selected_shows_a_prompt_not_an_error(): void
    {
        $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.index', ['tab' => 'trend']))
            ->assertOk()
            ->assertSee('Pick a group');
    }

    public function test_trend_tab_with_a_selected_group_renders_its_chart_data(): void
    {
        $group = $this->seedGroupWithSales();

        $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.index', ['tab' => 'trend', 'group' => $group->id]))
            ->assertOk()
            ->assertSee('Grape Product');
    }

    public function test_dimension_breakdown_tab_renders(): void
    {
        $this->seedGroupWithSales();

        $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.index', ['tab' => 'dimension-breakdown', 'dimension' => 'flavour']))
            ->assertOk()
            ->assertSee('Mix share');
    }

    public function test_cross_tab_with_no_dimensions_shows_a_prompt(): void
    {
        $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.index', ['tab' => 'cross-tab']))
            ->assertOk();
    }

    public function test_cross_tab_renders_a_grid_when_an_asin_has_memberships_in_both_dimensions(): void
    {
        $flavourDim = ProductGroupDimension::create(['slug' => 'flavour', 'name' => 'Flavour', 'sort_order' => 1]);
        $formatDim = ProductGroupDimension::create(['slug' => 'format', 'name' => 'Format', 'sort_order' => 2]);
        $flavourGroup = ProductGroup::create(['dimension_id' => $flavourDim->id, 'slug' => 'grape', 'name' => 'Grape', 'sort_order' => 1]);
        $formatGroup = ProductGroup::create(['dimension_id' => $formatDim->id, 'slug' => 'stick', 'name' => 'Stick Pack', 'sort_order' => 1]);
        $product = Product::create(['asin' => 'B0CROSS001', 'sku' => 'X', 'title' => 'X', 'type' => 'X', 'active' => true]);
        ProductGroupMember::create(['group_id' => $flavourGroup->id, 'asin' => $product->asin, 'assigned_by' => 'seed']);
        ProductGroupMember::create(['group_id' => $formatGroup->id, 'asin' => $product->asin, 'assigned_by' => 'seed']);
        $this->salesRow([
            'asin' => $product->asin, 'marketplace_id' => 'A2EUQ1WTGCTBG2', 'selling_program' => 'RETAIL',
            'distributor_view' => 'MANUFACTURING', 'period_type' => 'week',
            'period_start' => '2026-08-23', 'period_end' => '2026-08-29',
            'ordered_units' => 50, 'ordered_revenue' => 500, 'shipped_units' => 50,
            'shipped_cogs' => 200, 'shipped_revenue' => 450, 'customer_returns' => 0,
            'currency' => 'CAD', 'pulled_at' => now(),
        ]);

        $response = $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.index', ['tab' => 'cross-tab', 'row_dimension' => 'flavour', 'col_dimension' => 'format']));

        $response->assertOk()->assertSee('Grape')->assertSee('Stick Pack')->assertSee('50');
    }
}
