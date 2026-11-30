<?php

namespace Tests\Unit\Services\Geo;

use App\Models\GeoProvinceLookup;
use App\Models\GeoSeasonalityIndex;
use App\Services\Amazon\SpApiClient;
use App\Services\Geo\GeoSalesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GeoSalesServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): GeoSalesService
    {
        return new GeoSalesService(new SpApiClient);
    }

    public function test_classify_region_flags_genuine_strength(): void
    {
        $result = $this->service()->classifyRegion(120.0, ['availability_pct' => 85.0]);

        $this->assertSame('strong', $result['state']);
    }

    public function test_classify_region_flags_supply_constrained_not_weak_demand(): void
    {
        $result = $this->service()->classifyRegion(60.0, ['availability_pct' => 40.0]);

        $this->assertSame('supply_constrained', $result['state']);
    }

    public function test_classify_region_flags_genuine_weakness(): void
    {
        $result = $this->service()->classifyRegion(60.0, ['availability_pct' => 85.0]);

        $this->assertSame('weak', $result['state']);
    }

    public function test_classify_region_returns_unknown_without_availability_data(): void
    {
        $result = $this->service()->classifyRegion(120.0, null);

        $this->assertSame('unknown', $result['state']);
    }

    public function test_get_all_provinces_trailing_growth_suppresses_percentage_below_the_volume_floor(): void
    {
        DB::table('geo_sales_current')->insert([
            'dedup_key' => str_repeat('a', 64), 'grain' => 'country_province', 'query_hash' => str_repeat('b', 64),
            'asin' => 'B1', 'ship_to_province_code' => 'ON', 'period_start' => now()->subWeeks(2)->toDateString(),
            'period_end' => now()->subWeeks(2)->toDateString(), 'units' => 5, 'pulled_at' => now(),
        ]);

        $growth = $this->service()->getAllProvincesTrailingGrowth(13, 100);

        $this->assertTrue($growth['ON']['below_volume_floor']);
        $this->assertNull($growth['ON']['growth_pct']);
    }

    public function test_get_all_provinces_trailing_growth_computes_percentage_above_the_floor(): void
    {
        DB::table('geo_sales_current')->insert([
            'dedup_key' => str_repeat('a', 64), 'grain' => 'country_province', 'query_hash' => str_repeat('b', 64),
            'asin' => 'B1', 'ship_to_province_code' => 'ON', 'period_start' => now()->subWeeks(2)->toDateString(),
            'period_end' => now()->subWeeks(2)->toDateString(), 'units' => 500, 'pulled_at' => now(),
        ]);
        DB::table('geo_sales_current')->insert([
            'dedup_key' => str_repeat('c', 64), 'grain' => 'country_province', 'query_hash' => str_repeat('b', 64),
            'asin' => 'B1', 'ship_to_province_code' => 'ON', 'period_start' => now()->subWeeks(20)->toDateString(),
            'period_end' => now()->subWeeks(20)->toDateString(), 'units' => 400, 'pulled_at' => now(),
        ]);

        $growth = $this->service()->getAllProvincesTrailingGrowth(13, 100);

        $this->assertFalse($growth['ON']['below_volume_floor']);
        $this->assertSame(25.0, $growth['ON']['growth_pct']); // (500-400)/400 * 100
    }

    public function test_refresh_current_table_keeps_only_the_latest_pulled_at_per_natural_key(): void
    {
        DB::table('geo_sales_snapshots')->insert([
            'grain' => 'country_province', 'query_hash' => str_repeat('a', 64), 'asin' => 'B1',
            'ship_to_province_raw' => 'ONTARIO', 'ship_to_province_code' => 'ON',
            'period_start' => '2026-01-05', 'period_end' => '2026-01-11', 'units' => 10, 'pulled_at' => now()->subDay(),
        ]);
        DB::table('geo_sales_snapshots')->insert([
            'grain' => 'country_province', 'query_hash' => str_repeat('a', 64), 'asin' => 'B1',
            'ship_to_province_raw' => 'ONTARIO', 'ship_to_province_code' => 'ON',
            'period_start' => '2026-01-05', 'period_end' => '2026-01-11', 'units' => 15, 'pulled_at' => now(), // a later re-pull, restated
        ]);

        $this->service()->refreshCurrentTable();

        $current = DB::table('geo_sales_current')->where('asin', 'B1')->get();
        $this->assertCount(1, $current);
        $this->assertSame(15, $current->first()->units);
    }

    public function test_compute_seasonality_indices_is_relative_to_the_provinces_own_average(): void
    {
        // ON: Jan average 50, July average 150 -> Jan index well below 100, July well above.
        foreach ([1, 2] as $year) {
            DB::table('geo_sales_current')->insert([
                'dedup_key' => hash('sha256', 'jan-'.$year), 'grain' => 'country_province', 'query_hash' => str_repeat('b', 64),
                'asin' => 'B1', 'ship_to_province_code' => 'ON', 'period_start' => "202{$year}-01-05",
                'period_end' => "202{$year}-01-11", 'units' => 50, 'pulled_at' => now(),
            ]);
            DB::table('geo_sales_current')->insert([
                'dedup_key' => hash('sha256', 'jul-'.$year), 'grain' => 'country_province', 'query_hash' => str_repeat('b', 64),
                'asin' => 'B1', 'ship_to_province_code' => 'ON', 'period_start' => "202{$year}-07-05",
                'period_end' => "202{$year}-07-11", 'units' => 150, 'pulled_at' => now(),
            ]);
        }

        $this->service()->computeSeasonalityIndices();

        $jan = GeoSeasonalityIndex::where('province_code', 'ON')->where('month_of_year', 1)->first();
        $jul = GeoSeasonalityIndex::where('province_code', 'ON')->where('month_of_year', 7)->first();
        $this->assertLessThan(100, (float) $jan->seasonal_index);
        $this->assertGreaterThan(100, (float) $jul->seasonal_index);
        $this->assertSame(2, $jan->based_on_months);
    }

    public function test_normalize_province_resolves_via_the_lookup_table(): void
    {
        GeoProvinceLookup::create(['province_name_raw' => 'ONTARIO', 'province_code' => 'ON', 'population' => 15000000]);

        $this->assertSame('ON', $this->service()->normalizeProvince('Ontario'));
        $this->assertNull($this->service()->normalizeProvince('Nowhereland'));
    }

    public function test_normalize_city_auto_registers_an_unseen_pair(): void
    {
        $normalized = $this->service()->normalizeCity('toronto', 'ON');

        $this->assertSame('Toronto', $normalized);
        $this->assertDatabaseHas('geo_city_lookup', ['province_code' => 'ON', 'city_raw' => 'toronto', 'city_normalized' => 'Toronto']);
    }

    public function test_validate_fsa_structure_matches_letter_digit_letter(): void
    {
        $service = $this->service();

        $this->assertTrue($service->validateFsaStructure('N4S'));
        $this->assertFalse($service->validateFsaStructure('N4S 1B2'));
        $this->assertFalse($service->validateFsaStructure(null));
    }

    private function currentRow(string $key, string $currency, string $periodStart, float $revenue = 100.0, string $province = 'ON'): array
    {
        return ['dedup_key' => str_repeat($key, 64), 'grain' => 'country_province', 'query_hash' => str_repeat('b', 64),
            'asin' => 'B1', 'ship_to_province_code' => $province, 'period_start' => $periodStart, 'period_end' => $periodStart,
            'units' => 10, 'revenue_amount' => $revenue, 'revenue_currency' => $currency, 'pulled_at' => now()];
    }

    public function test_revenue_says_which_currency_it_is_in_and_is_hidden_when_mixed(): void
    {
        // Found issue 45: the old app's rows are USD; rows pulled again here are CAD.
        $old = now()->subWeeks(20)->toDateString();
        $recent = now()->subWeeks(2)->toDateString();
        DB::table('geo_sales_current')->insert([$this->currentRow('a', 'USD', $old), $this->currentRow('c', 'CAD', $recent)]);

        $usdOnly = $this->service()->getProvincePerformance(now()->subWeeks(26)->toDateString(), now()->subWeeks(10)->toDateString());
        $this->assertSame(['USD', 100.0], [$usdOnly[0]['revenue_currency'], $usdOnly[0]['revenue']]);

        $mixed = $this->service()->getProvincePerformance(now()->subWeeks(26)->toDateString(), now()->toDateString());
        $this->assertSame('mixed', $mixed[0]['revenue_currency']);
        $this->assertNull($mixed[0]['revenue'], 'US and Canadian dollars are never added together');
    }

    public function test_availability_leaves_out_pages_that_could_not_be_read(): void
    {
        // B.3: a blocked or failed page used to count as "no offer", which
        // made a province look less available than it was.
        DB::table('provinces')->insertOrIgnore(['code' => 'ON', 'name' => 'Ontario', 'capital' => 'Toronto', 'postal' => 'M5H2N2']);
        $run = DB::table('scan_runs')->insertGetId(['run_date' => now()->toDateString(), 'status' => 'complete']);
        foreach ([['ok', 'ok'], ['ok', 'ok'], ['no_offer', 'nooffer'], ['blocked', 'blocked'], ['fetch_failed', 'nooffer'], ['parse_failed', 'nooffer']] as $i => [$status, $evaluation]) {
            DB::table('price_observations')->insert(['scan_run_id' => $run, 'product_id' => $i + 1, 'province_code' => 'ON', 'observed_at' => now(),
                'status' => $status, 'evaluation' => $evaluation]);
        }

        $availability = $this->service()->getAllProvincesAvailability();

        $this->assertSame(3, $availability['ON']['total_tracked']);
        $this->assertEquals(66.7, $availability['ON']['availability_pct']);
    }
}
