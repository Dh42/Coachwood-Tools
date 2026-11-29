<?php

namespace Tests\Unit\Services\AmazonSalesTracking;

use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\ProductGroupDimension;
use App\Models\ProductGroupMember;
use App\Services\AmazonSalesTracking\GroupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GroupSeederTest extends TestCase
{
    use RefreshDatabase;

    private function row(array $overrides = []): array
    {
        return array_replace([
            'asin' => 'B0REAL0001',
            'sku' => null,
            'title' => 'Real Product',
            'product_type' => 'DRINK_FLAVORED',
            'is_parent' => false,
            'brand' => 'BioSteel',
            'flavor' => null,
        ], $overrides);
    }

    /** Every ASIN a test seeds must already exist in `products` — product_group_members.asin FKs to it. */
    private function makeProducts(array $rows): void
    {
        foreach ($rows as $row) {
            Product::firstOrCreate(['asin' => $row['asin']], [
                'sku' => $row['sku'], 'title' => $row['title'], 'type' => $row['product_type'], 'active' => true,
            ]);
        }
    }

    private function memberGroupName(string $asin, string $dimensionSlug): ?string
    {
        return ProductGroupMember::where('asin', $asin)
            ->whereHas('group.dimension', fn ($q) => $q->where('slug', $dimensionSlug))
            ->first()?->group?->name;
    }

    public function test_a_variation_parent_gets_no_group_membership_at_all(): void
    {
        $rows = [$this->row(['is_parent' => true, 'sku' => '001-315G', 'title' => 'BioSteel Electrolyte Hydration Mix, Grape, 45 Servings'])];
        $this->makeProducts($rows);

        (new GroupSeeder)->seed($rows);

        $this->assertDatabaseCount('product_group_members', 0);
    }

    public function test_sku_prefix_001_resolves_hydration_mix_with_container_size(): void
    {
        $rows = [$this->row(['sku' => '001-315G', 'title' => 'BioSteel Electrolyte Hydration Mix, Grape, 45 Servings', 'flavor' => 'Grape'])];
        $this->makeProducts($rows);

        (new GroupSeeder)->seed($rows);

        $this->assertSame('Hydration Mix', $this->memberGroupName('B0REAL0001', 'product-line'));
        $this->assertSame('Container/tub', $this->memberGroupName('B0REAL0001', 'format'));
        $this->assertSame('45 serving container', $this->memberGroupName('B0REAL0001', 'size'));
        $this->assertSame('Grape', $this->memberGroupName('B0REAL0001', 'flavour'));
    }

    public function test_title_fallback_resolves_product_line_when_sku_is_blank(): void
    {
        // Real case: "High Performance" line, SKU genuinely blank in the source file.
        $rows = [$this->row(['sku' => null, 'title' => 'Biosteel High Performance Sports Drink Powder, Naturally Sweetened with Stevia, Rainbow Twist, 42 To-Go Packets'])];
        $this->makeProducts($rows);

        (new GroupSeeder)->seed($rows);

        $this->assertSame('High Performance', $this->memberGroupName('B0REAL0001', 'product-line'));
        $this->assertSame('Stick pack', $this->memberGroupName('B0REAL0001', 'format'));
        $this->assertSame('42 ct stick', $this->memberGroupName('B0REAL0001', 'size'));
    }

    public function test_a_title_containing_variety_is_assigned_the_variety_pack_flavour(): void
    {
        $rows = [$this->row(['sku' => '001-B30VAUS', 'title' => 'BIOSTEEL Zero Sugar Sports Hydration Mix Variety - Mixed Berry, Rainbow Twist & Blue Raspberry Flavours, 30 Packets', 'flavor' => 'Mixed Berry, Rainbow Twist & Blue Raspberry'])];
        $this->makeProducts($rows);

        (new GroupSeeder)->seed($rows);

        $this->assertSame('Variety Pack', $this->memberGroupName('B0REAL0001', 'flavour'));
    }

    /**
     * Real case with no "Variety" in the title and no SKU signal either
     * (freeze pop, 50-count) — only caught because the title mentions more
     * than one known flavour name at once.
     */
    public function test_a_title_naming_multiple_known_flavours_is_assigned_variety_pack_even_without_a_variety_signal(): void
    {
        $rows = [
            $this->row(['asin' => 'B0FLAVOUR1', 'sku' => 'FP-1', 'title' => 'Some Rainbow Twist Freeze Pop', 'flavor' => 'Rainbow Twist']),
            $this->row(['asin' => 'B0FLAVOUR2', 'sku' => 'FP-2', 'title' => 'Some White Freeze Freeze Pop', 'flavor' => 'White Freeze']),
            $this->row(['asin' => 'B0REAL0001', 'sku' => '2050533', 'title' => 'BioSteel Electrolyte Freeze Pops, 50 Count | Blue Raspberry, Rainbow Twist & White Freeze', 'flavor' => null]),
        ];
        $this->makeProducts($rows);

        (new GroupSeeder)->seed($rows);

        $this->assertSame('Variety Pack', $this->memberGroupName('B0REAL0001', 'flavour'));
    }

    public function test_a_blank_flavor_field_is_filled_from_a_plain_single_flavour_title(): void
    {
        // Vocabulary is built from OTHER rows' clean flavor#1.value — this row's own field is blank.
        $rows = [
            $this->row(['asin' => 'B0VOCAB01', 'sku' => 'X-1', 'title' => 'Some Grape Product', 'flavor' => 'Grape']),
            $this->row(['asin' => 'B0REAL0001', 'sku' => null, 'title' => 'Biosteel High Performance Sports Drink Powder, Grape, 700g 1 Count', 'flavor' => null]),
        ];
        $this->makeProducts($rows);

        (new GroupSeeder)->seed($rows);

        $this->assertSame('Grape', $this->memberGroupName('B0REAL0001', 'flavour'));
    }

    public function test_protein_lines_get_no_flavour_membership_at_all(): void
    {
        $rows = [$this->row(['sku' => '070-IB725', 'title' => 'BioSteel 100% Whey Protein Powder, Chocolate, 14 Servings', 'flavor' => 'Chocolate'])];
        $this->makeProducts($rows);

        (new GroupSeeder)->seed($rows);

        $this->assertSame('Whey Protein', $this->memberGroupName('B0REAL0001', 'product-line'));
        $this->assertNull($this->memberGroupName('B0REAL0001', 'flavour'));
    }

    public function test_a_manual_membership_is_never_touched_by_reseeding(): void
    {
        $rows = [$this->row(['sku' => '001-315G', 'title' => 'BioSteel Electrolyte Hydration Mix, Grape, 45 Servings'])];
        $this->makeProducts($rows);

        $dimension = ProductGroupDimension::firstOrCreate(['slug' => 'product-line'], ['name' => 'Product Line', 'sort_order' => 1]);
        $manualGroup = ProductGroup::create(['dimension_id' => $dimension->id, 'slug' => 'manually-chosen', 'name' => 'Manually Chosen', 'sort_order' => 0]);
        ProductGroupMember::create(['group_id' => $manualGroup->id, 'asin' => 'B0REAL0001', 'assigned_by' => 'manual']);

        (new GroupSeeder)->seed($rows);

        $this->assertSame('Manually Chosen', $this->memberGroupName('B0REAL0001', 'product-line'));
    }

    public function test_a_stale_seed_membership_is_replaced_when_a_rerun_disagrees(): void
    {
        $seeder = new GroupSeeder;
        $rows = [$this->row(['sku' => '001-315G', 'title' => 'BioSteel Electrolyte Hydration Mix, Grape, 45 Servings'])];
        $this->makeProducts($rows);
        $seeder->seed($rows);
        $this->assertSame('Hydration Mix', $this->memberGroupName('B0REAL0001', 'product-line'));

        // Same ASIN, SKU now says a different line entirely — a real re-import scenario (e.g. a corrected export).
        $revised = [$this->row(['sku' => '011-16RT', 'title' => 'BioSteel Hydration Mix, Rainbow Twist, 16 Single Serving Packets'])];
        $seeder->seed($revised);

        $this->assertSame('High Performance', $this->memberGroupName('B0REAL0001', 'product-line'));
        $this->assertSame(1, ProductGroupMember::where('asin', 'B0REAL0001')->whereHas('group.dimension', fn ($q) => $q->where('slug', 'product-line'))->count());
    }

    public function test_reseeding_with_no_changes_does_not_duplicate_or_recreate_rows(): void
    {
        $rows = [$this->row(['sku' => '001-315G', 'title' => 'BioSteel Electrolyte Hydration Mix, Grape, 45 Servings', 'flavor' => 'Grape'])];
        $this->makeProducts($rows);
        $seeder = new GroupSeeder;

        $seeder->seed($rows);
        $memberIdsBefore = ProductGroupMember::pluck('id')->sort()->values();

        $result = $seeder->seed($rows);

        $memberIdsAfter = ProductGroupMember::pluck('id')->sort()->values();
        $this->assertSame(0, $result['seeded']);
        $this->assertTrue($memberIdsBefore->diff($memberIdsAfter)->isEmpty());
        $this->assertTrue($memberIdsAfter->diff($memberIdsBefore)->isEmpty());
    }

    public function test_an_unresolvable_asin_is_reported_in_the_review_list_not_silently_dropped(): void
    {
        $rows = [$this->row(['sku' => 'TOTALLY-UNKNOWN-SKU', 'title' => 'Something With No Recognizable Pattern At All'])];
        $this->makeProducts($rows);

        $result = (new GroupSeeder)->seed($rows);

        $this->assertArrayHasKey('B0REAL0001', $result['unresolved']);
        $this->assertContains('product-line', $result['unresolved']['B0REAL0001']);
        $this->assertNull($this->memberGroupName('B0REAL0001', 'product-line'));
    }
}
