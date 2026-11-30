<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3, batch 2: Net Realized Price, Net PPM Monitor and Deal Funding.
 *
 * The parameter and log tables are the old app's, unchanged, and copied from
 * it by `legacy:import-margin` until the `margin` group moves.
 * `product_cost_changes` belongs to Marketplace Forecast (batch 4); until
 * then `legacy:import-cost-changes` copies it and it is read-only here.
 *
 * The old app's `nrp_cost_snapshots` / `nrp_cost_current` (its own weekly
 * Data Kiosk pull) are replaced by `amazon_weekly_costs`, a view over
 * Phase 1's weekly costs with the old column names, so the ported tools
 * read the same figures from the one ingestion path (B.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nrp_deduction_rates', function (Blueprint $table) {
            $table->id();
            $table->string('rate_key', 30); // freight, damage, marketing, coop, early_pay
            $table->decimal('rate_pct', 6, 3);
            $table->string('base_type', 20)->default('gross'); // gross or running_remainder
            $table->unsignedTinyInteger('display_order')->default(0);
            $table->dateTime('effective_from');
            $table->string('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();

            $table->index(['rate_key', 'effective_from'], 'nrp_rate_key_effective');
        });

        Schema::create('nrp_params', function (Blueprint $table) {
            $table->id();
            $table->dateTime('effective_from');
            $table->string('owner', 20)->default('Marketplace');
            $table->string('unit_basis', 15)->default('received');
            $table->string('lump_sum_allocation_method', 20)->default('pro_rata_units');
            $table->decimal('variance_threshold_pct', 6, 2)->default(15);
            $table->boolean('below_cogs_alert_enabled')->default(true);
            $table->string('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('ppm_params', function (Blueprint $table) {
            $table->id();
            $table->dateTime('effective_from');
            $table->string('owner', 20)->default('Marketplace');
            $table->decimal('ppm_warning_threshold_pct', 6, 2)->default(15);
            $table->decimal('ppm_critical_threshold_pct', 6, 2)->default(5);
            $table->boolean('unsupported_ppm_critical')->default(true);
            $table->decimal('decline_rate_threshold_pct', 6, 2)->default(20);
            $table->unsignedInteger('min_shipped_units_window')->default(30);
            $table->string('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('ppm_cost_scenarios', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20);
            $table->decimal('proposed_new_cost', 10, 4);
            $table->dateTime('effective_from');
            $table->boolean('is_active')->default(true);
            $table->string('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();

            $table->index(['asin', 'is_active'], 'ppm_scenario_asin');
        });

        // New here (spec 12.5): the CRaP watchlist's ship-weight signal.
        // Versioned like ppm_params; kept apart so the copied ppm_params rows
        // stay an exact copy of the old app's until the move.
        Schema::create('ppm_watchlist_params', function (Blueprint $table) {
            $table->id();
            $table->dateTime('effective_from');
            // A product whose ship weight per dollar of Amazon's price is at or
            // above this is flagged "heavy for its price".
            $table->decimal('heavy_grams_per_dollar', 8, 2);
            $table->string('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
        });
        DB::table('ppm_watchlist_params')->insert([
            'effective_from' => now(), 'heavy_grams_per_dollar' => 100, 'reason' => 'Default (Phase 3, batch 2)',
        ]);

        Schema::create('deal_funding_asks', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20);
            $table->string('event_name', 120);
            $table->date('event_date');
            $table->decimal('deal_price', 10, 2);
            $table->decimal('funding_per_unit', 10, 2);
            $table->decimal('cost_at_time', 10, 2);
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['asin', 'event_date']);
        });

        Schema::create('product_cost_changes', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20);
            $table->decimal('old_cost', 10, 2)->nullable();
            $table->decimal('new_cost', 10, 2);
            $table->date('effective_date');
            $table->string('expected_demand_impact')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index('asin');
        });

        // The old nrp_cost_current's columns over Phase 1's weekly costs. A
        // week counts once the costs family has published it.
        DB::statement('DROP VIEW IF EXISTS amazon_weekly_costs');
        DB::statement('CREATE VIEW amazon_weekly_costs AS SELECT id, asin, week_start AS period_start, week_end AS period_end,
            shipped_units, shipped_revenue, shipped_cogs, contra_cogs_per_unit, contra_cogs AS effective_contra_cogs,
            asp AS average_selling_price, net_ppm, average_sales_discount, sales_discount AS effective_sales_discount,
            costs_quality AS quality, costs_observed_at AS pulled_at
            FROM amazon_asin_weekly_metrics WHERE costs_observed_at IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS amazon_weekly_costs');
        foreach (['product_cost_changes', 'deal_funding_asks', 'ppm_watchlist_params', 'ppm_cost_scenarios', 'ppm_params', 'nrp_params', 'nrp_deduction_rates'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
