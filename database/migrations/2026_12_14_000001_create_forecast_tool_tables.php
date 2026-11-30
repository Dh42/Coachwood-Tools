<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3, batch 4: PO Forecasting, Marketplace Forecast and Stock Forecast
 * (decision 2026-11-29, "Phase 3 batch 4 scope").
 *
 * The old app's tables, kept with their history (spec 7.5: "keep and migrate
 * with full history"). `legacy:import-forecast` copies them, ids preserved,
 * until the `forecast` group moves. Changes from the old app:
 *
 * - `po_forecast_params` gains the corrected simulator's settings (spec 9.3,
 *   changes 1–3 and 9), which runs in shadow until Lesley switches
 *   `simulator` to `corrected`. `po_forecast_runs` records which simulator
 *   a run used and whether it was the shadow.
 * - `po_forecast_results` gains the corrected simulator's inputs: open PO
 *   units and the lead time used.
 * - `mkt_forecast_params` drops the blend weights, the in-stock censor floor
 *   and the band width: nothing read them (B.1, "no dead parameters").
 * - No `mkt_amazon_forecast_snapshots`: Amazon's forecast is Phase 1's
 *   `amazon_forecast_vintages`, pulled daily with revision numbers (B.1).
 * - `product_cost_changes` already exists (batch 2).
 * - `amazon_open_po_lines`: Amazon's open POs from the latest
 *   `open-purchase-orders` pull, replaced whole each time, for Stock
 *   Forecast (the old tool read them live).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('amazon_open_po_lines', function (Blueprint $table) {
            $table->id();
            $table->string('po_number', 40);
            $table->string('asin', 20);
            $table->string('sku', 60)->nullable();
            $table->string('status', 30)->nullable();
            $table->date('order_date')->nullable();
            $table->date('window_start')->nullable();
            $table->date('window_end')->nullable();
            $table->string('ship_to_location', 60)->nullable();
            $table->integer('requested_quantity')->nullable();
            $table->decimal('cost', 10, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->foreignId('request_id')->nullable()->constrained('amazon_report_requests')->nullOnDelete();
            $table->timestamp('pulled_at');

            $table->index('asin');
        });

        Schema::create('po_coverage_targets', function (Blueprint $table) {
            $table->string('asin', 20)->primary();
            $table->decimal('inferred_weeks', 6, 2)->nullable();
            $table->unsignedInteger('inferred_from_events')->nullable();
            $table->dateTime('computed_at')->nullable();
            $table->decimal('override_weeks', 6, 2)->nullable();
            $table->string('override_reason')->nullable();
            $table->foreignId('override_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('override_at')->nullable();
            $table->unsignedSmallInteger('overstock_override_days')->nullable();
            $table->string('overstock_override_reason')->nullable();
            $table->foreignId('overstock_override_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('overstock_override_at')->nullable();
        });

        Schema::create('po_bulk_buy_scenarios', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20);
            $table->date('expected_date');
            $table->unsignedInteger('expected_units');
            $table->decimal('discount_pct', 6, 2)->nullable();
            $table->string('note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['asin', 'is_active']);
        });

        Schema::create('po_forecast_params', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('horizon_days')->default(90);
            $table->unsignedSmallInteger('overstock_suppression_days')->default(90);
            $table->unsignedSmallInteger('velocity_window_days')->default(90);
            $table->decimal('range_width_pct', 5, 2)->default(25.00);
            $table->decimal('default_coverage_weeks', 6, 2)->default(4.00);
            $table->unsignedTinyInteger('min_events_for_inference')->default(5);
            // The corrected simulator (spec 9.3). `current` is the old app's.
            $table->string('simulator', 12)->default('current');
            $table->unsignedSmallInteger('default_lead_time_days')->default(21);
            $table->unsignedTinyInteger('reporting_lag_days')->default(3);
            $table->unsignedSmallInteger('open_po_arrival_days')->default(35);
            $table->string('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('effective_from');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('po_forecast_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parameter_version_id')->constrained('po_forecast_params')->cascadeOnDelete();
            $table->dateTime('run_at');
            $table->unsignedInteger('asin_count')->default(0);
            $table->string('simulator', 12)->default('current');
            $table->boolean('is_shadow')->default(false);

            $table->index(['is_shadow', 'run_at']);
        });

        Schema::create('po_forecast_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('po_forecast_runs')->cascadeOnDelete();
            $table->string('asin', 20);
            $table->decimal('baseline_weekly_velocity', 10, 2)->nullable();
            $table->integer('current_inventory_units')->nullable();
            $table->integer('open_po_units')->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->decimal('coverage_weeks_used', 6, 2)->nullable();
            $table->string('coverage_source', 10)->nullable();
            $table->text('algorithmic_events_json')->nullable();
            $table->integer('bulk_buy_units_in_horizon')->default(0);
            $table->integer('total_units_low')->nullable();
            $table->integer('total_units_mid')->nullable();
            $table->integer('total_units_high')->nullable();
            $table->decimal('total_dollars_mid', 12, 2)->nullable();
            $table->boolean('is_overstock_suppressed')->default(false);
            $table->string('fetch_error')->nullable();

            $table->unique(['run_id', 'asin']);
        });

        Schema::create('po_velocity_modifiers', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20);
            $table->decimal('adjustment_pct', 6, 2);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('reason')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['asin', 'is_active']);
        });

        Schema::create('po_month_overrides', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20);
            $table->char('month_key', 7);
            $table->integer('override_units');
            $table->string('reason')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['asin', 'month_key', 'is_active']);
        });

        Schema::create('mkt_forecast_adjustments', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20);
            $table->string('layer', 20);
            $table->date('period_start');
            $table->date('period_end');
            $table->string('adjustment_type', 10);
            $table->decimal('adjustment_value', 10, 2);
            $table->string('reason_code', 40);
            $table->string('note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['asin', 'layer']);
        });

        Schema::create('mkt_forecast_params', function (Blueprint $table) {
            $table->id();
            $table->dateTime('effective_from');
            $table->string('owner', 20)->default('Marketplace');
            $table->unsignedInteger('overstock_suppression_days')->default(90);
            $table->unsignedInteger('eol_no_po_weeks_threshold')->default(26);
            $table->boolean('is_confirmed')->default(true);
            $table->string('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('mkt_forecast_runs', function (Blueprint $table) {
            $table->id();
            $table->dateTime('run_at');
            $table->foreignId('parameter_version_id')->constrained('mkt_forecast_params');
            $table->unsignedInteger('asin_count')->default(0);
        });

        Schema::create('mkt_forecast_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('mkt_forecast_runs')->cascadeOnDelete();
            $table->string('asin', 20);
            $table->string('layer', 20);
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('system_value', 12, 2);
            $table->decimal('adjustment_value', 12, 2)->nullable();
            $table->decimal('approved_value', 12, 2);
            $table->decimal('low_value', 12, 2)->nullable();
            $table->decimal('high_value', 12, 2)->nullable();
            $table->string('source_detail')->nullable();

            $table->index('run_id');
            $table->index(['asin', 'period_start']);
        });

        Schema::create('mkt_btr_ramp_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('source_asin', 20);
            $table->string('label', 120);
            $table->unsignedSmallInteger('week_number');
            $table->decimal('units_pct_of_steady_state', 6, 2);

            $table->index('source_asin');
        });

        Schema::create('mkt_new_product_ramps', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20);
            $table->date('launch_month');
            $table->unsignedInteger('initial_monthly_units');
            $table->string('ramp_profile_source_asin', 20)->nullable();
            $table->unsignedTinyInteger('ramp_period_months')->default(3);
            $table->date('steady_state_month')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique('asin');
        });

        Schema::create('mkt_eol_candidates', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20);
            $table->string('detection_signal', 60);
            $table->string('detail')->nullable();
            $table->dateTime('detected_at')->useCurrent();
            $table->string('status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('successor_asin', 20)->nullable();
            $table->date('end_date')->nullable();

            $table->unique(['asin', 'detection_signal']);
            $table->index('status');
        });

        Schema::create('stock_forecast', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->date('run_date');
            $table->string('asin', 20);
            $table->string('sku', 40);
            $table->decimal('avg_daily_sales', 10, 3);
            $table->unsignedInteger('current_inventory_units');
            $table->date('inventory_as_of_date')->nullable();
            $table->decimal('simple_days_of_stock', 10, 1)->nullable();
            $table->date('projected_stockout_date')->nullable();
            $table->date('next_po_arrival_date')->nullable();
            $table->unsignedInteger('next_po_incoming_units')->nullable();
            $table->string('risk_status', 20);
            $table->string('fetch_error')->nullable();
            $table->dateTime('created_at');

            $table->unique(['product_id', 'run_date']);
        });

        Schema::create('stock_cin7_params', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('min_days_to_expiry')->default(120);
            $table->dateTime('effective_from');
            $table->string('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['stock_cin7_params', 'stock_forecast', 'mkt_eol_candidates', 'mkt_new_product_ramps', 'mkt_btr_ramp_profiles',
            'mkt_forecast_results', 'mkt_forecast_runs', 'mkt_forecast_params', 'mkt_forecast_adjustments',
            'po_month_overrides', 'po_velocity_modifiers', 'po_forecast_results', 'po_forecast_runs', 'po_forecast_params',
            'po_bulk_buy_scenarios', 'po_coverage_targets', 'amazon_open_po_lines'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
