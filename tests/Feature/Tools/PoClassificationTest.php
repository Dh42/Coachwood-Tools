<?php

namespace Tests\Feature\Tools;

use App\Models\PoClassificationParams;
use App\Models\PoLineClassification;
use App\Models\PoOverride;
use App\Models\Tool;
use App\Models\User;
use App\Models\VcPoLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PoClassificationTest extends TestCase
{
    use RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'po-classification')->firstOrFail();
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    protected function seedPo(string $poNumber, string $lineClassification, int $requestedQty = 10, int $leadDays = 5): PoClassificationParams
    {
        $params = PoClassificationParams::query()->latest('id')->first() ?? PoClassificationParams::create([
            'discount_threshold_pct' => -5, 'lead_days_threshold' => 30, 'replenishment_weekday' => 'Monday',
            'standard_cost_window_days' => 90, 'standard_cost_min_lines' => 5, 'effective_from' => now()->subDay(),
        ]);

        VcPoLine::create([
            'source' => 'seed_csv', 'po_number' => $poNumber, 'asin' => 'ASIN-'.$poNumber, 'sku' => 'SKU-'.$poNumber,
            'order_date' => '2026-01-05', 'requested_quantity' => $requestedQty, 'cost' => 10.00, 'pulled_at' => now(),
        ]);
        PoLineClassification::create([
            'po_number' => $poNumber, 'asin' => 'ASIN-'.$poNumber, 'parameter_version_id' => $params->id,
            'lead_days' => $leadDays, 'order_weekday' => 'Monday', 'line_classification' => $lineClassification, 'computed_at' => now(),
        ]);

        return $params;
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.po-classification.index'))->assertForbidden();
    }

    public function test_index_lists_classified_pos_with_computed_type(): void
    {
        $this->seedPo('PO-BULK', 'bulk_buy');
        $this->seedPo('PO-ALGO', 'algorithmic');

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-classification.index'));

        $response->assertOk()->assertSee('PO-BULK')->assertSee('PO-ALGO');
    }

    public function test_needs_review_flag_clears_once_an_override_is_set_even_a_reverting_one(): void
    {
        $this->seedPo('PO-REVIEW', 'review_queue');
        $user = $this->userWithAccess();

        $response = $this->actingAs($user)->get(route('tools.po-classification.index'));
        $response->assertOk();
        $this->assertTrue(collect($response->viewData('poList'))->firstWhere('po_number', 'PO-REVIEW')['needs_review']);

        // An override that explicitly reverts to computed (blank override_type)
        // still counts as "a human looked at this" — must clear needs_review.
        PoOverride::create(['po_number' => 'PO-REVIEW', 'override_type' => null, 'reason' => 'confirmed correct', 'changed_at' => now()]);

        $response2 = $this->actingAs($user)->get(route('tools.po-classification.index'));
        $this->assertFalse(collect($response2->viewData('poList'))->firstWhere('po_number', 'PO-REVIEW')['needs_review']);
    }

    public function test_expanding_a_po_returns_the_detail_partial(): void
    {
        $this->seedPo('PO-DETAIL', 'algorithmic');

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-classification.index', ['po' => 'PO-DETAIL', 'ajax' => 1]));

        $response->assertOk()->assertSee('Override history');
    }

    public function test_setting_an_override_persists_and_flips_the_effective_type(): void
    {
        $this->seedPo('PO-OVERRIDE', 'algorithmic');
        $user = $this->userWithAccess();

        $response = $this->actingAs($user)->postJson(route('tools.po-classification.override'), [
            'po_number' => 'PO-OVERRIDE', 'override_type' => 'born_to_run', 'reason' => 'confirmed launch PO',
        ]);

        $response->assertOk();
        $this->assertSame('born_to_run', PoOverride::where('po_number', 'PO-OVERRIDE')->latest('id')->value('override_type'));

        $indexResponse = $this->actingAs($user)->get(route('tools.po-classification.index'));
        $row = collect($indexResponse->viewData('poList'))->firstWhere('po_number', 'PO-OVERRIDE');
        $this->assertSame('born_to_run', $row['effective_type']);
        $this->assertTrue($row['is_overridden']);
    }

    public function test_a_po_with_review_lines_and_no_bulk_buy_line_is_review_not_algorithmic(): void
    {
        // Appendix B.2: the old rollup counted every non-bulk PO as algorithmic, review-queue POs included.
        $this->seedPo('PO-REVIEW', 'review_queue');
        $this->seedPo('PO-ALGO', 'algorithmic');

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-classification.index'));

        $list = collect($response->viewData('poList'))->keyBy('po_number');
        $this->assertSame(['review', 'algorithmic'], [$list['PO-REVIEW']['computed_type'], $list['PO-ALGO']['computed_type']]);
        $this->assertSame(1, $response->viewData('statusCounts')['review']);
        $this->assertSame(1, $response->viewData('statusCounts')['algorithmic']);
    }

    public function test_reverting_an_override_falls_back_to_the_computed_type(): void
    {
        $this->seedPo('PO-REVERT', 'algorithmic');
        $user = $this->userWithAccess();

        PoOverride::create(['po_number' => 'PO-REVERT', 'override_type' => 'manual_order', 'reason' => 'initial', 'changed_at' => now()]);

        $this->actingAs($user)->postJson(route('tools.po-classification.override'), [
            'po_number' => 'PO-REVERT', 'override_type' => '', 'reason' => 'actually algorithmic after all',
        ])->assertOk();

        $indexResponse = $this->actingAs($user)->get(route('tools.po-classification.index'));
        $row = collect($indexResponse->viewData('poList'))->firstWhere('po_number', 'PO-REVERT');
        $this->assertSame('algorithmic', $row['effective_type']);
        $this->assertTrue($row['is_overridden']); // still has an override row on record, just a reverting one
    }
}
