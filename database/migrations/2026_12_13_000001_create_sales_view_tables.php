<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3, batch 3: the sales views.
 *
 * - `amazon_sales_rollups`: weekly (Sunday to Saturday) and calendar-month
 *   totals per ASIN, built from Phase 1's daily facts by
 *   `amazon:rollup-sales` (spec 7.2: "weekly and monthly sales views are
 *   rollups of daily facts"). A period is built only when every day in it
 *   is usable in the ledger. Amazon Sales Trends reads it in place of the
 *   old app's `amazon_vendor_sales`, with the same column names.
 * - Geo Sales Intelligence keeps its own tables (spec 7.2), as the old
 *   app's, unchanged. `legacy:import-geo-sales` copies them until the
 *   `sales` group moves; then `geo:snapshot` pulls here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('amazon_sales_rollups', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20);
            $table->string('period_type', 5); // week or month
            $table->date('period_start');
            $table->date('period_end');
            // Signed: Amazon has returned negative units for a real period (A.1).
            $table->integer('ordered_units')->nullable();
            $table->decimal('ordered_revenue', 12, 2)->nullable();
            $table->integer('shipped_units')->nullable();
            $table->decimal('shipped_revenue', 12, 2)->nullable();
            $table->decimal('shipped_cogs', 12, 2)->nullable();
            $table->integer('customer_returns')->nullable();
            // daily_facts, or amazon_report for a month before the daily
            // history starts, taken from Amazon's own monthly report
            $table->string('source', 20)->default('daily_facts');
            $table->timestamp('built_at');

            $table->unique(['asin', 'period_type', 'period_start'], 'sales_rollups_key');
            $table->index(['period_type', 'period_start']);
        });

        Schema::create('geo_sales_snapshots', function (Blueprint $table) {
            $table->id();
            $table->string('grain', 20); // 'country_province' | 'province_city' | 'fsa'
            $table->string('source_view', 20)->default('manufacturingView');
            $table->string('schema_version', 20)->default('2024_09_30');
            $table->char('query_hash', 64);
            $table->string('asin', 20);
            $table->string('ship_to_country_code', 5)->nullable();
            $table->string('ship_to_province_raw', 60)->nullable();
            $table->string('ship_to_province_code', 5)->nullable();
            $table->string('ship_to_city_raw', 120)->nullable();
            $table->string('ship_to_city_normalized', 120)->nullable();
            $table->string('ship_to_fsa_raw', 10)->nullable();
            $table->boolean('ship_to_fsa_valid')->nullable();
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedInteger('units')->default(0);
            $table->decimal('revenue_amount', 12, 2)->nullable();
            $table->string('revenue_currency', 5)->nullable();
            $table->dateTime('pulled_at');

            $table->index(['asin', 'period_start'], 'geo_snap_asin_period');
            $table->index(['ship_to_province_code', 'period_start'], 'geo_snap_province_period');
            $table->index(['ship_to_city_normalized', 'period_start'], 'geo_snap_city_period');
            $table->index(['ship_to_fsa_raw', 'period_start'], 'geo_snap_fsa_period');
            $table->index(['grain', 'period_start'], 'geo_snap_grain_period');
        });

        // Materialized "latest pulled_at wins" dedup of geo_sales_snapshots
        // — NOT a view. Legacy confirmed live that both a self-join read
        // and a window-function read had real problems at this row count
        // (~500K): the self-join hit a MariaDB derived-table-merge
        // optimizer bug that silently dropped matching rows under an
        // outer range filter, and the window-function version cost
        // 5-10+ seconds per call, unusable reused across a 13-province
        // loop. Rebuilt via GeoSalesService::refreshCurrentTable() after
        // every ingest instead — writes are rarer, reads need to be fast.
        // dedup_key is a SHA2 hash of the natural key (grain, asin,
        // province, city, fsa, period_start) with nullable columns
        // COALESCEd to empty string first — a plain UNIQUE key can't use
        // NULL for this since MySQL/MariaDB treat every NULL as distinct.
        Schema::create('geo_sales_current', function (Blueprint $table) {
            $table->id();
            $table->char('dedup_key', 64);
            $table->string('grain', 20);
            $table->string('source_view', 20)->default('manufacturingView');
            $table->string('schema_version', 20)->default('2024_09_30');
            $table->char('query_hash', 64);
            $table->string('asin', 20);
            $table->string('ship_to_country_code', 5)->nullable();
            $table->string('ship_to_province_raw', 60)->nullable();
            $table->string('ship_to_province_code', 5)->nullable();
            $table->string('ship_to_city_raw', 120)->nullable();
            $table->string('ship_to_city_normalized', 120)->nullable();
            $table->string('ship_to_fsa_raw', 10)->nullable();
            $table->boolean('ship_to_fsa_valid')->nullable();
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedInteger('units')->default(0);
            $table->decimal('revenue_amount', 12, 2)->nullable();
            $table->string('revenue_currency', 5)->nullable();
            $table->dateTime('pulled_at');

            $table->unique('dedup_key', 'geo_current_dedup_key');
            $table->index(['asin', 'period_start'], 'geo_current_asin_period');
            $table->index(['ship_to_province_code', 'period_start'], 'geo_current_province_period');
            $table->index(['ship_to_city_normalized', 'period_start'], 'geo_current_city_period');
            $table->index(['ship_to_fsa_raw', 'period_start'], 'geo_current_fsa_period');
            $table->index(['grain', 'period_start'], 'geo_current_grain_period');
        });

        // Raw name (as Amazon returns it, e.g. "ONTARIO") to 2-letter code
        // + StatCan population — powers the index-vs-population-share
        // calculation, the default sort (raw units just tracks
        // population; Ontario "wins" on volume purely from having ~39% of
        // Canada's population).
        Schema::create('geo_province_lookup', function (Blueprint $table) {
            $table->string('province_name_raw', 60)->primary();
            $table->string('province_code', 5);
            $table->unsignedInteger('population')->nullable();
        });

        // Raw city values collide across provinces and carry spelling
        // variants — keyed on province+raw so the same table catches
        // variant spellings within one province as they're discovered.
        // normalized_city is editable later; raw_city is retained as the
        // join key and never silently overwritten.
        Schema::create('geo_city_lookup', function (Blueprint $table) {
            $table->id();
            $table->string('province_code', 5);
            $table->string('city_raw', 120);
            $table->string('city_normalized', 120);

            $table->unique(['province_code', 'city_raw'], 'geo_city_province_raw');
        });

        // Resumable backfill state, one row per grain — a failure partway
        // through the historical backfill resumes from where it stopped
        // rather than restarting.
        Schema::create('geo_backfill_state', function (Blueprint $table) {
            $table->string('grain', 20)->primary();
            $table->date('earliest_pulled')->nullable();
            $table->date('target_start');
            $table->dateTime('last_run_at')->nullable();
            $table->string('last_error', 500)->nullable();
        });

        // Computed (not raw) regional seasonality — one row per (province,
        // month-of-year), index relative to that province's OWN annual
        // average, per the explicit "never one national index everywhere"
        // requirement. Feeds Marketplace Forecast's Sales-Out tab.
        Schema::create('geo_seasonality_index', function (Blueprint $table) {
            $table->id();
            $table->string('province_code', 5);
            $table->unsignedTinyInteger('month_of_year'); // 1-12
            $table->decimal('seasonal_index', 6, 2); // 100 = average month for this province
            $table->unsignedTinyInteger('based_on_months'); // distinct calendar years contributing
            $table->timestamp('computed_at')->useCurrent();

            $table->unique(['province_code', 'month_of_year'], 'geo_season_province_month');
        });
    }

    public function down(): void
    {
        foreach (['geo_seasonality_index', 'geo_backfill_state', 'geo_city_lookup', 'geo_province_lookup', 'geo_sales_current', 'geo_sales_snapshots', 'amazon_sales_rollups'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
