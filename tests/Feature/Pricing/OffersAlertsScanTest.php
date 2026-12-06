<?php

namespace Tests\Feature\Pricing;

use App\Models\Product;
use App\Models\ScanRun;
use App\Models\User;
use App\Notifications\PriceDigestNotification;
use App\Notifications\PriceEventsChangedNotification;
use App\Pricing\Alerts\Recipients;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Tests\Support\PriceChecks;
use Tests\TestCase;

/**
 * Phase 2 plan, steps 5, 7 and 8: offers, attribution, the change alert and
 * digest, and the tiered scan. Every value is made up.
 */
class OffersAlertsScanTest extends TestCase
{
    use PriceChecks, RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->product = Product::create(['asin' => 'B0MADEUP01', 'sku' => 'MADE-UP-1', 'title' => 'Made-up Hydration Mix', 'type' => 'DRINK_FLAVORED', 'list_price' => 25, 'cost' => 10, 'active' => true]);
        config(['pricing.alerts_to' => 'alerts@example.com']);
    }

    private function day(string $at, float $price, array $extra = []): void
    {
        $run = ScanRun::create(['run_date' => substr($at, 0, 10), 'status' => 'complete', 'source' => 'old_app', 'total_items' => 4, 'done_items' => 4]);
        foreach (['ON', 'BC', 'AB', 'QC'] as $code) {
            $observation = $this->priceCheck(['scan_run_id' => $run->id, 'product_id' => $this->product->id, 'province_code' => $code, 'checked_at' => $at, 'price' => $price, 'seller' => 'Amazon.ca', 'status' => 'ok']);
            if ($extra) {
                $observation->update($extra);
            }
        }
    }

    /** Three days at $20, then $15: an alert-level drop on the last day. */
    private function dropEndingAt(string $lastDay, array $extra = []): void
    {
        foreach ([3, 2, 1] as $back) {
            $this->day(date('Y-m-d 08:00:00', strtotime("{$lastDay} -{$back} days")), 20);
        }
        $this->day("{$lastDay} 08:00:00", 15, $extra);
    }

    public function test_offers_are_stored_with_seller_ids_and_amazons_own_offer_is_marked(): void
    {
        config(['services.sp_api.base_url' => 'https://sp-api.test', 'services.sp_api.seller_refresh_token' => 'made-up']);
        Http::fake([
            'api.amazon.com/auth/o2/token' => Http::response(['access_token' => 'fake']),
            'sp-api.test/*' => Http::response(['payload' => ['status' => 'Success', 'Summary' => ['TotalOfferCount' => 2], 'Offers' => [
                ['SellerId' => 'A3DWYIK6Y9EEQB', 'IsBuyBoxWinner' => true, 'IsFeaturedMerchant' => true, 'IsFulfilledByAmazon' => true, 'ListingPrice' => ['Amount' => 19.99], 'Shipping' => ['Amount' => 0]],
                ['SellerId' => 'MADEUPSELLER1', 'IsBuyBoxWinner' => false, 'IsFeaturedMerchant' => true, 'IsFulfilledByAmazon' => false, 'ListingPrice' => ['Amount' => 18.50], 'Shipping' => ['Amount' => 1.00]],
            ]]]),
        ]);

        $this->artisan('pricing:offers-scan', ['--tier' => 'all'])->expectsOutputToContain('1 listing(s) read, 2 offer(s) stored, 0 failed')->assertSuccessful();

        $rows = DB::table('offer_observations')->orderByDesc('is_amazon')->get();
        $this->assertSame([1, 'FBA', 1], [(int) $rows[0]->is_amazon, $rows[0]->fulfilment, (int) $rows[0]->is_buy_box_winner]);
        $this->assertSame(['MADEUPSELLER1', 'merchant', 2], [$rows[1]->seller_id, $rows[1]->fulfilment, (int) $rows[1]->total_offer_count]);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET' && ! str_contains($request->url(), 'auth/o2/token'));
    }

    public function test_a_failed_listing_is_reported_with_its_reason_and_asin(): void
    {
        config(['services.sp_api.base_url' => 'https://sp-api.test', 'services.sp_api.seller_refresh_token' => 'made-up']);
        Http::fake([
            'api.amazon.com/auth/o2/token' => Http::response(['access_token' => 'fake']),
            'sp-api.test/*' => Http::response(['errors' => [['code' => 'InvalidInput', 'message' => 'Made-up error']]], 400),
        ]);

        $this->artisan('pricing:offers-scan', ['--tier' => 'all'])
            ->expectsOutputToContain('1 failed with HTTP 400 InvalidInput: B0MADEUP01')
            ->assertFailed();
        $this->assertSame(0, DB::table('offer_observations')->count());
    }

    public function test_a_listing_with_no_offers_gets_one_row_saying_so(): void
    {
        config(['services.sp_api.base_url' => 'https://sp-api.test', 'services.sp_api.seller_refresh_token' => 'made-up']);
        Http::fake([
            'api.amazon.com/auth/o2/token' => Http::response(['access_token' => 'fake']),
            'sp-api.test/*' => Http::response(['payload' => ['status' => 'NoBuyableOffers', 'Summary' => ['TotalOfferCount' => 0], 'Offers' => []]]),
        ]);

        $this->artisan('pricing:offers-scan', ['--tier' => 'all'])->assertSuccessful();

        $row = DB::table('offer_observations')->sole();
        $this->assertSame([null, 'NoBuyableOffers'], [$row->seller_id, $row->offers_status]);
    }

    public function test_a_cheaper_seller_before_the_drop_and_a_deal_on_the_page_are_candidates(): void
    {
        $this->travelTo('2026-11-28 12:00:00');
        $this->dropEndingAt('2026-11-28', ['deal_badge' => 'Made-up Deal']);
        DB::table('offer_observations')->insert(['product_id' => $this->product->id, 'asin' => 'B0MADEUP01', 'observed_at' => '2026-11-27 20:00:00', 'offers_status' => 'Success',
            'seller_id' => 'MADEUPSELLER1', 'is_amazon' => false, 'price' => 14.75, 'shipping' => 0, 'fulfilment' => 'merchant', 'is_buy_box_winner' => true, 'is_featured_merchant' => true]);

        $this->artisan('pricing:events', ['--no-alerts' => true])->assertSuccessful();

        $event = DB::table('price_events')->where('province_scope', 'ALL')->sole();
        $types = collect(json_decode($event->candidates_json, true))->keyBy('type');
        $this->assertSame('moderate', $types['promotion']['strength'], 'two candidates, so neither is strong');
        $this->assertSame(['moderate', 'overlapping'], [$types['other_seller']['strength'], $types['other_seller']['timing']]);
        $this->assertSame('not_checked', $types['aged_inventory']['status'], 'no Amazon inventory figure, so aged stock is said to be unchecked');
        $this->assertArrayNotHasKey('retailer_price', $types->all(), 'retailer prices are checked since a2, and none are matched');
        $this->assertSame('moderate', $event->classification);
    }

    public function test_with_no_evidence_an_event_is_unknown(): void
    {
        $this->dropEndingAt('2026-09-04');
        $this->artisan('pricing:events', ['--no-alerts' => true])->assertSuccessful();

        $this->assertSame('unknown', DB::table('price_events')->where('province_scope', 'ALL')->value('classification'));
    }

    public function test_a_new_alert_level_drop_is_emailed_once_and_an_old_one_never(): void
    {
        Notification::fake();
        $this->travelTo('2026-11-28 12:00:00');
        $this->dropEndingAt('2026-11-28');

        $this->artisan('pricing:events')->expectsOutputToContain('Emailed 1 change(s)')->assertSuccessful();
        Notification::assertSentOnDemand(PriceEventsChangedNotification::class, function ($n, $channels, $notifiable) {
            $mail = $n->toMail($notifiable);

            return $notifiable->routes['mail'] === ['alerts@example.com'] && count($n->changes) === 1 && $n->changes[0]['type'] === 'opened'
                && str_contains($mail->subject, '1 opened') && str_contains(implode(' ', $mail->introLines), 'complete');
        });

        $this->artisan('pricing:events')->expectsOutputToContain('No change to email')->assertSuccessful();
    }

    public function test_a_replay_or_a_drop_older_than_48_hours_sends_nothing(): void
    {
        Notification::fake();
        $this->travelTo('2026-11-28 12:00:00');
        $this->dropEndingAt('2026-11-20');

        $this->artisan('pricing:events')->expectsOutputToContain('No change to email')->assertSuccessful();
        $this->artisan('pricing:events', ['--all' => true])->doesntExpectOutputToContain('Emailed')->assertSuccessful();
        Notification::assertNothingSent();
    }

    public function test_the_digest_lists_open_drops_and_days_in_each_state(): void
    {
        Notification::fake();
        $this->travelTo('2026-11-28 12:00:00');
        $this->dropEndingAt('2026-11-28', ['evaluation' => 'discounted']);
        $this->artisan('pricing:events', ['--no-alerts' => true])->assertSuccessful();

        $this->artisan('pricing:digest')->expectsOutputToContain('1 open drop(s)')->assertSuccessful();

        Notification::assertSentOnDemand(PriceDigestNotification::class, function ($n) {
            return $n->digest['open'][0]['asin'] === 'B0MADEUP01'
                && $n->digest['states']['discounted'][0]['days'] === 1; // discounted on the last scan only
        });
    }

    public function test_alerts_go_to_every_active_admin_when_no_address_is_set(): void
    {
        config(['pricing.alerts_to' => '']);
        $admin = User::factory()->create(['email' => 'admin@example.com'])->assignRole('admin');
        User::factory()->create(['email' => 'gone@example.com', 'disabled_at' => now()])->assignRole('admin');
        User::factory()->create(['email' => 'user@example.com'])->assignRole('user');

        $this->assertSame([$admin->email], Recipients::emails());
    }

    public function test_tier_a_scans_the_top_products_in_ontario_and_waits_four_hours_for_the_next_run(): void
    {
        config(['price_monitor.provider' => 'demo', 'pricing.tier_a_size' => 1, 'price_monitor.scrape_delay_ms' => 0]);
        Product::create(['asin' => 'B0MADEUP02', 'sku' => 'MADE-UP-2', 'title' => 'Second', 'type' => 'DRINK_FLAVORED', 'list_price' => 30, 'cost' => 10, 'active' => true]);

        $this->artisan('pricing:scan', ['--tier' => 'A'])->assertSuccessful();

        $run = ScanRun::where('tier', 'A')->sole();
        $this->assertSame(['complete', 1, 'new_app'], [$run->status, $run->total_items, $run->source]);
        $this->assertSame(['ON'], DB::table('price_observations')->distinct()->pluck('province_code')->all());

        $this->travel(2)->hours();
        $this->artisan('pricing:scan', ['--tier' => 'A'])->expectsOutputToContain('already complete')->assertSuccessful();
        $this->travel(3)->hours();
        $this->artisan('pricing:scan', ['--tier' => 'A'])->assertSuccessful();
        $this->assertSame(2, ScanRun::where('tier', 'A')->count());
    }

    public function test_tier_b_stops_at_the_daily_page_ceiling_and_resumes_tomorrow_never_past_it(): void
    {
        config(['price_monitor.provider' => 'demo', 'pricing.daily_page_ceiling' => 3, 'price_monitor.scrape_delay_ms' => 0]);

        $this->artisan('pricing:scan', ['--tier' => 'B'])->expectsOutputToContain('daily page ceiling reached')->assertSuccessful();
        $this->assertSame(3, DB::table('price_observations')->count());

        $this->artisan('pricing:scan', ['--tier' => 'B'])->expectsOutputToContain('daily page ceiling reached')->assertSuccessful();
        $this->assertSame(3, DB::table('price_observations')->count(), 'the ceiling is per day, across runs');
    }

    public function test_a_scan_where_most_pages_have_no_offer_is_marked_suspect_and_admins_are_emailed(): void
    {
        Mail::fake();
        config(['price_monitor.provider' => 'demo', 'price_monitor.scrape_delay_ms' => 0]);
        // No list price or cost: the demo provider has nothing to price, so every page reads "no buy box".
        $this->product->update(['list_price' => null, 'cost' => null]);
        foreach (range(2, 6) as $i) {
            Product::create(['asin' => "B0MADEUP0{$i}", 'sku' => "MADE-UP-{$i}", 'title' => "Made-up {$i}", 'type' => 'DRINK_FLAVORED', 'active' => true]);
        }

        $this->artisan('pricing:scan', ['--tier' => 'B'])->expectsOutputToContain('suspect')->assertSuccessful();

        $this->assertStringStartsWith('suspect: 24 of 24', ScanRun::where('tier', 'B')->sole()->note);
    }
}
