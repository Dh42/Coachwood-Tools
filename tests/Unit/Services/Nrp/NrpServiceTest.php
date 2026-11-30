<?php

namespace Tests\Unit\Services\Nrp;

use App\Models\NrpDeductionRate;
use App\Models\PoClassificationParams;
use App\Models\PoLineClassification;
use App\Models\PoOverride;
use App\Models\VcPoLine;
use App\Services\Nrp\NrpService;
use App\Services\PurchaseOrders\PoClassificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PriceChecks;
use Tests\Support\WeeklyCosts;
use Tests\TestCase;

class NrpServiceTest extends TestCase
{
    use PriceChecks, RefreshDatabase, WeeklyCosts;

    private function service(): NrpService
    {
        return new NrpService(new PoClassificationService);
    }

    private function rate(string $key, float $pct, string $base, int $order): NrpDeductionRate
    {
        return new NrpDeductionRate(['rate_key' => $key, 'rate_pct' => $pct, 'base_type' => $base, 'display_order' => $order]);
    }

    public function test_compute_modeled_fixed_treats_gross_rates_as_parallel(): void
    {
        // Two 10% "gross" rates on $1000 -> each computes against the
        // original $1000, so both total exactly $200 (parallel, not compounding).
        $rates = ['a' => $this->rate('a', 10, 'gross', 0), 'b' => $this->rate('b', 10, 'gross', 1)];

        $result = $this->service()->computeModeledFixed(1000.0, $rates);

        $this->assertSame(200.0, $result['total']);
        $this->assertSame(100.0, $result['breakdown']['a']['amount']);
        $this->assertSame(100.0, $result['breakdown']['b']['amount']);
    }

    public function test_compute_modeled_fixed_treats_running_remainder_rates_as_sequential(): void
    {
        // Two 10% "running_remainder" rates on $1000 -> first takes 10% of
        // 1000 = 100 (remainder 900), second takes 10% of 900 = 90. Total 190, not 200.
        $rates = ['a' => $this->rate('a', 10, 'running_remainder', 0), 'b' => $this->rate('b', 10, 'running_remainder', 1)];

        $result = $this->service()->computeModeledFixed(1000.0, $rates);

        $this->assertSame(190.0, $result['total']);
        $this->assertSame(100.0, $result['breakdown']['a']['amount']);
        $this->assertSame(90.0, $result['breakdown']['b']['amount']);
    }

    public function test_compute_modeled_fixed_mixed_bases_reduce_the_shared_remainder(): void
    {
        // A 'gross' rate still reduces the remainder for a later
        // 'running_remainder' rate, even though it computed against the
        // original figure itself: 10% gross of 1000 = 100 (remainder 900),
        // then 10% running_remainder of 900 = 90. Total 190.
        $rates = ['a' => $this->rate('a', 10, 'gross', 0), 'b' => $this->rate('b', 10, 'running_remainder', 1)];

        $result = $this->service()->computeModeledFixed(1000.0, $rates);

        $this->assertSame(190.0, $result['total']);
    }

    public function test_bulk_buy_scenario_computes_the_three_cost_components(): void
    {
        $rates = ['coop' => $this->rate('coop', 5, 'gross', 0)];

        $result = $this->service()->bulkBuyScenario($rates, unitCost: 10.0, discountPct: 30.0, bulkUnits: 1000, regularMonthlyVelocity: 200.0);

        $this->assertSame(7.0, $result['cost_bulk_per_unit']); // 10 * (1 - 0.30)
        $this->assertEqualsWithDelta(3000.0, $result['cost_1_discount_total'], 0.01); // (10-7) * 1000
        $this->assertSame(5.0, $result['cost_3_months_covered']); // 1000 / 200
        // Co-op on the bulk PO (7000 * 5%=350) vs a regular-cadence PO (200 units * 10 * 5% = 100) -> delta 250.
        $this->assertEqualsWithDelta(250.0, $result['cost_2_coop_delta'], 0.01);
    }

    public function test_get_buy_type_split_respects_a_manual_override(): void
    {
        $params = PoClassificationParams::create([
            'discount_threshold_pct' => -5, 'lead_days_threshold' => 30, 'replenishment_weekday' => 'Monday',
            'standard_cost_window_days' => 90, 'standard_cost_min_lines' => 5, 'effective_from' => now()->subDay(),
        ]);
        VcPoLine::create([
            'source' => 'seed_csv', 'po_number' => 'PO-1', 'asin' => 'B1', 'order_date' => now()->subWeek()->toDateString(),
            'requested_quantity' => 100, 'cost' => 5.00, 'pulled_at' => now(),
        ]);
        PoLineClassification::create(['po_number' => 'PO-1', 'asin' => 'B1', 'parameter_version_id' => $params->id, 'line_classification' => 'algorithmic', 'computed_at' => now()]);
        PoOverride::create(['po_number' => 'PO-1', 'override_type' => 'born_to_run', 'changed_at' => now()]);
        $this->weeklyCost([
            'dedup_key' => str_repeat('a', 64), 'asin' => 'B1', 'period_start' => now()->subWeek()->toDateString(), 'period_end' => now()->toDateString(),
            'shipped_units' => 100, 'shipped_cogs' => 500, 'effective_contra_cogs' => 50, 'pulled_at' => now(),
        ]);

        $split = $this->service()->getBuyTypeSplit(now()->subMonth()->toDateString(), now()->toDateString());

        $types = collect($split['by_asin'])->pluck('buy_type')->all();
        $this->assertSame(['born_to_run'], $types); // overridden away from the computed 'algorithmic'
    }
}
