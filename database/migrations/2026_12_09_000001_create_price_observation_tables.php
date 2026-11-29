<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pricing Intelligence's Amazon.ca tables (Phase 2 plan, step 2; build
 * spec 7.4). `price_observations` replaces the old app's `price_checks`.
 * `provinces`, `province_cookies`, `scan_runs` and `scan_queue` are kept from
 * the old app, with `source` and `tier` added to scan runs. The two alert
 * tables are the old app's, unchanged.
 *
 * Until the scanner switches (end of Phase 3, decision 2026-11-29), every
 * row here is copied from the old app by `legacy:import-price-monitor`, IDs
 * included, with `source` = old_app.
 *
 * Named 2026-12-09 to sort after the earlier, wrongly dated migrations
 * (context entry 2026-11-28); written 2026-11-29.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provinces', function (Blueprint $table) {
            $table->string('code', 2)->primary();
            $table->string('name', 40);
            $table->string('capital', 40);
            $table->string('postal', 10);
        });

        // The old app's seed: each capital's postal code, for the guest location cookie.
        DB::table('provinces')->insert([
            ['code' => 'ON', 'name' => 'Ontario', 'capital' => 'Toronto', 'postal' => 'M5H2N2'],
            ['code' => 'BC', 'name' => 'British Columbia', 'capital' => 'Victoria', 'postal' => 'V8W1P6'],
            ['code' => 'AB', 'name' => 'Alberta', 'capital' => 'Edmonton', 'postal' => 'T5J2R7'],
            ['code' => 'QC', 'name' => 'Quebec', 'capital' => 'Quebec City', 'postal' => 'G1R2L3'],
        ]);

        Schema::create('province_cookies', function (Blueprint $table) {
            $table->string('province_code', 2)->primary();
            $table->text('cookie_header');
            $table->dateTime('fetched_at');

            $table->foreign('province_code')->references('code')->on('provinces');
        });

        Schema::create('scan_runs', function (Blueprint $table) {
            $table->id();
            $table->date('run_date');
            $table->string('status', 16)->default('pending'); // pending, in_progress, throttled, complete
            $table->string('source', 16)->default('new_app'); // old_app (copied) or new_app
            $table->string('tier', 8)->nullable(); // A or B (spec 10.3); null for the old app's daily runs
            $table->unsignedInteger('total_items')->default(0);
            $table->unsignedInteger('done_items')->default(0);
            $table->unsignedInteger('consecutive_blocks')->default(0);
            $table->string('note')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('last_ran_at')->nullable();

            $table->index(['run_date', 'tier']);
        });

        Schema::create('scan_queue', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scan_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id');
            $table->string('province_code', 2);
            $table->string('status', 16)->default('pending'); // pending, done, error
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('updated_at')->nullable();

            $table->foreign('province_code')->references('code')->on('provinces');
            $table->unique(['scan_run_id', 'product_id', 'province_code'], 'uq_scan_queue_item');
            $table->index(['scan_run_id', 'status'], 'idx_scan_queue_pending');
        });

        Schema::create('price_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scan_run_id')->constrained()->cascadeOnDelete();
            // No foreign key: products are copied separately (legacy:import-products),
            // so an observation can arrive before its product does.
            $table->unsignedBigInteger('product_id');
            $table->string('province_code', 2);
            $table->dateTime('observed_at');
            $table->string('source', 16)->default('new_app'); // old_app (copied) or new_app

            // ok, no_offer, unavailable, fetch_failed, parse_failed, blocked (spec 10.1)
            $table->string('status', 16);
            // The old app's judgement of the price, kept so the ported pages
            // read the same: ok, discounted, belowcost, nooffer, blocked, nodata
            $table->string('evaluation', 16);

            $table->decimal('price', 10, 2)->nullable();
            // From the old app, unreliable where the page showed no list price (found issue 38)
            $table->decimal('page_list_price', 10, 2)->nullable();
            $table->string('seller', 80)->nullable();
            $table->string('delivery_text', 120)->nullable();
            $table->smallInteger('delivery_days')->nullable();
            $table->decimal('discount_pct', 5, 1)->nullable();
            $table->decimal('over_cost_pct', 5, 1)->nullable();

            // New in Phase 2, best effort; always null on rows from the old app
            $table->decimal('sns_price', 10, 2)->nullable();
            $table->string('availability_text')->nullable();
            $table->string('deal_badge')->nullable();
            $table->string('promo_text')->nullable();
            $table->string('coupon_text')->nullable();

            $table->index(['product_id', 'observed_at'], 'idx_price_observations_product_date');
            $table->index(['scan_run_id', 'province_code'], 'idx_price_observations_run_province');
            $table->index('observed_at');
            $table->index(['source', 'id'], 'idx_price_observations_source'); // the hourly copy's "highest copied ID"
        });

        Schema::create('price_monitor_alert_recipients', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->timestamps();

            $table->unique('email', 'pm_alert_recipients_email_unique');
        });

        Schema::create('price_monitor_alert_settings', function (Blueprint $table) {
            $table->id();
            $table->json('categories');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['price_monitor_alert_settings', 'price_monitor_alert_recipients', 'price_observations', 'scan_queue', 'scan_runs', 'province_cookies', 'provinces'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
