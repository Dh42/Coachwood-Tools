<?php

namespace Tests\Unit\Services\PurchaseOrders;

use App\Services\PurchaseOrders\Cin7Client;
use App\Services\PurchaseOrders\Cin7StockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class Cin7StockServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.cin7.api_key' => 'fake-key', 'services.cin7.branch_id' => 4]);
    }

    public function test_parse_expiry_reads_the_date_after_nf(): void
    {
        $service = new Cin7StockService(new Cin7Client);

        $this->assertSame('2027-10-04', $service->parseExpiry('7277BGA5-20-NF-04-OCT-27')->toDateString());
        $this->assertNull($service->parseExpiry('no-expiry-marker-here'));
    }

    public function test_collate_batches_groups_by_expiry_and_sums_available_sorted_fefo(): void
    {
        $service = new Cin7StockService(new Cin7Client);
        $cutoff = Carbon::parse('2026-08-01');

        $rows = [
            ['serialnumber' => 'A-NF-01-OCT-27', 'available' => 10],
            ['serialnumber' => 'B-NF-01-OCT-27', 'available' => 5], // same expiry, sums with the row above
            ['serialnumber' => 'C-NF-01-JAN-26', 'available' => 3], // earlier expiry, sorts first
            ['serialnumber' => 'D-NF-01-JAN-20', 'available' => 100], // before cutoff, ineligible
        ];

        $batches = $service->collateBatches($rows, $cutoff);

        $this->assertCount(3, $batches);
        $this->assertSame('2020-01-01', $batches[0]['expiry']->toDateString()); // soonest first (FEFO), even though ineligible
        $this->assertFalse($batches[0]['ok']); // before cutoff (2026-08-01)
        $this->assertSame('2026-01-01', $batches[1]['expiry']->toDateString());
        $this->assertFalse($batches[1]['ok']); // also before cutoff
        $this->assertSame(15.0, $batches[2]['available']); // 10 + 5 merged, same expiry date
        $this->assertTrue($batches[2]['ok']); // 2027-10-01, after cutoff
    }

    public function test_distribute_stock_splits_proportionally_by_largest_remainder(): void
    {
        $service = new Cin7StockService(new Cin7Client);

        // 3 lines requesting 10/10/10 = 30 total, only 10 eligible units — each line gets ~3.33, remainder to largest fractions.
        $result = $service->distributeStock([
            ['requested_qty' => 10], ['requested_qty' => 10], ['requested_qty' => 10],
        ], 10.0);

        $this->assertSame(10, array_sum($result));
        $this->assertSame([4, 3, 3], $result); // ties broken by original order, matching arsort()'s stability
    }

    public function test_distribute_stock_returns_zeros_when_nothing_is_eligible(): void
    {
        $service = new Cin7StockService(new Cin7Client);

        $this->assertSame([0, 0], $service->distributeStock([['requested_qty' => 5], ['requested_qty' => 5]], 0.0));
    }

    public function test_check_eligibility_applies_caddy_conversion_to_batch_stock(): void
    {
        Http::fake(['api.cin7.com/api/v1/SerialNumbers*' => Http::response([
            ['serialnumber' => 'A-NF-01-OCT-27', 'available' => 2],
        ])]);
        $service = new Cin7StockService(new Cin7Client);

        // A caddy ASIN present on the PO — 2 cases in Cin7 should become 12 eaches.
        $result = $service->checkEligibility('SKU-CADDY', ['B0H34RTR5G'], [['requested_qty' => 12]]);

        $this->assertTrue($result['is_caddy']);
        $this->assertSame(12.0, $result['eligible_stock']);
        $this->assertTrue($result['can_fill']);
    }

    public function test_check_eligibility_falls_back_to_non_batch_stock_when_no_serials_exist(): void
    {
        Http::fake([
            'api.cin7.com/api/v1/SerialNumbers*' => Http::response([]),
            'api.cin7.com/api/v1/Products*' => Http::response([
                ['productOptions' => [['code' => 'SKU-NB', 'stockAvailable' => 50]]],
            ]),
        ]);
        $service = new Cin7StockService(new Cin7Client);

        $result = $service->checkEligibility('SKU-NB', [], [['requested_qty' => 20]]);

        $this->assertTrue($result['is_non_batch']);
        $this->assertSame(50.0, $result['eligible_stock']);
        $this->assertTrue($result['can_fill']);
    }

    public function test_eligible_stock_for_splits_eligible_and_ineligible_batches_by_a_configurable_threshold(): void
    {
        Http::fake(['api.cin7.com/api/v1/SerialNumbers*' => Http::response([
            ['serialnumber' => 'A-NF-01-OCT-27', 'available' => 10], // far future, eligible
        ])]);
        $service = new Cin7StockService(new Cin7Client);

        // A short custom threshold (10 days) that a far-future batch clears easily.
        $result = $service->eligibleStockFor('SKU-A', 'B0000000', 10);

        $this->assertSame(10, $result['eligible_stock']);
        $this->assertSame(0, $result['ineligible_stock']);
        $this->assertFalse($result['is_non_batch']);
        $this->assertNull($result['error']);
        $this->assertSame('2027-10-01', $result['earliest_eligible_expiry']);
    }

    public function test_eligible_stock_for_respects_a_configurable_threshold_different_from_the_po_checker_default(): void
    {
        // A batch expiring in 50 days: ineligible under a 120-day threshold (PO Checker's
        // own default), but eligible under a shorter 30-day threshold — confirms this
        // method takes its own $minDaysToExpiry rather than MIN_DAYS_TO_EXPIRY.
        $expiry = Carbon::today()->addDays(50);
        Http::fake(['api.cin7.com/api/v1/SerialNumbers*' => Http::response([
            ['serialnumber' => 'A-NF-'.$expiry->format('d-M-y'), 'available' => 7],
        ])]);
        $service = new Cin7StockService(new Cin7Client);

        $under30 = $service->eligibleStockFor('SKU-A', 'B0000000', 30);
        $under120 = $service->eligibleStockFor('SKU-A', 'B0000000', 120);

        $this->assertSame(7, $under30['eligible_stock']);
        $this->assertSame(0, $under120['eligible_stock']);
        $this->assertSame(7, $under120['ineligible_stock']);
    }

    public function test_eligible_stock_for_applies_caddy_conversion(): void
    {
        Http::fake(['api.cin7.com/api/v1/SerialNumbers*' => Http::response([
            ['serialnumber' => 'A-NF-01-OCT-27', 'available' => 2],
        ])]);
        $service = new Cin7StockService(new Cin7Client);

        $result = $service->eligibleStockFor('SKU-CADDY', 'B0H34RTR5G', 120);

        $this->assertTrue($result['is_caddy']);
        $this->assertSame(12, $result['eligible_stock']); // 2 cases x CADDY_SIZE (6)
    }

    public function test_eligible_stock_for_falls_back_to_non_batch_stock(): void
    {
        Http::fake([
            'api.cin7.com/api/v1/SerialNumbers*' => Http::response([]),
            'api.cin7.com/api/v1/Products*' => Http::response([
                ['productOptions' => [['code' => 'SKU-NB', 'stockAvailable' => 33]]],
            ]),
        ]);
        $service = new Cin7StockService(new Cin7Client);

        $result = $service->eligibleStockFor('SKU-NB', 'B0000000', 120);

        $this->assertTrue($result['is_non_batch']);
        $this->assertSame(33, $result['eligible_stock']);
        $this->assertSame(0, $result['ineligible_stock']);
    }

    public function test_eligible_stock_for_returns_an_error_when_cin7_has_no_match_at_all(): void
    {
        Http::fake([
            'api.cin7.com/api/v1/SerialNumbers*' => Http::response([]),
            'api.cin7.com/api/v1/Products*' => Http::response([]),
        ]);
        $service = new Cin7StockService(new Cin7Client);

        $result = $service->eligibleStockFor('SKU-NONE', 'B0000000', 120);

        $this->assertNull($result['eligible_stock']);
        $this->assertNotNull($result['error']);
    }
}
