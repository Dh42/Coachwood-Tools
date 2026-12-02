<?php

namespace Tests\Unit\Services\ControlCentre;

use App\Models\Product;
use App\Models\StockForecast;
use App\Services\ControlCentre\ProductCards;
use App\Services\Feedback\FeedbackService;
use App\Services\Marketplace\MarketplaceForecastService;
use App\Services\Nrp\NrpService;
use App\Services\PurchaseOrders\PoForecastService;
use Tests\TestCase;

/** Ported from the old app's VcBirdseyeServiceTest: the card flags. */
class ProductCardsTest extends TestCase
{
    private function service(): ProductCards
    {
        return new ProductCards(app(FeedbackService::class), app(PoForecastService::class), app(MarketplaceForecastService::class), app(NrpService::class));
    }

    /** A fully "clean" card — no flags should fire off of this baseline. */
    private function baseCard(): array
    {
        return [
            'product' => Product::make(['cogs' => null]),
            'stock_risk' => null,
            'sentiment' => null,
            'realized_price' => null,
            'forecasts' => [],
            'listing_audit' => (object) ['id' => 1], // any non-null stand-in — flag only checks null vs. not
        ];
    }

    public function test_no_flags_on_a_clean_card(): void
    {
        $this->assertSame([], $this->service()->flags($this->baseCard()));
    }

    public function test_at_risk_flag_from_stock_risk_status(): void
    {
        $card = $this->baseCard();
        $card['stock_risk'] = StockForecast::make(['risk_status' => 'at_risk']);

        $this->assertSame(['at_risk'], $this->service()->flags($card));
    }

    public function test_no_at_risk_flag_for_other_risk_statuses(): void
    {
        $card = $this->baseCard();
        $card['stock_risk'] = StockForecast::make(['risk_status' => 'ok']);

        $this->assertSame([], $this->service()->flags($card));
    }

    public function test_not_audited_flag_when_listing_audit_is_null(): void
    {
        $card = $this->baseCard();
        $card['listing_audit'] = null;

        $this->assertSame(['not_audited'], $this->service()->flags($card));
    }

    public function test_negative_sentiment_flag_when_negative_count_is_positive(): void
    {
        $card = $this->baseCard();
        $card['sentiment'] = ['negative_count' => 3];

        $this->assertSame(['negative_sentiment'], $this->service()->flags($card));
    }

    public function test_no_negative_sentiment_flag_when_negative_count_is_zero(): void
    {
        $card = $this->baseCard();
        $card['sentiment'] = ['negative_count' => 0];

        $this->assertSame([], $this->service()->flags($card));
    }

    public function test_below_cogs_flag_when_net_per_unit_is_under_product_cogs(): void
    {
        $card = $this->baseCard();
        $card['product'] = Product::make(['cogs' => 10.00]);
        $card['realized_price'] = ['net_per_unit' => 8.50];

        $this->assertSame(['below_cogs'], $this->service()->flags($card));
    }

    public function test_no_below_cogs_flag_when_net_per_unit_meets_or_exceeds_cogs(): void
    {
        $card = $this->baseCard();
        $card['product'] = Product::make(['cogs' => 10.00]);
        $card['realized_price'] = ['net_per_unit' => 10.00];

        $this->assertSame([], $this->service()->flags($card));
    }

    public function test_no_below_cogs_flag_when_either_side_is_unknown(): void
    {
        $card = $this->baseCard();
        $card['product'] = Product::make(['cogs' => null]);
        $card['realized_price'] = ['net_per_unit' => 8.50];

        $this->assertSame([], $this->service()->flags($card));
    }

    public function test_overstock_flag_when_po_forecast_is_suppressed(): void
    {
        $card = $this->baseCard();
        $card['forecasts'] = ['po_forecast' => ['is_overstock_suppressed' => true]];

        $this->assertSame(['overstock'], $this->service()->flags($card));
    }

    public function test_all_flags_can_fire_together_and_are_never_blended(): void
    {
        $card = [
            'product' => Product::make(['cogs' => 10.00]),
            'stock_risk' => StockForecast::make(['risk_status' => 'at_risk']),
            'sentiment' => ['negative_count' => 1],
            'realized_price' => ['net_per_unit' => 5.00],
            'forecasts' => ['po_forecast' => ['is_overstock_suppressed' => true]],
            'listing_audit' => null,
            'cdq' => ['grade' => 'D'],
        ];

        $flags = $this->service()->flags($card);

        $this->assertCount(6, $flags);
        $this->assertEqualsCanonicalizing(['at_risk', 'not_audited', 'negative_sentiment', 'below_cogs', 'overstock', 'poor_cdq_score'], $flags);
    }

    public function test_poor_cdq_score_flag_fires_for_grade_d(): void
    {
        $card = $this->baseCard();
        $card['cdq'] = ['grade' => 'D'];

        $this->assertSame(['poor_cdq_score'], $this->service()->flags($card));
    }

    public function test_poor_cdq_score_flag_fires_for_grade_u(): void
    {
        $card = $this->baseCard();
        $card['cdq'] = ['grade' => 'U'];

        $this->assertSame(['poor_cdq_score'], $this->service()->flags($card));
    }

    public function test_no_poor_cdq_score_flag_for_a_b_or_c_grades(): void
    {
        foreach (['A', 'B', 'C'] as $grade) {
            $card = $this->baseCard();
            $card['cdq'] = ['grade' => $grade];

            $this->assertSame([], $this->service()->flags($card));
        }
    }

    public function test_no_poor_cdq_score_flag_when_never_scored(): void
    {
        $card = $this->baseCard();
        $card['cdq'] = null;

        $this->assertSame([], $this->service()->flags($card));
    }
}
