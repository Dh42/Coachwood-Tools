<?php

namespace Tests\Feature\Legacy;

use App\Cutover\Cutover;
use App\Legacy\PlatformImporter;
use App\Models\ScheduledTask;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `legacy:import-purchase-orders` and `compare:purchase-orders` (Phase 3,
 * batch 1) against a made-up old database. Every value is invented.
 */
class ImportPurchaseOrdersTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = ['po_sku_checks', 'po_import_forecast', 'po_import_lines', 'po_imports', 'po_overrides', 'po_line_classification', 'po_classification_params', 'po_holiday_calendar', 'warehouse_locations'];

    protected function setUp(): void
    {
        parent::setUp();
        $schema = Schema::connection('legacy');
        $schema->dropIfExists('v_vc_po_lines_latest');
        DB::connection('legacy')->statement('DROP VIEW IF EXISTS v_vc_po_lines_latest');
        $schema->dropIfExists('vc_po_lines');
        foreach (self::OLD as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('warehouse_locations', function (Blueprint $t) {
            $t->id();
            $t->string('code');
            $t->boolean('is_bulk')->default(false);
            foreach (['company', 'first_name', 'last_name', 'address1', 'address2', 'city', 'province', 'postal_code'] as $c) {
                $t->string($c)->nullable();
            }
            $t->string('country')->default('CA');
        });
        $schema->create('po_holiday_calendar', function (Blueprint $t) {
            $t->id();
            $t->date('holiday_date');
            $t->string('description')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        $schema->create('po_classification_params', function (Blueprint $t) {
            $t->id();
            $t->decimal('discount_threshold_pct', 6, 2);
            $t->unsignedSmallInteger('lead_days_threshold');
            $t->string('replenishment_weekday');
            $t->unsignedSmallInteger('standard_cost_window_days');
            $t->unsignedSmallInteger('standard_cost_min_lines');
            $t->string('reason')->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
            $t->dateTime('effective_from');
            $t->timestamp('created_at')->nullable();
        });
        $schema->create('po_line_classification', function (Blueprint $t) {
            $t->id();
            $t->string('po_number');
            $t->string('asin');
            $t->unsignedBigInteger('parameter_version_id');
            $t->string('line_classification');
        });
        $schema->create('po_overrides', function (Blueprint $t) {
            $t->id();
            $t->string('po_number');
            $t->string('override_type')->nullable();
            $t->string('reason')->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
            $t->dateTime('changed_at');
        });
        $schema->create('po_imports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('uploaded_by')->nullable();
            $t->dateTime('imported_at');
            $t->string('original_filename');
            $t->boolean('is_bulk')->default(false);
            $t->date('forecast_date')->nullable();
            $t->string('forecast_filename')->nullable();
            $t->binary('xls_blob');
            $t->binary('forecast_xls_blob')->nullable();
            $t->timestamps();
        });
        $schema->create('po_import_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('import_id');
            $t->unsignedSmallInteger('line_index');
            $t->string('po_number')->nullable();
            $t->string('amazon_sku');
            $t->string('cin7_sku')->nullable();
            $t->string('asin')->nullable();
            $t->text('product_name')->nullable();
            $t->string('ship_to_location')->nullable();
            $t->date('window_start')->nullable();
            $t->date('window_end')->nullable();
            $t->integer('requested_qty')->default(0);
            $t->integer('accepted_qty')->default(0);
            $t->decimal('cost', 10, 2)->nullable();
            $t->boolean('is_caddy')->default(false);
        });
        $schema->create('po_import_forecast', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('import_id');
            $t->string('asin');
            $t->decimal('new_fcst', 12, 2)->default(0);
            $t->decimal('existing_sum', 12, 2)->default(0);
            $t->string('notes')->nullable();
        });
        $schema->create('po_sku_checks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('import_id');
            $t->string('amazon_sku');
            $t->decimal('eligible_stock', 12, 2)->default(0);
            $t->boolean('can_fill')->default(false);
            $t->boolean('is_non_batch')->default(false);
            $t->json('batches')->nullable();
            $t->dateTime('checked_at');
        });
        $schema->create('vc_po_lines', function (Blueprint $t) {
            $t->id();
            $t->string('source');
            $t->string('po_number');
            $t->string('asin');
            $t->string('sku')->nullable();
            $t->string('product_name')->nullable();
            $t->date('order_date')->nullable();
            $t->date('window_start')->nullable();
            $t->integer('requested_quantity')->default(0);
            $t->decimal('cost', 10, 2)->nullable();
            $t->dateTime('pulled_at');
        });
        DB::connection('legacy')->statement('CREATE VIEW v_vc_po_lines_latest AS SELECT * FROM vc_po_lines');

        $old = DB::connection('legacy');
        $old->table('warehouse_locations')->insert(['id' => 3, 'code' => 'YYZ9', 'company' => 'Made-up FC', 'province' => 'ON']);
        $old->table('po_classification_params')->insert(['id' => 1, 'discount_threshold_pct' => -5, 'lead_days_threshold' => 30, 'replenishment_weekday' => 'Monday',
            'standard_cost_window_days' => 90, 'standard_cost_min_lines' => 5, 'effective_from' => '2026-08-01 00:00:00', 'created_at' => '2026-08-01 00:00:00']);
        $old->table('po_overrides')->insert(['id' => 7, 'po_number' => 'PO-MADEUP-2', 'override_type' => 'born_to_run', 'reason' => 'made up', 'changed_at' => '2026-09-01 10:00:00']);
        $old->table('po_imports')->insert(['id' => 5, 'imported_at' => '2026-10-01 09:00:00', 'original_filename' => 'made-up.xls', 'xls_blob' => 'not really a spreadsheet']);
        $old->table('po_import_lines')->insert(['id' => 11, 'import_id' => 5, 'line_index' => 0, 'po_number' => 'PO-MADEUP-1', 'amazon_sku' => 'SKU-1', 'asin' => 'B0MADEUP01', 'requested_qty' => 12, 'accepted_qty' => 12, 'cost' => 9.5]);
        $old->table('po_sku_checks')->insert(['id' => 2, 'import_id' => 5, 'amazon_sku' => 'SKU-1', 'eligible_stock' => 40, 'can_fill' => true, 'batches' => '[{"batch":"B1","ok":true}]', 'checked_at' => '2026-10-01 09:05:00']);
        // Two Monday lines (algorithmic) and one Wednesday line (review queue).
        foreach ([['PO-MADEUP-1', '2026-08-17'], ['PO-MADEUP-2', '2026-08-24'], ['PO-MADEUP-3', '2026-08-26']] as $i => [$po, $date]) {
            $old->table('vc_po_lines')->insert(['source' => 'api', 'po_number' => $po, 'asin' => 'B0MADEUP01', 'order_date' => $date, 'window_start' => $date, 'requested_quantity' => 12, 'cost' => 9.5, 'pulled_at' => '2026-09-01 06:00:00']);
        }
        $old->table('po_line_classification')->insert([
            ['po_number' => 'PO-MADEUP-1', 'asin' => 'B0MADEUP01', 'parameter_version_id' => 1, 'line_classification' => 'algorithmic'],
            ['po_number' => 'PO-MADEUP-2', 'asin' => 'B0MADEUP01', 'parameter_version_id' => 1, 'line_classification' => 'algorithmic'],
            ['po_number' => 'PO-MADEUP-3', 'asin' => 'B0MADEUP01', 'parameter_version_id' => 1, 'line_classification' => 'review_queue'],
        ]);
    }

    public function test_it_copies_the_po_tables_and_the_classifier_matches_the_old_one(): void
    {
        $this->artisan('legacy:import-purchase-orders')->assertSuccessful();

        $this->assertSame('not really a spreadsheet', DB::table('po_imports')->value('xls_blob'));
        $this->assertSame(['PO-MADEUP-1', 12], [DB::table('po_import_lines')->value('po_number'), (int) DB::table('po_import_lines')->value('accepted_qty')]);
        $this->assertSame(['YYZ9'], DB::table('warehouse_locations')->pluck('code')->all(), 'The old app\'s list replaces the seed.');
        $this->assertSame('born_to_run', DB::table('po_overrides')->where('id', 7)->value('override_type'));

        $this->artisan('compare:purchase-orders')->expectsOutputToContain('Everything matches.')->assertSuccessful();
    }

    public function test_a_classifier_disagreement_is_reported(): void
    {
        $this->artisan('legacy:import-purchase-orders')->assertSuccessful();
        DB::connection('legacy')->table('po_line_classification')->where('po_number', 'PO-MADEUP-3')->update(['line_classification' => 'algorithmic']);

        $this->artisan('compare:purchase-orders')->expectsOutputToContain('1 section(s) differ.')->doesntExpectOutputToContain('PO-MADEUP')->assertFailed();
    }

    public function test_a_dry_run_saves_nothing_and_the_import_stops_after_the_move(): void
    {
        $this->artisan('legacy:import-purchase-orders', ['--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, DB::table('po_overrides')->count());

        Cutover::markMoved('purchase-orders');
        $this->artisan('legacy:import-purchase-orders')->assertFailed();
        $this->assertSame(0, DB::table('po_overrides')->count());
    }

    public function test_classify_runs_after_this_apps_po_pull(): void
    {
        $this->assertSame('0 11 * * *', ScheduledTask::where('command', 'po:classify')->sole()->cron_expression);
        $this->assertSame('50 10 * * *', ScheduledTask::where('command', 'legacy:import-purchase-orders')->sole()->cron_expression);
        $this->assertSame('0 11 * * *', PlatformImporter::SHIFTED_UNTIL_CUTOVER['po:classify']);
    }
}
