<?php

namespace Tests\Feature\Tools;

use App\Models\PoBulkBuyScenario;
use App\Models\PoCoverageTarget;
use App\Models\PoForecastParams;
use App\Models\PoForecastResult;
use App\Models\PoForecastRun;
use App\Models\PoMonthOverride;
use App\Models\PoVelocityModifier;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The PO Forecasting page: the old app's tests first, then the live-only reads and the Shadow tab. Every value is invented. */
class PoForecastTest extends TestCase
{
    use RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'po-forecasting')->firstOrFail();
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    protected function params(): PoForecastParams
    {
        return PoForecastParams::query()->first() ?? PoForecastParams::create([
            'horizon_days' => 90, 'overstock_suppression_days' => 90, 'velocity_window_days' => 90,
            'range_width_pct' => 25, 'default_coverage_weeks' => 4, 'min_events_for_inference' => 5,
            'effective_from' => now()->subDay(),
        ]);
    }

    /** @param  array<string, int>  $midByAsin */
    protected function seedRun(array $midByAsin = ['B0MADEUP01' => 200], string $simulator = 'current', bool $shadow = false, int $eventInDays = 10): PoForecastRun
    {
        $run = PoForecastRun::create(['parameter_version_id' => $this->params()->id, 'run_at' => now(), 'asin_count' => count($midByAsin), 'simulator' => $simulator, 'is_shadow' => $shadow]);
        foreach ($midByAsin as $asin => $mid) {
            PoForecastResult::create([
                'run_id' => $run->id, 'asin' => $asin, 'baseline_weekly_velocity' => 50, 'current_inventory_units' => 100,
                'open_po_units' => $simulator === 'corrected' ? 40 : null, 'lead_time_days' => $simulator === 'corrected' ? 12 : null,
                'coverage_weeks_used' => 4, 'coverage_source' => 'default',
                'algorithmic_events_json' => [['date' => now()->addDays($eventInDays)->toDateString(), 'units' => $mid]],
                'bulk_buy_units_in_horizon' => 0, 'total_units_low' => (int) round($mid * 0.75), 'total_units_mid' => $mid, 'total_units_high' => (int) round($mid * 1.25),
                'is_overstock_suppressed' => false, 'fetch_error' => null,
            ]);
        }

        return $run->fresh();
    }

    // ---- Ported from the old app ----

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.po-forecasting.index'))->assertForbidden();
        $this->actingAs($user)->post(route('tools.po-forecasting.simulator'), ['simulator' => 'corrected', 'reason' => 'x'])->assertForbidden();
    }

    public function test_index_shows_a_message_when_no_run_exists_yet(): void
    {
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-forecasting.index'));

        $response->assertOk()->assertSee('No forecast run yet');
    }

    public function test_matrix_shows_the_latest_run(): void
    {
        $this->seedRun();

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-forecasting.index'));

        $response->assertOk()->assertSee('B0MADEUP01')->assertSee('Company-wide monthly rollup');
    }

    public function test_expanding_a_row_returns_the_asin_detail_partial(): void
    {
        $this->seedRun();

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-forecasting.index', ['asin' => 'B0MADEUP01', 'ajax' => 1]));

        $response->assertOk()->assertSee('Bulk-buy scenarios');
    }

    public function test_coverage_override_persists_and_returns_updated_row_html(): void
    {
        $this->seedRun();
        $user = $this->userWithAccess();

        $response = $this->actingAs($user)->postJson(route('tools.po-forecasting.coverage-override'), [
            'asin' => 'B0MADEUP01', 'weeks' => 6, 'reason' => 'test',
        ]);

        $response->assertOk()->assertJsonPath('asin', 'B0MADEUP01');
        $this->assertStringContainsString('Coverage target', $response->json('html'));
        $this->assertEquals(6, PoCoverageTarget::find('B0MADEUP01')->override_weeks);
    }

    public function test_overstock_override_persists(): void
    {
        $this->seedRun();
        $user = $this->userWithAccess();

        $this->actingAs($user)->postJson(route('tools.po-forecasting.overstock-override'), [
            'asin' => 'B0MADEUP01', 'days' => 120, 'reason' => 'test',
        ])->assertOk();

        $this->assertSame(120, PoCoverageTarget::find('B0MADEUP01')->overstock_override_days);
    }

    public function test_velocity_modifier_add_and_remove(): void
    {
        $this->seedRun();
        $user = $this->userWithAccess();

        $this->actingAs($user)->postJson(route('tools.po-forecasting.velocity-modifiers.add'), [
            'asin' => 'B0MADEUP01', 'adjustment_pct' => 15, 'effective_from' => now()->toDateString(),
        ])->assertOk();

        $modifier = PoVelocityModifier::where('asin', 'B0MADEUP01')->firstOrFail();
        $this->assertTrue($modifier->is_active);

        $this->actingAs($user)->postJson(route('tools.po-forecasting.velocity-modifiers.remove', $modifier))->assertOk();
        $this->assertFalse($modifier->fresh()->is_active);
    }

    public function test_month_override_add_and_clear(): void
    {
        $this->seedRun();
        $user = $this->userWithAccess();

        $monthKey = now()->addDays(10)->format('Y-m');
        $this->actingAs($user)->postJson(route('tools.po-forecasting.month-overrides.add'), [
            'asin' => 'B0MADEUP01', 'month_key' => $monthKey, 'override_units' => 999,
        ])->assertOk();

        $override = PoMonthOverride::where('asin', 'B0MADEUP01')->where('month_key', $monthKey)->firstOrFail();
        $this->assertTrue($override->is_active);

        $this->actingAs($user)->postJson(route('tools.po-forecasting.month-overrides.clear', $override))->assertOk();
        $this->assertFalse($override->fresh()->is_active);
    }

    public function test_bulk_buy_scenario_add_and_remove(): void
    {
        $this->seedRun();
        $user = $this->userWithAccess();

        $this->actingAs($user)->postJson(route('tools.po-forecasting.bulk-buy-scenarios.add'), [
            'asin' => 'B0MADEUP01', 'expected_date' => now()->addDays(20)->toDateString(), 'expected_units' => 500,
        ])->assertOk();

        $scenario = PoBulkBuyScenario::where('asin', 'B0MADEUP01')->firstOrFail();
        $this->assertTrue($scenario->is_active);

        $this->actingAs($user)->postJson(route('tools.po-forecasting.bulk-buy-scenarios.remove', $scenario))->assertOk();
        $this->assertFalse($scenario->fresh()->is_active);
    }

    public function test_csv_export_contains_the_matrix(): void
    {
        $this->seedRun();

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-forecasting.export'));

        $response->assertOk();
        $this->assertStringContainsString('B0MADEUP01', $response->getContent());
    }

    // ---- Live runs only, and the Shadow tab ----

    public function test_the_forecast_and_export_read_live_runs_only(): void
    {
        $this->seedRun(['B0MADEUP01' => 200]);
        $this->travel(1)->minutes();
        $this->seedRun(['B0MADEUP02' => 300], 'corrected', shadow: true);

        $user = $this->userWithAccess();
        $this->actingAs($user)->get(route('tools.po-forecasting.index'))->assertOk()->assertSee('B0MADEUP01')->assertDontSee('B0MADEUP02');
        $export = $this->actingAs($user)->get(route('tools.po-forecasting.export'))->getContent();
        $this->assertStringContainsString('B0MADEUP01', $export);
        $this->assertStringNotContainsString('B0MADEUP02', $export);
    }

    public function test_shadow_tab_explains_the_corrected_simulator_and_waits_for_both_runs(): void
    {
        $this->seedRun();

        $this->actingAs($this->userWithAccess())->get(route('tools.po-forecasting.index', ['tab' => 'shadow']))
            ->assertOk()
            ->assertSee('What the corrected simulator changes')
            ->assertSee('Stock on order counts')
            ->assertSee('Nothing to compare yet');
    }

    public function test_shadow_tab_compares_the_live_and_shadow_runs_per_asin_and_in_total(): void
    {
        $this->seedRun(['B0MADEUP01' => 200, 'B0MADEUP02' => 100]);
        $this->seedRun(['B0MADEUP01' => 150, 'B0MADEUP02' => 100], 'corrected', shadow: true, eventInDays: 17);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.po-forecasting.index', ['tab' => 'shadow']));

        $response->assertOk()
            ->assertViewHas('totals', fn (array $t) => $t['live_mid'] === 300 && $t['shadow_mid'] === 250 && $t['difference'] === -50
                && $t['changed'] === 1 && $t['first_date_changed'] === 2 && $t['open_po_units'] === 80)
            ->assertViewHas('comparison', fn (array $rows) => $rows[0]['asin'] === 'B0MADEUP01' && $rows[0]['difference'] === -50
                && $rows[0]['open_po_units'] === 40 && $rows[0]['lead_time_days'] === 12
                && $rows[0]['live_first'] === now()->addDays(10)->toDateString() && $rows[0]['shadow_first'] === now()->addDays(17)->toDateString())
            ->assertSee('B0MADEUP02')
            ->assertSee('-50');
    }

    public function test_switching_the_simulator_adds_a_params_version_with_a_reason(): void
    {
        $original = $this->params();
        $user = $this->userWithAccess();

        $this->actingAs($user)->post(route('tools.po-forecasting.simulator'), ['simulator' => 'corrected'])
            ->assertSessionHasErrors('reason');
        $this->assertSame(1, PoForecastParams::count());

        $this->travel(1)->seconds();
        $this->actingAs($user)->post(route('tools.po-forecasting.simulator'), ['simulator' => 'corrected', 'reason' => 'Compared for two weeks'])
            ->assertRedirect(route('tools.po-forecasting.index', ['tab' => 'shadow']));

        $latest = PoForecastParams::query()->orderByDesc('effective_from')->orderByDesc('id')->first();
        $this->assertNotSame($original->id, $latest->id);
        $this->assertSame('corrected', $latest->simulator);
        $this->assertSame('Compared for two weeks', $latest->reason);
        $this->assertSame($user->id, $latest->changed_by);
        foreach (['horizon_days', 'overstock_suppression_days', 'velocity_window_days', 'min_events_for_inference', 'default_lead_time_days', 'reporting_lag_days', 'open_po_arrival_days'] as $field) {
            $this->assertEquals($original->fresh()->{$field}, $latest->{$field}, $field);
        }

        // Already live: nothing changes.
        $this->actingAs($user)->post(route('tools.po-forecasting.simulator'), ['simulator' => 'corrected', 'reason' => 'again'])->assertRedirect();
        $this->assertSame(2, PoForecastParams::count());

        $this->actingAs($user)->post(route('tools.po-forecasting.simulator'), ['simulator' => 'other', 'reason' => 'x'])->assertSessionHasErrors('simulator');
    }
}
