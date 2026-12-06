<?php

use App\Scheduling\TaskRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 step 6: retailer prices and matching, and attribution a2
 * (docs/phase-2-step-6-plan.md; spec 7.3, 7.4, 10.4, 10.5, 10.8).
 *
 * - retailer_listings (spec 7.3): a product as a retailer sells it. Costco's
 *   warehouse and Costco.ca prices are two listings (channel), so they're
 *   stored separately (spec 10.4).
 * - retailer_product_matches (spec 7.3, 10.5): which listings may be
 *   compared with which product, and how. Rejected suggestions are kept so
 *   they aren't suggested again.
 * - retailer_price_observations (spec 7.4): an automated source writes one
 *   row per price state (observed_at = first seen, last_seen_at = latest
 *   seen); a manual or imported entry is its own row with its evidence.
 * - price_event_params: attribution thresholds, versioned with the rest.
 * - price_events.attribution_version: the attribution algorithm used (spec
 *   10.8: stored with each result).
 * - pricing:retail-prices: the BioSteel Shopify pull, daily.
 */
return new class extends Migration
{
    private const TASK = [
        'command' => 'pricing:retail-prices',
        'name' => 'Pricing: retailer prices',
        'description' => 'Reads the BioSteel Shopify store\'s variant prices (read-only) for Pricing Intelligence\'s retailer prices, and suggests matches from SKUs and barcodes. Daily.',
        'cron_expression' => '45 9 * * *',
    ];

    public function up(): void
    {
        Schema::create('retailer_listings', function (Blueprint $table) {
            $table->id();
            $table->string('retailer', 60);                     // display name: Costco, BioSteel Shopify, Well.ca…
            $table->string('channel', 10);                       // online, warehouse, store
            $table->string('provider', 20);                      // costco, shopify_bs, manual
            $table->string('retailer_product_id', 80)->nullable(); // Costco item number, Shopify variant ID…
            $table->string('url', 500)->nullable();
            $table->string('title');
            $table->string('sku', 80)->nullable();
            $table->string('form', 30)->nullable();
            $table->string('flavour', 80)->nullable();
            $table->string('gtin', 20)->nullable();
            $table->string('unit_basis', 10)->nullable();
            $table->unsignedInteger('units_per_pack')->nullable();
            $table->decimal('total_servings', 10, 2)->nullable();
            $table->decimal('total_volume_ml', 10, 2)->nullable();
            $table->decimal('net_weight_g', 10, 2)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['provider', 'retailer', 'channel', 'retailer_product_id'], 'uq_retailer_listing_key');
            $table->index('retailer');
            $table->index('sku');
            $table->index('gtin');
        });

        Schema::create('retailer_product_matches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->foreignId('retailer_listing_id')->constrained('retailer_listings')->cascadeOnDelete();
            $table->string('equivalence_type', 16);              // exact, equivalent_pack, related
            $table->string('match_status', 16);                  // verified, probable, needs_review, rejected
            $table->decimal('pack_ratio', 8, 4)->nullable();      // equivalent pack: retailer units ÷ Amazon units
            $table->string('suggested_by', 16)->nullable();       // sku, gtin, or null when added by hand
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['product_id', 'retailer_listing_id'], 'uq_retailer_match');
            $table->index(['match_status', 'equivalence_type']);
        });

        Schema::create('retailer_price_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('retailer_listing_id')->constrained('retailer_listings')->cascadeOnDelete();
            $table->dateTime('observed_at');                     // first seen at this price
            $table->dateTime('last_seen_at');                    // latest seen at it (= observed_at for an entry)
            $table->string('region', 10)->nullable();            // a province, or null for national
            $table->decimal('regular_price', 10, 2)->nullable();
            $table->decimal('promo_price', 10, 2)->nullable();
            $table->date('promo_start')->nullable();
            $table->date('promo_end')->nullable();
            $table->string('provider', 20);
            $table->string('evidence_type', 10);                 // api, feed, manual, import
            $table->string('evidence_url', 500)->nullable();
            $table->string('evidence_path')->nullable();         // a stored screenshot
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(['retailer_listing_id', 'observed_at'], 'retail_obs_listing_observed');
            $table->index('last_seen_at');
        });

        Schema::table('price_event_params', function (Blueprint $table) {
            $table->unsignedSmallInteger('retailer_window_hours')->default(72);  // spec 10.8
            $table->decimal('aged_share_pct', 5, 2)->default(25);              // [A] aged 90+ ÷ sellable on hand
            $table->unsignedInteger('aged_min_units')->default(10);            // [A]
            $table->unsignedSmallInteger('aged_lookback_days')->default(14);   // [A]
        });

        Schema::table('price_events', function (Blueprint $table) {
            $table->string('attribution_version', 8)->nullable()->after('candidates_json');
        });

        TaskRegistry::register(self::TASK);
    }

    public function down(): void
    {
        TaskRegistry::unregister(self::TASK['command']);

        Schema::table('price_events', fn (Blueprint $table) => $table->dropColumn('attribution_version'));
        Schema::table('price_event_params', fn (Blueprint $table) => $table->dropColumn(['retailer_window_hours', 'aged_share_pct', 'aged_min_units', 'aged_lookback_days']));

        foreach (['retailer_price_observations', 'retailer_product_matches', 'retailer_listings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
