<?php

namespace Tests\Unit\Services;

use App\Services\PriceMonitor\CheckEvaluator;
use Tests\TestCase;

class CheckEvaluatorTest extends TestCase
{
    public function test_blocked_takes_priority_over_everything_else(): void
    {
        $result = CheckEvaluator::evaluate(
            ['list_price' => 20.0, 'cost' => 10.0],
            ['price' => 5.0, 'pageList' => null, 'source' => null, 'blocked' => true, 'deliveryText' => null],
            0.10
        );

        $this->assertSame('blocked', $result['status']);
    }

    public function test_no_price_means_nooffer(): void
    {
        $result = CheckEvaluator::evaluate(
            ['list_price' => 20.0, 'cost' => 10.0],
            ['price' => null, 'pageList' => null, 'source' => 'No buy box', 'blocked' => false, 'deliveryText' => null],
            0.10
        );

        $this->assertSame('nooffer', $result['status']);
    }

    public function test_price_below_cost(): void
    {
        $result = CheckEvaluator::evaluate(
            ['list_price' => 20.0, 'cost' => 10.0],
            ['price' => 9.0, 'pageList' => 20.0, 'source' => 'Amazon.ca', 'blocked' => false, 'deliveryText' => null],
            0.10
        );

        $this->assertSame('belowcost', $result['status']);
    }

    public function test_discount_at_or_above_threshold(): void
    {
        // 20 -> 17.99 is exactly 10.05% off, at the 0.10 threshold.
        $result = CheckEvaluator::evaluate(
            ['list_price' => 20.0, 'cost' => 10.0],
            ['price' => 17.99, 'pageList' => 20.0, 'source' => 'Amazon.ca', 'blocked' => false, 'deliveryText' => null],
            0.10
        );

        $this->assertSame('discounted', $result['status']);
        $this->assertSame(10.1, $result['discount_pct']);
    }

    public function test_ok_when_priced_and_not_flagged(): void
    {
        $result = CheckEvaluator::evaluate(
            ['list_price' => 20.0, 'cost' => 10.0],
            ['price' => 19.0, 'pageList' => 20.0, 'source' => 'Amazon.ca', 'blocked' => false, 'deliveryText' => null],
            0.10
        );

        $this->assertSame('ok', $result['status']);
    }

    public function test_nodata_when_no_list_or_cost_to_compare_against(): void
    {
        $result = CheckEvaluator::evaluate(
            ['list_price' => null, 'cost' => null],
            ['price' => 19.0, 'pageList' => null, 'source' => 'Amazon.ca', 'blocked' => false, 'deliveryText' => null],
            0.10
        );

        $this->assertSame('nodata', $result['status']);
    }

    public function test_over_cost_pct_is_computed_when_a_cost_exists(): void
    {
        $result = CheckEvaluator::evaluate(
            ['list_price' => null, 'cost' => 10.0],
            ['price' => 15.0, 'pageList' => null, 'source' => 'Amazon.ca', 'blocked' => false, 'deliveryText' => null],
            0.10
        );

        $this->assertSame(50.0, $result['over_cost_pct']);
    }
}
