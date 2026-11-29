<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Amazon fact tables (build spec 7.2; Phase 1 plan, section 1). Stored at
 * the grain Amazon sends: daily facts, weekly metrics, forecast vintages, PO
 * line snapshots, and Amazon's own weekly and monthly sales report.
 *
 * Every value column is nullable: unknown is not zero (B.1, B.2). Units are
 * signed: Amazon has returned negative net units for a real period (A.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('amazon_asin_daily_facts', function (Blueprint $table) {
            $table->id();
            $table->string('marketplace_id', 20);
            $table->string('vendor_code', 10)->default('ALL');
            $table->string('asin', 20);
            $table->date('fact_date');
            $table->string('selling_program', 16)->default('RETAIL');
            $table->string('distributor_view', 16)->default('MANUFACTURING');

            $table->integer('ordered_units')->nullable();
            $table->decimal('ordered_revenue', 12, 2)->nullable();
            $table->integer('shipped_units')->nullable();
            $table->decimal('shipped_revenue', 12, 2)->nullable();
            $table->decimal('shipped_cogs', 12, 2)->nullable();
            $table->integer('customer_returns')->nullable();

            $table->integer('sellable_on_hand_units')->nullable();
            $table->integer('unsellable_on_hand_units')->nullable();
            $table->integer('open_po_units')->nullable();
            $table->integer('aged_90_day_units')->nullable();
            $table->integer('unhealthy_units')->nullable();
            $table->integer('net_received_units')->nullable();
            $table->integer('unfilled_customer_ordered_units')->nullable();
            $table->decimal('procurable_oos_rate', 8, 4)->nullable();
            $table->decimal('sourceable_oos_rate', 8, 4)->nullable();
            $table->decimal('sell_through_rate', 8, 4)->nullable();
            $table->decimal('receive_fill_rate', 8, 4)->nullable();
            $table->decimal('vendor_confirmation_rate', 8, 4)->nullable();
            $table->decimal('vendor_lead_time_days', 8, 2)->nullable();
            $table->date('inventory_observed_for_date')->nullable();

            $table->foreignId('sales_request_id')->nullable()->constrained('amazon_report_requests')->nullOnDelete();
            $table->foreignId('inventory_request_id')->nullable()->constrained('amazon_report_requests')->nullOnDelete();
            $table->string('sales_quality', 20)->nullable();
            $table->string('inventory_quality', 20)->nullable();
            $table->timestamp('sales_observed_at')->nullable();
            $table->timestamp('inventory_observed_at')->nullable();

            $table->unique(['marketplace_id', 'vendor_code', 'asin', 'fact_date', 'selling_program', 'distributor_view'], 'daily_facts_key');
            $table->index(['fact_date', 'asin']);
        });

        Schema::create('amazon_asin_weekly_metrics', function (Blueprint $table) {
            $table->id();
            $table->string('marketplace_id', 20);
            $table->string('vendor_code', 10)->default('ALL');
            $table->string('asin', 20);
            $table->date('week_start');
            $table->date('week_end');

            // costs family (Data Kiosk; the old app's nrp_cost_*)
            $table->integer('shipped_units')->nullable();
            $table->decimal('shipped_revenue', 12, 2)->nullable();
            $table->decimal('shipped_cogs', 12, 2)->nullable();
            $table->decimal('contra_cogs', 12, 2)->nullable();
            $table->decimal('contra_cogs_per_unit', 10, 4)->nullable();
            $table->decimal('sales_discount', 12, 2)->nullable();
            $table->decimal('average_sales_discount', 10, 4)->nullable();
            $table->decimal('asp', 10, 4)->nullable();
            $table->decimal('net_ppm', 12, 6)->nullable();
            // traffic family (the old app's vc_traffic_*), percentages 0-100 as the old tools read them
            $table->unsignedInteger('glance_views')->nullable();
            $table->decimal('lost_featured_offer_pct', 7, 4)->nullable();
            $table->decimal('sourceable_roos_pct', 7, 4)->nullable();
            $table->decimal('sell_through_rate_pct', 9, 4)->nullable();
            // subscriptions family (the old app's vc_replenishment_*); point-in-time counts, never summed across weeks
            $table->unsignedInteger('active_subscriptions')->nullable();
            $table->integer('subscription_units')->nullable();
            $table->decimal('subscription_revenue', 12, 2)->nullable();
            $table->decimal('subscription_revenue_penetration_pct', 7, 4)->nullable();
            $table->decimal('subscription_not_delivered_oos_pct', 7, 4)->nullable();
            $table->decimal('subscription_oos_lost_revenue', 12, 2)->nullable();

            foreach (['costs', 'traffic', 'subscriptions'] as $family) {
                $table->foreignId("{$family}_request_id")->nullable()->constrained('amazon_report_requests')->nullOnDelete();
                $table->string("{$family}_quality", 20)->nullable();
                $table->timestamp("{$family}_observed_at")->nullable();
            }

            $table->unique(['marketplace_id', 'vendor_code', 'asin', 'week_start'], 'weekly_metrics_key');
            $table->index(['week_start', 'asin']);
        });

        Schema::create('amazon_forecast_vintages', function (Blueprint $table) {
            $table->id();
            $table->date('generation_date');
            $table->string('asin', 20);
            $table->date('target_week_start');
            $table->date('target_week_end');
            $table->string('selling_program', 20)->default('RETAIL');
            $table->unsignedSmallInteger('revision_number')->default(1);
            $table->decimal('mean_units', 10, 2)->nullable();
            $table->decimal('p70_units', 10, 2)->nullable();
            $table->decimal('p80_units', 10, 2)->nullable();
            $table->decimal('p90_units', 10, 2)->nullable();
            $table->foreignId('request_id')->nullable()->constrained('amazon_report_requests')->nullOnDelete();
            $table->timestamp('pulled_at');
            $table->char('payload_hash', 64);

            $table->unique(['generation_date', 'asin', 'target_week_start', 'selling_program', 'revision_number'], 'forecast_vintages_key');
            $table->index(['asin', 'generation_date']);
        });

        Schema::create('amazon_po_lines', function (Blueprint $table) {
            $table->id();
            // The old app's vc_po_lines id, for rows copied from it.
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->string('source', 20);
            $table->string('po_number', 40);
            $table->string('asin', 20);
            $table->string('sku', 60)->nullable();
            $table->string('product_name')->nullable();
            $table->string('status', 30)->nullable();
            $table->date('order_date')->nullable();
            $table->date('window_start')->nullable();
            $table->date('window_end')->nullable();
            $table->string('ship_to_location', 60)->nullable();
            $table->integer('requested_quantity')->nullable();
            $table->integer('accepted_quantity')->nullable();
            $table->integer('asn_quantity')->nullable();
            $table->integer('received_quantity')->nullable();
            $table->integer('cancelled_quantity')->nullable();
            $table->integer('remaining_quantity')->nullable();
            $table->decimal('cost', 10, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->date('expected_date')->nullable();
            $table->date('cancellation_deadline')->nullable();
            $table->foreignId('request_id')->nullable()->constrained('amazon_report_requests')->nullOnDelete();
            $table->timestamp('pulled_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['po_number', 'asin', 'id']);
            $table->index(['asin', 'order_date']);
        });

        // The latest snapshot of each PO line (spec 7.2: "a latest-state view, as today").
        // migrate:fresh drops tables but not views, so drop any left from before.
        DB::statement('DROP VIEW IF EXISTS amazon_po_lines_latest');
        DB::statement('CREATE VIEW amazon_po_lines_latest AS SELECT l.* FROM amazon_po_lines l INNER JOIN (SELECT po_number, asin, MAX(id) AS max_id FROM amazon_po_lines GROUP BY po_number, asin) m ON m.max_id = l.id');

        // Amazon's own weekly and monthly sales report, kept to reconcile the
        // daily rollups against (spec 7.2 note). selling_program is in the key (B.4).
        Schema::create('amazon_sales_period_reports', function (Blueprint $table) {
            $table->id();
            $table->string('marketplace_id', 20);
            $table->string('asin', 20);
            $table->string('period_type', 5);
            $table->date('period_start');
            $table->date('period_end');
            $table->string('selling_program', 16);
            $table->string('distributor_view', 16);
            $table->integer('ordered_units')->nullable();
            $table->decimal('ordered_revenue', 12, 2)->nullable();
            $table->integer('shipped_units')->nullable();
            $table->decimal('shipped_revenue', 12, 2)->nullable();
            $table->decimal('shipped_cogs', 12, 2)->nullable();
            $table->integer('customer_returns')->nullable();
            $table->string('currency', 3)->nullable();
            $table->foreignId('request_id')->nullable()->constrained('amazon_report_requests')->nullOnDelete();
            $table->timestamp('observed_at');

            $table->unique(['marketplace_id', 'asin', 'period_type', 'period_start', 'selling_program', 'distributor_view'], 'sales_period_reports_key');
            $table->index(['period_type', 'period_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('amazon_sales_period_reports');
        DB::statement('DROP VIEW IF EXISTS amazon_po_lines_latest');
        Schema::dropIfExists('amazon_po_lines');
        Schema::dropIfExists('amazon_forecast_vintages');
        Schema::dropIfExists('amazon_asin_weekly_metrics');
        Schema::dropIfExists('amazon_asin_daily_facts');
    }
};
