<?php

namespace Tests\Feature\Tools;

use App\Models\Product;
use App\Models\StockCin7Param;
use App\Models\StockForecast;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Stock Forecast's page, ported from the old app, plus the new design's freshness line. Every value is invented. */
class StockForecastTest extends TestCase
{
    use RefreshDatabase;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'stock-forecast')->firstOrFail();

        config(['services.cin7.api_key' => 'fake-key', 'services.cin7.branch_id' => 4]);
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    private function product(string $asin): Product
    {
        return Product::create([
            'asin' => $asin, 'sku' => $asin.'-SKU', 'title' => 'Test '.$asin, 'type' => 'DRINK_FLAVORED', 'active' => true,
        ]);
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.stock-forecast.index'))->assertForbidden();
    }

    public function test_index_shows_a_message_when_no_run_has_happened_yet(): void
    {
        $response = $this->actingAs($this->userWithAccess())->get(route('tools.stock-forecast.index'));

        $response->assertOk();
        $response->assertSee('No forecast has run yet');
    }

    public function test_index_shows_the_latest_run_sorted_by_risk_then_days_of_stock(): void
    {
        // Several rows per risk status, interleaved on insert — a small or
        // uniform fixture wouldn't reliably catch a multi-key sort that's
        // silently broken (confirmed by hand: a naive but wrong
        // implementation passed against a 4-row version of this fixture
        // purely by luck of uasort()'s internal comparisons on that input;
        // this larger, deliberately-interleaved set does fail against it).
        $rows = [
            ['asin' => 'B1OK-A', 'risk' => 'ok', 'days' => 80.0],
            ['asin' => 'B1RISK-A', 'risk' => 'at_risk', 'days' => 5.0],
            ['asin' => 'B1OK-B', 'risk' => 'ok', 'days' => 10.0],
            ['asin' => 'B1RISK-B', 'risk' => 'at_risk', 'days' => 1.0],
            ['asin' => 'B1OK-C', 'risk' => 'ok', 'days' => 40.0],
            ['asin' => 'B1RISK-C', 'risk' => 'at_risk', 'days' => 3.0],
            ['asin' => 'B1OK-D', 'risk' => 'ok', 'days' => 20.0],
            ['asin' => 'B1RISK-D', 'risk' => 'at_risk', 'days' => 8.0],
        ];
        foreach ($rows as $r) {
            $p = $this->product($r['asin']);
            StockForecast::create([
                'product_id' => $p->id, 'run_date' => today()->toDateString(), 'asin' => $r['asin'], 'sku' => $r['asin'].'-SKU',
                'avg_daily_sales' => 5, 'current_inventory_units' => 50, 'simple_days_of_stock' => $r['days'],
                'risk_status' => $r['risk'], 'created_at' => now(),
            ]);
        }

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.stock-forecast.index'));

        $response->assertOk();
        // Every at_risk row (sorted by days ascending within the group) comes before every ok row.
        $response->assertSeeInOrder(['B1RISK-B', 'B1RISK-C', 'B1RISK-A', 'B1RISK-D', 'B1OK-B', 'B1OK-D', 'B1OK-C', 'B1OK-A']);
        $response->assertViewHas('counts', ['at_risk' => 4, 'ok' => 4, 'no_sales_data' => 0, 'no_inventory_data' => 0]);
    }

    public function test_only_the_latest_run_date_is_shown(): void
    {
        $p = $this->product('B1TEST');
        StockForecast::create([
            'product_id' => $p->id, 'run_date' => today()->subDay()->toDateString(), 'asin' => 'B1TEST', 'sku' => 'B1TEST-SKU',
            'avg_daily_sales' => 1, 'current_inventory_units' => 1, 'risk_status' => 'ok', 'created_at' => now(),
        ]);
        StockForecast::create([
            'product_id' => $p->id, 'run_date' => today()->toDateString(), 'asin' => 'B1TEST', 'sku' => 'B1TEST-SKU',
            'avg_daily_sales' => 2, 'current_inventory_units' => 2, 'risk_status' => 'ok', 'created_at' => now(),
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.stock-forecast.index'));

        $response->assertViewHas('rows', fn ($rows) => $rows->count() === 1 && (float) $rows->first()->avg_daily_sales === 2.0);
    }

    public function test_query_inventory_batch_returns_live_cin7_results_without_persisting_anything(): void
    {
        $p = $this->product('B1CIN7');
        StockForecast::create([
            'product_id' => $p->id, 'run_date' => today()->toDateString(), 'asin' => 'B1CIN7', 'sku' => 'B1CIN7-SKU',
            'avg_daily_sales' => 1, 'current_inventory_units' => 1, 'risk_status' => 'ok', 'created_at' => now(),
        ]);

        Http::fake(['api.cin7.com/api/v1/SerialNumbers*' => Http::response([
            ['serialnumber' => 'A-NF-01-OCT-27', 'available' => 15],
        ])]);

        $response = $this->actingAs($this->userWithAccess())->postJson(route('tools.stock-forecast.query-inventory-batch'), [
            'offset' => 0, 'batch' => 10,
        ]);

        $response->assertOk()->assertJson(['processed' => 1, 'checked' => 1, 'failed' => 0, 'done' => true]);
        $this->assertSame(15, $response->json('results.0.eligible_stock'));
        $this->assertDatabaseCount('stock_forecast', 1); // unchanged — nothing new persisted by the live query
    }

    public function test_query_inventory_batch_paginates_and_reports_done_only_on_the_last_page(): void
    {
        $this->product('B1A');
        $this->product('B1B');
        foreach (['B1A', 'B1B'] as $asin) {
            StockForecast::create([
                'product_id' => Product::where('asin', $asin)->value('id'), 'run_date' => today()->toDateString(), 'asin' => $asin, 'sku' => $asin.'-SKU',
                'avg_daily_sales' => 1, 'current_inventory_units' => 1, 'risk_status' => 'ok', 'created_at' => now(),
            ]);
        }

        Http::fake(['api.cin7.com/api/v1/SerialNumbers*' => Http::response([])]);
        Http::fake(['api.cin7.com/api/v1/Products*' => Http::response([])]);

        $user = $this->userWithAccess();
        $first = $this->actingAs($user)->postJson(route('tools.stock-forecast.query-inventory-batch'), ['offset' => 0, 'batch' => 1]);
        $first->assertOk()->assertJson(['processed' => 1, 'done' => false, 'nextOffset' => 1]);

        $second = $this->actingAs($user)->postJson(route('tools.stock-forecast.query-inventory-batch'), ['offset' => 1, 'batch' => 1]);
        $second->assertOk()->assertJson(['processed' => 1, 'done' => true, 'nextOffset' => 2]);
    }

    public function test_update_cin7_params_creates_a_new_versioned_row_requiring_a_reason(): void
    {
        $user = $this->userWithAccess();

        $missingReason = $this->actingAs($user)->post(route('tools.stock-forecast.cin7-params.update'), ['min_days_to_expiry' => 90]);
        $missingReason->assertSessionHasErrors('reason');

        $ok = $this->actingAs($user)->post(route('tools.stock-forecast.cin7-params.update'), [
            'min_days_to_expiry' => 90, 'reason' => 'Testing a shorter threshold',
        ]);
        $ok->assertRedirect(route('tools.stock-forecast.index'));

        $param = StockCin7Param::current();
        $this->assertSame(90, $param->min_days_to_expiry);
        $this->assertSame($user->id, $param->changed_by);
    }

    public function test_the_page_says_when_the_run_was_written_and_which_days_of_sales_it_averaged(): void
    {
        $this->travelTo('2026-08-25 12:00:00');
        $p = $this->product('B1FRESH');
        StockForecast::create([
            'product_id' => $p->id, 'run_date' => '2026-08-25', 'asin' => 'B1FRESH', 'sku' => 'B1FRESH-SKU',
            'avg_daily_sales' => 4, 'current_inventory_units' => 10, 'simple_days_of_stock' => 2.5, 'projected_stockout_date' => '2026-08-28',
            'risk_status' => 'at_risk', 'created_at' => now()->subHours(1),
        ]);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.stock-forecast.index'));

        $response->assertOk();
        $response->assertSee('Jul 24, 2026 – Aug 22, 2026');
        $response->assertSee('Updated 1 hour ago');
        $response->assertDontSee('Stale');
        $response->assertSee('id="stock-forecast-config"', false);
        $response->assertSee('id="query-inventory-btn"', false);
        $response->assertSee(route('tools.stock-forecast.cin7-params.update'), false);
        $response->assertSee('data-risk="at_risk"', false);
        $response->assertSee('2026-08-28');
    }

    public function test_a_run_older_than_30_hours_is_marked_stale(): void
    {
        $this->travelTo('2026-08-25 12:00:00');
        $p = $this->product('B1OLD');
        StockForecast::create([
            'product_id' => $p->id, 'run_date' => '2026-08-23', 'asin' => 'B1OLD', 'sku' => 'B1OLD-SKU',
            'avg_daily_sales' => 1, 'current_inventory_units' => 1, 'risk_status' => 'ok', 'created_at' => now()->subDays(2),
        ]);

        $this->actingAs($this->userWithAccess())->get(route('tools.stock-forecast.index'))->assertOk()->assertSee('Stale');
    }

    public function test_the_threshold_form_shows_the_current_threshold(): void
    {
        $p = $this->product('B1TEST');
        StockForecast::create([
            'product_id' => $p->id, 'run_date' => today()->toDateString(), 'asin' => 'B1TEST', 'sku' => 'B1TEST-SKU',
            'avg_daily_sales' => 1, 'current_inventory_units' => 1, 'risk_status' => 'ok', 'created_at' => now(),
        ]);
        StockCin7Param::create(['min_days_to_expiry' => 95, 'effective_from' => now(), 'reason' => 'Invented']);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.stock-forecast.index'));

        $response->assertSee('name="min_days_to_expiry" type="number"', false);
        $response->assertSee('value="95"', false);
        $response->assertSee('"threshold":95', false);
    }
}
