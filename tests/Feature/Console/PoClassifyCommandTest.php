<?php

namespace Tests\Feature\Console;

use App\Models\PoClassificationParams;
use App\Models\PoLineClassification;
use App\Models\VcPoLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PoClassifyCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_classify_command_runs_the_classifier_and_reports_counts(): void
    {
        PoClassificationParams::create([
            'discount_threshold_pct' => -5.00,
            'lead_days_threshold' => 30,
            'replenishment_weekday' => 'Monday',
            'standard_cost_window_days' => 90,
            'standard_cost_min_lines' => 5,
            'effective_from' => now()->subDay(),
        ]);
        VcPoLine::create([
            'source' => 'api', 'po_number' => 'PO-1', 'asin' => 'B0000TEST', 'sku' => 'SKU-1',
            'order_date' => '2026-08-17', 'window_start' => '2026-08-24', 'requested_quantity' => 10,
            'cost' => 10.00, 'pulled_at' => now(),
        ]);

        $this->artisan('po:classify')
            ->expectsOutputToContain('Classified 1 line(s)')
            ->assertSuccessful();

        $this->assertSame('algorithmic', PoLineClassification::where('po_number', 'PO-1')->value('line_classification'));
    }
}
