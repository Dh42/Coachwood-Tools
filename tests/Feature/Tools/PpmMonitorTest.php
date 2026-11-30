<?php

namespace Tests\Feature\Tools;

use App\Models\PpmCostScenario;
use App\Models\PpmParams;
use App\Models\PpmWatchlistParams;
use App\Models\Product;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\Support\PriceChecks;
use Tests\Support\WeeklyCosts;
use Tests\TestCase;

class PpmMonitorTest extends TestCase
{
    use PriceChecks, RefreshDatabase, WeeklyCosts;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'ppm-monitor')->firstOrFail();

        PpmParams::create([
            'effective_from' => now(), 'owner' => 'Marketplace',
            'ppm_warning_threshold_pct' => 15, 'ppm_critical_threshold_pct' => 5,
            'unsupported_ppm_critical' => true, 'decline_rate_threshold_pct' => 20,
            'min_shipped_units_window' => 30, 'reason' => 'seed', 'changed_by' => null,
        ]);
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    protected function seedPositionData(): void
    {
        Product::factory()->create(['asin' => 'B1', 'sku' => 'SKU-1', 'title' => 'Widget']);
        $this->weeklyCost([
            'dedup_key' => str_repeat('a', 64), 'asin' => 'B1',
            'period_start' => now()->subWeeks(2)->toDateString(), 'period_end' => now()->subWeeks(2)->toDateString(),
            'shipped_units' => 100, 'shipped_revenue' => 3600, 'shipped_cogs' => 1000,
            'effective_contra_cogs' => 200, 'effective_sales_discount' => 0, 'net_ppm' => 0.75, 'pulled_at' => now(),
        ]);
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.ppm-monitor.index'))->assertForbidden();
    }

    public function test_shows_empty_state_message_with_no_data(): void
    {
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.ppm-monitor.index'));

        $response->assertOk()->assertSee('No PPM data yet');
    }

    public function test_position_tab_renders_with_real_data(): void
    {
        $this->seedPositionData();

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.ppm-monitor.index', ['tab' => 'position']));

        $response->assertOk()->assertSee('SKU-1');
    }

    public function test_watchlist_tab_renders(): void
    {
        $this->seedPositionData();

        $this->actingAs($this->userWithAccess())->get(route('tools.ppm-monitor.index', ['tab' => 'watchlist']))->assertOk();
    }

    public function test_correlation_tab_renders(): void
    {
        $this->seedPositionData();

        $this->actingAs($this->userWithAccess())->get(route('tools.ppm-monitor.index', ['tab' => 'correlation']))->assertOk();
    }

    public function test_readiness_tab_renders(): void
    {
        $this->seedPositionData();

        $this->actingAs($this->userWithAccess())->get(route('tools.ppm-monitor.index', ['tab' => 'readiness']))->assertOk();
    }

    public function test_quadrant_tab_renders(): void
    {
        $this->seedPositionData();

        $this->actingAs($this->userWithAccess())->get(route('tools.ppm-monitor.index', ['tab' => 'quadrant']))->assertOk();
    }

    public function test_alerts_tab_renders(): void
    {
        $this->seedPositionData();

        $this->actingAs($this->userWithAccess())->get(route('tools.ppm-monitor.index', ['tab' => 'alerts']))->assertOk();
    }

    public function test_params_tab_renders(): void
    {
        $this->seedPositionData();

        $this->actingAs($this->userWithAccess())->get(route('tools.ppm-monitor.index', ['tab' => 'params']))->assertOk();
    }

    public function test_updating_params_creates_a_new_version_rather_than_editing_in_place(): void
    {
        $this->seedPositionData();
        $this->assertSame(1, PpmParams::count());

        $response = $this->actingAs($this->userWithAccess())->post(route('tools.ppm-monitor.params.update'), [
            'ppm_warning_threshold_pct' => 18, 'ppm_critical_threshold_pct' => 6,
            'decline_rate_threshold_pct' => 25, 'min_shipped_units_window' => 50, 'reason' => 'test change',
        ]);

        $response->assertRedirect(route('tools.ppm-monitor.index', ['tab' => 'params']));
        $this->assertSame(2, PpmParams::count());
        $this->assertSame(18.0, (float) PpmParams::query()->orderByDesc('id')->first()->ppm_warning_threshold_pct);
    }

    public function test_watchlist_tab_labels_a_heavy_for_its_price_product_in_plain_words(): void
    {
        $this->seedPositionData();
        // 9,000 g over B1's $36 ASP is 250 g per $, over the default of 100.
        DB::table('product_unit_specs')->insert(['asin' => 'B1', 'ship_weight_g' => 9000]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.ppm-monitor.index', ['tab' => 'watchlist']));

        $response->assertOk()
            ->assertSee('SKU-1')
            ->assertSee('Heavy for its price')
            ->assertSee('250 g per $', false);
    }

    public function test_updating_watchlist_params_creates_a_new_version_and_requires_a_reason(): void
    {
        $this->seedPositionData();
        $user = $this->userWithAccess();
        $versions = PpmWatchlistParams::count(); // the migration's default row

        $this->actingAs($user)->post(route('tools.ppm-monitor.watchlist-params.update'), ['heavy_grams_per_dollar' => 120])
            ->assertSessionHasErrors('watchlist_reason');
        $this->actingAs($user)->post(route('tools.ppm-monitor.watchlist-params.update'), ['heavy_grams_per_dollar' => 0, 'watchlist_reason' => 'zero'])
            ->assertSessionHasErrors('heavy_grams_per_dollar');
        $this->assertSame($versions, PpmWatchlistParams::count());

        $this->actingAs($user)->post(route('tools.ppm-monitor.watchlist-params.update'), [
            'heavy_grams_per_dollar' => 120, 'watchlist_reason' => 'test change',
        ])->assertRedirect(route('tools.ppm-monitor.index', ['tab' => 'params']));

        $this->assertSame($versions + 1, PpmWatchlistParams::count());
        $this->assertSame(120.0, PpmWatchlistParams::current()->heavy_grams_per_dollar);
        $this->assertSame($user->id, PpmWatchlistParams::current()->changed_by);

        $this->actingAs($user)->get(route('tools.ppm-monitor.index', ['tab' => 'params']))
            ->assertOk()->assertSee('test change')->assertSee($user->name);
    }

    public function test_storing_a_cost_scenario_deactivates_the_prior_active_one_for_that_asin(): void
    {
        $this->seedPositionData();
        $user = $this->userWithAccess();

        $this->actingAs($user)->post(route('tools.ppm-monitor.cost-scenarios.store'), [
            'asin' => 'B1', 'proposed_new_cost' => 8.5, 'scenario_reason' => 'first proposal',
        ])->assertRedirect(route('tools.ppm-monitor.index', ['tab' => 'readiness']));

        $first = PpmCostScenario::where('asin', 'B1')->first();
        $this->assertTrue($first->is_active);

        $this->actingAs($user)->post(route('tools.ppm-monitor.cost-scenarios.store'), [
            'asin' => 'B1', 'proposed_new_cost' => 9.0, 'scenario_reason' => 'revised proposal',
        ])->assertRedirect(route('tools.ppm-monitor.index', ['tab' => 'readiness']));

        $this->assertSame(2, PpmCostScenario::where('asin', 'B1')->count());
        $this->assertFalse($first->fresh()->is_active);
        $this->assertTrue(PpmCostScenario::where('asin', 'B1')->where('proposed_new_cost', 9.0)->first()->is_active);
    }

    public function test_removing_a_cost_scenario_deactivates_rather_than_deletes(): void
    {
        $this->seedPositionData();
        $scenario = PpmCostScenario::create([
            'asin' => 'B1', 'proposed_new_cost' => 8.5, 'effective_from' => now(), 'is_active' => true, 'changed_by' => null,
        ]);

        $response = $this->actingAs($this->userWithAccess())->post(route('tools.ppm-monitor.cost-scenarios.destroy', $scenario->id));

        $response->assertRedirect(route('tools.ppm-monitor.index', ['tab' => 'readiness']));
        $this->assertFalse($scenario->fresh()->is_active);
        $this->assertNotNull(PpmCostScenario::find($scenario->id));
    }
}
