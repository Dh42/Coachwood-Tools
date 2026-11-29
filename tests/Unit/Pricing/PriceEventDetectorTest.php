<?php

namespace Tests\Unit\Pricing;

use App\Pricing\Events\PriceEventDetector;
use App\Pricing\Events\PriceEventParams;
use PHPUnit\Framework\TestCase;

/**
 * The price event rules (spec 10.7; Phase 2 plan, step 4) on made-up daily
 * price series. Thresholds are the plan's starting values.
 */
class PriceEventDetectorTest extends TestCase
{
    private function params(): PriceEventParams
    {
        return new PriceEventParams(1, logDropPct: 2, alertDrop24hPct: 8, alertMedianPct: 10, closeWithinPct: 2, maxAgeDays: 60, medianWindowDays: 30);
    }

    /** @param  list<float>  $prices  one a day from 2026-09-01, 08:00 */
    private function days(array $prices): array
    {
        return array_map(fn (float $price, int $i) => ['at' => date('Y-m-d 08:00:00', strtotime("2026-09-01 +{$i} days")), 'price' => $price], $prices, array_keys($prices));
    }

    public function test_a_steady_price_has_no_events(): void
    {
        $this->assertSame([], PriceEventDetector::detect($this->days([20, 20, 20, 20, 20]), $this->params()));
    }

    public function test_a_drop_opens_an_event_with_the_interval_and_closes_when_the_price_is_back(): void
    {
        $events = PriceEventDetector::detect($this->days([20, 20, 20, 15, 15, 20, 20]), $this->params());

        $this->assertCount(1, $events);
        $e = $events[0];
        $this->assertSame(['2026-09-03 08:00:00', '2026-09-04 08:00:00'], [$e['last_old_observed_at'], $e['first_new_observed_at']]);
        $this->assertSame([20.0, 15.0, 25.0, 25.0], [$e['old_price'], $e['new_price'], $e['depth_pct'], $e['vs_30d_median_pct']]);
        $this->assertTrue($e['alert'], 'a 25% fall within a day');
        $this->assertSame(['closed', 'recovered', '2026-09-06 08:00:00'], [$e['status'], $e['close_reason'], $e['ended_at']]);
    }

    public function test_a_small_drop_is_logged_without_an_alert(): void
    {
        $events = PriceEventDetector::detect($this->days([20, 20, 20, 19.40]), $this->params());

        $this->assertCount(1, $events);
        $this->assertSame([3.0, false, 'open'], [$events[0]['depth_pct'], $events[0]['alert'], $events[0]['status']]);
    }

    public function test_a_drop_under_the_log_threshold_is_not_an_event(): void
    {
        $this->assertSame([], PriceEventDetector::detect($this->days([20, 20, 20, 19.70]), $this->params()));
    }

    public function test_a_further_fall_deepens_the_event_and_can_raise_the_alert(): void
    {
        $events = PriceEventDetector::detect($this->days([20, 20, 20, 19.40, 19.40, 17.00]), $this->params());

        $this->assertCount(1, $events);
        $this->assertSame([17.0, '2026-09-06 08:00:00', 15.0], [$events[0]['new_price'], $events[0]['deepest_observed_at'], $events[0]['depth_pct']]);
        $this->assertTrue($events[0]['alert'], '15% below the median');
    }

    public function test_a_slow_slide_opens_against_the_median(): void
    {
        // Each day is under 2% below the one before, but the price ends well below its median.
        $events = PriceEventDetector::detect($this->days([20, 20, 20, 20, 20, 19.70, 19.45, 19.20]), $this->params());

        $this->assertCount(1, $events);
        $this->assertSame('median', $events[0]['opened_by']);
    }

    public function test_coming_back_down_from_a_brief_spike_is_not_a_drop(): void
    {
        $this->assertSame([], PriceEventDetector::detect($this->days([20, 20, 20, 25, 20, 20]), $this->params()));
    }

    public function test_an_event_closes_after_the_maximum_age_whatever_the_price(): void
    {
        $prices = [20, 20, 20, ...array_fill(0, 70, 15.0)];
        $events = PriceEventDetector::detect($this->days($prices), $this->params());

        $this->assertSame('max_age', $events[0]['close_reason']);
        $this->assertSame('2026-11-03 08:00:00', $events[0]['ended_at'], '60 days after the drop on Sep 4');
    }

    public function test_a_price_raised_before_a_drop_is_measured_against_both_the_old_price_and_the_median(): void
    {
        $events = PriceEventDetector::detect($this->days([24, 24, 24, 24, 30, 30, 14.40]), $this->params());

        $this->assertSame([30.0, 52.0, 40.0], [$events[0]['old_price'], $events[0]['depth_pct'], $events[0]['vs_30d_median_pct']]);
    }
}
