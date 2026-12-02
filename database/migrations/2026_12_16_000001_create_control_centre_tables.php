<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4, batch 1: the exception engine and the Control Centre (spec 7.6,
 * 11; docs/phase-4-plan.md). Every threshold is a versioned exception_params
 * column; each rule's shadow state is an incident_rules row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exception_params', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('exposure_window_days')->default(120);
            $table->unsignedSmallInteger('group_window_days')->default(14);
            $table->unsignedSmallInteger('clear_after_days')->default(7);
            $table->unsignedSmallInteger('shadow_days')->default(14);
            $table->unsignedSmallInteger('completeness_days')->default(7);
            $table->decimal('worsened_pct', 6, 2)->default(25);
            // Ranking, spec 11.3.
            $table->decimal('weight_exposure', 4, 2)->default(0.45);
            $table->decimal('weight_urgency', 4, 2)->default(0.30);
            $table->decimal('weight_quality', 4, 2)->default(0.15);
            $table->decimal('weight_irreversibility', 4, 2)->default(0.10);
            // Rules, spec 11.1.
            $table->decimal('undercut_pct', 6, 2)->default(2);
            $table->decimal('other_seller_probability', 4, 2)->default(0.5);
            $table->decimal('low_margin_warning_probability', 4, 2)->default(0.25);
            $table->decimal('low_margin_critical_probability', 4, 2)->default(0.5);
            $table->unsignedSmallInteger('stock_out_days')->default(14);
            $table->decimal('po_surge_pct', 6, 2)->default(50);
            $table->unsignedSmallInteger('po_surge_lookback_days')->default(7);
            $table->decimal('po_shortfall_po_pct', 6, 2)->default(60);
            $table->decimal('po_shortfall_demand_pct', 6, 2)->default(80);
            $table->unsignedSmallInteger('po_shortfall_weeks')->default(4);
            $table->decimal('divergence_pct', 6, 2)->default(30);
            $table->unsignedSmallInteger('divergence_weeks')->default(4);
            $table->unsignedSmallInteger('feed_grace_hours')->default(48);
            $table->string('reason', 255)->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('effective_from');
            $table->timestamps();
        });

        Schema::create('incident_rules', function (Blueprint $table) {
            $table->id();
            $table->string('rule_key', 40)->unique();
            $table->boolean('enabled')->default(true);
            $table->timestamp('shadow_started_at')->nullable();
            $table->timestamp('notifying_since')->nullable();
            $table->foreignId('notifying_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('asin', 20)->nullable();
            $table->foreignId('family_id')->nullable()->constrained('product_groups')->nullOnDelete();
            // Incidents without a product (a feed) group by this key.
            $table->string('subject_key', 80);
            $table->date('window_start');
            $table->date('window_end');
            $table->string('primary_type', 40);
            $table->string('status', 20)->default('open');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('realized_loss', 14, 2)->nullable();
            $table->decimal('weighted_exposure', 14, 2)->nullable();
            $table->decimal('gross_at_risk', 14, 2)->nullable();
            $table->decimal('rank_score', 6, 4)->nullable();
            $table->string('rule_version', 40);
            $table->foreignId('params_id')->nullable()->constrained('exception_params')->nullOnDelete();
            $table->boolean('in_shadow')->default(true);
            $table->timestamp('opened_at');
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution_note', 1000)->nullable();
            $table->timestamp('all_clear_since')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->decimal('notified_exposure', 14, 2)->nullable();
            $table->string('notified_types', 255)->nullable();
            $table->timestamps();

            $table->index(['status', 'subject_key']);
            $table->index('asin');
        });

        Schema::create('incident_signals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->constrained('incidents')->cascadeOnDelete();
            $table->string('signal_type', 40);
            $table->string('signal_key', 120);
            $table->string('rule_version', 40);
            $table->string('summary', 500);
            $table->timestamp('detected_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('cleared_at')->nullable();
            $table->decimal('realized_loss', 14, 2)->nullable();
            $table->decimal('weighted_exposure', 14, 2)->nullable();
            $table->decimal('gross_at_risk', 14, 2)->nullable();
            $table->decimal('urgency', 4, 3);
            $table->decimal('quality', 4, 3);
            $table->decimal('irreversibility', 4, 3);
            $table->json('evidence_json');
            $table->string('source_table', 64)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->timestamps();

            $table->unique(['incident_id', 'signal_key']);
            $table->index(['signal_type', 'cleared_at']);
        });

        Schema::create('incident_digests', function (Blueprint $table) {
            $table->id();
            $table->timestamp('sent_at');
            $table->unsignedInteger('recipients');
            $table->unsignedInteger('new_count');
            $table->unsignedInteger('worsened_count');
            $table->json('incident_ids');
            $table->boolean('is_test')->default(false);
        });

        Schema::create('control_centre_ai_summaries', function (Blueprint $table) {
            $table->id();
            $table->string('asin', 20)->unique();
            $table->char('content_hash', 64);
            $table->text('summary');
            $table->string('model', 80)->nullable();
            $table->timestamp('generated_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['control_centre_ai_summaries', 'incident_digests', 'incident_signals', 'incidents', 'incident_rules', 'exception_params'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
