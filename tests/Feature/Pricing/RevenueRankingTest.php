<?php

namespace Tests\Feature\Pricing;

use App\Models\Product;
use App\Pricing\Scanning\RevenueRanking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Tier A's revenue ranking (Phase 2 step 8), on Phase 1's own sales data. Every value is made up. */
class RevenueRankingTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, int> asin => product id */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 12:00:00');
        foreach (['B0MADEUP01', 'B0MADEUP02', 'B0MADEUP03'] as $asin) {
            $this->ids[$asin] = Product::create(['asin' => $asin, 'title' => "Made-up {$asin}", 'type' => 'X', 'active' => true])->id;
        }
        Product::create(['asin' => 'B0MADEUP04', 'title' => 'Made-up inactive', 'type' => 'X', 'active' => false]);
        Schema::connection('legacy')->dropIfExists('amazon_vendor_sales');
    }

    private function daily(string $asin, string $date, float $revenue): void
    {
        DB::table('amazon_asin_daily_facts')->insert(['marketplace_id' => 'A2EUQ1WTGCTBG2', 'asin' => $asin, 'fact_date' => $date, 'ordered_units' => 1, 'ordered_revenue' => $revenue]);
    }

    public function test_daily_facts_rank_first_and_old_days_and_inactive_products_are_left_out(): void
    {
        $this->daily('B0MADEUP02', '2026-11-10', 500);
        $this->daily('B0MADEUP03', '2026-11-10', 200);
        $this->daily('B0MADEUP03', '2026-11-11', 200);
        $this->daily('B0MADEUP01', '2026-06-01', 9000);
        $this->daily('B0MADEUP04', '2026-11-10', 9000);

        $this->assertSame([$this->ids['B0MADEUP02'], $this->ids['B0MADEUP03'], $this->ids['B0MADEUP01']], app(RevenueRanking::class)->top(5, 90));
        $this->assertSame([$this->ids['B0MADEUP02']], app(RevenueRanking::class)->top(1, 90));
    }

    public function test_amazons_weekly_report_is_used_before_there_are_daily_facts(): void
    {
        DB::table('amazon_sales_period_reports')->insert([
            ['marketplace_id' => 'A2EUQ1WTGCTBG2', 'asin' => 'B0MADEUP03', 'period_type' => 'week', 'period_start' => '2026-11-01', 'period_end' => '2026-11-07', 'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING', 'ordered_revenue' => 900, 'observed_at' => now()],
            ['marketplace_id' => 'A2EUQ1WTGCTBG2', 'asin' => 'B0MADEUP03', 'period_type' => 'month', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING', 'ordered_revenue' => 1, 'observed_at' => now()],
        ]);

        $this->assertSame($this->ids['B0MADEUP03'], app(RevenueRanking::class)->top(3, 90)[0]);
    }

    public function test_with_no_sales_anywhere_it_falls_back_to_product_order(): void
    {
        $this->assertSame(array_values($this->ids), app(RevenueRanking::class)->top(5, 90));
    }
}
