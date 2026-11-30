<?php

namespace Tests\Feature\Tools;

use App\Models\NrpDeductionRate;
use App\Models\NrpParams;
use App\Models\Product;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Support\PriceChecks;
use Tests\Support\WeeklyCosts;
use Tests\TestCase;

class NetRealizedPriceTest extends TestCase
{
    use PriceChecks, RefreshDatabase, WeeklyCosts;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'net-realized-price')->firstOrFail();

        NrpParams::create([
            'effective_from' => now(), 'owner' => 'Marketplace', 'unit_basis' => 'received',
            'lump_sum_allocation_method' => 'pro_rata_units', 'variance_threshold_pct' => 15,
            'below_cogs_alert_enabled' => true, 'reason' => 'seed', 'changed_by' => null,
        ]);
        foreach (['freight' => 0, 'damage' => 1, 'marketing' => 2, 'coop' => 3, 'early_pay' => 4] as $key => $order) {
            NrpDeductionRate::create([
                'rate_key' => $key, 'rate_pct' => 5, 'base_type' => 'gross', 'display_order' => $order,
                'effective_from' => now(), 'reason' => 'seed', 'changed_by' => null,
            ]);
        }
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

        $this->actingAs($user)->get(route('tools.net-realized-price.index'))->assertForbidden();
    }

    public function test_shows_empty_state_message_with_no_data(): void
    {
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.net-realized-price.index'));

        $response->assertOk()->assertSee('No cost data yet');
    }

    public function test_overview_tab_renders_with_real_data(): void
    {
        Product::factory()->create(['asin' => 'B1', 'sku' => 'SKU-1', 'cost' => 10]);
        $this->weeklyCost([
            'dedup_key' => str_repeat('a', 64), 'asin' => 'B1',
            'period_start' => now()->subWeeks(2)->toDateString(), 'period_end' => now()->subWeeks(2)->toDateString(),
            'shipped_units' => 100, 'shipped_revenue' => 3600, 'shipped_cogs' => 1000,
            'effective_contra_cogs' => 200, 'pulled_at' => now(),
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.net-realized-price.index', ['tab' => 'overview']));

        $response->assertOk()->assertSee('SKU-1');
    }

    /** Seeds one week of NRP data for B1 netting $8.00/unit: (1000 − 200) ÷ 100. */
    protected function seedB1Week(): void
    {
        $this->weeklyCost([
            'asin' => 'B1', 'period_start' => now()->subWeeks(2)->toDateString(), 'period_end' => now()->subWeeks(2)->toDateString(),
            'shipped_units' => 100, 'shipped_revenue' => 3600, 'shipped_cogs' => 1000,
            'effective_contra_cogs' => 200, 'pulled_at' => now(),
        ]);
    }

    public function test_overview_cogs_column_and_below_cogs_flag_use_our_cogs_not_amazons_cost(): void
    {
        // Amazon pays $10, it costs us $9 to make, we net $8: below OUR cost.
        Product::factory()->create(['asin' => 'B1', 'sku' => 'SKU-1', 'cost' => 10, 'cogs' => 9]);
        $this->seedB1Week();

        $this->actingAs($this->userWithAccess())->get(route('tools.net-realized-price.index', ['tab' => 'overview']))
            ->assertOk()->assertSee('Our COGS')->assertSee('$9.00')->assertSee('$8.00 ⚠', false)
            ->assertSee('Amazon cost')->assertSee('$10.00');
    }

    public function test_net_price_under_amazons_cost_but_over_our_cogs_is_not_flagged(): void
    {
        // Used to be flagged: $8 net < $10 Amazon cost, but it only costs us $5.
        Product::factory()->create(['asin' => 'B1', 'sku' => 'SKU-1', 'cost' => 10, 'cogs' => 5]);
        $this->seedB1Week();

        $this->actingAs($this->userWithAccess())->get(route('tools.net-realized-price.index', ['tab' => 'overview']))
            ->assertOk()->assertSee('$8.00')->assertDontSee('$8.00 ⚠', false);
    }

    public function test_calendar_range_includes_weeks_starting_inside_it_only(): void
    {
        Product::factory()->create(['asin' => 'B1', 'sku' => 'IN-RANGE', 'cogs' => 5]);
        Product::factory()->create(['asin' => 'B2', 'sku' => 'OUT-OF-RANGE', 'cogs' => 5]);
        foreach (['B1' => '2026-03-01', 'B2' => '2026-05-03'] as $asin => $week) {
            $this->weeklyCost([
                'dedup_key' => hash('sha256', $asin), 'asin' => $asin, 'period_start' => $week, 'period_end' => $week,
                'shipped_units' => 10, 'shipped_revenue' => 300, 'shipped_cogs' => 100, 'effective_contra_cogs' => 20, 'pulled_at' => now(),
            ]);
        }

        // Entered backwards on purpose — gets swapped, not rejected.
        $this->actingAs($this->userWithAccess())
            ->get(route('tools.net-realized-price.index', ['tab' => 'overview', 'start' => '2026-03-31', 'end' => '2026-03-01']))
            ->assertOk()->assertSee('IN-RANGE')->assertDontSee('OUT-OF-RANGE')
            ->assertSee('value="2026-03-01"', false)->assertSee('value="2026-03-31"', false);
    }

    public function test_csv_export_follows_the_date_range(): void
    {
        Product::factory()->create(['asin' => 'B1', 'sku' => 'IN-RANGE', 'title' => 'Whey, Vanilla', 'cost' => 10, 'cogs' => 9]);
        Product::factory()->create(['asin' => 'B2', 'sku' => 'OUT-OF-RANGE', 'cogs' => 5]);
        foreach (['B1' => '2026-03-01', 'B2' => '2026-05-03'] as $asin => $week) {
            $this->weeklyCost([
                'dedup_key' => hash('sha256', $asin), 'asin' => $asin, 'period_start' => $week, 'period_end' => $week,
                'shipped_units' => 1000, 'shipped_revenue' => 30000, 'shipped_cogs' => 10000, 'effective_contra_cogs' => 2000, 'pulled_at' => now(),
            ]);
        }

        $response = $this->actingAs($this->userWithAccess())
            ->get(route('tools.net-realized-price.export-csv', ['table' => 'asins', 'start' => '2026-03-01', 'end' => '2026-03-31']))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=utf-8')
            ->assertDownload('net-realized-price-asins-2026-03-01-to-2026-03-31.csv');

        $rows = array_map('str_getcsv', array_filter(explode("\n", $response->getContent())));
        $this->assertSame(['SKU', 'ASIN', 'Title', 'Units', 'Shipped COGS', 'Actual contra-COGS', 'Modeled fixed', 'Residual', 'Net revenue', 'Amazon cost', 'Net/unit', 'Our COGS', 'Below our COGS', 'Price Monitor below cost'], $rows[0]);
        $this->assertCount(2, $rows);
        // Unformatted numbers (no $ or thousands separators); net/unit (10000 − 2000) ÷ 1000 = 8 < our COGS 9.
        $this->assertSame(['IN-RANGE', 'B1', 'Whey, Vanilla', '1000', '10000.00', '2000.00'], array_slice($rows[1], 0, 6));
        $this->assertSame(['8000.00', '10.00', '8.00', '9.00', 'Yes', 'No'], array_slice($rows[1], 8));
    }

    public function test_buy_type_tables_export_and_the_export_needs_the_tool_permission(): void
    {
        foreach (['buy_type_summary' => 'Buy type', 'buy_type_detail' => 'SKU'] as $table => $firstColumn) {
            $response = $this->actingAs($this->userWithAccess())
                ->get(route('tools.net-realized-price.export-csv', ['table' => $table, 'start' => '2026-03-01', 'end' => '2026-03-31']))
                ->assertOk();
            $this->assertSame($firstColumn, str_getcsv(strtok($response->getContent(), "\n"))[0]);
        }

        $this->seedB1Week();
        $this->actingAs($this->userWithAccess())->get(route('tools.net-realized-price.index', ['tab' => 'buy_type', 'start' => '2026-03-01', 'end' => '2026-03-31']))
            ->assertOk()->assertSee(route('tools.net-realized-price.export-csv', ['table' => 'buy_type_detail', 'start' => '2026-03-01', 'end' => '2026-03-31']));

        $user = User::factory()->create();
        $user->assignRole('user');
        $this->actingAs($user)->get(route('tools.net-realized-price.export-csv'))->assertForbidden();
    }

    public function test_old_weeks_links_still_work_and_bad_dates_fall_back_to_the_default(): void
    {
        $this->actingAs($this->userWithAccess())
            ->get(route('tools.net-realized-price.index', ['weeks' => 4]))
            ->assertOk()->assertViewHas('start', now()->subWeeks(4)->toDateString());

        $this->actingAs($this->userWithAccess())
            ->get(route('tools.net-realized-price.index', ['start' => 'last tuesday', 'end' => '2026-02-30']))
            ->assertOk()->assertViewHas('end', now()->toDateString())->assertViewHas('start', now()->subWeeks(13)->toDateString());
    }

    public function test_cogs_can_be_entered_inline_even_for_a_product_with_no_sku(): void
    {
        $product = Product::factory()->create(['asin' => 'B07BDQBTNY', 'sku' => null, 'cost' => 30]);

        $this->actingAs($this->userWithAccess())
            ->postJson(route('tools.net-realized-price.cogs.update', 'B07BDQBTNY'), ['cogs' => '15.99'])
            ->assertOk()->assertJson(['asin' => 'B07BDQBTNY', 'cogs' => '15.99']);

        $this->assertSame('15.99', $product->fresh()->cogs);
        $this->assertSame('30.00', $product->fresh()->cost);

        // Blank clears it; nonsense is rejected.
        $this->actingAs($this->userWithAccess())
            ->postJson(route('tools.net-realized-price.cogs.update', 'B07BDQBTNY'), ['cogs' => null])->assertOk();
        $this->assertNull($product->fresh()->cogs);
        $this->actingAs($this->userWithAccess())
            ->postJson(route('tools.net-realized-price.cogs.update', 'B07BDQBTNY'), ['cogs' => -1])->assertUnprocessable();
    }

    public function test_cogs_edit_needs_the_tool_permission(): void
    {
        Product::factory()->create(['asin' => 'B1', 'sku' => 'SKU-1']);
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->postJson(route('tools.net-realized-price.cogs.update', 'B1'), ['cogs' => 5])->assertForbidden();
    }

    public function test_buy_type_tab_renders(): void
    {
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.net-realized-price.index', ['tab' => 'buy_type']));

        $response->assertOk();
    }

    public function test_bulk_calc_tab_renders_and_computes(): void
    {
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.net-realized-price.index', [
            'tab' => 'bulk_calc', 'calc_unit_cost' => 10, 'calc_discount_pct' => 30, 'calc_bulk_units' => 500, 'calc_velocity' => 100,
        ]));

        $response->assertOk()->assertViewHas('result', function ($result) {
            return $result !== null && abs($result['cost_1_discount_total'] - 1500.0) < 0.01;
        });
    }

    public function test_bulk_calc_product_picker_is_the_only_calc_asin_field_and_prefills_the_cost(): void
    {
        // The old form also sent a hidden calc_asin after the select. The last
        // value wins, so picking a product never reached the server.
        Product::factory()->create(['asin' => 'B1', 'sku' => 'SKU-1', 'title' => 'Test product', 'cost' => 12.5, 'active' => true]);
        $this->seedB1Week();

        $html = $this->actingAs($this->userWithAccess())
            ->get(route('tools.net-realized-price.index', ['tab' => 'bulk_calc', 'calc_asin' => 'B1']))
            ->assertOk()
            ->assertSee('id="nrp-calc-unit-cost"', false)->assertSee('value="12.50"', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, 'name="calc_asin"'));
    }

    public function test_updating_rates_creates_a_new_version_rather_than_editing_in_place(): void
    {
        $this->assertSame(5, NrpDeductionRate::count());
        // On MariaDB a rolled-back test doesn't reset auto-increment, so compare with the seeded ids, not 1-5.
        $lastSeededId = NrpDeductionRate::max('id');

        $payload = ['reason' => 'test change'];
        foreach (['freight', 'damage', 'marketing', 'coop', 'early_pay'] as $key) {
            $payload["rate_{$key}"] = 7.5;
            $payload["base_{$key}"] = 'running_remainder';
        }

        $response = $this->actingAs($this->userWithAccess())->post(route('tools.net-realized-price.rates.update'), $payload);

        $response->assertRedirect(route('tools.net-realized-price.index'));
        $this->assertSame(10, NrpDeductionRate::count());
        $this->assertSame(0, NrpDeductionRate::where('rate_pct', 5)->where('id', '>', $lastSeededId)->count());
        $this->assertSame(5, NrpDeductionRate::where('rate_pct', 7.5)->count());
    }

    public function test_updating_params_creates_a_new_version_rather_than_editing_in_place(): void
    {
        $this->assertSame(1, NrpParams::count());

        $response = $this->actingAs($this->userWithAccess())->post(route('tools.net-realized-price.params.update'), [
            'unit_basis' => 'requested', 'variance_threshold_pct' => 20, 'params_reason' => 'test change',
        ]);

        $response->assertRedirect(route('tools.net-realized-price.index'));
        $this->assertSame(2, NrpParams::count());
        $this->assertSame('requested', NrpParams::query()->orderByDesc('id')->first()->unit_basis);
    }
}
