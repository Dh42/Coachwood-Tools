<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The ingestion ledger (build spec 7.1; Phase 1 plan, section 1). Every pull
 * from Amazon is one request row; each period it covers gets a coverage row
 * saying whether that period can be trusted; each published value that
 * changes gets a revision row. Run history stays in scheduled_task_runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('amazon_report_requests', function (Blueprint $table) {
            $table->id();
            $table->string('source_key', 40);
            // reports_api, data_kiosk, vendor_orders, replenishment, history_grab, legacy_import
            $table->string('source_system', 20);
            $table->string('report_type', 80)->nullable();
            $table->json('options_json')->nullable();
            $table->date('requested_from')->nullable();
            $table->date('requested_to')->nullable();
            $table->string('requested_grain', 10);
            $table->string('amazon_request_id', 100)->nullable();
            $table->string('document_id', 200)->nullable();
            // queued, submitted, failed, empty, done
            $table->string('status', 20)->default('queued');
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->string('error_code', 60)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->char('document_sha256', 64)->nullable();
            $table->string('document_path')->nullable();
            $table->string('parser_version', 20)->nullable();
            $table->unsignedInteger('row_count')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['source_key', 'id']);
        });

        Schema::create('amazon_ingestion_coverage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('amazon_report_requests')->cascadeOnDelete();
            $table->string('metric_family', 40);
            $table->date('period_start');
            $table->date('period_end');
            $table->string('expected_grain', 10);
            $table->unsignedInteger('observed_asins')->default(0);
            $table->unsignedInteger('valid_row_count')->default(0);
            $table->unsignedInteger('invalid_row_count')->default(0);
            // complete, provisional, partial, missing, quarantined
            $table->string('status', 20);
            $table->string('reason', 300)->nullable();
            // The period's unit total, compared with the next pull of the same period.
            $table->decimal('units_total', 14, 2)->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();

            $table->index(['metric_family', 'period_start', 'id']);
            $table->index(['status', 'metric_family']);
        });

        Schema::create('amazon_fact_revisions', function (Blueprint $table) {
            $table->id();
            $table->string('fact_table', 60);
            $table->char('fact_key_hash', 64);
            $table->string('asin', 20)->nullable();
            $table->date('period_start')->nullable();
            $table->string('field_name', 60);
            $table->string('old_value', 60)->nullable();
            $table->string('new_value', 60)->nullable();
            $table->foreignId('previous_request_id')->nullable()->constrained('amazon_report_requests')->nullOnDelete();
            $table->foreignId('replacement_request_id')->nullable()->constrained('amazon_report_requests')->nullOnDelete();
            $table->timestamp('detected_at');

            $table->index(['fact_table', 'fact_key_hash']);
            $table->index('detected_at');
        });

        // Versioned thresholds (spec 6.3): a change inserts a new row.
        Schema::create('ingestion_params', function (Blueprint $table) {
            $table->id();
            $table->timestamp('effective_from');
            $table->decimal('quarantine_change_pct', 5, 2);
            $table->decimal('quarantine_min_units', 10, 2);
            $table->unsignedSmallInteger('provisional_days');
            $table->decimal('gate_tolerance_pct', 5, 2);
            $table->string('note')->nullable();
            $table->timestamps();
        });

        DB::table('ingestion_params')->insert([
            'effective_from' => '2026-11-29 00:00:00',
            'quarantine_change_pct' => 20,
            'quarantine_min_units' => 50,
            'provisional_days' => 7,
            'gate_tolerance_pct' => 0.5,
            'note' => 'Spec defaults: 20% change quarantines (6.1); 0.5% gate (13).',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // The daily gate check against the old app (spec 13, Phase 1 gate).
        Schema::create('amazon_reconciliation_runs', function (Blueprint $table) {
            $table->id();
            $table->date('run_date');
            $table->string('family', 40);
            $table->unsignedInteger('matched_rows')->default(0);
            $table->unsignedInteger('within_tolerance')->default(0);
            $table->unsignedInteger('outside_tolerance')->default(0);
            $table->decimal('max_diff_pct', 10, 4)->nullable();
            // pass, fail, no_data
            $table->string('status', 10);
            $table->json('details_json')->nullable();
            $table->timestamps();

            $table->unique(['run_date', 'family']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('amazon_reconciliation_runs');
        Schema::dropIfExists('ingestion_params');
        Schema::dropIfExists('amazon_fact_revisions');
        Schema::dropIfExists('amazon_ingestion_coverage');
        Schema::dropIfExists('amazon_report_requests');
    }
};
