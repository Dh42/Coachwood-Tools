<?php

namespace Tests\Unit\Services;

use App\Services\PriceMonitor\Categorizer;
use Tests\TestCase;

class CategorizerTest extends TestCase
{
    private function cell(string $status, ?float $price, ?string $seller = 'Amazon.ca', ?int $deliveryDays = null, ?float $overCostPct = null): array
    {
        return ['status' => $status, 'price' => $price, 'seller' => $seller, 'delivery_text' => null, 'delivery_days' => $deliveryDays, 'over_cost_pct' => $overCostPct];
    }

    public function test_gap_when_some_provinces_have_no_offer_but_others_do(): void
    {
        $product = ['cells' => [
            'ON' => $this->cell('ok', 20.0),
            'BC' => $this->cell('nooffer', null),
        ]];

        $flags = Categorizer::computeFlags($product);

        $this->assertTrue($flags['gap']);
    }

    public function test_gap_when_delivery_spread_across_provinces_is_wide(): void
    {
        $product = ['cells' => [
            'ON' => $this->cell('ok', 20.0, deliveryDays: 1),
            'BC' => $this->cell('ok', 20.0, deliveryDays: 6), // spread of 5, >= REGIONAL_GAP_DAYS (4)
        ]];

        $flags = Categorizer::computeFlags($product);

        $this->assertTrue($flags['gap']);
    }

    public function test_no_gap_when_delivery_spread_is_within_threshold(): void
    {
        $product = ['cells' => [
            'ON' => $this->cell('ok', 20.0, deliveryDays: 1),
            'BC' => $this->cell('ok', 20.0, deliveryDays: 3), // spread of 2, under the threshold
        ]];

        $flags = Categorizer::computeFlags($product);

        $this->assertFalse($flags['gap']);
    }

    public function test_blocked_cells_are_excluded_from_the_known_set(): void
    {
        // A single blocked cell with nothing else shouldn't count as a gap or
        // as "none priced" — it's excluded from "known" entirely.
        $product = ['cells' => [
            'ON' => $this->cell('blocked', null),
        ]];

        $flags = Categorizer::computeFlags($product);

        $this->assertFalse($flags['gap']);
        $this->assertFalse($flags['allPriced']);
        $this->assertFalse($flags['nonePriced']);
        $this->assertTrue($flags['anyBlocked']);
    }

    public function test_third_party_seller_is_flagged(): void
    {
        $product = ['cells' => [
            'ON' => $this->cell('ok', 20.0, seller: 'Some Reseller'),
        ]];

        $flags = Categorizer::computeFlags($product);

        $this->assertTrue($flags['anyThirdParty']);
    }

    public function test_categories_for_ok_product(): void
    {
        $product = ['cells' => [
            'ON' => $this->cell('ok', 20.0),
            'BC' => $this->cell('ok', 20.0),
        ]];

        $flags = Categorizer::computeFlags($product);
        $cats = Categorizer::categoriesFor($flags);

        $this->assertSame(['ok'], $cats);
        $this->assertFalse(Categorizer::isFlagged($flags));
    }

    public function test_categories_for_none_priced_product(): void
    {
        $product = ['cells' => [
            'ON' => $this->cell('nooffer', null),
            'BC' => $this->cell('nooffer', null),
        ]];

        $flags = Categorizer::computeFlags($product);
        $cats = Categorizer::categoriesFor($flags);

        $this->assertSame(['none'], $cats);
    }

    public function test_below_cost_and_discounted_are_flagged(): void
    {
        $product = ['cells' => [
            'ON' => $this->cell('belowcost', 5.0),
            'BC' => $this->cell('discounted', 17.0),
        ]];

        $flags = Categorizer::computeFlags($product);

        $this->assertTrue($flags['anyBelowCost']);
        $this->assertTrue($flags['anyDiscounted']);
        $this->assertTrue(Categorizer::isFlagged($flags));
    }

    public function test_near_cost_is_flagged_for_a_thin_but_not_negative_margin(): void
    {
        // 5% over cost — not belowcost (status is still 'ok'), but within the near-cost band.
        $product = ['cells' => [
            'ON' => $this->cell('ok', 21.0, overCostPct: 5.0),
        ]];

        $flags = Categorizer::computeFlags($product);
        $cats = Categorizer::categoriesFor($flags);

        $this->assertTrue($flags['anyNearCost']);
        $this->assertTrue(Categorizer::isFlagged($flags));
        $this->assertSame(['nearcost'], $cats);
    }

    public function test_near_cost_lower_boundary_is_inclusive_at_exactly_cost(): void
    {
        // over_cost_pct === 0.0 means price === cost exactly — still "near cost", not "ok".
        $product = ['cells' => ['ON' => $this->cell('ok', 20.0, overCostPct: 0.0)]];

        $flags = Categorizer::computeFlags($product);

        $this->assertTrue($flags['anyNearCost']);
    }

    public function test_near_cost_upper_boundary_is_exclusive_at_ten_percent(): void
    {
        // Exactly 10% over cost is the same round number the "discounted" threshold uses,
        // but for a different base (cost, not list) — kept exclusive here to match how
        // DISCOUNT_THRESHOLD's >= 10% starts "discounted" at the boundary, not just after it.
        $atBoundary = ['cells' => ['ON' => $this->cell('ok', 22.0, overCostPct: 10.0)]];
        $justUnder = ['cells' => ['ON' => $this->cell('ok', 21.99, overCostPct: 9.9)]];

        $this->assertFalse(Categorizer::computeFlags($atBoundary)['anyNearCost']);
        $this->assertTrue(Categorizer::computeFlags($justUnder)['anyNearCost']);
    }

    public function test_near_cost_does_not_apply_when_over_cost_pct_is_unknown(): void
    {
        // No cost on file for this product at check time — over_cost_pct is null, not 0.
        $product = ['cells' => ['ON' => $this->cell('ok', 20.0, overCostPct: null)]];

        $flags = Categorizer::computeFlags($product);
        $cats = Categorizer::categoriesFor($flags);

        $this->assertFalse($flags['anyNearCost']);
        $this->assertSame(['ok'], $cats);
    }

    public function test_a_below_cost_cell_is_not_also_counted_as_near_cost(): void
    {
        // Negative over_cost_pct — belowcost and nearcost are meant to be distinct bands.
        $product = ['cells' => ['ON' => $this->cell('belowcost', 18.0, overCostPct: -10.0)]];

        $flags = Categorizer::computeFlags($product);
        $cats = Categorizer::categoriesFor($flags);

        $this->assertTrue($flags['anyBelowCost']);
        $this->assertFalse($flags['anyNearCost']);
        $this->assertSame(['belowcost'], $cats);
    }
}
