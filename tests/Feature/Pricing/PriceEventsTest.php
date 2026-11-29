<?php

namespace Tests\Feature\Pricing;

use App\Models\Product;
use App\Models\ScanRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PriceChecks;
use Tests\TestCase;

/**
 * pricing:events and the events and timeline pages (Phase 2 plan, step 4).
 * Every value is made up.
 */
class PriceEventsTest extends TestCase
{
    use PriceChecks, RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->product = Product::create(['asin' => 'B0MADEUP01', 'sku' => 'MADE-UP-1', 'title' => 'Made-up Hydration Mix', 'type' => 'DRINK_FLAVORED', 'list_price' => 25, 'cost' => 10, 'active' => true]);
    }

    /** One daily scan, every province at the same price unless given. */
    private function day(string $date, float $price, array $provinces = ['ON' => null, 'BC' => null, 'AB' => null, 'QC' => null], string $seller = 'Amazon.ca'): void
    {
        $run = ScanRun::create(['run_date' => $date, 'status' => 'complete', 'source' => 'old_app']);
        foreach ($provinces as $code => $override) {
            $this->priceCheck(['scan_run_id' => $run->id, 'product_id' => $this->product->id, 'province_code' => $code, 'checked_at' => "{$date} 08:00:00",
                'price' => $override ?? $price, 'seller' => $seller, 'status' => 'ok']);
        }
    }

    private function viewer(): User
    {
        $user = User::factory()->create()->assignRole('user');
        $user->givePermissionTo('tool.pricing-intelligence');

        return $user;
    }

    public function test_a_drop_in_every_province_is_an_event_there_and_for_all_provinces(): void
    {
        foreach (['2026-09-01', '2026-09-02', '2026-09-03'] as $date) {
            $this->day($date, 20);
        }
        $this->day('2026-09-04', 15);

        $this->artisan('pricing:events')->expectsOutputToContain('Opened 5')->assertSuccessful();

        $this->assertEqualsCanonicalizing(['ALL', 'ON', 'BC', 'AB', 'QC'], DB::table('price_events')->pluck('province_scope')->all());
        $all = DB::table('price_events')->where('province_scope', 'ALL')->sole();
        $this->assertSame(['open', 15.0, 25.0], [$all->status, (float) $all->new_price, (float) $all->depth_pct]);
    }

    public function test_a_drop_in_one_province_is_not_an_all_provinces_event(): void
    {
        foreach (['2026-09-01', '2026-09-02', '2026-09-03'] as $date) {
            $this->day($date, 20);
        }
        $this->day('2026-09-04', 20, ['ON' => 15.0, 'BC' => null, 'AB' => null, 'QC' => null]);

        $this->artisan('pricing:events')->assertSuccessful();

        $this->assertSame(['ON'], DB::table('price_events')->pluck('province_scope')->all());
    }

    public function test_other_sellers_and_failed_checks_never_read_as_a_drop(): void
    {
        foreach (['2026-09-01', '2026-09-02', '2026-09-03'] as $date) {
            $this->day($date, 20);
        }
        $this->day('2026-09-04', 9.99, seller: 'Made-up Seller');
        $run = ScanRun::create(['run_date' => '2026-09-05', 'status' => 'complete', 'source' => 'old_app']);
        $this->priceCheck(['scan_run_id' => $run->id, 'product_id' => $this->product->id, 'province_code' => 'ON', 'checked_at' => '2026-09-05 08:00:00', 'seller' => 'Fetch failed', 'status' => 'nooffer']);

        $this->artisan('pricing:events')->assertSuccessful();

        $this->assertSame(0, DB::table('price_events')->count());
    }

    public function test_an_event_keeps_its_id_as_it_deepens_and_closes_and_only_products_with_new_prices_are_replayed(): void
    {
        foreach (['2026-09-01', '2026-09-02', '2026-09-03'] as $date) {
            $this->day($date, 20);
        }
        $this->day('2026-09-04', 18);
        $this->artisan('pricing:events')->assertSuccessful();
        $id = DB::table('price_events')->where('province_scope', 'ALL')->value('id');

        $this->artisan('pricing:events')->expectsOutputToContain('Replayed 0 product(s)')->assertSuccessful();

        $this->day('2026-09-05', 15);
        $this->artisan('pricing:events')->expectsOutputToContain('deepened 5')->assertSuccessful();
        $this->day('2026-09-06', 20);
        $this->artisan('pricing:events')->expectsOutputToContain('closed 5')->assertSuccessful();

        $event = DB::table('price_events')->where('province_scope', 'ALL')->sole();
        $this->assertSame([$id, 'closed', 15.0], [$event->id, $event->status, (float) $event->new_price]);

        $this->artisan('pricing:events', ['--all' => true])->expectsOutputToContain('Opened 0')->assertSuccessful();
        $this->assertSame($id, DB::table('price_events')->where('province_scope', 'ALL')->value('id'), 'a full replay keeps the same rows');
    }

    public function test_the_events_page_lists_all_provinces_events_and_filters(): void
    {
        foreach (['2026-09-01', '2026-09-02', '2026-09-03'] as $date) {
            $this->day($date, 20);
        }
        $this->day('2026-09-04', 19.40);
        $this->artisan('pricing:events')->assertSuccessful();

        $this->actingAs($this->viewer())->get(route('tools.pricing-intelligence.events.index'))
            ->assertOk()->assertSee('Made-up Hydration Mix')->assertSee('−3.0%', false)->assertSee('data-tour="pe-tour-btn-steps"', false);

        $this->actingAs($this->viewer())->get(route('tools.pricing-intelligence.events.index', ['alerts' => 1]))
            ->assertOk()->assertDontSee('Made-up Hydration Mix')->assertSee('No price events');
    }

    public function test_the_timeline_shows_the_prices_and_the_events(): void
    {
        foreach (['2026-09-01', '2026-09-02', '2026-09-03'] as $date) {
            $this->day($date, 20);
        }
        $this->day('2026-09-04', 15);
        $this->artisan('pricing:events')->assertSuccessful();

        $this->actingAs($this->viewer())->get(route('tools.pricing-intelligence.timeline', ['product' => $this->product->id, 'range' => 'all']))
            ->assertOk()->assertSee('Made-up Hydration Mix')->assertSee('id="pt-chart"', false)->assertSee('All provinces')->assertSee('−25.0%', false)->assertDontSee('<td>ON</td>', false);
    }

    public function test_the_pages_need_the_tool_permission(): void
    {
        $user = User::factory()->create()->assignRole('user');

        $this->actingAs($user)->get(route('tools.pricing-intelligence.events.index'))->assertForbidden();
        $this->actingAs($user)->get(route('tools.pricing-intelligence.timeline', ['product' => $this->product->id]))->assertForbidden();
    }
}
