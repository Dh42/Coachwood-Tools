<?php

namespace Tests\Feature\Tools;

use App\Models\GeoProvinceLookup;
use App\Models\Product;
use App\Models\ScanRun;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\Support\PriceChecks;
use Tests\TestCase;

class GeoSalesTest extends TestCase
{
    use PriceChecks, RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'geo-sales')->firstOrFail();
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.geo-sales.index'))->assertForbidden();
    }

    public function test_shows_empty_state_message_with_no_data(): void
    {
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.geo-sales.index'));

        $response->assertOk()->assertSee('No geo sales data yet');
    }

    public function test_regional_tab_renders_with_real_data(): void
    {
        GeoProvinceLookup::create(['province_name_raw' => 'ONTARIO', 'province_code' => 'ON', 'population' => 15000000]);
        DB::table('geo_sales_current')->insert([
            'dedup_key' => str_repeat('a', 64), 'grain' => 'country_province', 'query_hash' => str_repeat('b', 64),
            'asin' => 'B1', 'ship_to_province_raw' => 'ONTARIO', 'ship_to_province_code' => 'ON',
            'period_start' => now()->subWeeks(2)->toDateString(), 'period_end' => now()->subWeeks(2)->toDateString(),
            'units' => 500, 'revenue_amount' => 199.99, 'pulled_at' => now(),
        ]);
        DB::table('geo_sales_snapshots')->insert([
            'grain' => 'country_province', 'query_hash' => str_repeat('b', 64), 'asin' => 'B1',
            'period_start' => now()->subWeeks(2)->toDateString(), 'period_end' => now()->subWeeks(2)->toDateString(),
            'units' => 500, 'pulled_at' => now(),
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.geo-sales.index', ['tab' => 'regional']));

        $response->assertOk()->assertSee('Ontario');
    }

    /** Regression: getAllProvincesAvailability() must join price_checks on scan_run_id — this app's actual column name, not legacy's run_id. Only exercised when a real ScanRun exists. */
    public function test_regional_tab_renders_availability_from_the_latest_scan_run(): void
    {
        GeoProvinceLookup::create(['province_name_raw' => 'ONTARIO', 'province_code' => 'ON', 'population' => 15000000]);
        DB::table('geo_sales_snapshots')->insert([
            'grain' => 'country_province', 'query_hash' => str_repeat('b', 64), 'asin' => 'B1',
            'period_start' => now()->subWeeks(2)->toDateString(), 'period_end' => now()->subWeeks(2)->toDateString(),
            'units' => 500, 'pulled_at' => now(),
        ]);
        DB::table('geo_sales_current')->insert([
            'dedup_key' => str_repeat('d', 64), 'grain' => 'country_province', 'query_hash' => str_repeat('b', 64),
            'asin' => 'B1', 'ship_to_province_raw' => 'ONTARIO', 'ship_to_province_code' => 'ON',
            'period_start' => now()->subWeeks(2)->toDateString(), 'period_end' => now()->subWeeks(2)->toDateString(),
            'units' => 500, 'revenue_amount' => 199.99, 'pulled_at' => now(),
        ]);
        $product = Product::factory()->create(['asin' => 'B1']);
        $scanRun = ScanRun::create(['run_date' => now()->toDateString(), 'status' => 'complete', 'total_items' => 1, 'done_items' => 1]);
        $this->priceCheck([
            'scan_run_id' => $scanRun->id, 'product_id' => $product->id, 'province_code' => 'ON',
            'checked_at' => now(), 'status' => 'ok', 'delivery_days' => 2,
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.geo-sales.index', ['tab' => 'regional']));

        $response->assertOk()->assertSee('100%');
    }

    public function test_sku_tab_renders_and_respects_the_volume_floor(): void
    {
        GeoProvinceLookup::create(['province_name_raw' => 'ONTARIO', 'province_code' => 'ON', 'population' => 15000000]);
        Product::factory()->create(['asin' => 'B-BELOW-FLOOR', 'sku' => 'SKU-LOW']);
        Product::factory()->create(['asin' => 'B-ABOVE-FLOOR', 'sku' => 'SKU-HIGH']);

        DB::table('geo_sales_snapshots')->insert(['grain' => 'country_province', 'query_hash' => str_repeat('a', 64), 'asin' => 'B-BELOW-FLOOR', 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'units' => 1, 'pulled_at' => now()]);
        DB::table('geo_sales_current')->insert([
            ['dedup_key' => str_repeat('a', 64), 'grain' => 'country_province', 'query_hash' => str_repeat('a', 64), 'asin' => 'B-BELOW-FLOOR', 'ship_to_province_code' => 'ON', 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'units' => 5, 'pulled_at' => now()],
            ['dedup_key' => str_repeat('b', 64), 'grain' => 'country_province', 'query_hash' => str_repeat('b', 64), 'asin' => 'B-ABOVE-FLOOR', 'ship_to_province_code' => 'ON', 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'units' => 200, 'pulled_at' => now()],
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.geo-sales.index', ['tab' => 'sku', 'province' => 'ON']));

        $response->assertOk();
        $response->assertViewHas('skuRows', function ($rows) {
            $asins = collect($rows)->pluck('asin');

            return $asins->contains('B-ABOVE-FLOOR') && ! $asins->contains('B-BELOW-FLOOR');
        });
    }

    public function test_city_tab_ranks_cities_by_share_of_province_and_respects_the_volume_floor(): void
    {
        GeoProvinceLookup::create(['province_name_raw' => 'ONTARIO', 'province_code' => 'ON', 'population' => 15000000]);

        DB::table('geo_sales_current')->insert([
            ['dedup_key' => str_repeat('a', 64), 'grain' => 'province_city', 'query_hash' => str_repeat('a', 64), 'asin' => 'B1', 'ship_to_province_code' => 'ON', 'ship_to_city_normalized' => 'Toronto', 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'units' => 300, 'revenue_amount' => 999.0, 'pulled_at' => now()],
            ['dedup_key' => str_repeat('b', 64), 'grain' => 'province_city', 'query_hash' => str_repeat('b', 64), 'asin' => 'B1', 'ship_to_province_code' => 'ON', 'ship_to_city_normalized' => 'Ottawa', 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'units' => 100, 'revenue_amount' => 333.0, 'pulled_at' => now()],
            ['dedup_key' => str_repeat('c', 64), 'grain' => 'province_city', 'query_hash' => str_repeat('c', 64), 'asin' => 'B1', 'ship_to_province_code' => 'ON', 'ship_to_city_normalized' => 'Tinytown', 'period_start' => now()->toDateString(), 'period_end' => now()->toDateString(), 'units' => 1, 'revenue_amount' => null, 'pulled_at' => now()],
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.geo-sales.index', ['tab' => 'city', 'province' => 'ON']));

        $response->assertOk();
        $response->assertViewHas('cityRows', function ($rows) {
            $cities = collect($rows)->pluck('city');
            if (! $cities->contains('Toronto') || ! $cities->contains('Ottawa') || $cities->contains('Tinytown')) {
                return false;
            }

            $toronto = collect($rows)->firstWhere('city', 'Toronto');

            // Share is against the *true* province total (300+100+1=401, including
            // the sub-floor Tinytown row), not just the displayed rows — same
            // before-the-floor-filter denominator pattern as the SKU tab.
            return $toronto['units'] === 300 && $toronto['share_of_province'] === round(300 / 401 * 100, 1);
        });
    }

    /** Inserts made-up country_province rows for Ontario, one per [weeks ago, revenue, currency]. */
    private function ontarioWeeks(array $weeks, string $grain = 'country_province'): void
    {
        GeoProvinceLookup::create(['province_name_raw' => 'ONTARIO', 'province_code' => 'ON', 'population' => 15000000]);
        foreach ($weeks as $i => [$weeksAgo, $revenue, $currency]) {
            $week = now()->subWeeks($weeksAgo)->toDateString();
            DB::table('geo_sales_current')->insert([
                'dedup_key' => hash('sha256', "row-{$i}"), 'grain' => $grain, 'query_hash' => hash('sha256', "query-{$i}"),
                'asin' => 'B1', 'ship_to_province_raw' => 'ONTARIO', 'ship_to_province_code' => 'ON',
                'ship_to_city_normalized' => $grain === 'province_city' ? 'Sampleton' : null,
                'period_start' => $week, 'period_end' => $week,
                'units' => 300, 'revenue_amount' => $revenue, 'revenue_currency' => $currency, 'pulled_at' => now(),
            ]);
        }
    }

    /** Found issue 45: revenue the old app pulled in US dollars is labelled US$, not a plain "$". */
    public function test_regional_tab_labels_us_dollar_revenue(): void
    {
        $this->ontarioWeeks([[2, 1234.0, 'USD'], [3, 4321.0, 'USD']]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.geo-sales.index', ['tab' => 'regional']));

        $response->assertOk()
            ->assertSee('Revenue (US$)')
            ->assertSee('US$5,555')
            ->assertSee('Revenue is in US dollars (US$).');
    }

    public function test_regional_tab_labels_canadian_dollar_revenue_without_a_notice(): void
    {
        $this->ontarioWeeks([[2, 1234.0, 'CAD']]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.geo-sales.index', ['tab' => 'regional']));

        $response->assertOk()
            ->assertSee('Revenue (CA$)')
            ->assertSee('CA$1,234')
            ->assertDontSee('id="geo-currency-notice"', false);
    }

    /** Found issue 45: weeks in US dollars and weeks in Canadian dollars are never added together. */
    public function test_regional_tab_hides_revenue_when_currencies_are_mixed(): void
    {
        $this->ontarioWeeks([[2, 1234.0, 'CAD'], [3, 4321.0, 'USD']]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.geo-sales.index', ['tab' => 'regional']));

        $response->assertOk()
            ->assertSee('Revenue is hidden for now.')
            ->assertSee('Units are not affected.')
            ->assertSee('600')
            ->assertDontSee('5,555')
            ->assertDontSee('US$')
            ->assertDontSee('CA$');
    }

    public function test_city_tab_hides_revenue_when_currencies_are_mixed(): void
    {
        $this->ontarioWeeks([[2, 1234.0, 'CAD'], [3, 4321.0, 'USD']], 'province_city');

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.geo-sales.index', ['tab' => 'city', 'province' => 'ON']));

        $response->assertOk()
            ->assertSee('Sampleton')
            ->assertSee('Revenue is hidden for now.')
            ->assertDontSee('5,555');
    }

    public function test_city_tab_labels_us_dollar_revenue(): void
    {
        $this->ontarioWeeks([[2, 1234.0, 'USD'], [3, 4321.0, 'USD']], 'province_city');

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.geo-sales.index', ['tab' => 'city', 'province' => 'ON']));

        $response->assertOk()
            ->assertSee('Revenue (52 wk, US$)')
            ->assertSee('US$5,555');
    }

    public function test_shows_freshness_and_warns_when_the_latest_week_is_stale(): void
    {
        $this->ontarioWeeks([[4, 100.0, 'CAD']]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.geo-sales.index'));

        $response->assertOk()->assertSee('Weeks on file:')->assertSee('Stale · ')->assertSee('Latest week ends');
    }
}
