<?php

namespace Tests\Feature\Legacy;

use App\Cutover\Cutover;
use App\Legacy\PlatformImporter;
use App\Models\ScheduledTask;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SalesRollupRows;
use Tests\TestCase;

/**
 * `legacy:import-geo-sales` and `compare:sales-views` (Phase 3, batch 3)
 * against a made-up old database. Every value is invented.
 */
class ImportGeoSalesTest extends TestCase
{
    use RefreshDatabase, SalesRollupRows;

    private const OLD = ['geo_sales_current', 'geo_province_lookup', 'geo_city_lookup', 'geo_backfill_state', 'geo_seasonality_index', 'amazon_vendor_sales'];

    protected function setUp(): void
    {
        parent::setUp();
        $schema = Schema::connection('legacy');
        foreach (self::OLD as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('geo_sales_current', function (Blueprint $t) {
            $t->id();
            $t->char('dedup_key', 64);
            $t->string('grain');
            $t->string('source_view')->default('manufacturingView');
            $t->string('schema_version')->default('2024_09_30');
            $t->char('query_hash', 64);
            $t->string('asin');
            foreach (['ship_to_country_code', 'ship_to_province_raw', 'ship_to_province_code', 'ship_to_city_raw', 'ship_to_city_normalized', 'ship_to_fsa_raw'] as $c) {
                $t->string($c)->nullable();
            }
            $t->boolean('ship_to_fsa_valid')->nullable();
            $t->date('period_start');
            $t->date('period_end');
            $t->unsignedInteger('units')->default(0);
            $t->decimal('revenue_amount', 12, 2)->nullable();
            $t->string('revenue_currency')->nullable();
            $t->dateTime('pulled_at');
        });
        $schema->create('geo_province_lookup', function (Blueprint $t) {
            $t->string('province_name_raw')->primary();
            $t->string('province_code');
            $t->unsignedInteger('population')->nullable();
        });
        $schema->create('geo_city_lookup', function (Blueprint $t) {
            $t->id();
            $t->string('province_code');
            $t->string('city_raw');
            $t->string('city_normalized');
        });
        $schema->create('geo_backfill_state', function (Blueprint $t) {
            $t->string('grain')->primary();
            $t->date('earliest_pulled')->nullable();
            $t->date('target_start');
            $t->dateTime('last_run_at')->nullable();
            $t->string('last_error')->nullable();
        });
        $schema->create('geo_seasonality_index', function (Blueprint $t) {
            $t->id();
            $t->string('province_code');
            $t->unsignedTinyInteger('month_of_year');
            $t->decimal('seasonal_index', 6, 2);
            $t->unsignedTinyInteger('based_on_months');
            $t->timestamp('computed_at')->nullable();
        });
        $schema->create('amazon_vendor_sales', function (Blueprint $t) {
            $t->id();
            $t->string('asin');
            $t->string('selling_program');
            $t->string('distributor_view');
            $t->string('period_type');
            $t->date('period_start');
            $t->date('period_end');
            $t->integer('shipped_units')->nullable();
            $t->decimal('shipped_cogs', 12, 2)->nullable();
            $t->decimal('ordered_revenue', 12, 2)->nullable();
        });

        $old = DB::connection('legacy');
        $old->table('geo_province_lookup')->insert(['province_name_raw' => 'ONTARIO', 'province_code' => 'ON', 'population' => 1000]);
        $old->table('geo_city_lookup')->insert(['id' => 4, 'province_code' => 'ON', 'city_raw' => 'MADE UP CITY', 'city_normalized' => 'Made Up City']);
        $old->table('geo_backfill_state')->insert(['grain' => 'country_province', 'earliest_pulled' => '2025-01-01', 'target_start' => '2025-01-01']);
        $old->table('geo_seasonality_index')->insert(['id' => 2, 'province_code' => 'ON', 'month_of_year' => 3, 'seasonal_index' => 104.5, 'based_on_months' => 2, 'computed_at' => '2026-10-01 00:00:00']);
        $this->oldCurrent(1, 'a', 12, '2026-10-01 00:00:00');
        $this->oldCurrent(2, 'b', 7, '2026-10-08 00:00:00');

        foreach ([['week', '2026-10-04', '2026-10-10'], ['month', '2026-10-01', '2026-10-31']] as [$type, $start, $end]) {
            $old->table('amazon_vendor_sales')->insert(['asin' => 'B0MADEUP01', 'selling_program' => 'RETAIL', 'distributor_view' => 'MANUFACTURING', 'period_type' => $type,
                'period_start' => $start, 'period_end' => $end, 'shipped_units' => 40, 'shipped_cogs' => 160, 'ordered_revenue' => 400]);
            $this->salesRow(['asin' => 'B0MADEUP01', 'period_type' => $type, 'period_start' => $start, 'period_end' => $end, 'shipped_units' => 40, 'shipped_cogs' => 160, 'ordered_revenue' => 400]);
        }
    }

    private function oldCurrent(int $id, string $key, int $units, string $pulledAt): void
    {
        DB::connection('legacy')->table('geo_sales_current')->upsert([[
            'id' => $id, 'dedup_key' => str_repeat($key, 64), 'grain' => 'country_province', 'query_hash' => str_repeat('q', 64), 'asin' => 'B0MADEUP01',
            'ship_to_province_raw' => 'ONTARIO', 'ship_to_province_code' => 'ON', 'period_start' => '2026-10-04', 'period_end' => '2026-10-10',
            'units' => $units, 'revenue_amount' => $units * 10, 'revenue_currency' => 'USD', 'pulled_at' => $pulledAt,
        ]], ['id'], ['units', 'revenue_amount', 'pulled_at']);
    }

    public function test_it_copies_the_geo_tables_and_everything_matches(): void
    {
        $this->artisan('legacy:import-geo-sales')->assertSuccessful();

        $this->assertSame(2, DB::table('geo_sales_current')->count());
        $this->assertSame('ON', DB::table('geo_province_lookup')->value('province_code'));
        $this->assertSame('Made Up City', DB::table('geo_city_lookup')->where('id', 4)->value('city_normalized'));

        $this->artisan('compare:sales-views')->expectsOutputToContain('Everything matches.')->assertSuccessful();
    }

    public function test_later_runs_copy_only_rows_pulled_since_and_updated_rows_keep_their_id(): void
    {
        $this->artisan('legacy:import-geo-sales')->assertSuccessful();
        $this->oldCurrent(2, 'b', 9, '2026-10-15 00:00:00');   // restated in place
        $this->oldCurrent(3, 'c', 4, '2026-10-15 00:00:00');   // new

        $this->artisan('legacy:import-geo-sales')
            ->expectsTable(['Table', 'Rows read from old app', 'New here', 'Updated', 'Removed here'], [
                ['geo_city_lookup', 1, 0, 1, 0], ['geo_seasonality_index', 1, 0, 1, 0],
                ['geo_province_lookup', 1, 0, 1, 0], ['geo_backfill_state', 1, 0, 1, 0],
                ['geo_sales_current', 2, 1, 1, 0],
            ])->assertSuccessful();

        $this->assertSame(9, (int) DB::table('geo_sales_current')->where('id', 2)->value('units'));
        $this->artisan('compare:sales-views')->expectsOutputToContain('Everything matches.')->assertSuccessful();
    }

    public function test_a_sales_trends_difference_is_reported_without_values(): void
    {
        $this->artisan('legacy:import-geo-sales')->assertSuccessful();
        DB::table('amazon_sales_rollups')->where('period_type', 'week')->update(['shipped_units' => 30]);

        $this->artisan('compare:sales-views')
            ->expectsOutputToContain('1 ASIN-periods in both, 1 outside 0.5% (shipped_units: 1; lower here: 1); outside by period: 2026-10-04: 1')
            ->doesntExpectOutputToContain('B0MADEUP01')->assertFailed();
    }

    public function test_weeks_the_old_app_never_had_are_not_differences(): void
    {
        // The old app's weekly report starts in August 2026; the daily facts
        // go back two years. Only periods the old app has are compared.
        $this->artisan('legacy:import-geo-sales')->assertSuccessful();
        $this->salesRow(['asin' => 'B0MADEUP01', 'period_type' => 'week', 'period_start' => '2025-01-05', 'period_end' => '2025-01-11', 'shipped_units' => 9]);
        $this->artisan('compare:sales-views')->expectsOutputToContain('Everything matches.')->assertSuccessful();

        // An ASIN with sales here in a week the old app has is still a difference.
        $this->salesRow(['asin' => 'B0MADEUP02', 'period_type' => 'week', 'period_start' => '2026-10-04', 'period_end' => '2026-10-10', 'shipped_units' => 9]);
        $this->artisan('compare:sales-views')->expectsOutputToContain('with sales only in the old app: 0, only here: 1')->assertFailed();
    }

    public function test_the_import_stops_after_the_move_and_the_geo_pull_stays_off_until_then(): void
    {
        $this->artisan('legacy:import-geo-sales', ['--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, DB::table('geo_sales_current')->count());

        $this->assertFalse((bool) ScheduledTask::where('command', 'geo:snapshot')->sole()->enabled);
        $this->assertContains('geo:snapshot', PlatformImporter::DISABLED_UNTIL_CUTOVER);
        $this->assertSame('sales', Cutover::groupForTask('geo:snapshot'));

        Cutover::markMoved('sales');
        $this->artisan('legacy:import-geo-sales')->assertFailed();
        $this->assertSame(0, DB::table('geo_sales_current')->count());
    }
}
