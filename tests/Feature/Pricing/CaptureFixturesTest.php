<?php

namespace Tests\Feature\Pricing;

use App\Pricing\Fixtures\FixtureCleaner;
use App\Services\PriceMonitor\AmazonScraperProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * pricing:capture-fixtures (Phase 2 plan, step 1) and the cleaning of saved
 * pages. The scraper is replaced by a stand-in, so nothing reaches Amazon.ca.
 * Every page, ASIN and price is made up.
 */
class CaptureFixturesTest extends TestCase
{
    private const PAGE = <<<'HTML'
        <html><head><script>var ue_sid = "123-made-up-session"; CSRF_TOKEN: "made-up-csrf"</script><style>.x{}</style></head>
        <body>
          <form><input type="hidden" name="session-id" value="123-made-up-session"><input type="hidden" name="asin" value="B0MADEUP01"></form>
          <div id="nav" data-csrf="made-up-csrf" anti-csrftoken-a2z="made-up-token"></div>
          <div id="corePriceDisplay_desktop_feature_div"><span class="a-price priceToPay"><span class="a-offscreen">$24.99</span></span>
            <span class="a-price a-text-price"><span class="a-offscreen">$29.99</span></span></div>
          <div id="merchantInfoFeature_feature_div"><span class="offer-display-feature-text-message">Amazon.ca</span></div>
          <div id="couponsInBuybox_feature_div">Apply $2 coupon</div>
        </body></html>
        HTML;

    private function fakeScraper(bool $cookieFails = false): void
    {
        FakeAmazonScraper::$fetched = [];
        $this->app->instance(AmazonScraperProvider::class, new FakeAmazonScraper(self::PAGE, cookieFails: $cookieFails));
    }

    private function fakeSpApi(): void
    {
        config([
            'services.sp_api.base_url' => 'https://sp-api.test',
            'services.sp_api.seller_refresh_token' => 'made-up-seller-token',
        ]);
        Http::fake([
            'api.amazon.com/auth/o2/token' => Http::response(['access_token' => 'fake']),
            'sp-api.test/products/pricing/v0/items/*' => Http::response(['payload' => ['Offers' => [
                ['SellerId' => 'MADEUPSELLER1', 'IsBuyBoxWinner' => true, 'ListingPrice' => ['Amount' => 24.99, 'CurrencyCode' => 'CAD']],
                ['SellerId' => 'MADEUPSELLER2', 'IsBuyBoxWinner' => false, 'ListingPrice' => ['Amount' => 26.5, 'CurrencyCode' => 'CAD']],
            ]]]),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Sleep::fake();
    }

    public function test_cleaning_removes_scripts_and_session_values_and_keeps_what_the_parser_reads(): void
    {
        $clean = FixtureCleaner::clean(self::PAGE);

        $this->assertStringNotContainsString('made-up-session', $clean);
        $this->assertStringNotContainsString('made-up-csrf', $clean);
        $this->assertStringNotContainsString('made-up-token', $clean);
        $this->assertStringNotContainsString('<style', $clean);
        $this->assertStringContainsString('name="asin" value="B0MADEUP01"', $clean, 'only session-like values are emptied');

        $parsed = (new AmazonScraperProvider)->parse($clean);
        $this->assertSame(24.99, $parsed['price']);
        $this->assertSame(29.99, $parsed['pageList']);
        $this->assertSame('Amazon.ca', $parsed['source']);
    }

    /** Where the first real pages (2026-11-29) still carried session values after cleaning. */
    public function test_cleaning_also_empties_sid_attributes_json_keys_and_query_parameters(): void
    {
        $page = '<div data-sid="111-made-up-sid" data-side="left" inside="kept"></div>'
            .'<div data-a-state="{&quot;lazyWidgetCsrfToken&quot;:&quot;made-up/csrf+1=&quot;,&quot;refId&quot;:&quot;dp&quot;,&quot;clientId&quot;:&quot;1370137-1234567-7654321&quot;}"></div>'
            .'<div data-json=\'{"shareAapiCsrfToken":"made-up-csrf-2","asin":"B0MADEUP01"}\'></div>'
            .'<a href="/gp/x?session-id=111-made-up-sid&amp;sid=222-made-up-sid&amp;zipcode=">x</a>'
            .'<a href="/dp/B0MADEUP02/ref=pd_sbs_d_1/137-1234567-7654321?pd_rd_w=x">y</a>'
            .'<div data-x="{&quot;ipAddress&quot;:&quot;203.0.113.77&quot;}" data-ua="Chrome/124.0.0.0"></div>'
            ."<meta name='amz-aapi-bsx-csrf-token' content='2@made-up-meta'><meta name='encrypted-slate-token' content='made-up-slate'><meta name='flow-closure-id' content='42'>";

        $clean = FixtureCleaner::clean($page);

        $this->assertStringNotContainsString('made-up-sid', $clean);
        $this->assertStringNotContainsString('made-up/csrf', $clean);
        $this->assertStringNotContainsString('made-up-csrf-2', $clean);
        $this->assertStringContainsString('&quot;clientId&quot;:&quot;&quot;', $clean);
        $this->assertStringContainsString('data-side="left" inside="kept"', $clean);
        $this->assertStringContainsString('&quot;refId&quot;:&quot;dp&quot;', $clean);
        $this->assertStringContainsString('"asin":"B0MADEUP01"', $clean);
        $this->assertStringContainsString('?session-id=&amp;sid=&amp;zipcode=', $clean);
        $this->assertStringNotContainsString('made-up-meta', $clean);
        $this->assertStringNotContainsString('made-up-slate', $clean);
        $this->assertStringContainsString("content='42'", $clean);
        $this->assertStringContainsString('/ref=pd_sbs_d_1/000-0000000-0000000?', $clean);
        $this->assertStringNotContainsString('203.0.113.77', $clean);
        $this->assertStringContainsString('Chrome/124.0.0.0', $clean);
    }

    public function test_it_saves_each_page_raw_and_clean_with_its_offers_and_prints_no_prices(): void
    {
        $this->fakeScraper();
        $this->fakeSpApi();

        $this->artisan('pricing:capture-fixtures', ['--asin' => ['B0MADEUP01', 'B0MADEUP02'], '--force' => true])
            ->expectsOutputToContain('2 offers')
            ->doesntExpectOutputToContain('24.99')
            ->assertSuccessful();

        $this->assertSame(['B0MADEUP01', 'B0MADEUP02'], FakeAmazonScraper::$fetched);
        $disk = Storage::disk('local');
        foreach (['B0MADEUP01', 'B0MADEUP02'] as $asin) {
            $this->assertStringContainsString('made-up-session', $disk->get("pricing/fixtures/raw/{$asin}.html"));
            $this->assertStringNotContainsString('made-up-session', $disk->get("pricing/fixtures/clean/{$asin}.html"));
            $this->assertSame(200, json_decode($disk->get("pricing/fixtures/clean/{$asin}.offers.json"), true)['status']);
        }

        $manifest = json_decode($disk->get('pricing/fixtures/manifest.json'), true);
        $this->assertSame(['seller' => 'Amazon.ca', 'has_price' => 'yes', 'has_list_price' => 'yes', 'has_delivery' => 'no'],
            array_intersect_key($manifest['pages']['B0MADEUP01'], array_flip(['seller', 'has_price', 'has_list_price', 'has_delivery'])));
        $this->assertSame(['coupon'], $manifest['pages']['B0MADEUP01']['mentions']);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/products/pricing/v0/items/B0MADEUP02/offers')
            && $request['MarketplaceId'] === 'A2EUQ1WTGCTBG2' && $request->method() === 'GET');
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET' && ! str_contains($request->url(), 'auth/o2/token'));
    }

    public function test_pick_chooses_pages_of_each_kind_from_the_old_apps_latest_complete_run(): void
    {
        $legacy = Schema::connection('legacy');
        foreach (['price_checks', 'scan_runs', 'products'] as $table) {
            $legacy->dropIfExists($table);
        }
        $legacy->create('products', fn (Blueprint $t) => [$t->id(), $t->string('asin')]);
        $legacy->create('scan_runs', fn (Blueprint $t) => [$t->id(), $t->date('run_date'), $t->string('status')]);
        $legacy->create('price_checks', fn (Blueprint $t) => [$t->id(), $t->integer('scan_run_id'), $t->integer('product_id'),
            $t->string('province_code'), $t->string('status'), $t->string('seller')->nullable()]);

        $db = DB::connection('legacy');
        $db->table('scan_runs')->insert([
            ['id' => 1, 'run_date' => '2026-11-01', 'status' => 'complete'],
            ['id' => 2, 'run_date' => '2026-11-02', 'status' => 'complete'],
            ['id' => 3, 'run_date' => '2026-11-03', 'status' => 'in_progress'],
        ]);
        $rows = [
            ['B0AMAZON01', 'ok', 'Amazon.ca'], ['B0DISC0001', 'discounted', 'Amazon.ca'], ['B0THIRD001', 'ok', 'Made-up Seller'],
            ['B0NOBOX001', 'nooffer', 'No buy box'], ['B0UNAVAIL1', 'nooffer', 'Unavailable'], ['B0FAILED01', 'nooffer', 'Fetch failed'],
        ];
        foreach ($rows as $i => [$asin, $status, $seller]) {
            $db->table('products')->insert(['id' => $i + 1, 'asin' => $asin]);
            foreach ([1 => 'ON', 2 => 'ON', 3 => 'ON'] as $run => $province) {
                $db->table('price_checks')->insert(['scan_run_id' => $run, 'product_id' => $i + 1, 'province_code' => $province, 'status' => $status, 'seller' => $seller]);
            }
            $db->table('price_checks')->insert(['scan_run_id' => 2, 'product_id' => $i + 1, 'province_code' => 'BC', 'status' => 'ok', 'seller' => 'Amazon.ca']);
        }
        $this->fakeScraper();
        config(['services.sp_api.seller_refresh_token' => null]);

        $this->artisan('pricing:capture-fixtures', ['--pick' => true, '--force' => true])
            ->expectsOutputToContain('SP_API_SELLER_REFRESH_TOKEN is empty')
            ->assertSuccessful();

        $this->assertEqualsCanonicalizing(['B0AMAZON01', 'B0DISC0001', 'B0THIRD001', 'B0NOBOX001', 'B0UNAVAIL1'], FakeAmazonScraper::$fetched);
        $manifest = json_decode(Storage::disk('local')->get('pricing/fixtures/manifest.json'), true);
        $this->assertSame('third_party', $manifest['pages']['B0THIRD001']['picked_as']);
        $this->assertArrayNotHasKey('offers', $manifest['pages']['B0THIRD001']);
    }

    public function test_it_refuses_too_many_asins_an_unknown_province_or_none_at_all(): void
    {
        $this->fakeScraper();
        $many = array_map(fn ($i) => sprintf('B0MADEUP%02d', $i), range(1, 16));

        $this->artisan('pricing:capture-fixtures', ['--asin' => $many, '--force' => true])->expectsOutputToContain('the limit is 15')->assertFailed();
        $this->artisan('pricing:capture-fixtures', ['--asin' => ['B0MADEUP01'], '--province' => 'NS', '--force' => true])->assertFailed();
        $this->artisan('pricing:capture-fixtures', ['--force' => true])->expectsOutputToContain('--pick')->assertFailed();

        $this->assertSame([], FakeAmazonScraper::$fetched);
    }

    public function test_offers_only_fetches_the_offers_for_the_saved_pages_and_no_page(): void
    {
        $this->fakeScraper();
        $this->fakeSpApi();
        Storage::disk('local')->put('pricing/fixtures/manifest.json', json_encode(['captured_at' => 'x', 'province' => 'ON', 'pages' => [
            'B0MADEUP01' => ['picked_as' => 'amazon', 'page' => 'saved', 'seller' => 'Amazon.ca', 'offers' => 'HTTP 403'],
            'B0MADEUP02' => ['picked_as' => 'no_buy_box', 'page' => 'saved', 'seller' => 'No buy box', 'offers' => 'HTTP 403'],
        ]]));

        $this->artisan('pricing:capture-fixtures', ['--offers-only' => true, '--force' => true])
            ->expectsOutputToContain('No Amazon.ca pages')
            ->assertSuccessful();

        $this->assertSame([], FakeAmazonScraper::$fetched);
        $manifest = json_decode(Storage::disk('local')->get('pricing/fixtures/manifest.json'), true);
        $this->assertSame('2 offers', $manifest['pages']['B0MADEUP02']['offers']);
        $this->assertSame('amazon', $manifest['pages']['B0MADEUP01']['picked_as'], 'the page details are kept');
        $this->assertTrue(Storage::disk('local')->exists('pricing/fixtures/clean/B0MADEUP01.offers.json'));
        Http::assertSentCount(3); // the token, then one offers call per ASIN
    }

    public function test_nothing_is_fetched_when_the_location_cookie_fails(): void
    {
        $this->fakeScraper(cookieFails: true);

        $this->artisan('pricing:capture-fixtures', ['--asin' => ['B0MADEUP01'], '--force' => true])
            ->expectsOutputToContain('nothing was fetched')
            ->assertFailed();

        $this->assertSame([], FakeAmazonScraper::$fetched);
        $this->assertFalse(Storage::disk('local')->exists('pricing/fixtures/manifest.json'));
    }
}
