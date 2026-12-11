<?php

namespace Tests\Feature\Pricing;

use App\Models\Product;
use App\Models\User;
use App\Pricing\Retail\Crawl\CostcoCaCrawler;
use App\Pricing\Retail\Crawl\JsonLdProduct;
use App\Pricing\Retail\Crawl\RobotsTxt;
use App\Pricing\Retail\Crawl\WellCaCrawler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * The retailer-site crawlers (decision 2026-12-10): Well.ca and Costco.ca.
 * The pages here are hand-written in the shape the real ones had on
 * 2026-12-10; every product, number and price is made up. Nothing is
 * fetched: Http is faked and the pauses are skipped.
 */
class RetailerCrawlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        config([
            'combined_shipping.brands.BS.store' => null, 'combined_shipping.brands.CP.store' => null,
            'pricing.crawl.retailers' => [WellCaCrawler::class, CostcoCaCrawler::class],
            'pricing.crawl.brands' => ['BioSteel'],
            'pricing.crawl.user_agent' => 'Mozilla/5.0 (compatible; MadeUpBot/1.0)',
            'pricing.crawl.max_pages' => 50,
        ]);
    }

    private static function wellItem(int $id, string $name, string $price, string $brand = 'BioSteel', string $size = '7 Count'): string
    {
        $json = json_encode(['name' => $name, 'id' => (string) $id, 'price' => $price, 'brand' => $brand]);

        return '<div class="product-item product-id-'.$id.'" data-product="'.$id.'"><a href="https://well.ca/products/made-up_'.$id.'.html" class="product_grid_link"></a>'
            .'<script> productList.add('.$json.', $(".product-item product-id-'.$id.'").last()) </script>'
            .'<div class="product_grid_info_subtitle">'.$size.'</div><div class="product_grid_price">$'.$price.'</div></div>';
    }

    private static function wellPage(string ...$items): string
    {
        return '<html><head><title>Shop BioSteel at Well.ca</title></head><body>'.implode('', $items).'</body></html>';
    }

    private static function costcoPage(string $name, string $item, ?float $price, string $brand = 'BioSteel'): string
    {
        $product = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $name, 'sku' => $item, 'brand' => ['@type' => 'Brand', 'name' => $brand],
            'url' => 'https://www.costco.ca/p/-/made-up/'.$item] + ($price === null ? [] : ['offers' => ['@type' => 'Offer', 'priceCurrency' => 'CAD', 'price' => $price]]);

        return '<html><head><script type="application/ld+json">{"@type":"BreadcrumbList"}</script><script type="application/ld+json">'.json_encode($product).'</script></head><body></body></html>';
    }

    private static function sitemap(string $tag, string ...$urls): string
    {
        return '<?xml version="1.0"?><x>'.implode('', array_map(fn ($u) => "<{$tag}><loc>{$u}</loc></{$tag}>", $urls)).'</x>';
    }

    /** @var array<string, array{0: string, 1: int}> URL (ending) => body and status; a later call replaces a page */
    private array $site = [];

    /**
     * The two sites as they answer today. Http::fake keeps its first answer
     * for a URL, so the pages live here and one fake reads them.
     *
     * @param  array<string, array{0: string, 1: int}>  $changed
     */
    private function fakeSites(array $changed = []): void
    {
        $first = $this->site === [];
        $this->site = $changed + $this->site + [
            'well.ca/robots.txt' => ["User-agent: *\nDisallow: /searchresult.html\n", 200],
            'well.ca/brand/biosteel.html' => [self::wellPage(
                self::wellItem(101, 'BioSteel Made-up Mix Lemon', '25.9800'),
                self::wellItem(102, 'BioSteel Made-up Drink', '3.4900', 'BioSteel', '500 mL'),
                self::wellItem(900, 'Made-up Gift Box', '40.0000', 'Well.ca'),
            ), 200],
            'www.costco.ca/robots.txt' => ["User-agent: *\nDisallow: /*UserAccountView*\n", 200],
            'www.costco.ca/sitemap_lw_index.xml' => [self::sitemap('sitemap', 'https://www.costco.ca/sitemap_lw_c_000.xml', 'https://www.costco.ca/sitemap_lw_i_001.xml'), 200],
            'www.costco.ca/sitemap_lw_i_001.xml' => [self::sitemap('url',
                'https://www.costco.ca/BioSteel-Made-up-Mix%2C-30-count.product.1.html',
                'https://www.costco.ca/Biosteel-Gone.product.2.html',
                'https://www.costco.ca/Other-Brand-Vitamins.product.3.html',
            ), 200],
            'www.costco.ca/BioSteel-Made-up-Mix%2C-30-count.product.1.html' => [self::costcoPage('BioSteel Made-up Mix, 30-count', '7000001', 24.99), 200],
            'www.costco.ca/Biosteel-Gone.product.2.html' => ['Not found', 404],
        ];

        if ($first) {
            Http::fake(function (Request $request) {
                foreach ($this->site as $url => [$body, $status]) {
                    if (str_ends_with($request->url(), $url)) {
                        return Http::response($body, $status);
                    }
                }

                return Http::response('Not a page these tests know', 500);
            });
        }
    }

    public function test_both_sites_are_read_and_new_listings_wait_to_be_matched(): void
    {
        $this->fakeSites();

        $this->artisan('pricing:retail-prices')
            ->expectsOutputToContain('Well.ca: 2 listing(s), 2 new price(s)')
            ->expectsOutputToContain('Costco.ca: 1 listing(s), 1 new price(s)')
            ->assertSuccessful();

        $well = DB::table('retailer_listings')->where('provider', 'wellca')->orderBy('retailer_product_id')->get();
        $this->assertSame([['Well.ca', '101', 'BioSteel Made-up Mix Lemon – 7 Count', 'https://well.ca/products/made-up_101.html'], ['Well.ca', '102', 'BioSteel Made-up Drink – 500 mL', 'https://well.ca/products/made-up_102.html']],
            $well->map(fn ($l) => [$l->retailer, $l->retailer_product_id, $l->title, $l->url])->all());
        $obs = DB::table('retailer_price_observations')->where('retailer_listing_id', $well[0]->id)->sole();
        $this->assertSame([25.98, null, 'wellca', 'page'], [(float) $obs->regular_price, $obs->promo_price, $obs->provider, $obs->evidence_type]);

        $costco = DB::table('retailer_listings')->where('provider', 'costco_ca')->sole();
        $this->assertSame(['Costco', 'online', '7000001', 'BioSteel Made-up Mix, 30-count'], [$costco->retailer, $costco->channel, $costco->retailer_product_id, $costco->title]);

        // The other brand's page was never asked for, and every request said what it was.
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'Other-Brand'));
        Http::assertSent(fn (Request $r) => $r->hasHeader('User-Agent', 'Mozilla/5.0 (compatible; MadeUpBot/1.0)'));
        Sleep::assertSleptTimes(6);   // 7 requests, a pause before each but the first

        $user = User::factory()->create()->assignRole('user');
        $user->givePermissionTo('tool.pricing-intelligence');
        $this->actingAs($user)->get(route('tools.pricing-intelligence.retailers.index', ['tab' => 'matches']))
            ->assertOk()->assertSee('not matched yet (3)')->assertSee('BioSteel Made-up Drink – 500 mL');
    }

    public function test_the_next_day_a_new_product_is_flagged_and_a_gone_one_retired(): void
    {
        $this->fakeSites();
        $this->artisan('pricing:retail-prices', ['--only' => 'wellca'])->assertSuccessful();

        $this->travel(1)->days();
        $this->fakeSites(['well.ca/brand/biosteel.html' => [self::wellPage(
            self::wellItem(101, 'BioSteel Made-up Mix Lemon', '19.9900'),
            self::wellItem(103, 'BioSteel Made-up New Flavour', '25.9800'),
        ), 200]]);

        $this->artisan('pricing:retail-prices', ['--only' => 'wellca'])
            ->expectsOutputToContain('Well.ca: 2 listing(s), 2 new price(s), 0 unchanged. 1 new listing(s) to match.')
            ->assertSuccessful();

        $this->assertSame(['101' => 1, '102' => 0, '103' => 1], DB::table('retailer_listings')->where('provider', 'wellca')->orderBy('retailer_product_id')->pluck('active', 'retailer_product_id')->map(fn ($a) => (int) $a)->all());
        $this->assertSame(2, DB::table('retailer_price_observations')->where('retailer_listing_id', DB::table('retailer_listings')->where('retailer_product_id', '101')->value('id'))->count());
        $this->assertSame(0, DB::table('retailer_listings')->where('provider', 'costco_ca')->count());
    }

    public function test_a_site_that_refuses_the_crawler_is_reported_and_left_alone(): void
    {
        $this->fakeSites();
        $this->artisan('pricing:retail-prices')->assertSuccessful();

        $this->fakeSites(['well.ca/brand/biosteel.html' => ['<html><script src="https://ct.captcha-delivery.com/c.js"></script></html>', 403]]);

        $this->artisan('pricing:retail-prices')
            ->expectsOutputToContain('Well.ca: blocked.')
            ->expectsOutputToContain('Costco.ca: 1 listing(s), 0 new price(s), 1 unchanged.')
            ->assertExitCode(1);

        // Nothing retired, and the refused page was asked for once.
        $this->assertSame(2, DB::table('retailer_listings')->where(['provider' => 'wellca', 'active' => true])->count());
        Http::assertSentCount(7 + 7);   // the first run, then robots and the page for Well.ca and five for Costco.ca
    }

    public function test_a_page_robots_txt_disallows_is_not_fetched(): void
    {
        $this->fakeSites(['well.ca/robots.txt' => ["User-agent: *\nDisallow: /brand/\n", 200]]);

        $this->artisan('pricing:retail-prices', ['--only' => 'wellca'])
            ->expectsOutputToContain('robots.txt disallows')
            ->assertExitCode(1);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/brand/'));
    }

    public function test_a_changed_layout_fails_loudly_instead_of_retiring_everything(): void
    {
        $this->fakeSites();
        $this->artisan('pricing:retail-prices', ['--only' => 'wellca'])->assertSuccessful();

        $this->fakeSites(['well.ca/brand/biosteel.html' => ['<html><body><div class="new-design">'.str_repeat('BioSteel ', 5000).'</div></body></html>', 200]]);

        $this->artisan('pricing:retail-prices', ['--only' => 'wellca'])
            ->expectsOutputToContain('layout may have changed')
            ->assertExitCode(1);

        $this->assertSame(2, DB::table('retailer_listings')->where(['provider' => 'wellca', 'active' => true])->count());
    }

    public function test_a_run_stops_at_the_page_ceiling(): void
    {
        config(['pricing.crawl.max_pages' => 3]);
        $this->fakeSites();

        $this->artisan('pricing:retail-prices')
            ->expectsOutputToContain('Well.ca: 2 listing(s)')
            ->expectsOutputToContain('Costco.ca: Stopped at the ceiling of 3 pages')
            ->assertExitCode(1);

        Http::assertSentCount(3);
    }

    public function test_a_costco_ca_listing_is_suggested_for_the_product_its_item_number_already_matches(): void
    {
        $product = Product::create(['asin' => 'B0MADEUP01', 'sku' => 'MADE-UP-1', 'title' => 'Made-up Mix', 'type' => 'DRINK_FLAVORED', 'active' => true]);
        $byHand = DB::table('retailer_listings')->insertGetId(['retailer' => 'Costco', 'channel' => 'warehouse', 'provider' => 'costco', 'retailer_product_id' => '7000001', 'title' => 'Made-up Mix', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('retailer_product_matches')->insert(['product_id' => $product->id, 'retailer_listing_id' => $byHand, 'equivalence_type' => 'equivalent_pack', 'match_status' => 'verified', 'created_at' => now(), 'updated_at' => now()]);
        $this->fakeSites();

        $this->artisan('pricing:retail-prices', ['--only' => 'costco_ca'])->expectsOutputToContain('Suggested 1 new match')->assertSuccessful();

        $match = DB::table('retailer_product_matches')->where('retailer_listing_id', DB::table('retailer_listings')->where('provider', 'costco_ca')->value('id'))->sole();
        $this->assertSame([$product->id, 'probable', 'costco', 'equivalent_pack'], [(int) $match->product_id, $match->match_status, $match->suggested_by, $match->equivalence_type]);
    }

    public function test_an_unknown_source_key_is_refused(): void
    {
        Http::fake();

        $this->artisan('pricing:retail-prices', ['--only' => 'nowhere'])->expectsOutputToContain('No retailer price source')->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_robots_rules_follow_the_longest_match(): void
    {
        $robots = RobotsTxt::parse("User-agent: otherbot\nDisallow: /\n\nUser-agent: *\nDisallow: /en/ip/*\nAllow: /en/ip/*/*\nDisallow: /search?*\nDisallow: /*.pdf$\n# Disallow: /brand/\n");

        $this->assertTrue($robots->allows('https://shop.example/brand/made-up.html'));
        $this->assertFalse($robots->allows('https://shop.example/en/ip/123'));
        $this->assertTrue($robots->allows('https://shop.example/en/ip/made-up/123'));
        $this->assertFalse($robots->allows('https://shop.example/search?q=made-up'));
        $this->assertFalse($robots->allows('https://shop.example/files/a.pdf'));
        $this->assertTrue($robots->allows('https://shop.example/files/a.pdf.html'));
    }

    public function test_product_data_is_read_from_a_graph_a_list_or_one_object(): void
    {
        $page = fn (array $data) => '<script type="application/ld+json">'.json_encode($data).'</script>';

        $graph = JsonLdProduct::fromHtml($page(['@graph' => [['@type' => 'WebPage'], ['@type' => 'Product', 'name' => 'Made-up &amp; Co Mix', 'gtin13' => '0012345678905', 'brand' => 'Made-up', 'offers' => [['price' => '12.50']]]]]));
        $this->assertSame(['Made-up & Co Mix', '0012345678905', 'Made-up', 12.5], [$graph['name'], $graph['gtin'], $graph['brand'], $graph['price']]);

        $this->assertNull(JsonLdProduct::fromHtml($page(['@type' => 'BreadcrumbList'])));
        $this->assertNull(JsonLdProduct::fromHtml('<script type="application/ld+json">{not json</script>'));
        $this->assertNull(JsonLdProduct::fromHtml($page(['@type' => 'Product', 'name' => 'No price']))['price']);
    }
}
