<?php

namespace Tests\Feature\Tools;

use App\Forecast\Engine\Backtester;
use App\Models\DemandEvent;
use App\Models\ForecastBacktest;
use App\Models\ForecastParams;
use App\Models\ForecastRun;
use App\Models\PoForecastResult;
use App\Models\PoForecastRun;
use App\Models\Tool;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ForecastEngineFixtures;
use Tests\TestCase;

/** The Forecast Accuracy Lab page (Phase 3, batch 5; decision 2026-11-30). Every value is invented. */
class ForecastAccuracyLabTest extends TestCase
{
    use ForecastEngineFixtures, RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 12:00:00');
        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'forecast-accuracy-lab')->firstOrFail();
    }

    private function user(string $role = 'user'): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    private function seedRunAndBacktest(): void
    {
        $this->product('B0MADEUP01');
        $this->weeklySales('B0MADEUP01', array_merge(array_fill(0, 52, 10), array_fill(0, 18, 20)));
        app(Backtester::class)->run(CarbonImmutable::parse('2026-11-30'));
        Artisan::call('forecast:run');
    }

    public function test_access_needs_the_tool_permission(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.forecast-accuracy-lab.index'))->assertForbidden();
    }

    public function test_every_tab_renders_empty_and_with_data(): void
    {
        $user = $this->user();
        foreach (['scores', 'gates', 'forecasts', 'events', 'supply'] as $tab) {
            $this->actingAs($user)->get(route('tools.forecast-accuracy-lab.index', ['tab' => $tab]))->assertOk();
        }

        $this->seedRunAndBacktest();

        $this->actingAs($user)->get(route('tools.forecast-accuracy-lab.index'))->assertOk()
            ->assertSee('retrospective reconstruction')->assertSee('Weighted 13 weeks');
        $this->actingAs($user)->get(route('tools.forecast-accuracy-lab.index', ['tab' => 'gates']))->assertOk()
            ->assertSee('Lead-time horizon')->assertSee('Only an admin can switch the live model.');
        $this->actingAs($user)->get(route('tools.forecast-accuracy-lab.index', ['tab' => 'forecasts', 'asin' => 'B0MADEUP01']))->assertOk()
            ->assertSee('Weekly forecast')->assertSee('Nov 22, 2026');
    }

    public function test_only_an_admin_switches_the_live_model_and_only_to_one_that_passes_every_gate(): void
    {
        $this->post(route('tools.forecast-accuracy-lab.live-model'), ['model' => 'e13', 'reason' => 'x'])->assertRedirect();
        $this->actingAs($this->user())->post(route('tools.forecast-accuracy-lab.live-model'), ['model' => 'flat90', 'reason' => 'x'])->assertForbidden();

        $admin = $this->user('admin');
        $this->actingAs($admin)->post(route('tools.forecast-accuracy-lab.live-model'), ['model' => 'e13', 'reason' => 'Looks better'])
            ->assertSessionHasErrors('model');
        $this->assertSame('flat90', ForecastParams::current()->live_model_key);

        // Every gate passing: scores well under flat90 and four clean weekly runs.
        $p = ForecastParams::current();
        $bt = ForecastBacktest::create(['params_id' => $p->id, 'status' => 'ok', 'context_json' => ['major_families' => []], 'created_at' => now()]);
        foreach ([4, 8, 13, 17] as $H) {
            foreach (['portfolio', 'top80'] as $scope) {
                DB::table('forecast_backtest_scores')->insert(['backtest_id' => $bt->id, 'model_key' => 'e13', 'horizon_weeks' => $H, 'scope' => $scope, 'pairs' => 10,
                    'actual_units' => 100, 'wape' => 0.2, 'bias' => 0.0, 'under_error' => 0.1, 'benchmark_wape' => 0.3, 'benchmark_bias' => 0.0, 'benchmark_under_error' => 0.2]);
            }
        }
        foreach ([3, 2, 1, 0] as $k) {
            ForecastRun::create(['model_key' => 'e13', 'origin_date' => $this->sunday($k)->addDays(6), 'params_id' => $p->id, 'status' => 'ok',
                'model_settings_json' => ['model' => 'e13'], 'source_versions_json' => ['sales_to' => 'x'], 'created_at' => now()]);
        }

        $this->actingAs($admin)->post(route('tools.forecast-accuracy-lab.live-model'), ['model' => 'e13', 'reason' => 'Passed the gates'])->assertSessionHasNoErrors();
        $current = ForecastParams::current();
        $this->assertSame('e13', $current->live_model_key);
        $this->assertSame('Passed the gates', $current->reason);
        $this->assertSame($admin->id, $current->changed_by);

        $this->actingAs($admin)->post(route('tools.forecast-accuracy-lab.live-model'), ['model' => 'flat90', 'reason' => 'Back'])->assertSessionHasNoErrors();
        $this->assertSame('flat90', ForecastParams::current()->live_model_key, 'switching back is always allowed');
    }

    public function test_anyone_with_access_adds_removes_and_confirms_a_planned_event(): void
    {
        $this->product('B0MADEUP01');
        $user = $this->user();

        $this->actingAs($user)->post(route('tools.forecast-accuracy-lab.events.store'), [
            'target' => 'asin:B0MADEUP01', 'event_type' => 'prime_day', 'start_date' => '2027-07-08', 'end_date' => '2027-07-09', 'expected_multiplier' => 2, 'note' => 'Made-up',
        ])->assertSessionHasNoErrors();
        $event = DemandEvent::sole();
        $this->assertSame(['manual', 'B0MADEUP01', 2.0, $user->id], [$event->source, $event->asin, $event->expected_multiplier, $event->created_by]);

        $this->actingAs($user)->post(route('tools.forecast-accuracy-lab.events.store'), ['target' => 'asin:NOPE', 'event_type' => 'deal', 'start_date' => '2027-01-01', 'end_date' => '2027-01-01'])
            ->assertSessionHasErrors('target');

        $this->actingAs($user)->post(route('tools.forecast-accuracy-lab.events.confirm', $event))->assertRedirect();
        $this->assertSame($user->id, $event->refresh()->confirmed_by);

        $synced = DemandEvent::create(['asin' => 'B0MADEUP01', 'event_type' => 'price_event', 'start_date' => '2026-11-01', 'end_date' => '2026-11-05', 'source' => 'price_monitor', 'source_ref' => 'price_event:9']);
        $this->actingAs($user)->post(route('tools.forecast-accuracy-lab.events.destroy', $synced))->assertForbidden();
        $this->actingAs($user)->post(route('tools.forecast-accuracy-lab.events.destroy', $event))->assertRedirect();
        $this->assertSame(1, DemandEvent::count());
        $this->actingAs($user)->get(route('tools.forecast-accuracy-lab.index', ['tab' => 'events']))->assertOk()->assertSee('Pricing Intelligence');
    }

    public function test_the_supply_export_downloads_as_csv_and_xlsx(): void
    {
        $user = $this->user();
        $this->actingAs($user)->get(route('tools.forecast-accuracy-lab.supply', 'csv'))->assertNotFound();

        $this->product('B0MADEUP01');
        $params = $this->forecastParams(['horizon_days' => 90]);
        $run = PoForecastRun::create(['parameter_version_id' => $params->id, 'run_at' => now(), 'asin_count' => 1, 'simulator' => 'current', 'is_shadow' => false]);
        PoForecastResult::create(['run_id' => $run->id, 'asin' => 'B0MADEUP01', 'algorithmic_events_json' => [['date' => '2026-12-07', 'units' => 40]],
            'bulk_buy_units_in_horizon' => 0, 'total_units_low' => 30, 'total_units_mid' => 40, 'total_units_high' => 50, 'is_overstock_suppressed' => false]);

        $csv = $this->actingAs($user)->get(route('tools.forecast-accuracy-lab.supply', 'csv'))->assertOk()->getContent();
        $this->assertStringContainsString('Decision support only', $csv);
        $this->assertStringContainsString('B0MADEUP01,SKU-B0MADEUP01', $csv);
        $this->actingAs($user)->get(route('tools.forecast-accuracy-lab.supply', 'xlsx'))->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->actingAs($user)->get(route('tools.forecast-accuracy-lab.index', ['tab' => 'supply']))->assertOk()->assertSee('Download (.xlsx)');
    }
}
