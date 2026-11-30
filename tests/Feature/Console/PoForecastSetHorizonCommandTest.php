<?php

namespace Tests\Feature\Console;

use App\Models\PoForecastParams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PoForecastSetHorizonCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_fails_cleanly_when_no_params_row_exists_yet(): void
    {
        $this->artisan('po-forecast:set-horizon', ['days' => 270])
            ->assertFailed();

        $this->assertSame(0, PoForecastParams::count());
    }

    public function test_it_inserts_a_new_version_carrying_other_fields_forward(): void
    {
        PoForecastParams::create([
            'horizon_days' => 90, 'overstock_suppression_days' => 120, 'velocity_window_days' => 45,
            'range_width_pct' => 20, 'default_coverage_weeks' => 3, 'min_events_for_inference' => 7,
            'simulator' => 'corrected', 'default_lead_time_days' => 14, 'reporting_lag_days' => 2, 'open_po_arrival_days' => 30,
            'effective_from' => now()->subDay(),
        ]);

        $this->artisan('po-forecast:set-horizon', ['days' => 270])->assertSuccessful();

        $this->assertSame(2, PoForecastParams::count());
        $latest = PoForecastParams::query()->orderByDesc('effective_from')->orderByDesc('id')->first();
        $this->assertSame(270, $latest->horizon_days);
        // Everything else carried forward from the previous version unchanged.
        $this->assertSame(120, $latest->overstock_suppression_days);
        $this->assertSame(45, $latest->velocity_window_days);
        $this->assertEquals(20, $latest->range_width_pct);
        $this->assertEquals(3, $latest->default_coverage_weeks);
        $this->assertSame(7, $latest->min_events_for_inference);
        $this->assertSame('corrected', $latest->simulator);
        $this->assertSame([14, 2, 30], [$latest->default_lead_time_days, $latest->reporting_lag_days, $latest->open_po_arrival_days]);
    }

    public function test_it_is_a_no_op_when_the_current_horizon_already_matches(): void
    {
        PoForecastParams::create([
            'horizon_days' => 270, 'overstock_suppression_days' => 90, 'velocity_window_days' => 90,
            'range_width_pct' => 25, 'default_coverage_weeks' => 4, 'min_events_for_inference' => 5,
            'effective_from' => now()->subDay(),
        ]);

        $this->artisan('po-forecast:set-horizon', ['days' => 270])->assertSuccessful();

        $this->assertSame(1, PoForecastParams::count());
    }
}
