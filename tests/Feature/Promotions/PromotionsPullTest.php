<?php

namespace Tests\Feature\Promotions;

use App\Amazon\Ingestion\Fetcher;
use App\Amazon\Ingestion\FetchRequest;
use App\Amazon\Ingestion\FetchResult;
use App\Models\DemandEvent;
use App\Models\Product;
use App\Services\DealFunding\DealFundingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\WeeklyCosts;
use Tests\TestCase;

/**
 * Promotion actuals (Phase 4, batch 2; spec 12.2): the two reports saved
 * per promotion and ASIN, turned into demand events, and teaching Deal
 * Funding the margin Amazon kept. Every value is made up.
 */
class PromotionsPullTest extends TestCase
{
    use RefreshDatabase, WeeklyCosts;

    /** @var list<FetchRequest> */
    public array $requests = [];

    public bool $fail = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-02 12:00:00');
        $test = $this;
        $this->app->instance(Fetcher::class, new class($test) implements Fetcher
        {
            public function __construct(private $test) {}

            public function fetch(FetchRequest $request): FetchResult
            {
                $this->test->requests[] = $request;
                if ($this->test->fail) {
                    return FetchResult::failed('fatal', 'Report ended FATAL.');
                }

                return FetchResult::ok(json_encode($request->payload['reportType'] === 'GET_PROMOTION_PERFORMANCE_REPORT' ? $this->test->promotions() : $this->test->coupons()));
            }
        });
    }

    public function promotions(): array
    {
        return ['reportSpecification' => ['reportType' => 'GET_PROMOTION_PERFORMANCE_REPORT'], 'promotions' => [
            ['promotionId' => 'PROMO-1', 'promotionName' => 'Made-up lightning deal', 'type' => 'LIGHTNING_DEAL', 'status' => 'APPROVED', 'creationChannel' => 'SELF-SERVICE',
                'vendorCode' => 'MADE1', 'startDateTime' => '2026-10-07T07:00:00Z', 'endDateTime' => '2026-10-08T07:00:00Z', 'unitsSold' => 100, 'revenue' => 2000, 'revenueCurrencyCode' => 'CAD',
                'amountSpent' => 300, 'lastUpdatedDateTime' => '2026-10-09T00:00:00Z', 'includedProducts' => [
                    ['asin' => 'B0MADEUP01', 'productName' => 'Made up', 'productUnitsSold' => 100, 'productRevenue' => 2000, 'productRevenueCurrencyCode' => 'CAD', 'productAmountSpent' => 300, 'productGlanceViews' => 900],
                ]],
            ['promotionId' => 'PROMO-2', 'promotionName' => 'Cancelled one', 'type' => 'BEST_DEAL', 'status' => 'CANCELED', 'creationChannel' => 'SELF-SERVICE',
                'startDateTime' => '2026-11-01T07:00:00Z', 'endDateTime' => '2026-11-05T07:00:00Z', 'unitsSold' => 0, 'revenue' => 0, 'revenueCurrencyCode' => 'CAD', 'includedProducts' => [
                    ['asin' => 'B0MADEUP01', 'productName' => 'Made up', 'productUnitsSold' => 0, 'productRevenue' => 0, 'productRevenueCurrencyCode' => 'CAD'],
                ]],
        ]];
    }

    public function coupons(): array
    {
        return ['reportSpecification' => ['reportType' => 'GET_COUPON_PERFORMANCE_REPORT'], 'campaigns' => [
            ['campaignId' => 'CAMP-1', 'campaignName' => 'Made-up campaign', 'vendorCode' => 'MADE1', 'isSubscribeAndSave' => false, 'budgetType' => 'PER_INDIVIDUAL_COUPON',
                'totalClips' => 40, 'totalRedemptions' => 12, 'currencyCode' => 'CAD', 'coupons' => [
                    ['couponId' => 'COUP-1', 'name' => '15% off made up', 'startDateTime' => '2026-11-10T05:00:00Z', 'endDateTime' => '2026-11-20T05:00:00Z', 'isOncePerCustomer' => true,
                        'customerSegment' => 'All (Default)', 'clips' => 40, 'redemptions' => 12, 'totalDiscount' => 45.5, 'budget' => 500, 'budgetSpent' => 60, 'budgetPercentageUsed' => 12,
                        'asins' => [['asin' => 'B0MADEUP01', 'discountType' => 'PERCENT_OFF_LIST_PRICE', 'discountAmount' => 15], ['asin' => 'B0MADEUP02', 'discountType' => 'PERCENT_OFF_LIST_PRICE', 'discountAmount' => 15]]],
                ]],
        ]];
    }

    public function test_both_reports_are_read_and_saved_per_promotion_and_asin(): void
    {
        $this->artisan('promotions:pull')->assertSuccessful();

        $this->assertSame(['GET_PROMOTION_PERFORMANCE_REPORT', 'GET_COUPON_PERFORMANCE_REPORT'], array_map(fn ($r) => $r->payload['reportType'], $this->requests));
        $this->assertSame(['promotionStartDateFrom', 'promotionStartDateTo'], array_keys($this->requests[0]->payload['body']['reportOptions']));
        $this->assertSame(['campaignStartDateFrom', 'campaignStartDateTo'], array_keys($this->requests[1]->payload['body']['reportOptions']));
        $this->assertSame('2026-10-03T00:00:00Z', $this->requests[0]->payload['body']['reportOptions']['promotionStartDateFrom']);

        $promo = DB::table('promotion_performance')->where('promotion_id', 'PROMO-1')->first();
        $this->assertSame(['LIGHTNING_DEAL', 100, '2026-10-07 07:00:00'], [$promo->type, (int) $promo->units_sold, (string) $promo->start_at]);
        $this->assertEquals(300, $promo->amount_spent);
        $this->assertSame(2, DB::table('coupon_performance')->count());
        $this->assertSame(['ok', 'ok'], DB::table('finance_pulls')->orderBy('id')->pluck('status')->all());

        // Read again: updated in place.
        $this->artisan('promotions:pull')->assertSuccessful();
        $this->assertSame(2, DB::table('promotion_performance')->count());
    }

    public function test_promotions_and_coupons_become_demand_events_and_cancelled_ones_dont(): void
    {
        $this->artisan('promotions:pull')->assertSuccessful();
        $this->artisan('forecast:sync-demand-events')->expectsOutputToContain('amazon_promotion: 1 event(s).')->assertSuccessful();

        $deal = DemandEvent::where('source', 'amazon_promotion')->sole();
        $this->assertSame(['deal', '2026-10-07', '2026-10-08'], [$deal->event_type, $deal->start_date->toDateString(), $deal->end_date->toDateString()]);
        $coupons = DemandEvent::where('source', 'amazon_coupon')->orderBy('asin')->get();
        $this->assertSame(['B0MADEUP01', 'B0MADEUP02'], $coupons->pluck('asin')->all());
        $this->assertSame([15.0, 'coupon'], [$coupons->first()->depth_pct, $coupons->first()->event_type]);
        $this->assertNotContains('amazon_promotion', DemandEvent::PLANNED_SOURCES, 'seen after the fact, so it never lifts a forecast');
    }

    public function test_a_funded_promotion_teaches_deal_funding_the_margin_amazon_kept(): void
    {
        Product::factory()->create(['asin' => 'B0MADEUP01', 'cost' => 25]);
        // The promotion's week: Amazon paid us $20 a unit. Then the 90 days Deal Funding reads.
        $this->weeklyCost(['dedup_key' => hash('sha256', 'w1'), 'asin' => 'B0MADEUP01', 'period_start' => '2026-10-04', 'period_end' => '2026-10-10', 'shipped_units' => 100, 'shipped_revenue' => 2500, 'shipped_cogs' => 2000, 'pulled_at' => now()]);
        $this->artisan('promotions:pull')->assertSuccessful();

        $row = collect(app(DealFundingService::class)->report()['rows'])->firstWhere('asin', 'B0MADEUP01');

        // Deal price $2,000 / 100 = $20, funding $300 / 100 = $3: Amazon kept 1 − (20 − 3) / 20 = 15%.
        $this->assertSame(['sku', 1], [$row['margin_source'], $row['margin_basis']]);
        $this->assertEqualsWithDelta(0.15, $row['target_margin'], 0.0001);
    }

    public function test_a_failed_report_fails_the_pull(): void
    {
        $this->fail = true;

        $this->artisan('promotions:pull')->assertFailed();

        $this->assertSame(['failed', 'failed'], DB::table('finance_pulls')->orderBy('id')->pluck('status')->all());
        $this->assertSame('fatal: Report ended FATAL.', DB::table('finance_pulls')->value('error'));
    }
}
