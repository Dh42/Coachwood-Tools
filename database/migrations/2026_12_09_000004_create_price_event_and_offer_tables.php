<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2, steps 4 and 5 (docs/phase-2-plan.md; decision 2026-11-29).
 *
 * - price_event_params: the thresholds, versioned (spec 6.3). A change
 *   inserts a row with a later effective_from; events keep the row they used.
 * - price_events (spec 7.4): one sustained drop in Amazon's own price, per
 *   province and for all provinces. Keyed by (product, scope, first time the
 *   new price was seen), so a rebuild updates the same row.
 * - price_event_progress: per product, the last observation the detector read.
 * - offer_observations (spec 7.4): every offer on a listing from the offers
 *   API. Seller IDs only, no names (decision 2026-11-29).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_event_params', function (Blueprint $table) {
            $table->id();
            $table->date('effective_from');
            $table->decimal('log_drop_pct', 5, 2);            // open an event at this fall, vs the previous price or the 30-day median
            $table->decimal('alert_drop_24h_pct', 5, 2);      // alert at this fall within 24 hours
            $table->decimal('alert_median_pct', 5, 2);        // or at this fall below the 30-day median
            $table->decimal('close_within_pct', 5, 2);        // close when back within this of the median before the event
            $table->unsignedSmallInteger('max_age_days');     // close after this long whatever the price
            $table->unsignedSmallInteger('median_window_days');
            $table->string('note')->nullable();
            $table->timestamps();
        });

        // The plan's starting values (decision 2026-11-29, answer 8) [A].
        DB::table('price_event_params')->insert([
            'effective_from' => '2026-01-01', 'log_drop_pct' => 2, 'alert_drop_24h_pct' => 8, 'alert_median_pct' => 10,
            'close_within_pct' => 2, 'max_age_days' => 60, 'median_window_days' => 30,
            'note' => 'Phase 2 starting values', 'created_at' => now(), 'updated_at' => now(),
        ]);

        Schema::create('price_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('province_scope', 3);              // ON, BC, AB, QC, or ALL (every province moved)
            $table->dateTime('last_old_observed_at');          // the last time the old price was seen
            $table->dateTime('first_new_observed_at');         // the first time the new price was seen
            $table->dateTime('deepest_observed_at');
            $table->dateTime('last_observed_at');              // the latest observation the event covers
            $table->dateTime('ended_at')->nullable();          // the first time the price was back
            $table->decimal('old_price', 10, 2);
            $table->decimal('median_30d', 10, 2);             // the median before the event
            $table->decimal('new_price', 10, 2);              // the lowest price during the event
            $table->decimal('current_price', 10, 2);
            $table->decimal('depth_pct', 5, 1);               // new price vs old price
            $table->decimal('vs_30d_median_pct', 5, 1);       // new price vs the median
            $table->string('opened_by', 8);                    // previous or median
            $table->boolean('alert');                          // crossed an alert threshold
            $table->string('status', 8);                       // open or closed
            $table->string('close_reason', 16)->nullable();    // recovered or max_age
            $table->string('classification', 16)->nullable(); // step 7: the strongest candidate's strength
            $table->json('candidates_json')->nullable();       // step 7: attribution candidates
            $table->string('algorithm_version', 16);
            $table->foreignId('params_id')->constrained('price_event_params');
            $table->timestamps();

            $table->unique(['product_id', 'province_scope', 'first_new_observed_at'], 'uq_price_events_key');
            $table->index(['status', 'first_new_observed_at']);
            $table->index('first_new_observed_at');
        });

        Schema::create('price_event_progress', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->primary();
            $table->unsignedBigInteger('last_observation_id');
            $table->dateTime('processed_at');
        });

        Schema::create('offer_observations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('asin', 20);
            $table->dateTime('observed_at');
            $table->string('offers_status', 24);               // the API's payload status: Success, NoBuyableOffers...
            $table->string('seller_id', 32)->nullable();       // null on the row that records "no offers"
            $table->boolean('is_amazon')->default(false);
            $table->decimal('price', 10, 2)->nullable();
            $table->decimal('shipping', 10, 2)->nullable();
            $table->string('fulfilment', 8)->nullable();       // FBA or merchant
            $table->boolean('is_buy_box_winner')->default(false);
            $table->boolean('is_featured_merchant')->default(false);
            $table->unsignedInteger('total_offer_count')->nullable();

            $table->index(['product_id', 'observed_at']);
            $table->index(['seller_id', 'observed_at']);
            $table->index('observed_at');
        });
    }

    public function down(): void
    {
        foreach (['offer_observations', 'price_event_progress', 'price_events', 'price_event_params'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
