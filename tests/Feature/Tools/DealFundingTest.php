<?php

namespace Tests\Feature\Tools;

use App\Models\DealFundingAsk;
use App\Models\Product;
use App\Models\Tool;
use App\Models\User;
use App\Services\DealFunding\DealFundingService;
use App\Services\DealFunding\FundingAgreementImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\Support\PriceChecks;
use Tests\Support\WeeklyCosts;
use Tests\TestCase;

class DealFundingTest extends TestCase
{
    use PriceChecks, RefreshDatabase, WeeklyCosts;

    protected Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'user']);
        $this->tool = Tool::where('slug', 'deal-funding')->firstOrFail();
    }

    protected function userWithAccess(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        $user->givePermissionTo($this->tool->permissionName());

        return $user;
    }

    private function seedWeek(string $asin, string $start, int $units, float $revenue): void
    {
        $this->weeklyCost([
            'dedup_key' => hash('sha256', $asin.$start),
            'asin' => $asin,
            'period_start' => $start,
            'period_end' => date('Y-m-d', strtotime($start.' +6 days')),
            'shipped_units' => $units,
            'shipped_revenue' => $revenue,
            'pulled_at' => now(),
        ]);
    }

    private function row(string $asin, int $days = 90, string $ref = 'asp'): array
    {
        return collect(app(DealFundingService::class)->report($days, $ref)['rows'])->firstWhere('asin', $asin);
    }

    public function test_the_tool_registers_itself(): void
    {
        $this->assertDatabaseHas('permissions', ['name' => 'tool.deal-funding']);
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get(route('tools.deal-funding.index'))->assertForbidden();
    }

    public function test_shows_empty_state_with_no_sales_data(): void
    {
        $this->actingAs($this->userWithAccess())
            ->get(route('tools.deal-funding.index'))
            ->assertOk()
            ->assertSee('No weekly sales data yet');
    }

    public function test_asp_is_weighted_by_units_not_averaged_across_weeks(): void
    {
        Product::factory()->create(['asin' => 'B1', 'cost' => 15]);
        $this->seedWeek('B1', '2026-09-06', 1000, 20000); // $20
        $this->seedWeek('B1', '2026-09-13', 100, 4000);   // $40

        $row = $this->row('B1');

        // (20000 + 4000) / 1100, not the $30 mean of the two weekly prices.
        $this->assertEqualsWithDelta(21.818, $row['asp'], 0.001);
        $this->assertSame(1100, $row['units']);
        $this->assertEqualsWithDelta(20.0, $row['week_min'], 0.001);
        $this->assertEqualsWithDelta(40.0, $row['week_max'], 0.001);
        $this->assertEqualsWithDelta($row['asp'], $row['reference_price'], 0.001, 'ASP reference');
        $this->assertSame([40, 20], array_column($row['price_bands'], 'from'));
        $this->assertEqualsWithDelta(1000 / 1100, $row['price_bands'][1]['share'], 0.0001);
    }

    public function test_window_is_anchored_on_the_latest_week_and_excludes_older_weeks(): void
    {
        Product::factory()->create(['asin' => 'B1', 'cost' => 15]);
        $this->seedWeek('B1', '2026-09-13', 10, 200);
        $this->seedWeek('B1', '2026-08-02', 10, 300); // inside 13 weeks, outside 4
        $this->seedWeek('B1', '2026-06-14', 10, 900); // 14th week back from 2026-09-19

        $this->assertSame(20, $this->row('B1')['units']);
        $this->assertSame(10, $this->row('B1', 30)['units']);
    }

    public function test_median_reference_is_the_price_half_the_units_sold_at(): void
    {
        Product::factory()->create(['asin' => 'B1', 'cost' => 15]);
        $this->seedWeek('B1', '2026-08-30', 100, 3000); // $30
        $this->seedWeek('B1', '2026-09-06', 300, 6000); // $20
        $this->seedWeek('B1', '2026-09-13', 50, 2000);  // $40

        $this->assertEqualsWithDelta(20.0, $this->row('B1', 90, 'median')['reference_price'], 0.001);
    }

    public function test_without_logged_asks_amazon_keeps_its_current_margin_percent(): void
    {
        Product::factory()->create(['asin' => 'B1', 'cost' => 20, 'list_price' => 30]);
        $this->seedWeek('B1', '2026-09-13', 100, 2500); // ASP $25 → Amazon margin 20%

        $row = $this->row('B1');
        $tier = $row['tiers'][20];

        $this->assertSame('default', $row['margin_source']);
        $this->assertEqualsWithDelta(0.20, $row['target_margin'], 0.0001);
        $this->assertEqualsWithDelta(20.0, $tier['deal_price'], 0.001);
        // 20 − 20 × (1 − 0.20) = 4.00 — 20% off ASP ≈ 20% of cost.
        $this->assertEqualsWithDelta(4.0, $tier['funding_per_unit'], 0.001);
        $this->assertEqualsWithDelta(0.20, $tier['pct_of_cost'], 0.0001);
    }

    public function test_the_default_never_assumes_amazon_accepts_less_than_the_margin_floor(): void
    {
        Product::factory()->create(['asin' => 'B1', 'cost' => 20]);
        $this->seedWeek('B1', '2026-09-13', 100, 1800); // ASP $18, below cost

        $row = $this->row('B1');

        $this->assertEqualsWithDelta(DealFundingService::DEFAULT_MARGIN_FLOOR, $row['target_margin'], 0.0001);
        // 20% off $18 = $14.40 → 20 − 14.40 × 0.95 = 6.32, more than 20% of cost.
        $this->assertEqualsWithDelta(6.32, $row['tiers'][20]['funding_per_unit'], 0.001);
    }

    public function test_products_with_no_sales_in_the_window_are_left_out(): void
    {
        Product::factory()->create(['asin' => 'B1', 'cost' => 20]);
        Product::factory()->create(['asin' => 'B2', 'cost' => 20]);
        $this->seedWeek('B1', '2026-09-13', 100, 2500);

        $report = app(DealFundingService::class)->report();

        $this->assertSame(['B1'], array_column($report['rows'], 'asin'));
        $this->assertSame(1, $report['unsold_count']);
    }

    public function test_a_skus_own_logged_asks_calibrate_its_target_margin(): void
    {
        Product::factory()->create(['asin' => 'B1', 'cost' => 20]);
        $this->seedWeek('B1', '2026-09-13', 100, 2500);
        // Deal at $20 with $6 funding → Amazon kept 1 − (20 − 6) / 20 = 30%.
        DealFundingAsk::create(['asin' => 'B1', 'event_name' => 'Prime Day', 'event_date' => '2026-07-08', 'deal_price' => 20, 'funding_per_unit' => 6, 'cost_at_time' => 20]);

        $row = $this->row('B1');

        $this->assertSame('sku', $row['margin_source']);
        $this->assertSame(1, $row['margin_basis']);
        $this->assertEqualsWithDelta(0.30, $row['target_margin'], 0.0001);
        // 15% off $25 = $21.25 → 20 − 21.25 × 0.7 = 5.125; 25% off = $18.75 → 20 − 13.125 = 6.875.
        $this->assertEqualsWithDelta(5.13, $row['tiers'][15]['funding_per_unit'], 0.001);
        $this->assertEqualsWithDelta(6.0, $row['tiers'][20]['funding_per_unit'], 0.001);
        $this->assertEqualsWithDelta(6.88, $row['tiers'][25]['funding_per_unit'], 0.001);
    }

    public function test_falls_back_to_asks_for_the_same_product_type(): void
    {
        Product::factory()->create(['asin' => 'B1', 'cost' => 20, 'type' => 'PROTEIN_DRINK']);
        Product::factory()->create(['asin' => 'B2', 'cost' => 10, 'type' => 'PROTEIN_DRINK']);
        Product::factory()->create(['asin' => 'B3', 'cost' => 10, 'type' => 'DRINK_FLAVORED']);
        $this->seedWeek('B1', '2026-09-13', 100, 2500);
        $this->seedWeek('B3', '2026-09-13', 100, 1250);
        DealFundingAsk::create(['asin' => 'B2', 'event_name' => 'BFCM', 'event_date' => '2025-11-28', 'deal_price' => 10, 'funding_per_unit' => 2.5, 'cost_at_time' => 10]);

        $this->assertSame('type', $this->row('B1')['margin_source']);
        $this->assertEqualsWithDelta(0.25, $this->row('B1')['target_margin'], 0.0001);
        $this->assertSame('default', $this->row('B3')['margin_source']);
    }

    public function test_thirty_day_low_only_counts_amazon_sold_prices(): void
    {
        $product = Product::factory()->create(['asin' => 'B1', 'cost' => 15]);
        $this->seedWeek('B1', '2026-09-13', 100, 2500);
        $runId = DB::table('scan_runs')->insertGetId(['run_date' => now()->toDateString(), 'status' => 'complete']);
        DB::table('provinces')->insertOrIgnore(['code' => 'ON', 'name' => 'Ontario', 'capital' => 'Toronto', 'postal' => 'M5V 2T6']);
        foreach ([['Amazon.ca', 22.49, 2], ['Amazon.ca', 19.99, 40], ['Some Reseller', 9.99, 2]] as [$seller, $price, $daysAgo]) {
            $this->priceCheck(['scan_run_id' => $runId, 'product_id' => $product->id, 'province_code' => 'ON', 'checked_at' => now()->subDays($daysAgo), 'price' => $price, 'seller' => $seller, 'status' => 'ok']);
        }

        $this->assertEqualsWithDelta(22.49, $this->row('B1', 90, 'low30')['reference_price'], 0.001);
    }

    public function test_index_renders_the_guide(): void
    {
        Product::factory()->create(['asin' => 'B1', 'sku' => 'SKU-ONE', 'cost' => 20]);
        $this->seedWeek('B1', '2026-09-13', 100, 2500);

        $this->actingAs($this->userWithAccess())
            ->get(route('tools.deal-funding.index'))
            ->assertOk()
            ->assertSee('SKU-ONE')
            ->assertSee('$25.00')
            ->assertSee('$4.00')
            ->assertSee('No history');
    }

    public function test_logging_an_ask_snapshots_the_current_cost(): void
    {
        $user = $this->userWithAccess();
        Product::factory()->create(['asin' => 'B1', 'cost' => 18.5]);

        $this->actingAs($user)->post(route('tools.deal-funding.asks.store'), [
            'asin' => 'B1', 'event_name' => 'Prime Big Deal Days', 'event_date' => '2026-10-07', 'deal_price' => 22, 'funding_per_unit' => 5,
        ])->assertRedirect(route('tools.deal-funding.index'));

        $this->assertDatabaseHas('deal_funding_asks', ['asin' => 'B1', 'cost_at_time' => 18.5, 'created_by' => $user->id]);
    }

    public function test_logging_an_ask_validates_the_product_and_needs_a_cost(): void
    {
        $user = $this->userWithAccess();
        Product::factory()->create(['asin' => 'B1', 'cost' => null]);
        $base = ['event_name' => 'X', 'event_date' => '2026-10-07', 'deal_price' => 22, 'funding_per_unit' => 5];

        $this->actingAs($user)->post(route('tools.deal-funding.asks.store'), [...$base, 'asin' => 'NOPE'])->assertSessionHasErrors('asin');
        $this->actingAs($user)->post(route('tools.deal-funding.asks.store'), [...$base, 'asin' => 'B1'])->assertSessionHasErrors('cost_at_time');
        $this->actingAs($user)->post(route('tools.deal-funding.asks.store'), [...$base, 'asin' => 'B1', 'cost_at_time' => 17])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('deal_funding_asks', 1);
    }

    public function test_an_ask_can_be_removed(): void
    {
        Product::factory()->create(['asin' => 'B1', 'cost' => 20]);
        $ask = DealFundingAsk::create(['asin' => 'B1', 'event_name' => 'X', 'event_date' => '2026-07-08', 'deal_price' => 20, 'funding_per_unit' => 6, 'cost_at_time' => 20]);

        $this->actingAs($this->userWithAccess())
            ->delete(route('tools.deal-funding.asks.destroy', $ask))
            ->assertRedirect();

        $this->assertDatabaseCount('deal_funding_asks', 0);
    }

    public function test_csv_export_includes_every_tier(): void
    {
        Product::factory()->create(['asin' => 'B1', 'sku' => 'SKU-ONE', 'cost' => 20]);
        $this->seedWeek('B1', '2026-09-13', 100, 2500);

        $response = $this->actingAs($this->userWithAccess())->get(route('tools.deal-funding.export-csv'));

        $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=utf-8');
        $lines = explode("\n", trim($response->getContent()));
        $this->assertStringContainsString('25% funding/unit', $lines[0]);
        $this->assertStringStartsWith('B1,SKU-ONE,', $lines[1]);
        $this->assertStringContainsString(',default,25,', $lines[1]);
        $this->assertStringContainsString(',20,4,0.2,', $lines[1]);
    }

    private function seedPriceCheck(Product $product, string $at, float $price, string $seller = 'Amazon.ca'): void
    {
        DB::table('provinces')->insertOrIgnore(['code' => 'ON', 'name' => 'Ontario', 'capital' => 'Toronto', 'postal' => 'M5V 2T6']);
        $runId = DB::table('scan_runs')->where('run_date', substr($at, 0, 10))->value('id')
            ?? DB::table('scan_runs')->insertGetId(['run_date' => substr($at, 0, 10), 'status' => 'complete']);
        $this->priceCheck(['scan_run_id' => $runId, 'product_id' => $product->id, 'province_code' => 'ON', 'checked_at' => $at, 'price' => $price, 'seller' => $seller, 'status' => 'ok']);
    }

    public function test_agreement_text_parses_from_the_pdf_table_or_a_plain_list(): void
    {
        $pdf = <<<'TXT'
            Num Product ASIN Product Name Discount in Canadian Dollar
            1 B075TGNPY7 BioSteel Electrolyte Hydration Mix, Mixed Berry, 20 Servings $6.52
            14 B07RZVGY26
            Canadian Protein Vegan Protein Blend Powder 22g of Plant-Based Protein
            Vanilla Flavoured Workout Recovery Drink | 1 kg of Contains Pea Protein
            $12.50
            TXT;
        $importer = app(FundingAgreementImporter::class);

        $this->assertSame(['B075TGNPY7' => 6.52, 'B07RZVGY26' => 12.5], $importer->parse($pdf));
        $this->assertSame(['B0H34P1VL9' => 3.5, 'B0BSP2F9XG' => 4.0], $importer->parse("B0H34P1VL9\t3.50\nB0BSP2F9XG, $4"));
    }

    public function test_importing_an_agreement_takes_the_deal_price_from_price_monitor(): void
    {
        $user = $this->userWithAccess();
        $tub = Product::factory()->create(['asin' => 'B07GRFC5MM', 'cost' => 60]);
        $max = Product::factory()->create(['asin' => 'B0H34MC1X8', 'cost' => 46]);
        Product::factory()->create(['asin' => 'B0853D8P2K', 'cost' => 16]);
        $this->seedPriceCheck($tub, '2026-10-05 10:00:00', 71.99);
        $this->seedPriceCheck($tub, '2026-10-07 08:00:00', 55.49);
        $this->seedPriceCheck($tub, '2026-10-07 14:00:00', 53.99);
        $this->seedPriceCheck($tub, '2026-10-08 14:00:00', 49.99, 'Some Reseller');
        $this->seedPriceCheck($max, '2026-10-05 10:00:00', 50.74);
        $this->seedPriceCheck($max, '2026-10-07 10:00:00', 50.71); // no real cut seen

        $this->actingAs($user)->post(route('tools.deal-funding.asks.import'), [
            'event_name' => 'PBDD 2026', 'event_start' => '2026-10-07', 'event_end' => '2026-10-08',
            'agreement' => "1 B07GRFC5MM Mixed Berry 100 $9.08\n2 B0H34MC1X8 Variety $6.00\n3 B0853D8P2K Sticks $3.58\n4 B07RZVGY26 Canadian Protein $12.50",
        ])->assertRedirect()->assertSessionHas('import_skipped', fn ($skipped) => array_keys($skipped) === ['B0H34MC1X8', 'B0853D8P2K', 'B07RZVGY26']);

        $ask = DealFundingAsk::sole();
        $this->assertSame('B07GRFC5MM', $ask->asin);
        $this->assertEqualsWithDelta(53.99, (float) $ask->deal_price, 0.001);
        $this->assertEqualsWithDelta(9.08, (float) $ask->funding_per_unit, 0.001);
        $this->assertEqualsWithDelta(60.0, (float) $ask->cost_at_time, 0.001);
        $this->assertSame('2026-10-07', $ask->event_date->toDateString());

        // Re-importing the same agreement doesn't double-count.
        $this->actingAs($user)->post(route('tools.deal-funding.asks.import'), [
            'event_name' => 'PBDD 2026', 'event_start' => '2026-10-07', 'event_end' => '2026-10-08', 'agreement' => 'B07GRFC5MM 9.08',
        ]);
        $this->assertDatabaseCount('deal_funding_asks', 1);
    }

    public function test_import_rejects_text_with_nothing_to_import(): void
    {
        $this->actingAs($this->userWithAccess())->post(route('tools.deal-funding.asks.import'), [
            'event_name' => 'X', 'event_start' => '2026-10-07', 'event_end' => '2026-10-08', 'agreement' => 'nothing useful here',
        ])->assertSessionHasErrors('agreement');
    }

    public function test_funding_formula_and_its_inverse_agree(): void
    {
        $margin = DealFundingService::impliedMargin(20, 18, 5.5);
        $this->assertEqualsWithDelta(5.5, DealFundingService::fundingPerUnit(20, 18, $margin), 0.0001);
        $this->assertSame(0.0, DealFundingService::fundingPerUnit(10, 20, 0.2), 'never negative');
        $this->assertNull(DealFundingService::impliedMargin(20, 0, 5));
    }
}
