<?php

namespace Tests\Unit\Services\PurchaseOrders;

use App\Models\PoClassificationParams;
use App\Models\PoHolidayCalendar;
use App\Models\PoLineClassification;
use App\Models\PoOverride;
use App\Models\VcPoLine;
use App\Services\PurchaseOrders\PoClassificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PoClassificationServiceTest extends TestCase
{
    use RefreshDatabase;

    private function params(array $overrides = []): PoClassificationParams
    {
        return PoClassificationParams::create(array_merge([
            'discount_threshold_pct' => -5.00,
            'lead_days_threshold' => 30,
            'replenishment_weekday' => 'Monday',
            'standard_cost_window_days' => 90,
            'standard_cost_min_lines' => 5,
            'effective_from' => now()->subDay(),
        ], $overrides));
    }

    private function line(array $overrides = []): VcPoLine
    {
        return VcPoLine::create(array_merge([
            'source' => 'api',
            'po_number' => 'PO-1',
            'asin' => 'B0000TEST',
            'sku' => 'SKU-1',
            'order_date' => '2026-08-17', // a real Monday
            'window_start' => '2026-08-24',
            'window_end' => '2026-08-31',
            'requested_quantity' => 100,
            'cost' => 10.00,
            'pulled_at' => now(),
        ], $overrides));
    }

    public function test_a_deeply_discounted_line_is_classified_bulk_buy_regardless_of_replenishment_day(): void
    {
        $params = $this->params();
        // 5 "clean" lines to establish a $10 standard cost, then one discounted outlier.
        for ($i = 0; $i < 5; $i++) {
            $this->line(['po_number' => "PO-CLEAN-{$i}", 'order_date' => '2026-08-'.(3 + $i * 7), 'window_start' => '2026-08-'.(10 + $i * 7)]);
        }
        $this->line(['po_number' => 'PO-DISCOUNT', 'order_date' => '2026-08-19', 'window_start' => '2026-08-26', 'cost' => 5.00]); // -50%, deep discount, a Wednesday

        (new PoClassificationService)->run($params);

        $this->assertSame('bulk_buy', PoLineClassification::where('po_number', 'PO-DISCOUNT')->value('line_classification'));
    }

    public function test_a_long_lead_undiscounted_line_is_classified_bulk_buy(): void
    {
        $params = $this->params();
        $this->line(['po_number' => 'PO-FORWARD-BUY', 'order_date' => '2026-08-17', 'window_start' => '2026-12-01']); // ~3.5 months out, no discount data at all

        (new PoClassificationService)->run($params);

        $this->assertSame('bulk_buy', PoLineClassification::where('po_number', 'PO-FORWARD-BUY')->value('line_classification'));
    }

    public function test_a_short_lead_replenishment_day_line_is_classified_algorithmic(): void
    {
        $params = $this->params();
        $this->line(['po_number' => 'PO-NORMAL', 'order_date' => '2026-08-17', 'window_start' => '2026-08-24']); // a Monday, 7-day lead

        (new PoClassificationService)->run($params);

        $this->assertSame('algorithmic', PoLineClassification::where('po_number', 'PO-NORMAL')->value('line_classification'));
    }

    public function test_a_short_lead_non_replenishment_day_line_needs_review(): void
    {
        $params = $this->params();
        $this->line(['po_number' => 'PO-OFFDAY', 'order_date' => '2026-08-19', 'window_start' => '2026-08-26']); // a Wednesday, short lead — rule can't place it

        (new PoClassificationService)->run($params);

        $this->assertSame('review_queue', PoLineClassification::where('po_number', 'PO-OFFDAY')->value('line_classification'));
    }

    public function test_replenishment_day_shifts_past_a_holiday(): void
    {
        $params = $this->params();
        // 2026-08-17 is a real Monday — mark it a holiday, so the effective
        // replenishment day shifts to Tuesday 2026-08-18.
        PoHolidayCalendar::create(['holiday_date' => '2026-08-17']);
        $this->line(['po_number' => 'PO-HOLIDAY-SHIFT', 'order_date' => '2026-08-18', 'window_start' => '2026-08-25']);
        $this->line(['po_number' => 'PO-ON-HOLIDAY', 'order_date' => '2026-08-17', 'window_start' => '2026-08-24']);

        (new PoClassificationService)->run($params);

        $this->assertSame('algorithmic', PoLineClassification::where('po_number', 'PO-HOLIDAY-SHIFT')->value('line_classification'));
        $this->assertSame('review_queue', PoLineClassification::where('po_number', 'PO-ON-HOLIDAY')->value('line_classification'));
    }

    public function test_standard_cost_widens_the_window_before_falling_back_to_full_history(): void
    {
        $params = $this->params(['standard_cost_window_days' => 7, 'standard_cost_min_lines' => 3]);
        // Only 2 clean lines inside the base 7-day window as of the target
        // date — not enough (min 3) — must widen to find a 3rd further back.
        $this->line(['po_number' => 'PO-OLD', 'order_date' => '2026-07-01', 'window_start' => '2026-07-08', 'cost' => 9.00]);
        $this->line(['po_number' => 'PO-NEAR-1', 'order_date' => '2026-08-10', 'window_start' => '2026-08-17', 'cost' => 10.00]);
        $this->line(['po_number' => 'PO-NEAR-2', 'order_date' => '2026-08-17', 'window_start' => '2026-08-24', 'cost' => 10.00]);

        (new PoClassificationService)->run($params);

        $row = PoLineClassification::where('po_number', 'PO-NEAR-2')->first();
        $this->assertSame('low', $row->standard_cost_confidence); // had to widen past the base window
        $this->assertNotNull($row->standard_cost_used);
    }

    public function test_active_override_returns_the_latest_row_null_means_reverted(): void
    {
        $service = new PoClassificationService;
        PoOverride::create(['po_number' => 'PO-OVR', 'override_type' => 'born_to_run', 'changed_at' => now()->subDay()]);

        $this->assertSame('born_to_run', $service->activeOverride('PO-OVR'));

        PoOverride::create(['po_number' => 'PO-OVR', 'override_type' => null, 'changed_at' => now()]);

        $this->assertNull($service->activeOverride('PO-OVR'));
    }

    public function test_rollup_type_is_bulk_buy_if_any_line_on_the_po_is(): void
    {
        $params = $this->params();
        $this->line(['po_number' => 'PO-MIXED', 'asin' => 'A1', 'order_date' => '2026-08-17', 'window_start' => '2026-08-24']); // algorithmic
        $this->line(['po_number' => 'PO-MIXED', 'asin' => 'A2', 'order_date' => '2026-08-17', 'window_start' => '2027-06-01']); // bulk_buy (long lead)

        (new PoClassificationService)->run($params);
        $rollup = (new PoClassificationService)->rollupType($params->id);

        $this->assertSame('bulk_buy', $rollup['PO-MIXED']);
    }

    public function test_rollup_type_is_review_when_a_line_needs_review_and_none_is_bulk_buy(): void
    {
        // Appendix B.2: the old rollup returned algorithmic here.
        $params = $this->params();
        $this->line(['po_number' => 'PO-REV', 'asin' => 'A1', 'order_date' => '2026-08-17', 'window_start' => '2026-08-24']); // algorithmic (Monday)
        $this->line(['po_number' => 'PO-REV', 'asin' => 'A2', 'order_date' => '2026-08-19', 'window_start' => '2026-08-24']); // review_queue (Wednesday)

        (new PoClassificationService)->run($params);

        $this->assertSame('review', (new PoClassificationService)->rollupType($params->id)['PO-REV']);
    }
}
