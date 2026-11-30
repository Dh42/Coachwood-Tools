<?php

namespace Tests\Feature\Console;

use App\Models\GeoSalesCurrent;
use App\Models\GeoSalesSnapshot;
use App\Services\Geo\GeoSalesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GeoRepairNormalizationCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_repairs_null_province_rows_once_the_lookup_table_is_populated(): void
    {
        // Simulates the real incident: ingested before geo_province_lookup
        // existed, so normalizeProvince() returned null at pull time.
        GeoSalesSnapshot::create([
            'grain' => 'country_province', 'source_view' => 'manufacturingView', 'schema_version' => '2024_09_30',
            'query_hash' => str_repeat('a', 64), 'asin' => 'B1',
            'ship_to_country_code' => 'CA', 'ship_to_province_raw' => 'ONTARIO', 'ship_to_province_code' => null,
            'period_start' => '2026-01-05', 'period_end' => '2026-01-11', 'units' => 12, 'pulled_at' => now()->subDay(),
        ]);
        GeoSalesSnapshot::create([
            'grain' => 'province_city', 'source_view' => 'manufacturingView', 'schema_version' => '2024_09_30',
            'query_hash' => str_repeat('b', 64), 'asin' => 'B1',
            'ship_to_country_code' => 'CA', 'ship_to_province_raw' => 'ONTARIO', 'ship_to_province_code' => null,
            'ship_to_city_raw' => 'TORONTO', 'ship_to_city_normalized' => null,
            'period_start' => '2026-01-05', 'period_end' => '2026-01-11', 'units' => 5, 'pulled_at' => now()->subDay(),
        ]);

        // A snapshot's own province_code is trusted as-is at refresh time
        // (see GeoSalesServiceTest), so an initial refresh with an empty
        // lookup table reproduces geo_sales_current stuck at null exactly
        // like production was.
        app(GeoSalesService::class)->refreshCurrentTable();

        $this->assertNull(GeoSalesCurrent::where('asin', 'B1')->where('grain', 'country_province')->first()->ship_to_province_code);

        // Lookup tables get populated (e.g. geo:import-legacy-data finally runs).
        \DB::table('geo_province_lookup')->insert(['province_name_raw' => 'ONTARIO', 'province_code' => 'ON', 'population' => 15000000]);

        $this->artisan('geo:repair-normalization')->assertSuccessful();

        $countryProvince = GeoSalesCurrent::where('asin', 'B1')->where('grain', 'country_province')->first();
        $this->assertSame('ON', $countryProvince->ship_to_province_code);
        $this->assertSame(12, $countryProvince->units);

        $provinceCity = GeoSalesCurrent::where('asin', 'B1')->where('grain', 'province_city')->first();
        $this->assertSame('ON', $provinceCity->ship_to_province_code);
        $this->assertSame('Toronto', $provinceCity->ship_to_city_normalized);
        $this->assertSame(5, $provinceCity->units);

        // The original broken rows are still there (append-only) — repair adds restatements, never mutates.
        $this->assertSame(2, GeoSalesSnapshot::where('ship_to_province_code', null)->count());
        $this->assertSame(2, GeoSalesSnapshot::where('ship_to_province_code', 'ON')->count());
    }

    public function test_is_safe_to_re_run_and_leaves_a_genuinely_unmapped_raw_value_alone(): void
    {
        GeoSalesSnapshot::create([
            'grain' => 'country_province', 'source_view' => 'manufacturingView', 'schema_version' => '2024_09_30',
            'query_hash' => str_repeat('c', 64), 'asin' => 'B2',
            'ship_to_country_code' => 'CA', 'ship_to_province_raw' => 'NOWHERESVILLE', 'ship_to_province_code' => null,
            'period_start' => '2026-01-05', 'period_end' => '2026-01-11', 'units' => 3, 'pulled_at' => now()->subDay(),
        ]);
        app(GeoSalesService::class)->refreshCurrentTable();

        $this->artisan('geo:repair-normalization')->assertSuccessful();
        $this->artisan('geo:repair-normalization')->assertSuccessful();

        $this->assertNull(GeoSalesCurrent::where('asin', 'B2')->first()->ship_to_province_code);
        $this->assertSame(1, GeoSalesSnapshot::where('asin', 'B2')->count());
    }
}
