<?php

namespace Tests\Feature\Console;

use App\Models\MktForecastParams;
use App\Models\MktForecastRun;
use App\Models\PoForecastResult;
use App\Models\PoForecastRun;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PoForecastFixtures;
use Tests\TestCase;

/** po:forecast-run: reads this app's sales and inventory (no SP-API), runs the live simulator, then the other in shadow. Every value is invented. */
class PoForecastRunCommandTest extends TestCase
{
    use PoForecastFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-03-10 12:00:00');
        $today = CarbonImmutable::parse('2026-03-10');
        $this->classificationParams();
        // A 13-day window to yesterday: 50 units a day.
        $this->salesDays('B0MADEUP01', $today->subDays(13), $today->subDay(), 50);
        $this->salesCoverage($today->subDays(13), $today->subDays(4));
        $this->inventoryOn('B0MADEUP01', $today->subDays(3), 500);
        MktForecastParams::create(['effective_from' => now()->subDay(), 'owner' => 'Marketplace']);
    }

    public function test_the_run_saves_marketplace_forecasts_sales_in_run_once_a_day(): void
    {
        // B.1: the old app saved it only when someone opened the page.
        $this->forecastParams();

        $this->artisan('po:forecast-run')->expectsOutputToContain('Sales-In run #')->assertSuccessful();
        $this->artisan('po:forecast-run')->expectsOutputToContain('already saved')->assertSuccessful();

        $this->assertSame(1, MktForecastRun::count());
    }

    public function test_forecast_run_reads_this_apps_data_and_persists_a_result_per_asin(): void
    {
        $this->forecastParams();

        $this->artisan('po:forecast-run')->assertSuccessful();

        $run = PoForecastRun::live()->sole();
        $result = PoForecastResult::where('run_id', $run->id)->where('asin', 'B0MADEUP01')->firstOrFail();
        $this->assertEqualsWithDelta(650 / 13 * 7, (float) $result->baseline_weekly_velocity, 0.01);
        $this->assertSame(500, $result->current_inventory_units);
        $this->assertNull($result->fetch_error);
        $this->assertIsArray($result->algorithmic_events_json);

        $this->assertSame(1, $result->run->asin_count);
        $this->assertSame('current', $run->simulator);
    }

    public function test_the_other_simulator_runs_in_shadow_after_the_live_one(): void
    {
        $this->forecastParams();

        $this->artisan('po:forecast-run')
            ->expectsOutputToContain('(current simulator)')
            ->expectsOutputToContain('Shadow run')
            ->assertSuccessful();

        $live = PoForecastRun::live()->sole();
        $shadow = PoForecastRun::shadow()->sole();
        $this->assertSame('corrected', $shadow->simulator);
        $this->assertLessThan($shadow->id, $live->id);
        $this->assertSame(1, $shadow->results()->count());
    }

    public function test_when_the_corrected_simulator_is_live_the_current_one_runs_in_shadow(): void
    {
        $this->forecastParams(['simulator' => 'corrected']);

        $this->artisan('po:forecast-run')->assertSuccessful();

        $this->assertSame('corrected', PoForecastRun::live()->sole()->simulator);
        $this->assertSame('current', PoForecastRun::shadow()->sole()->simulator);
    }

    public function test_missing_sales_days_fail_the_command_and_save_nothing(): void
    {
        $this->forecastParams();
        $today = CarbonImmutable::parse('2026-03-10');
        $this->salesCoverage($today->subDays(7), $today->subDays(5), 'quarantined');

        $this->artisan('po:forecast-run')
            ->expectsOutputToContain('missing for 3 day(s)')
            ->assertFailed();

        $this->assertSame(0, PoForecastRun::count());
        $this->assertSame(0, PoForecastResult::count());
    }
}
