<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4, batch 2: the Deductions Tracker and promotion actuals (spec 7.6,
 * 12.1, 12.2; docs/phase-4-plan.md).
 *
 * - remittances, remittance_lines: Amazon's payments and what each one paid
 *   or deducted, from the Finance Remittance API (2026-03-17) or, as the
 *   fallback, an upload of the Vendor Central export. Each line has a
 *   category, a dispute status and a note.
 * - deduction_rules: how a line is categorised, editable by an admin, since
 *   Amazon's descriptions aren't documented.
 * - promotion_performance, coupon_performance: the two reports, one row per
 *   promotion (or coupon) and ASIN.
 * - finance_pulls: one row per pull, for the page and the data reliability
 *   rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('remittances', function (Blueprint $table) {
            $table->id();
            // api:<uniquePaymentId> or upload:<payment number>.
            $table->string('source_key', 80)->unique();
            $table->string('source', 10); // api, upload
            $table->string('unique_payment_id', 40)->nullable()->index();
            $table->string('payment_number', 60)->nullable()->index();
            $table->date('payment_date');
            $table->decimal('payment_amount', 14, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('remittance_status', 20)->nullable(); // IN_PROGRESS, SUCCESSFUL, FAILED
            $table->string('payment_method', 40)->nullable();
            $table->unsignedInteger('line_count')->nullable();
            $table->string('vendor_codes', 120)->nullable();
            $table->timestamp('lines_fetched_at')->nullable();
            $table->foreignId('upload_id')->nullable();
            $table->timestamps();

            $table->index('payment_date');
        });

        Schema::create('deduction_rules', function (Blueprint $table) {
            $table->id();
            $table->string('field', 20); // description, invoice_type, invoice_number
            $table->string('match', 12)->default('contains'); // contains, starts_with
            $table->string('pattern', 80);
            $table->string('category', 20);
            // The Net Realized Price rate box a line counts toward, if any.
            $table->string('nrp_rate_key', 30)->nullable();
            $table->unsignedSmallInteger('priority')->default(100);
            $table->boolean('active')->default(true);
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('remittance_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('remittance_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('line_no');
            $table->string('invoice_number', 80)->nullable()->index();
            $table->date('invoice_date')->nullable();
            $table->string('invoice_type', 40)->nullable();
            $table->string('description', 255)->nullable();
            $table->string('payment_terms', 40)->nullable();
            $table->string('vendor_code', 20)->nullable();
            $table->string('po_number', 40)->nullable();
            // Amazon's figures as returned; amount is the line's total (negative for a deduction).
            $table->decimal('amount', 14, 2);
            $table->decimal('tax_amount', 14, 2)->nullable();
            $table->decimal('withholding_amount', 14, 2)->nullable();
            $table->decimal('terms_discount', 14, 2)->nullable();
            $table->decimal('amount_paid', 14, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('category', 20);
            $table->string('category_source', 10)->default('rule'); // rule, manual
            $table->foreignId('deduction_rule_id')->nullable()->constrained()->nullOnDelete();
            $table->string('nrp_rate_key', 30)->nullable();
            // Payments have none; a deduction starts undisputed.
            $table->string('dispute_status', 20)->nullable();
            $table->text('dispute_note')->nullable();
            $table->foreignId('dispute_updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dispute_updated_at')->nullable();
            $table->timestamps();

            $table->unique(['remittance_id', 'line_no']);
            $table->index(['category', 'dispute_status']);
        });

        Schema::create('deduction_uploads', function (Blueprint $table) {
            $table->id();
            $table->string('filename', 255);
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('remittance_count')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('finance_pulls', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20); // remittances, promotions, coupons
            $table->string('status', 12)->default('running'); // running, ok, empty, failed
            $table->date('window_from')->nullable();
            $table->date('window_to')->nullable();
            $table->json('counts')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();

            $table->index(['kind', 'status', 'finished_at']);
        });

        Schema::create('promotion_performance', function (Blueprint $table) {
            $table->id();
            $table->string('promotion_id', 64);
            $table->string('asin', 20);
            $table->string('promotion_name', 255)->nullable();
            $table->string('type', 20)->nullable(); // BEST_DEAL, LIGHTNING_DEAL, PRICE_DISCOUNT, …
            $table->string('status', 24)->nullable(); // APPROVED, CANCELED, …
            $table->string('creation_channel', 16)->nullable();
            $table->string('vendor_code', 20)->nullable();
            $table->string('funding_agreement_id', 40)->nullable();
            $table->timestamp('start_at')->nullable();
            $table->timestamp('end_at')->nullable();
            // The ASIN's own figures.
            $table->unsignedInteger('units_sold')->default(0);
            $table->decimal('revenue', 14, 2)->nullable();
            $table->decimal('amount_spent', 14, 2)->nullable();
            $table->unsignedInteger('glance_views')->nullable();
            $table->string('currency', 3)->nullable();
            // The whole promotion's figures, repeated on each of its ASINs.
            $table->unsignedInteger('promotion_units_sold')->nullable();
            $table->decimal('promotion_revenue', 14, 2)->nullable();
            $table->decimal('promotion_amount_spent', 14, 2)->nullable();
            $table->timestamp('amazon_updated_at')->nullable();
            $table->foreignId('finance_pull_id')->nullable();
            $table->timestamps();

            $table->unique(['promotion_id', 'asin']);
            $table->index(['asin', 'start_at']);
        });

        Schema::create('coupon_performance', function (Blueprint $table) {
            $table->id();
            $table->string('campaign_id', 64)->nullable();
            $table->string('coupon_id', 64);
            $table->string('asin', 20);
            $table->string('campaign_name', 255)->nullable();
            $table->string('coupon_name', 255)->nullable();
            $table->string('vendor_code', 20)->nullable();
            $table->boolean('is_subscribe_and_save')->default(false);
            $table->string('budget_type', 24)->nullable();
            $table->string('customer_segment', 60)->nullable();
            $table->boolean('once_per_customer')->nullable();
            $table->timestamp('start_at')->nullable();
            $table->timestamp('end_at')->nullable();
            $table->string('discount_type', 30)->nullable();
            $table->decimal('discount_amount', 10, 2)->nullable();
            // The coupon's figures (Amazon doesn't split them by ASIN), repeated on each of its ASINs.
            $table->unsignedInteger('clips')->nullable();
            $table->unsignedInteger('redemptions')->nullable();
            $table->decimal('total_discount', 14, 2)->nullable();
            $table->decimal('budget', 14, 2)->nullable();
            $table->decimal('budget_spent', 14, 2)->nullable();
            $table->decimal('budget_pct_used', 6, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->timestamp('amazon_updated_at')->nullable();
            $table->foreignId('finance_pull_id')->nullable();
            $table->timestamps();

            $table->unique(['coupon_id', 'asin']);
            $table->index(['asin', 'start_at']);
        });

        Schema::table('exception_params', function (Blueprint $table) {
            // Deduction anomaly (spec 11.1, the tenth rule).
            $table->decimal('deduction_jump_pct', 6, 2)->default(50);
            $table->decimal('deduction_jump_min_pts', 6, 2)->default(0.5);
            $table->unsignedSmallInteger('deduction_baseline_months')->default(6);
            $table->unsignedSmallInteger('deduction_dispute_warn_days')->default(21);
            $table->unsignedSmallInteger('deduction_dispute_window_days')->default(30);
            $table->decimal('deduction_min_amount', 10, 2)->default(250);
        });

        // Starting rules [A]: Amazon doesn't document its line descriptions,
        // so these are common Vendor Central wordings, checked in priority
        // order. An admin adds or changes them on the page; a line nothing
        // matches is "other" and listed there.
        $now = now();
        $rules = [
            ['description', 'contains', 'shortage', 'shortage', null, 10],
            ['invoice_number', 'contains', 'SCR', 'shortage', null, 11],
            ['description', 'contains', 'chargeback', 'chargeback', null, 20],
            ['description', 'contains', 'charge back', 'chargeback', null, 21],
            ['description', 'contains', 'compliance', 'chargeback', null, 22],
            ['description', 'contains', 'freight', 'co-op', 'freight', 30],
            ['description', 'contains', 'damage', 'co-op', 'damage', 31],
            ['description', 'contains', 'marketing', 'co-op', 'marketing', 32],
            ['description', 'contains', 'co-op', 'co-op', 'coop', 33],
            ['description', 'contains', 'coop', 'co-op', 'coop', 34],
            ['description', 'contains', 'accrual', 'co-op', 'coop', 35],
            ['description', 'contains', 'allowance', 'co-op', 'coop', 36],
            ['description', 'contains', 'return', 'return', null, 40],
            ['description', 'contains', 'RTV', 'return', null, 41],
            ['description', 'contains', 'advertising', 'advertising', null, 50],
            ['description', 'contains', 'sponsored', 'advertising', null, 51],
        ];
        DB::table('deduction_rules')->insert(array_map(fn ($r) => [
            'field' => $r[0], 'match' => $r[1], 'pattern' => $r[2], 'category' => $r[3], 'nrp_rate_key' => $r[4], 'priority' => $r[5],
            'active' => true, 'note' => 'Starting rule (Phase 4, batch 2)', 'created_at' => $now, 'updated_at' => $now,
        ], $rules));
    }

    public function down(): void
    {
        Schema::table('exception_params', function (Blueprint $table) {
            $table->dropColumn(['deduction_jump_pct', 'deduction_jump_min_pts', 'deduction_baseline_months', 'deduction_dispute_warn_days',
                'deduction_dispute_window_days', 'deduction_min_amount']);
        });
        foreach (['coupon_performance', 'promotion_performance', 'finance_pulls', 'remittance_lines', 'deduction_uploads', 'deduction_rules', 'remittances'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
