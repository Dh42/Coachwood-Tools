<?php

namespace Tests\Feature\Tools\AmazonSalesTracking;

use App\Models\Product;
use App\Models\ProductCatalogAttribute;
use App\Models\ProductGroup;
use App\Models\ProductGroupDimension;
use App\Models\ProductGroupMember;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GroupManagementTest extends TestCase
{
    use RefreshDatabase;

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

    private function product(string $asin, string $title = 'Real Product'): Product
    {
        return Product::create(['asin' => $asin, 'sku' => "SKU-{$asin}", 'title' => $title, 'type' => 'DRINK_FLAVORED', 'active' => true]);
    }

    private function dimension(string $slug = 'flavour'): ProductGroupDimension
    {
        return ProductGroupDimension::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug), 'sort_order' => 1]);
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.amazon-sales-tracking.groups.index'))->assertForbidden();
    }

    public function test_groups_index_lists_dimensions_and_groups(): void
    {
        $dimension = $this->dimension();
        $group = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'grape', 'name' => 'Grape', 'sort_order' => 1]);

        $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.groups.index'))
            ->assertOk()
            ->assertSee('Flavour')
            ->assertSee('Grape');
    }

    public function test_a_new_dimension_can_be_created(): void
    {
        $response = $this->actingAs($this->userWithAccess())
            ->post(route('tools.amazon-sales-tracking.groups.dimensions.store'), ['name' => 'Packaging']);

        $response->assertRedirect();
        $this->assertDatabaseHas('product_group_dimensions', ['slug' => 'packaging', 'name' => 'Packaging']);
    }

    public function test_a_duplicate_dimension_name_is_rejected(): void
    {
        $this->dimension('packaging');

        $response = $this->actingAs($this->userWithAccess())
            ->post(route('tools.amazon-sales-tracking.groups.dimensions.store'), ['name' => 'Packaging']);

        $response->assertSessionHasErrors('name');
        $this->assertSame(1, ProductGroupDimension::where('slug', 'packaging')->count());
    }

    public function test_a_new_group_can_be_created_within_a_dimension(): void
    {
        $dimension = $this->dimension();

        $response = $this->actingAs($this->userWithAccess())
            ->post(route('tools.amazon-sales-tracking.groups.store'), ['dimension_id' => $dimension->id, 'name' => 'Watermelon']);

        $response->assertRedirect();
        $this->assertDatabaseHas('product_groups', ['dimension_id' => $dimension->id, 'slug' => 'watermelon']);
    }

    public function test_group_show_lists_current_members_and_candidates(): void
    {
        $dimension = $this->dimension();
        $group = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'grape', 'name' => 'Grape', 'sort_order' => 1]);
        $member = $this->product('B0MEMBER01', 'Already In Group');
        ProductGroupMember::create(['group_id' => $group->id, 'asin' => $member->asin, 'assigned_by' => 'seed']);
        $candidate = $this->product('B0CANDIDATE1', 'Not Yet Added');

        $response = $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.groups.show', $group));

        $response->assertOk()
            ->assertSee('Already In Group')
            ->assertSee('Not Yet Added')
            ->assertSee('Seeded');
    }

    public function test_adding_members_writes_assigned_by_manual(): void
    {
        $dimension = $this->dimension();
        $group = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'grape', 'name' => 'Grape', 'sort_order' => 1]);
        $product = $this->product('B0NEWMEMB1');

        $response = $this->actingAs($this->userWithAccess())
            ->post(route('tools.amazon-sales-tracking.groups.members.add', $group), ['asins' => [$product->asin]]);

        $response->assertRedirect();
        $this->assertDatabaseHas('product_group_members', ['group_id' => $group->id, 'asin' => $product->asin, 'assigned_by' => 'manual']);
    }

    public function test_removing_a_member_only_affects_that_group(): void
    {
        $dimension = $this->dimension();
        $groupA = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'grape', 'name' => 'Grape', 'sort_order' => 1]);
        $groupB = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'grape-again', 'name' => 'Grape Again', 'sort_order' => 2]);
        $product = $this->product('B0MULTI001');
        ProductGroupMember::create(['group_id' => $groupA->id, 'asin' => $product->asin, 'assigned_by' => 'manual']);
        ProductGroupMember::create(['group_id' => $groupB->id, 'asin' => $product->asin, 'assigned_by' => 'manual']);

        $this->actingAs($this->userWithAccess())
            ->delete(route('tools.amazon-sales-tracking.groups.members.remove', [$groupA, $product->asin]))
            ->assertRedirect();

        $this->assertDatabaseMissing('product_group_members', ['group_id' => $groupA->id, 'asin' => $product->asin]);
        $this->assertDatabaseHas('product_group_members', ['group_id' => $groupB->id, 'asin' => $product->asin]);
    }

    public function test_a_group_can_be_renamed(): void
    {
        $dimension = $this->dimension();
        $group = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'grape', 'name' => 'Grape', 'sort_order' => 1]);

        $this->actingAs($this->userWithAccess())
            ->put(route('tools.amazon-sales-tracking.groups.update', $group), ['name' => 'Concord Grape', 'sort_order' => 5])
            ->assertRedirect();

        $group->refresh();
        $this->assertSame('Concord Grape', $group->name);
        $this->assertSame(5, $group->sort_order);
    }

    public function test_deleting_a_group_cascades_its_memberships(): void
    {
        $dimension = $this->dimension();
        $group = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'grape', 'name' => 'Grape', 'sort_order' => 1]);
        $product = $this->product('B0DELETEE1');
        ProductGroupMember::create(['group_id' => $group->id, 'asin' => $product->asin, 'assigned_by' => 'manual']);

        $this->actingAs($this->userWithAccess())
            ->delete(route('tools.amazon-sales-tracking.groups.destroy', $group))
            ->assertRedirect();

        $this->assertDatabaseMissing('product_groups', ['id' => $group->id]);
        $this->assertDatabaseMissing('product_group_members', ['group_id' => $group->id]);
    }

    public function test_products_page_lists_group_memberships_as_chips(): void
    {
        $dimension = $this->dimension();
        $group = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'grape', 'name' => 'Grape', 'sort_order' => 1]);
        $product = $this->product('B0CHIPTET1', 'Chip Test Product');
        ProductCatalogAttribute::create(['asin' => $product->asin, 'is_parent' => false, 'status' => 'active']);
        ProductGroupMember::create(['group_id' => $group->id, 'asin' => $product->asin, 'assigned_by' => 'manual']);

        $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.products.index'))
            ->assertOk()
            ->assertSee('Chip Test Product')
            ->assertSee('Grape');
    }

    public function test_products_page_filters_to_unassigned_in_a_dimension(): void
    {
        $dimension = $this->dimension();
        $group = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'grape', 'name' => 'Grape', 'sort_order' => 1]);

        $assigned = $this->product('B0ASSIGND1', 'Assigned Product');
        ProductCatalogAttribute::create(['asin' => $assigned->asin, 'is_parent' => false, 'status' => 'active']);
        ProductGroupMember::create(['group_id' => $group->id, 'asin' => $assigned->asin, 'assigned_by' => 'manual']);

        $unassigned = $this->product('B0UNASSGN1', 'Unassigned Product');
        ProductCatalogAttribute::create(['asin' => $unassigned->asin, 'is_parent' => false, 'status' => 'active']);

        $response = $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.products.index', ['unassigned_in' => 'flavour']));

        $response->assertOk()->assertSee('Unassigned Product')->assertDontSee('Assigned Product');
    }

    public function test_a_parent_asin_never_appears_on_the_products_page(): void
    {
        $parent = $this->product('B0PARENT01', 'Variation Parent');
        ProductCatalogAttribute::create(['asin' => $parent->asin, 'is_parent' => true, 'status' => 'active']);

        $this->actingAs($this->userWithAccess())
            ->get(route('tools.amazon-sales-tracking.products.index'))
            ->assertOk()
            ->assertDontSee('Variation Parent');
    }
}
