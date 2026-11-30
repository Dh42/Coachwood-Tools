<?php

namespace Tests\Unit\Services\StockForecast;

use App\Forecast\ForecastInputs;
use App\Services\StockForecast\StockForecastService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** StockForecastService::computeForecast(), ported unchanged from the old app, and the input windows. */
class StockForecastServiceTest extends TestCase
{
    private function service(): StockForecastService
    {
        return new StockForecastService(new ForecastInputs);
    }

    public function test_the_sales_window_is_the_30_days_ending_3_days_before_the_run(): void
    {
        [$from, $to] = $this->service()->salesWindow(Carbon::parse('2026-08-25 14:30:00'));

        $this->assertSame(['2026-07-24', '2026-08-22'], [$from->toDateString(), $to->toDateString()]);
        $this->assertSame(30, (int) $from->diffInDays($to) + 1);
    }

    public function test_the_inventory_window_runs_from_10_to_3_days_before_the_run(): void
    {
        [$from, $to] = $this->service()->inventoryWindow(Carbon::parse('2026-08-25'));

        $this->assertSame(['2026-08-15', '2026-08-22'], [$from->toDateString(), $to->toDateString()]);
    }

    public function test_no_sales_data_when_average_daily_sales_is_zero_or_negative(): void
    {
        $result = $this->service()->computeForecast(100.0, 0.0, [], Carbon::parse('2026-08-25'));

        $this->assertSame('no_sales_data', $result['risk']);
        $this->assertNull($result['simpleDays']);
        $this->assertNull($result['stockoutDate']);
    }

    public function test_simple_days_of_stock_is_inventory_over_daily_sales_regardless_of_incoming_pos(): void
    {
        $result = $this->service()->computeForecast(100.0, 10.0, [], Carbon::parse('2026-08-25'));

        $this->assertSame(10.0, $result['simpleDays']);
    }

    public function test_at_risk_when_nothing_incoming_and_stock_runs_out_within_the_horizon(): void
    {
        $today = Carbon::parse('2026-08-25');
        $result = $this->service()->computeForecast(50.0, 10.0, [], $today);

        // Balance goes negative on day 6 (50 - 6*10 = -10).
        $this->assertSame('at_risk', $result['risk']);
        $this->assertSame('2026-08-31', $result['stockoutDate']);
    }

    public function test_ok_when_an_incoming_po_covers_the_gap_before_stock_runs_out(): void
    {
        $today = Carbon::parse('2026-08-25');
        // Would run out day 6 without help; a PO arriving day 4 with plenty of units prevents it.
        $events = [['date' => '2026-08-29', 'units' => 1000]];

        $result = $this->service()->computeForecast(50.0, 10.0, $events, $today);

        $this->assertSame('ok', $result['risk']);
        $this->assertNull($result['stockoutDate']);
        $this->assertSame('2026-08-29', $result['nextPoDate']);
        $this->assertSame(1000, $result['nextPoUnits']);
    }

    public function test_a_small_near_term_po_does_not_mask_a_real_shortfall_later(): void
    {
        // The exact scenario the legacy fix targets: a small nearby PO arrives in time to
        // avoid an immediate stockout, but isn't enough to prevent running out again a few
        // weeks later — the full day-by-day simulation must still catch that, not just ask
        // "does something arrive before the naive stockout date."
        $today = Carbon::parse('2026-08-25');
        $events = [
            ['date' => '2026-08-27', 'units' => 20], // small, arrives early
        ];

        $result = $this->service()->computeForecast(50.0, 10.0, $events, $today);

        // Balance: day0=50, day1=40, day2=30+20(po)=50, day3=40, day4=30, day5=20, day6=10, day7=0, day8=-10 -> stockout day 8.
        $this->assertSame('at_risk', $result['risk']);
        $this->assertSame('2026-09-02', $result['stockoutDate']);
    }

    public function test_incoming_events_with_an_arrival_date_already_in_the_past_are_ignored(): void
    {
        $today = Carbon::parse('2026-08-25');
        // This PO's estimated arrival has already passed — a stale "open" PO, per the
        // documented real bug: counting these was the single biggest source of wrong "ok"
        // verdicts before the fix.
        $events = [['date' => '2026-08-20', 'units' => 1000]];

        $result = $this->service()->computeForecast(50.0, 10.0, $events, $today);

        $this->assertSame('at_risk', $result['risk']);
        $this->assertNull($result['nextPoDate']);
    }

    public function test_next_po_reported_is_the_soonest_event_not_the_largest_or_a_sum(): void
    {
        $today = Carbon::parse('2026-08-25');
        $events = [
            ['date' => '2026-08-30', 'units' => 10000], // soonest, large enough to keep the whole horizon in stock
            ['date' => '2026-09-05', 'units' => 40],
        ];

        $result = $this->service()->computeForecast(50.0, 10.0, $events, $today);

        $this->assertSame('ok', $result['risk']);
        $this->assertSame('2026-08-30', $result['nextPoDate']);
        $this->assertSame(10000, $result['nextPoUnits']);
    }

    public function test_events_on_the_same_date_are_summed(): void
    {
        $today = Carbon::parse('2026-08-25');
        $events = [
            ['date' => '2026-08-26', 'units' => 500],
            ['date' => '2026-08-26', 'units' => 500],
        ];

        $result = $this->service()->computeForecast(10.0, 10.0, $events, $today);

        $this->assertSame(1000, $result['nextPoUnits']);
        $this->assertSame('ok', $result['risk']);
    }

    public function test_a_stockout_beyond_the_horizon_is_not_flagged_at_risk(): void
    {
        // Negligible sales velocity, nothing incoming — technically runs out eventually,
        // but not within the 90-day horizon, so it isn't a near-term concern.
        $result = $this->service()->computeForecast(10000.0, 1.0, [], Carbon::parse('2026-08-25'));

        $this->assertSame('ok', $result['risk']);
        $this->assertNull($result['stockoutDate']);
    }
}
