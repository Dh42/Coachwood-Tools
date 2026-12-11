<?php

namespace Tests\Feature\Pricing;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Retailer prices and matching (Phase 2 step 6; spec 10.4, 10.5): the
 * BioSteel Shopify pull, the Costco table, manual entries and CSVs, the match
 * review, and the Retailers page. Every value is made up.
 */
class RetailerPricesTest extends TestCase
{
    use RefreshDatabase;

    private const SHOPIFY = 'made-up-store.myshopify.com/*';

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        config(['combined_shipping.brands.BS.store' => 'made-up-store.myshopify.com', 'combined_shipping.brands.BS.access_token' => 'made-up-token']);
        // The retailer-site crawlers have their own tests (RetailerCrawlTest).
        config(['pricing.crawl.retailers' => []]);
        // Canadian Protein's store is not set up unless a test says so.
        config(['combined_shipping.brands.CP.store' => null, 'combined_shipping.brands.CP.access_token' => null]);
        $this->product = Product::create(['asin' => 'B0MADEUP01', 'sku' => 'MADE-UP-1', 'title' => 'Made-up Hydration Mix', 'type' => 'DRINK_FLAVORED', 'list_price' => 25, 'cost' => 10, 'active' => true]);
    }

    /** @param  list<array<string, mixed>>  $variants */
    private static function page(array $variants, ?string $next = null): array
    {
        return ['data' => ['products' => [
            'pageInfo' => ['hasNextPage' => $next !== null, 'endCursor' => $next],
            'nodes' => [['id' => 'gid://shopify/Product/1', 'title' => 'Made-up Hydration Mix', 'onlineStoreUrl' => 'https://shop.example.com/products/made-up',
                'variants' => ['nodes' => $variants]]],
        ]]];
    }

    private static function variant(int $id, string $price, ?string $compareAt = null, ?string $sku = null, ?string $barcode = null, string $title = 'Lemon'): array
    {
        return ['id' => "gid://shopify/ProductVariant/{$id}", 'title' => $title, 'sku' => $sku, 'barcode' => $barcode, 'price' => $price, 'compareAtPrice' => $compareAt];
    }

    private function user(bool $admin = false): User
    {
        $user = User::factory()->create()->assignRole($admin ? 'admin' : 'user');
        $user->givePermissionTo('tool.pricing-intelligence');

        return $user;
    }

    private function setUpCanadianProtein(): void
    {
        config(['combined_shipping.brands.CP.store' => 'made-up-cp.myshopify.com', 'combined_shipping.brands.CP.access_token' => 'made-up-cp-token']);
    }

    public function test_a_store_that_is_not_set_up_is_skipped_not_failed(): void
    {
        Http::fake([self::SHOPIFY => Http::response(self::page([self::variant(11, '24.99')]))]);

        $this->artisan('pricing:retail-prices')
            ->expectsOutputToContain('Canadian Protein Shopify: skipped')
            ->assertSuccessful();

        $this->assertSame(['shopify_bs'], DB::table('retailer_listings')->pluck('provider')->all());
    }

    public function test_both_stores_are_read_and_kept_apart(): void
    {
        $this->setUpCanadianProtein();
        $cp = [self::page([self::variant(11, '39.99', '49.99', 'made-up-1'), self::variant(12, '9.99')])];
        Http::fake([
            self::SHOPIFY => Http::response(self::page([self::variant(11, '24.99')])),
            'made-up-cp.myshopify.com/*' => function () use (&$cp) {
                return Http::response($cp[0]);
            },
        ]);

        $this->artisan('pricing:retail-prices')
            ->expectsOutputToContain('BioSteel Shopify: 1 listing(s)')
            ->expectsOutputToContain('Canadian Protein Shopify: 2 listing(s), 2 new price(s)')
            ->assertSuccessful();

        // The same variant number in both stores is two listings.
        $this->assertEqualsCanonicalizing(
            [['shopify_bs', 'BioSteel Shopify'], ['shopify_cp', 'Canadian Protein Shopify']],
            DB::table('retailer_listings')->where('retailer_product_id', '11')->get()->map(fn ($l) => [$l->provider, $l->retailer])->all(),
        );
        $cpListing = DB::table('retailer_listings')->where(['provider' => 'shopify_cp', 'retailer_product_id' => '11'])->sole();
        $obs = DB::table('retailer_price_observations')->where('retailer_listing_id', $cpListing->id)->sole();
        $this->assertSame(['shopify_cp', 49.99, 39.99], [$obs->provider, (float) $obs->regular_price, (float) $obs->promo_price]);
        $this->assertTrue(DB::table('retailer_product_matches')->where(['retailer_listing_id' => $cpListing->id, 'product_id' => $this->product->id, 'suggested_by' => 'sku'])->exists());

        // A variant leaving one store retires only that store's listing.
        $cp = [self::page([self::variant(11, '39.99', '49.99', 'made-up-1')])];
        $this->artisan('pricing:retail-prices')->assertSuccessful();

        $this->assertSame(0, (int) DB::table('retailer_listings')->where(['provider' => 'shopify_cp', 'retailer_product_id' => '12'])->value('active'));
        $this->assertSame(1, (int) DB::table('retailer_listings')->where(['provider' => 'shopify_bs', 'retailer_product_id' => '11'])->value('active'));
    }

    public function test_one_store_failing_fails_the_command_but_the_other_is_still_read(): void
    {
        $this->setUpCanadianProtein();
        Http::fake([
            self::SHOPIFY => Http::response(['errors' => [['message' => 'Made-up refusal']]]),
            'made-up-cp.myshopify.com/*' => Http::response(self::page([self::variant(21, '9.99')])),
        ]);

        $this->artisan('pricing:retail-prices')
            ->expectsOutputToContain('BioSteel Shopify: Shopify refused the product read')
            ->expectsOutputToContain('Canadian Protein Shopify: 1 listing(s)')
            ->assertExitCode(1);
    }

    public function test_the_shopify_pull_stores_price_states_marks_sales_and_suggests_matches(): void
    {
        DB::table('product_unit_specs')->insert(['asin' => 'B0MADEUP02', 'gtin' => '00012345678905', 'created_at' => now(), 'updated_at' => now()]);
        $other = Product::create(['asin' => 'B0MADEUP02', 'title' => 'Made-up Second Mix', 'type' => 'DRINK_FLAVORED', 'active' => true]);
        $replies = [
            self::page([self::variant(11, '24.99', null, 'made-up-1')], 'CURSOR1'),
            self::page([self::variant(12, '19.99', '24.99', null, '12345678905')]),
        ];
        Http::fake([self::SHOPIFY => function () use (&$replies) {
            return Http::response(count($replies) > 1 ? array_shift($replies) : $replies[0]);
        }]);

        $this->artisan('pricing:retail-prices')->expectsOutputToContain('2 listing(s), 2 new price(s)')->expectsOutputToContain('Suggested 2')->assertSuccessful();

        $sale = DB::table('retailer_listings')->where('retailer_product_id', '12')->sole();
        $this->assertSame(['BioSteel Shopify', 'Made-up Hydration Mix – Lemon', 'https://shop.example.com/products/made-up?variant=12'], [$sale->retailer, $sale->title, $sale->url]);
        $obs = DB::table('retailer_price_observations')->where('retailer_listing_id', $sale->id)->sole();
        $this->assertSame([24.99, 19.99, now()->toDateString(), 'api'], [(float) $obs->regular_price, (float) $obs->promo_price, substr((string) $obs->promo_start, 0, 10), $obs->evidence_type]);
        $this->assertEqualsCanonicalizing([[$this->product->id, 'sku'], [$other->id, 'gtin']],
            DB::table('retailer_product_matches')->where('match_status', 'probable')->get()->map(fn ($m) => [(int) $m->product_id, $m->suggested_by])->all());

        // The next day: one price unchanged, the sale over, a variant gone.
        $this->travel(1)->days();
        $replies = [self::page([self::variant(12, '24.99')])];
        $this->artisan('pricing:retail-prices')->expectsOutputToContain('1 new price(s), 0 unchanged')->expectsOutputToContain('Suggested 0')->assertSuccessful();

        $this->assertSame(2, DB::table('retailer_price_observations')->where('retailer_listing_id', $sale->id)->count());
        $this->assertSame(now()->subDay()->toDateString(), substr((string) DB::table('retailer_price_observations')->find($obs->id)->promo_end, 0, 10), 'the sale state is closed');
        $this->assertFalse((bool) DB::table('retailer_listings')->where('retailer_product_id', '11')->value('active'));

        // Unchanged a day later: no new row, only last seen moves.
        $this->travel(1)->days();
        $this->artisan('pricing:retail-prices')->expectsOutputToContain('0 new price(s), 1 unchanged')->assertSuccessful();
        $this->assertSame(now()->format('Y-m-d H:i'), substr((string) DB::table('retailer_price_observations')->where('retailer_listing_id', $sale->id)->orderByDesc('id')->value('last_seen_at'), 0, 16));
    }

    public function test_a_refused_shopify_read_fails_the_command_and_writes_nothing(): void
    {
        Http::fake([self::SHOPIFY => Http::response(['errors' => [['message' => 'Access denied for products field.', 'extensions' => ['code' => 'ACCESS_DENIED']]]], 200)]);

        $this->artisan('pricing:retail-prices')->expectsOutputToContain('Access denied for products field')->assertFailed();

        $this->assertSame(0, DB::table('retailer_listings')->count());
    }

    public function test_an_admin_keeps_the_costco_table_with_warehouse_and_online_prices_apart(): void
    {
        $this->actingAs($this->user())->post(route('tools.pricing-intelligence.retailers.costco.save'), ['item_number' => '123456', 'title' => 'Made-up Costco Pack', 'warehouse_regular' => 49.99])->assertForbidden();

        $this->actingAs($this->user(admin: true))->post(route('tools.pricing-intelligence.retailers.costco.save'), [
            'item_number' => '123456', 'title' => 'Made-up Costco Pack', 'units_per_pack' => 48, 'warehouse_regular' => 49.99, 'warehouse_promo' => 44.99,
            'promo_start' => '2026-12-01', 'promo_end' => '2026-12-14', 'costco_ca_price' => 54.99, 'url' => 'https://www.example.com/costco-made-up',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $listings = DB::table('retailer_listings')->where('provider', 'costco')->get()->keyBy('channel');
        $this->assertSame(['123456', '123456'], [$listings['warehouse']->retailer_product_id, $listings['online']->retailer_product_id]);
        $warehouse = DB::table('retailer_price_observations')->where('retailer_listing_id', $listings['warehouse']->id)->sole();
        $this->assertSame([49.99, 44.99, '2026-12-14'], [(float) $warehouse->regular_price, (float) $warehouse->promo_price, substr((string) $warehouse->promo_end, 0, 10)]);
        $this->assertSame(54.99, (float) DB::table('retailer_price_observations')->where('retailer_listing_id', $listings['online']->id)->value('regular_price'));

        $this->get(route('tools.pricing-intelligence.retailers.index', ['tab' => 'costco']))->assertOk()->assertSee('Made-up Costco Pack')->assertSee('$44.99');
    }

    public function test_the_costco_csv_is_imported_whole_or_refused_whole_with_reasons(): void
    {
        $admin = $this->user(admin: true);
        $bad = UploadedFile::fake()->createWithContent('costco.csv', "Item Number,Title,Warehouse Regular\n111,Made-up A,29.99\n222,Made-up B,free\n");
        $this->actingAs($admin)->post(route('tools.pricing-intelligence.retailers.costco.import'), ['file' => $bad])
            ->assertSessionHas('error', fn ($e) => str_contains($e, 'Nothing was imported') && str_contains($e, "Row 3: warehouse_regular isn't a price"));
        $this->assertSame(0, DB::table('retailer_listings')->count());

        $missing = UploadedFile::fake()->createWithContent('costco.csv', "item,title\n111,Made-up A\n");
        $this->actingAs($admin)->post(route('tools.pricing-intelligence.retailers.costco.import'), ['file' => $missing])
            ->assertSessionHas('error', fn ($e) => str_contains($e, 'Missing column(s): item_number, warehouse_regular') && str_contains($e, 'Columns found: item, title'));

        $good = UploadedFile::fake()->createWithContent('costco.csv', "item_number,title,warehouse_regular,costco_ca_price\n111,Made-up A,29.99,\n222,Made-up B,\$31.50,33.99\n");
        $this->actingAs($admin)->post(route('tools.pricing-intelligence.retailers.costco.import'), ['file' => $good])->assertSessionHas('status', '2 Costco items imported.');
        $this->assertSame(3, DB::table('retailer_price_observations')->where('evidence_type', 'import')->count());
    }

    public function test_a_manual_price_needs_evidence_and_a_screenshot_is_kept_private(): void
    {
        Storage::fake('local');
        $user = $this->user();
        $entry = ['retailer' => 'Made-up Pharmacy', 'channel' => 'store', 'title' => 'Made-up Hydration Mix 24', 'regular_price' => 29.99, 'promo_price' => 24.99, 'observed_on' => '2026-12-02', 'region' => 'ON'];

        $this->actingAs($user)->post(route('tools.pricing-intelligence.retailers.prices.store'), $entry)->assertSessionHasErrors('evidence_url');
        $this->assertSame(0, DB::table('retailer_price_observations')->count());

        $this->actingAs($user)->post(route('tools.pricing-intelligence.retailers.prices.store'), $entry + ['screenshot' => UploadedFile::fake()->image('shelf.png')])->assertSessionHasNoErrors();

        $obs = DB::table('retailer_price_observations')->sole();
        $this->assertSame(['2026-12-02 12:00:00', 'ON', $user->id, 'manual'], [substr((string) $obs->observed_at, 0, 19), $obs->region, (int) $obs->entered_by, $obs->evidence_type]);
        Storage::disk('local')->assertExists($obs->evidence_path);
        $this->get(route('tools.pricing-intelligence.retailers.prices.evidence', ['observation' => $obs->id]))->assertOk();

        // A second price for the same listing, with its URL as the evidence.
        $listing = (int) $obs->retailer_listing_id;
        $this->post(route('tools.pricing-intelligence.retailers.prices.store'), ['listing_id' => $listing, 'regular_price' => 28.99, 'observed_on' => '2026-12-03', 'evidence_url' => 'https://example.com/made-up'])->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('retailer_price_observations')->where('retailer_listing_id', $listing)->count());

        auth()->logout();
        $this->actingAs(User::factory()->create()->assignRole('user'))->get(route('tools.pricing-intelligence.retailers.prices.evidence', ['observation' => $obs->id]))->assertForbidden();
    }

    public function test_a_csv_of_any_retailers_prices_needs_a_url_on_every_row(): void
    {
        $user = $this->user();
        $noUrl = UploadedFile::fake()->createWithContent('prices.csv', "retailer,title,regular_price,url\nMade-up Store,Made-up Mix,19.99,\n");
        $this->actingAs($user)->post(route('tools.pricing-intelligence.retailers.prices.import'), ['file' => $noUrl])
            ->assertSessionHas('error', fn ($e) => str_contains($e, 'Row 2: url must be a web address'));

        $good = UploadedFile::fake()->createWithContent('prices.csv', "Retailer,Title,Regular Price,URL,Promo Price,Observed At,Region\nMade-up Store,Made-up Mix,19.99,https://example.com/a,17.49,2026-11-30,bc\nMade-up Store,Made-up Mix,19.99,https://example.com/a,,2026-12-01,\n");
        $this->actingAs($user)->post(route('tools.pricing-intelligence.retailers.prices.import'), ['file' => $good])->assertSessionHas('status', '2 prices imported.');

        $this->assertSame(1, DB::table('retailer_listings')->count(), 'the same URL is the same listing');
        $first = DB::table('retailer_price_observations')->orderBy('observed_at')->first();
        $this->assertSame([17.49, 'BC', 'import', 'https://example.com/a'], [(float) $first->promo_price, $first->region, $first->evidence_type, $first->evidence_url]);
    }

    public function test_a_person_verifies_rejects_or_ends_a_match_and_a_rejected_pair_is_never_suggested_again(): void
    {
        $user = $this->user();
        $listing = DB::table('retailer_listings')->insertGetId(['retailer' => 'BioSteel Shopify', 'channel' => 'online', 'provider' => 'shopify_bs', 'retailer_product_id' => '12',
            'title' => 'Made-up Hydration Mix 12', 'sku' => 'MADE-UP-1', 'units_per_pack' => 12, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_unit_specs')->insert(['asin' => 'B0MADEUP01', 'units_per_pack' => 24, 'created_at' => now(), 'updated_at' => now()]);
        Http::fake([self::SHOPIFY => Http::response(self::page([]))]);
        $this->artisan('pricing:retail-prices')->assertSuccessful();
        $match = DB::table('retailer_product_matches')->sole();

        $this->actingAs($user)->get(route('tools.pricing-intelligence.retailers.index', ['tab' => 'matches']))->assertOk()
            ->assertSee('Matches (1 to review)')->assertSee('same SKU')->assertSee('value="0.5"', false)
            ->assertSee('<option value="equivalent_pack" selected>', false)->assertSee('pack sizes differ: 0.5');

        $this->post(route('tools.pricing-intelligence.retailers.matches.verify', ['match' => $match->id]), ['equivalence_type' => 'equivalent_pack'])->assertSessionHasErrors('pack_ratio');
        $this->post(route('tools.pricing-intelligence.retailers.matches.verify', ['match' => $match->id]), ['equivalence_type' => 'equivalent_pack', 'pack_ratio' => 0.5])->assertSessionHasNoErrors();
        $row = DB::table('retailer_product_matches')->find($match->id);
        $this->assertSame(['verified', 'equivalent_pack', 0.5, $user->id, null], [$row->match_status, $row->equivalence_type, (float) $row->pack_ratio, (int) $row->verified_by, $row->valid_from]);

        $this->post(route('tools.pricing-intelligence.retailers.matches.end', ['match' => $match->id]))->assertSessionHasNoErrors();
        $this->assertSame(today()->toDateString(), substr((string) DB::table('retailer_product_matches')->find($match->id)->valid_to, 0, 10));

        $this->post(route('tools.pricing-intelligence.retailers.matches.reject', ['match' => $match->id]))->assertSessionHasNoErrors();
        $this->artisan('pricing:retail-prices')->assertSuccessful();
        $this->assertSame(['rejected'], DB::table('retailer_product_matches')->pluck('match_status')->all());
    }

    public function test_every_tab_renders_empty_and_with_data_and_needs_the_tool(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('user'))->get(route('tools.pricing-intelligence.retailers.index'))->assertForbidden();

        $user = $this->user();
        foreach (['prices', 'matches', 'costco', 'add'] as $tab) {
            $this->actingAs($user)->get(route('tools.pricing-intelligence.retailers.index', ['tab' => $tab]))->assertOk();
        }
        $this->get(route('tools.pricing-intelligence.retailers.index'))->assertSee('No retailer prices yet');

        Http::fake([self::SHOPIFY => Http::response(self::page([self::variant(12, '19.99', '24.99', 'made-up-1')]))]);
        $this->artisan('pricing:retail-prices')->assertSuccessful();
        foreach (['prices', 'matches', 'costco', 'add'] as $tab) {
            $this->get(route('tools.pricing-intelligence.retailers.index', ['tab' => $tab]))->assertOk();
        }
        $this->get(route('tools.pricing-intelligence.retailers.index'))->assertSee('Made-up Hydration Mix – Lemon')->assertSee('$19.99')->assertSee('To review');
        $this->get(route('tools.pricing-intelligence.index'))->assertSee('Retailer prices');
    }
}
