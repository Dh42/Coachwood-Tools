<?php

namespace Tests\Feature\Tools;

use App\Models\Product;
use App\Models\Tool;
use App\Models\User;
use App\Models\VcPoLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PoStatsTest extends TestCase
{
    use RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'po-stats')->firstOrFail();
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    /** A confirmed (seed_csv) line — has_confirmed_acceptance = 1 in v_po_stats_source. */
    protected function confirmedLine(string $poNumber, string $windowStart, int $requested, int $accepted, float $cost): VcPoLine
    {
        return VcPoLine::create([
            'source' => 'seed_csv', 'po_number' => $poNumber, 'asin' => 'ASIN'.substr(md5($poNumber), 0, 8),
            'sku' => 'SKU-'.$poNumber, 'window_start' => $windowStart, 'window_end' => $windowStart,
            'requested_quantity' => $requested, 'accepted_quantity' => $accepted, 'cost' => $cost, 'pulled_at' => now(),
        ]);
    }

    /** An API-only line never checked by PO Checker — has_confirmed_acceptance = 0. */
    protected function unconfirmedLine(string $poNumber, string $windowStart, int $requested, float $cost): VcPoLine
    {
        return VcPoLine::create([
            'source' => 'api', 'po_number' => $poNumber, 'asin' => 'ASIN'.substr(md5($poNumber), 0, 8),
            'sku' => 'SKU-'.$poNumber, 'window_start' => $windowStart, 'window_end' => $windowStart,
            'requested_quantity' => $requested, 'accepted_quantity' => 0, 'cost' => $cost, 'pulled_at' => now(),
        ]);
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.po-stats.index'))->assertForbidden();
    }

    public function test_default_range_excludes_a_far_future_window(): void
    {
        $this->confirmedLine('PO-NEAR', now()->subDays(5)->toDateString(), 10, 10, 5.00);
        $this->confirmedLine('PO-FUTURE', now()->addMonths(3)->toDateString(), 20, 20, 5.00);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-stats.index'));

        $response->assertOk();
        $response->assertViewHas('kpis', fn ($kpis) => $kpis['units_accepted'] === 10);
    }

    public function test_explicit_future_end_date_includes_the_future_window(): void
    {
        $this->confirmedLine('PO-NEAR', now()->subDays(5)->toDateString(), 10, 10, 5.00);
        $this->confirmedLine('PO-FUTURE', now()->addMonths(3)->toDateString(), 20, 20, 5.00);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-stats.index', [
            'start' => now()->subYear()->toDateString(),
            'end' => now()->addYear()->toDateString(),
        ]));

        $response->assertOk();
        $response->assertViewHas('kpis', fn ($kpis) => $kpis['units_accepted'] === 30);
    }

    public function test_all_time_preset_clears_both_bounds_and_includes_everything(): void
    {
        $this->confirmedLine('PO-OLD', now()->subYears(3)->toDateString(), 10, 10, 5.00);
        $this->confirmedLine('PO-FUTURE', now()->addYears(2)->toDateString(), 20, 20, 5.00);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-stats.index', ['start' => '', 'end' => '']));

        $response->assertOk();
        $response->assertViewHas('kpis', fn ($kpis) => $kpis['units_accepted'] === 30);
    }

    public function test_unconfirmed_api_only_lines_never_count_toward_lost_revenue(): void
    {
        $this->unconfirmedLine('PO-API', now()->subDays(2)->toDateString(), 50, 9.99);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-stats.index'));

        $response->assertOk();
        $kpis = $response->viewData('kpis');
        $this->assertEquals(0, $kpis['lost_revenue']);
        $this->assertSame(0, $kpis['po_count']);
    }

    public function test_sku_table_rolls_up_each_sku_with_product_costs_and_exports_for_the_same_range(): void
    {
        Product::factory()->create(['asin' => 'B0WHEY', 'sku' => 'WHEY-1', 'title' => 'Whey, Vanilla', 'cost' => 20, 'cogs' => 8]);
        $line = fn (string $po, string $asin, string $sku, string $window, int $requested, int $accepted, float $cost) => VcPoLine::create([
            'source' => 'seed_csv', 'po_number' => $po, 'asin' => $asin, 'sku' => $sku, 'product_name' => 'From the PO',
            'window_start' => $window, 'window_end' => $window,
            'requested_quantity' => $requested, 'accepted_quantity' => $accepted, 'cost' => $cost, 'pulled_at' => now(),
        ]);
        $line('PO-1', 'B0WHEY', 'WHEY-1', '2026-03-02', 100, 80, 20.00);
        $line('PO-2', 'B0WHEY', 'WHEY-1', '2026-03-09', 50, 50, 18.00);
        $line('PO-3', 'B0BAR', 'BAR-1', '2026-03-09', 10, 0, 5.00);
        $line('PO-4', 'B0WHEY', 'WHEY-1', '2026-06-01', 999, 999, 20.00); // outside the range

        $range = ['start' => '2026-03-01', 'end' => '2026-03-31'];
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-stats.index', $range))->assertOk();

        $rows = collect($response->viewData('skuRows'))->keyBy('sku');
        $this->assertSame(['WHEY-1', 'BAR-1'], $rows->keys()->all());
        $whey = $rows['WHEY-1'];
        $this->assertSame([2, 150, 130, 'Whey, Vanilla', 20.0, 8.0, 20], [$whey['po_count'], $whey['requested'], $whey['accepted'], $whey['title'], $whey['amazon_cost'], $whey['our_cogs'], $whey['units_short']]);
        $this->assertEqualsWithDelta(130 / 150, $whey['fill_rate'], 1e-9);
        $this->assertEquals(2500.00, $whey['dollars_sent']); // 80 × 20 + 50 × 18
        $this->assertEqualsWithDelta((100 * 20 + 50 * 18) / 150, $whey['po_unit_cost'], 1e-9);
        $this->assertEquals(400.00, $whey['lost_revenue']);
        // No product on file: falls back to the PO's own name, no costs; a fully rejected SKU still has a PO price.
        $this->assertSame(['From the PO', null, 0.0, 5.0], [$rows['BAR-1']['title'], $rows['BAR-1']['amazon_cost'], $rows['BAR-1']['fill_rate'], $rows['BAR-1']['po_unit_cost']]);
        $response->assertSee(route('tools.po-stats.export-csv', $range));

        $csv = $this->actingAs($this->userWithAccess())->get(route('tools.po-stats.export-csv', $range))
            ->assertOk()->assertDownload('po-stats-skus-2026-03-01-to-2026-03-31.csv')->getContent();
        $lines = array_map('str_getcsv', explode("\n", trim($csv)));
        $this->assertSame(['SKU', 'ASIN', 'Title', 'POs', 'Units requested', 'Units accepted', 'Fill rate', '$ sent', 'PO unit cost', 'Amazon cost', 'Our COGS', 'Units short', 'Lost revenue'], $lines[0]);
        $this->assertSame(['WHEY-1', 'B0WHEY', 'Whey, Vanilla', '2', '150', '130', '0.8667', '2500.00', '19.33', '20.00', '8.00', '20', '400.00'], $lines[1]);
        $this->assertCount(3, $lines);

        $user = User::factory()->create();
        $user->assignRole('user');
        $this->actingAs($user)->get(route('tools.po-stats.export-csv'))->assertForbidden();
    }
}
