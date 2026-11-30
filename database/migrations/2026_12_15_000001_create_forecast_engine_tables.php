<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3, batch 5: the new forecast engine (spec 9.1, 9.5 to 9.7).
 *
 * - forecast_params: versioned, like po_forecast_params. Every [A] number in
 *   spec 9.1 and 9.7 is a column, and the live demand model is one too.
 * - demand_events: weeks that aren't normal (deals, coupons, price drops,
 *   planned events). Filled from Pricing Intelligence and Deal Funding, or
 *   by hand (decision 2026-11-30).
 * - forecast_runs, forecast_result_asins, forecast_result_weeks: one run per
 *   model per week; every active ASIN gets a row, with numbers or a status.
 * - forecast_backtests, forecast_backtest_scores, forecast_po_scores: the
 *   backtest harness (spec 9.6), which the gates (9.7) and the ranges read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forecast_params', function (Blueprint $table) {
            $table->id();
            $table->string('live_model_key', 20)->default('flat90');
            // Step 1: a price event at least this deep makes a week not normal.
            $table->decimal('event_depth_pct', 5, 2)->default(8);
            // Step 2: stock-out correction.
            $table->decimal('availability_floor', 4, 2)->default(0.5);
            $table->decimal('availability_min', 4, 2)->default(0.4);
            $table->unsignedSmallInteger('min_instock_weeks')->default(8);
            $table->unsignedSmallInteger('min_history_weeks')->default(12);
            // Step 4: seasonality shrinkage (lambda).
            $table->decimal('seasonal_shrink', 4, 2)->default(0.5);
            // Step 7: trend cap.
            $table->decimal('trend_cap_low', 4, 2)->default(0.8);
            $table->decimal('trend_cap_high', 4, 2)->default(1.2);
            // Step 3: model settings.
            $table->decimal('e13_decay', 4, 2)->default(0.9);
            $table->decimal('damped_phi', 4, 2)->default(0.85);
            $table->decimal('damped_beta', 4, 2)->default(0.1);
            $table->string('damped_alphas', 60)->default('0.15,0.20,0.25,0.30');
            $table->string('blend_base_model', 20)->default('e13');
            $table->decimal('blend_amazon_weight', 4, 2)->default(0.3);
            // Step 5: an event factor at or above this is "large" and needs confirming once a model is live.
            $table->decimal('large_event_factor', 5, 2)->default(1.5);
            $table->unsignedSmallInteger('horizon_weeks')->default(26);
            $table->unsignedSmallInteger('backtest_min_history_weeks')->default(52);
            // Spec 9.7 gates, in percent.
            $table->decimal('gate_overall_pct', 5, 2)->default(7);
            $table->decimal('gate_lead_time_pct', 5, 2)->default(10);
            $table->decimal('gate_no_harm_pct', 5, 2)->default(3);
            $table->decimal('gate_bias_portfolio_pct', 5, 2)->default(5);
            $table->decimal('gate_bias_family_pct', 5, 2)->default(10);
            $table->decimal('gate_big_sellers_pct', 5, 2)->default(2);
            $table->decimal('major_family_revenue_pct', 5, 2)->default(10);
            $table->unsignedSmallInteger('gate_stability_runs')->default(4);
            $table->decimal('gate_po_pct', 5, 2)->default(10);
            $table->string('reason', 255)->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('effective_from');
            $table->timestamps();
        });

        Schema::create('demand_events', function (Blueprint $table) {
            $table->id();
            // One ASIN, or a whole family (a product_groups row in the family dimension).
            $table->string('asin', 20)->nullable();
            $table->unsignedBigInteger('family_group_id')->nullable();
            // deal, coupon, price_event, prime_day, other
            $table->string('event_type', 20);
            $table->date('start_date');
            $table->date('end_date');
            // price_monitor, deal_funding, manual
            $table->string('source', 20);
            $table->string('source_ref', 64)->nullable();
            $table->decimal('depth_pct', 5, 1)->nullable();
            // A person's expected lift; null means the family's measured past lift.
            $table->decimal('expected_multiplier', 5, 2)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['source', 'source_ref']);
            $table->index(['start_date', 'end_date']);
            $table->index('asin');
        });

        Schema::create('forecast_backtests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('params_id')->constrained('forecast_params');
            $table->date('origin_from')->nullable();
            $table->date('origin_to')->nullable();
            $table->unsignedSmallInteger('origin_count')->default(0);
            $table->unsignedInteger('asin_count')->default(0);
            // Spec 9.6 point 5: past data versions weren't saved.
            $table->string('label', 40)->default('retrospective reconstruction');
            $table->decimal('damped_alpha', 4, 2)->nullable();
            // ok, failed
            $table->string('status', 12);
            $table->string('message', 500)->nullable();
            // availability_check (the price monitor against Amazon's out-of-stock rate, where both
            // exist), major_families (revenue share at or above the gate's), top80 (ASIN count).
            $table->json('context_json')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('forecast_backtest_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backtest_id')->constrained('forecast_backtests')->cascadeOnDelete();
            $table->string('model_key', 20);
            $table->unsignedSmallInteger('horizon_weeks');
            // portfolio, top80, or family:<product_groups id>
            $table->string('scope', 40);
            $table->unsignedInteger('pairs');
            $table->decimal('actual_units', 14, 2);
            $table->decimal('wape', 10, 6)->nullable();
            $table->decimal('bias', 10, 6)->nullable();
            $table->decimal('under_error', 10, 6)->nullable();
            // flat90 over the same ASIN-origin pairs, so a model scored on fewer origins compares fairly.
            $table->decimal('benchmark_wape', 10, 6)->nullable();
            $table->decimal('benchmark_bias', 10, 6)->nullable();
            $table->decimal('benchmark_under_error', 10, 6)->nullable();
            // Actual over forecast, 10th and 90th percentile: the ranges.
            $table->decimal('q10_ratio', 10, 4)->nullable();
            $table->decimal('q90_ratio', 10, 4)->nullable();

            $table->index(['backtest_id', 'model_key']);
        });

        Schema::create('forecast_po_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backtest_id')->constrained('forecast_backtests')->cascadeOnDelete();
            // current, corrected, naive
            $table->string('simulator', 12);
            $table->unsignedSmallInteger('horizon_weeks');
            $table->unsignedInteger('runs');
            $table->unsignedInteger('asins');
            $table->decimal('actual_units', 14, 2);
            $table->decimal('unit_wape', 10, 6)->nullable();
            $table->decimal('count_error', 10, 6)->nullable();
            $table->decimal('timing_hit_share', 10, 6)->nullable();
        });

        Schema::create('forecast_runs', function (Blueprint $table) {
            $table->id();
            $table->string('model_key', 20);
            // The training cutoff: the last day of the last complete week used.
            $table->date('origin_date');
            $table->boolean('is_live')->default(false);
            $table->foreignId('params_id')->constrained('forecast_params');
            $table->foreignId('backtest_id')->nullable()->constrained('forecast_backtests')->nullOnDelete();
            // ok, source_incomplete
            $table->string('status', 20);
            $table->string('message', 500)->nullable();
            $table->unsignedInteger('asin_count')->default(0);
            $table->json('source_versions_json')->nullable();
            $table->json('model_settings_json')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['model_key', 'origin_date']);
        });

        Schema::create('forecast_result_asins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('forecast_runs')->cascadeOnDelete();
            $table->string('asin', 20);
            $table->unsignedBigInteger('family_group_id')->nullable();
            // ok, low_confidence, insufficient_history, ramp, no_amazon_forecast
            $table->string('status', 24);
            $table->unsignedSmallInteger('history_weeks')->default(0);
            $table->unsignedSmallInteger('usable_weeks')->default(0);
            // price_monitor, amazon_roos, mixed, none
            $table->string('availability_source', 16)->nullable();
            $table->json('notes_json')->nullable();

            $table->unique(['run_id', 'asin']);
        });

        Schema::create('forecast_result_weeks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('forecast_runs')->cascadeOnDelete();
            $table->string('asin', 20);
            $table->date('week_start');
            $table->decimal('mean_units', 12, 2);
            $table->decimal('low_units', 12, 2)->nullable();
            $table->decimal('high_units', 12, 2)->nullable();
            $table->decimal('event_factor', 6, 3)->nullable();
            $table->boolean('event_unconfirmed')->default(false);
            $table->decimal('amazon_mean', 10, 2)->nullable();
            $table->decimal('amazon_p70', 10, 2)->nullable();
            $table->decimal('amazon_p80', 10, 2)->nullable();
            $table->decimal('amazon_p90', 10, 2)->nullable();

            $table->unique(['run_id', 'asin', 'week_start']);
        });
    }

    public function down(): void
    {
        foreach (['forecast_result_weeks', 'forecast_result_asins', 'forecast_runs', 'forecast_po_scores', 'forecast_backtest_scores', 'forecast_backtests', 'demand_events', 'forecast_params'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
