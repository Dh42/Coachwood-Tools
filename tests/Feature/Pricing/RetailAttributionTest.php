<?php

namespace Tests\Feature\Pricing;

use App\Models\Product;
use App\Models\ScanRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Support\PriceChecks;
use Tests\TestCase;

/**
 * Attribution a2 (Phase 2 step 6; spec 10.8): retailer prices through
 * verified matches, funded promotions from Amazon's reports and Deal
 * Funding, and aged inventory. Every value is made up.
 *
 * Each test's drop: $20 on Nov 25 to 27 at 08:00, then $15 on Nov 28 at 08:00.
 * So Amazon's last old price was seen Nov 27 08:00 and its first new one
 * Nov 28 08:00.
 */
class RetailAttributionTest extends TestCase
{
    use PriceChecks, RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-28 12:00:00');
        $this->product = Product::create(['asin' => 'B0MADEUP01', 'sku' => 'MADE-UP-1', 'title' => 'Made-up Hydration Mix', 'type' => 'DRINK_FLAVORED', 'list_price' => 25, 'cost' => 10, 'active' => true]);
        foreach (['2026-11-25' => 20, '2026-11-26' => 20, '2026-11-27' => 20, '2026-11-28' => 15] as $day => $price) {
            $run = ScanRun::create(['run_date' => $day, 'status' => 'complete', 'source' => 'old_app', 'total_items' => 4, 'done_items' => 4]);
            foreach (['ON', 'BC', 'AB', 'QC'] as $code) {
                $this->priceCheck(['scan_run_id' => $run->id, 'product_id' => $this->product->id, 'province_code' => $code, 'checked_at' => "{$day} 08:00:00", 'price' => $price, 'seller' => 'Amazon.ca', 'status' => 'ok']);
            }
        }
    }

    /** @return array{0: object, 1: Collection<string, array<string, mixed>>} the all-provinces event and its candidates by type */
    private function attribute(): array
    {
        $this->artisan('pricing:events', ['--no-alerts' => true])->assertSuccessful();
        $event = DB::table('price_events')->where('province_scope', 'ALL')->sole();

        return [$event, collect(json_decode($event->candidates_json, true))->keyBy('type')];
    }

    private function listing(array $extra = []): int
    {
        return DB::table('retailer_listings')->insertGetId($extra + ['retailer' => 'Made-up Retailer', 'channel' => 'online', 'provider' => 'manual',
            'retailer_product_id' => 'MU-'.uniqid(), 'title' => 'Made-up Hydration Mix 24', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function match(int $listingId, string $type = 'exact', string $status = 'verified', ?float $ratio = null): void
    {
        DB::table('retailer_product_matches')->insert(['product_id' => $this->product->id, 'retailer_listing_id' => $listingId, 'equivalence_type' => $type,
            'match_status' => $status, 'pack_ratio' => $ratio, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function price(int $listingId, string $from, string $lastSeen, float $regular, ?float $promo = null): void
    {
        DB::table('retailer_price_observations')->insert(['retailer_listing_id' => $listingId, 'observed_at' => $from, 'last_seen_at' => $lastSeen,
            'regular_price' => $regular, 'promo_price' => $promo, 'provider' => 'manual', 'evidence_type' => 'manual',
            'evidence_url' => 'https://example.com/made-up', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_an_exact_match_seen_changing_to_amazons_price_just_before_is_strong(): void
    {
        $listing = $this->listing();
        $this->match($listing);
        $this->price($listing, '2026-11-20 09:00:00', '2026-11-26 09:00:00', 19.99);
        $this->price($listing, '2026-11-27 07:00:00', '2026-11-28 07:00:00', 19.99, promo: 14.99);

        [$event, $types] = $this->attribute();

        $c = $types['retailer_price'];
        $this->assertSame(['strong', 'before', true, 1.0], [$c['strength'], $c['timing'], $c['changed'], (float) $c['age_hours']]);
        $this->assertSame(14.99, $c['evidence']['price']);
        $this->assertSame(['strong', 'a2'], [$event->classification, $event->attribution_version]);
    }

    public function test_a_retailer_price_that_never_changed_is_moderate_and_one_too_far_off_or_too_old_is_not_a_candidate(): void
    {
        $standing = $this->listing();
        $this->match($standing);
        $this->price($standing, '2026-10-01 09:00:00', '2026-11-28 06:00:00', 15.20);
        $off = $this->listing();
        $this->match($off);
        $this->price($off, '2026-11-27 07:00:00', '2026-11-28 07:00:00', 13.00);
        $stale = $this->listing();
        $this->match($stale);
        $this->price($stale, '2026-11-01 07:00:00', '2026-11-24 07:00:00', 15.00);

        [, $types] = $this->attribute();

        $this->assertSame(['moderate', false], [$types['retailer_price']['strength'], $types['retailer_price']['changed']]);
        $this->assertSame(1, collect(json_decode(DB::table('price_events')->where('province_scope', 'ALL')->value('candidates_json'), true))->where('type', 'retailer_price')->count(),
            '$13 is more than $0.50 under, and a price last seen 4 days before is past the 72 hours');
    }

    public function test_only_verified_exact_and_equivalent_pack_matches_count(): void
    {
        foreach ([['exact', 'probable'], ['related', 'verified'], ['exact', 'rejected']] as [$type, $status]) {
            $listing = $this->listing();
            $this->match($listing, $type, $status);
            $this->price($listing, '2026-11-27 07:00:00', '2026-11-28 07:00:00', 15.00);
        }

        [$event, $types] = $this->attribute();

        $this->assertArrayNotHasKey('retailer_price', $types->all());
        $this->assertSame('unknown', $event->classification);
    }

    public function test_an_equivalent_pack_compares_per_unit_and_is_always_weak(): void
    {
        $twelvePack = $this->listing(['title' => 'Made-up Hydration Mix 12']);
        $this->match($twelvePack, 'equivalent_pack', ratio: 0.5);
        $this->price($twelvePack, '2026-11-20 07:00:00', '2026-11-26 07:00:00', 9.99);
        $this->price($twelvePack, '2026-11-27 07:00:00', '2026-11-28 07:00:00', 7.49);

        [, $types] = $this->attribute();

        $c = $types['retailer_pack'];
        $this->assertSame(['weak', 7.49, 14.98, 0.5], [$c['strength'], $c['evidence']['price'], $c['evidence']['per_amazon_pack'], $c['evidence']['pack_ratio']]);
    }

    public function test_a_funded_promotion_from_amazons_report_is_strong_alone_and_confirms_the_deal_on_the_page(): void
    {
        DB::table('promotion_performance')->insert(['promotion_id' => 'MADEUP-P1', 'asin' => 'B0MADEUP01', 'promotion_name' => 'Made-up Best Deal', 'type' => 'BEST_DEAL',
            'status' => 'APPROVED', 'start_at' => '2026-11-27 12:00:00', 'end_at' => '2026-12-02 00:00:00', 'units_sold' => 0, 'amount_spent' => 100, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('promotion_performance')->insert(['promotion_id' => 'MADEUP-P2', 'asin' => 'B0MADEUP01', 'promotion_name' => 'Cancelled one', 'type' => 'BEST_DEAL',
            'status' => 'CANCELED', 'start_at' => '2026-11-27 12:00:00', 'units_sold' => 0, 'created_at' => now(), 'updated_at' => now()]);

        [$event, $types] = $this->attribute();

        $c = $types['funded_promotion'];
        $this->assertSame(['strong', 'promotion report', 'Made-up Best Deal', true], [$c['strength'], $c['evidence']['source'], $c['evidence']['name'], $c['evidence']['funded']]);
        $this->assertSame('strong', $event->classification);

        // The same promotion seen on Amazon's page is the same kind of
        // candidate, so the two don't mark each other down.
        DB::table('price_observations')->where('observed_at', '2026-11-28 08:00:00')->update(['deal_badge' => 'Made-up Deal']);
        DB::table('price_event_progress')->delete();
        [, $types] = $this->attribute();
        $this->assertSame(['strong', 'strong'], [$types['promotion']['strength'], $types['funded_promotion']['strength']]);
    }

    public function test_a_coupon_or_a_deal_funding_ask_is_a_funded_promotion_and_another_kind_of_candidate_makes_it_moderate(): void
    {
        DB::table('coupon_performance')->insert(['coupon_id' => 'MADEUP-C1', 'asin' => 'B0MADEUP01', 'coupon_name' => 'Made-up Coupon', 'discount_type' => 'PERCENT_OFF_LIST_PRICE',
            'discount_amount' => 15, 'start_at' => '2026-11-26 00:00:00', 'end_at' => '2026-11-30 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('deal_funding_asks')->insert(['asin' => 'B0MADEUP01', 'event_name' => 'Made-up Deal Days', 'event_date' => '2026-11-28', 'deal_price' => 15, 'funding_per_unit' => 2.5, 'cost_at_time' => 10, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('offer_observations')->insert(['product_id' => $this->product->id, 'asin' => 'B0MADEUP01', 'observed_at' => '2026-11-27 20:00:00', 'offers_status' => 'Success',
            'seller_id' => 'MADEUPSELLER1', 'is_amazon' => false, 'price' => 14.75, 'shipping' => 0, 'fulfilment' => 'merchant', 'is_buy_box_winner' => true, 'is_featured_merchant' => true]);

        [, $types] = $this->attribute();
        $all = collect(json_decode(DB::table('price_events')->where('province_scope', 'ALL')->value('candidates_json'), true));

        $this->assertEqualsCanonicalizing(['coupon report', 'Deal Funding'], $all->where('type', 'funded_promotion')->pluck('evidence.source')->all());
        $this->assertSame(['moderate'], $all->where('type', 'funded_promotion')->pluck('strength')->unique()->values()->all(), 'another seller competes');
        $this->assertSame('15%', $all->firstWhere('evidence.source', 'coupon report')['evidence']['discount']);
        $this->assertSame('moderate', $types['other_seller']['strength']);
    }

    public function test_aged_stock_at_amazon_is_a_candidate_when_high_and_unchecked_without_a_figure(): void
    {
        [, $types] = $this->attribute();
        $this->assertSame('not_checked', $types['aged_inventory']['status']);

        DB::table('amazon_asin_daily_facts')->insert(['marketplace_id' => 'A2EUQ1WTGCTBG2', 'asin' => 'B0MADEUP01', 'fact_date' => '2026-11-25',
            'aged_90_day_units' => 40, 'sellable_on_hand_units' => 100]);
        DB::table('price_event_progress')->delete();
        [$event, $types] = $this->attribute();

        $this->assertSame(['moderate', 40.0], [$types['aged_inventory']['strength'], (float) $types['aged_inventory']['evidence']['aged_share_pct']]);
        $this->assertSame('moderate', $event->classification);

        DB::table('amazon_asin_daily_facts')->update(['aged_90_day_units' => 5]);
        DB::table('price_event_progress')->delete();
        [, $types] = $this->attribute();
        $this->assertArrayNotHasKey('aged_inventory', $types->all(), 'below the minimum units, so checked and nothing found');
    }
}
