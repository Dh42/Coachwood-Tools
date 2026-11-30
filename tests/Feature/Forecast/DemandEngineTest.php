<?php

namespace Tests\Feature\Forecast;

use App\Forecast\Engine\AmazonVintages;
use App\Forecast\Engine\DemandEngine;
use App\Forecast\Engine\History;
use App\Forecast\Engine\HistoryLoader;
use App\Models\DemandEvent;
use App\Models\ForecastParams;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ForecastEngineFixtures;
use Tests\TestCase;

/** Layer 1 (spec 9.1): the history, the cleaning steps and the models. Every value is invented. */
class DemandEngineTest extends TestCase
{
    use ForecastEngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 12:00:00');
    }

    private function history(): History
    {
        return app(HistoryLoader::class)->load(CarbonImmutable::parse('2026-11-27'));
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    private function forecast(array $models = ['b13'], array $opts = []): array
    {
        $h = $this->history();

        return (new DemandEngine(ForecastParams::current()))->forecast($h, $h->lastWeek(), 26, $models, [], $opts);
    }

    public function test_weeks_run_sunday_to_saturday_and_a_week_with_a_missing_day_is_unknown_not_zero(): void
    {
        $this->product('B0MADEUP01');
        $this->weeklySales('B0MADEUP01', array_fill(0, 20, 10));
        DB::table('amazon_ingestion_coverage')->where('period_start', $this->sunday(4)->addDays(2)->toDateString())->update(['status' => 'quarantined']);

        $h = $this->history();

        $this->assertCount(20, $h->weeks);
        $this->assertSame(self::LAST_SUNDAY, $h->weekStart($h->lastWeek()));
        $this->assertSame('2026-11-21', $h->weekEnd($h->lastWeek()));
        $this->assertNull($h->units['B0MADEUP01'][15]);
        $this->assertSame(10, $h->units['B0MADEUP01'][14]);
        $this->assertFalse($h->complete[15]);
    }

    public function test_a_stock_out_week_is_corrected_and_one_below_the_minimum_is_imputed(): void
    {
        // 10 a week, except: 40% out of stock, 6 sold (6 / 0.6 = 10); 80% out of stock, 2 sold (imputed from the weeks around).
        $this->product('B0MADEUP01');
        $units = array_fill(0, 20, 10);
        $units[17] = 6;
        $units[18] = 2;
        $this->weeklySales('B0MADEUP01', $units);
        for ($k = 19; $k >= 0; $k--) {
            $this->outOfStock('B0MADEUP01', $this->sunday($k), ['2' => 40, '1' => 80][$k] ?? 0);
        }

        $fc = $this->forecast()['b13']['B0MADEUP01'];

        $this->assertSame('ok', $fc['status']);
        $this->assertEqualsWithDelta(10.0, $fc['weeks'][1], 0.001, 'without the correction it would be (110 + 6 + 2) / 13 = 9.08');
        $this->assertSame('amazon_roos', $fc['source']);
    }

    public function test_an_event_week_is_left_out_of_the_baseline_but_a_shallow_price_event_is_not(): void
    {
        $this->product('B0MADEUP01');
        $this->product('B0MADEUP02');
        $units = array_fill(0, 20, 10);
        $units[18] = 40;
        $this->weeklySales('B0MADEUP01', $units);
        $this->weeklySales('B0MADEUP02', $units, cover: false);
        $week = $this->sunday(1);
        DemandEvent::create(['asin' => 'B0MADEUP01', 'event_type' => 'deal', 'start_date' => $week->addDay(), 'end_date' => $week->addDays(2), 'source' => 'deal_funding', 'source_ref' => 'deal_funding:1']);
        DemandEvent::create(['asin' => 'B0MADEUP02', 'event_type' => 'price_event', 'start_date' => $week, 'end_date' => $week->addDays(6), 'depth_pct' => 5, 'source' => 'price_monitor', 'source_ref' => 'price_event:1']);

        $fc = $this->forecast()['b13'];

        $this->assertEqualsWithDelta(10.0, $fc['B0MADEUP01']['weeks'][1], 0.001);
        $this->assertEqualsWithDelta(160 / 13, $fc['B0MADEUP02']['weeks'][1], 0.001, 'a 5% drop is under the 8% threshold, so the week counts');
    }

    public function test_a_planned_event_lifts_its_week_and_a_large_unconfirmed_one_is_left_out_of_a_live_run(): void
    {
        $this->product('B0MADEUP01');
        $this->weeklySales('B0MADEUP01', array_fill(0, 20, 10));
        $next = CarbonImmutable::parse(self::LAST_SUNDAY)->addWeek();
        DemandEvent::create(['asin' => 'B0MADEUP01', 'event_type' => 'deal', 'start_date' => $next, 'end_date' => $next, 'expected_multiplier' => 1.3, 'source' => 'manual']);
        DemandEvent::create(['asin' => 'B0MADEUP01', 'event_type' => 'prime_day', 'start_date' => $next->addWeek(), 'end_date' => $next->addWeek(), 'expected_multiplier' => 2.0, 'source' => 'manual']);

        $shadow = $this->forecast(['b13', 'flat90']);
        $live = $this->forecast(['b13'], ['live' => true])['b13']['B0MADEUP01'];

        $this->assertEqualsWithDelta(13.0, $shadow['b13']['B0MADEUP01']['weeks'][1], 0.001);
        $this->assertEqualsWithDelta(20.0, $shadow['b13']['B0MADEUP01']['weeks'][2], 0.001);
        $this->assertTrue($shadow['b13']['B0MADEUP01']['factors'][2][1], 'marked unconfirmed');
        $this->assertEqualsWithDelta(10.0, $live['weeks'][2], 0.001, 'a live run leaves the large unconfirmed event out');
        $this->assertEqualsWithDelta(13.0, $live['weeks'][1], 0.001, 'a small one still counts');
        $this->assertEqualsWithDelta(130 / 90 * 7, $shadow['flat90']['B0MADEUP01']['weeks'][1], 0.001, 'flat90 is the incumbent, as it was: 13 Wednesdays in 90 days');
    }

    public function test_every_active_asin_gets_a_result_and_one_with_little_history_is_marked(): void
    {
        $this->product('B0MADEUP01');
        $this->product('B0MADEUP02');
        $this->product('B0MADEUP03');
        $this->weeklySales('B0MADEUP01', array_fill(0, 20, 10));
        $this->weeklySales('B0MADEUP02', array_fill(0, 8, 10), cover: false);

        $fc = $this->forecast(DemandEngine::MODELS);

        foreach (DemandEngine::MODELS as $model) {
            $this->assertSame(['B0MADEUP01', 'B0MADEUP02', 'B0MADEUP03'], array_keys($fc[$model]));
            $this->assertSame('insufficient_history', $fc[$model]['B0MADEUP02']['status']);
            $this->assertSame([], $fc[$model]['B0MADEUP03']['weeks']);
        }
    }

    public function test_family_seasonality_is_shrunk_toward_one_and_averages_one(): void
    {
        // Two years: 10 a week, 20 in December.
        $fam = $this->family('Hydration');
        $this->product('B0MADEUP01', $fam);
        $h0 = $this->sunday(103);
        $units = [];
        for ($k = 0; $k < 104; $k++) {
            $units[] = (int) $h0->addWeeks($k)->addDays(3)->format('n') === 12 ? 20 : 10;
        }
        $this->weeklySales('B0MADEUP01', $units);

        $weeks = $this->forecast()['b13']['B0MADEUP01']['weeks'];
        $first = CarbonImmutable::parse(self::LAST_SUNDAY)->addWeek();
        $dec = $jan = null;
        foreach ($weeks as $k => $v) {
            $month = (int) $first->addWeeks($k - 1)->addDays(3)->format('n');
            $dec ??= $month === 12 ? $v : null;
            $jan ??= $month === 1 ? $v : null;
        }

        $this->assertGreaterThan($jan * 1.2, $dec);
        $this->assertLessThan($jan * 2.0, $dec, 'shrunk: December is less than the raw doubling');
    }

    public function test_the_damped_trend_is_capped(): void
    {
        $this->product('B0MADEUP01');
        // Under 26 weeks, so no seasonality moves the weeks.
        $this->weeklySales('B0MADEUP01', array_map(fn ($k) => (int) round(10 * 1.2 ** $k), range(0, 24)));

        $weeks = $this->forecast(['damped'])['damped']['B0MADEUP01']['weeks'];

        $this->assertEqualsWithDelta($weeks[25], $weeks[26], 0.001, 'at the 1.2 cap the trend stops growing (uncapped it would be about 1.26)');
        $this->assertGreaterThan($weeks[1], $weeks[26]);
    }

    public function test_amazon_and_the_blend_read_amazons_forecast_at_the_origin(): void
    {
        $this->product('B0MADEUP01');
        $this->weeklySales('B0MADEUP01', array_fill(0, 20, 10));
        $this->amazonForecast('B0MADEUP01', CarbonImmutable::parse('2026-11-22'), 20);
        $this->amazonForecast('B0MADEUP01', CarbonImmutable::parse('2026-11-29'), 99);

        $h = $this->history();
        $amazon = app(AmazonVintages::class)->at($h->weekStart($h->lastWeek() + 1), $h->asins, 26);
        $fc = (new DemandEngine(ForecastParams::current()))->forecast($h, $h->lastWeek(), 26, ['amazon_mean', 'blend'], $amazon);

        $this->assertEqualsWithDelta(20.0, $fc['amazon_mean']['B0MADEUP01']['weeks'][1], 0.001, 'the generation of the origin Sunday, not a later one');
        $this->assertEqualsWithDelta(0.7 * 10 + 0.3 * 20, $fc['blend']['B0MADEUP01']['weeks'][1], 0.001);
    }
}
