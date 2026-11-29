<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3, batch 1 (docs/phase-3-batch-1-plan.md): the PO tools' tables, as
 * the old app made them, on this app's PO lines (`amazon_po_lines`, Phase 1).
 *
 * - po_imports (the uploaded PO and forecast files), po_import_lines,
 *   po_import_forecast, po_sku_checks: PO Checker
 * - po_classification_params, po_line_classification, po_overrides,
 *   po_holiday_calendar: PO Classification
 * - warehouse_locations, seeded as the old app seeds it: PO Stats and the
 *   Cin7 export
 * - views: amazon_po_lines_latest is redefined with the old app's rule (the
 *   latest pull of each PO and ASIN, with the product name from any pull)
 *   so the classifier sees exactly what the old one saw; v_po_import_lines_latest
 *   and v_po_stats_source as in the old app
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('po_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('imported_at');
            $table->string('original_filename');
            $table->boolean('is_bulk')->default(false);
            $table->date('forecast_date')->nullable();
            $table->string('forecast_filename')->nullable();
            $table->timestamps();
        });
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('po_imports', function (Blueprint $table) {
                $table->binary('xls_blob')->nullable();
                $table->binary('forecast_xls_blob')->nullable();
            });
        } else {
            DB::statement('ALTER TABLE po_imports ADD xls_blob LONGBLOB NOT NULL, ADD forecast_xls_blob LONGBLOB NULL');
        }

        Schema::create('po_import_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained('po_imports')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_index');
            $table->string('po_number', 40)->nullable();
            $table->string('amazon_sku', 60);
            $table->string('cin7_sku', 60)->nullable();
            $table->string('asin', 20)->nullable();
            $table->text('product_name')->nullable();
            $table->string('ship_to_location', 60)->nullable();
            $table->date('window_start')->nullable();
            $table->date('window_end')->nullable();
            $table->integer('requested_qty')->default(0);
            $table->integer('accepted_qty')->default(0);
            $table->decimal('cost', 10, 2)->nullable();
            $table->boolean('is_caddy')->default(false);

            $table->unique(['import_id', 'amazon_sku', 'line_index'], 'uq_po_import_line');
            $table->index('amazon_sku');
            $table->index('ship_to_location');
            $table->index('window_start');
            $table->index('po_number');
        });

        Schema::create('po_import_forecast', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained('po_imports')->cascadeOnDelete();
            $table->string('asin', 20);
            $table->decimal('new_fcst', 12, 2)->default(0);
            $table->decimal('existing_sum', 12, 2)->default(0);
            $table->string('notes')->nullable();

            $table->unique(['import_id', 'asin']);
        });

        Schema::create('po_sku_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained('po_imports')->cascadeOnDelete();
            $table->string('amazon_sku', 60);
            $table->decimal('eligible_stock', 12, 2)->default(0);
            $table->boolean('can_fill')->default(false);
            $table->boolean('is_non_batch')->default(false);
            $table->json('batches')->nullable();
            $table->dateTime('checked_at');

            $table->unique(['import_id', 'amazon_sku'], 'uq_po_sku_check');
        });

        Schema::create('po_classification_params', function (Blueprint $table) {
            $table->id();
            $table->decimal('discount_threshold_pct', 6, 2)->default(-5.00);
            $table->unsignedSmallInteger('lead_days_threshold')->default(30);
            $table->string('replenishment_weekday', 10)->default('Monday');
            $table->unsignedSmallInteger('standard_cost_window_days')->default(90);
            $table->unsignedSmallInteger('standard_cost_min_lines')->default(5);
            $table->string('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('effective_from');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('po_line_classification', function (Blueprint $table) {
            $table->id();
            $table->string('po_number', 40);
            $table->string('asin', 20);
            $table->foreignId('parameter_version_id')->constrained('po_classification_params')->cascadeOnDelete();
            $table->decimal('discount_pct', 8, 2)->nullable();
            $table->unsignedSmallInteger('lead_days')->nullable();
            $table->string('order_weekday', 10)->nullable();
            $table->decimal('standard_cost_used', 10, 2)->nullable();
            $table->string('standard_cost_confidence', 10)->nullable();
            $table->string('line_classification', 20);
            $table->dateTime('computed_at');

            $table->unique(['po_number', 'asin', 'parameter_version_id'], 'uq_po_line_classification');
        });

        Schema::create('po_overrides', function (Blueprint $table) {
            $table->id();
            $table->string('po_number', 40);
            $table->string('override_type', 20)->nullable();
            $table->string('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('changed_at');

            $table->index('po_number');
        });

        Schema::create('po_holiday_calendar', function (Blueprint $table) {
            $table->id();
            $table->date('holiday_date')->unique();
            $table->string('description')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('warehouse_locations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 10);
            $table->boolean('is_bulk')->default(false);
            $table->string('company')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('address1')->nullable();
            $table->string('address2')->nullable();
            $table->string('city')->nullable();
            $table->string('province', 5)->nullable();
            $table->string('postal_code', 10)->nullable();
            $table->string('country', 2)->default('CA');

            $table->unique(['code', 'is_bulk']);
        });
        $this->seedWarehouses();

        DB::statement('DROP VIEW IF EXISTS v_po_stats_source');
        DB::statement('DROP VIEW IF EXISTS amazon_po_lines_latest');
        DB::statement(<<<'SQL'
            CREATE VIEW amazon_po_lines_latest AS
            SELECT
                l.id, l.legacy_id, l.source, l.po_number, l.asin, l.sku,
                COALESCE(l.product_name, pn.product_name) AS product_name,
                l.status, l.order_date, l.window_start, l.window_end, l.ship_to_location,
                l.requested_quantity, l.accepted_quantity, l.asn_quantity, l.received_quantity,
                l.cancelled_quantity, l.remaining_quantity, l.cost, l.currency, l.expected_date,
                l.cancellation_deadline, l.request_id, l.pulled_at, l.created_at
            FROM amazon_po_lines l
            INNER JOIN (
                SELECT po_number, asin, MAX(pulled_at) AS max_pulled_at
                FROM amazon_po_lines GROUP BY po_number, asin
            ) latest ON latest.po_number = l.po_number AND latest.asin = l.asin AND latest.max_pulled_at = l.pulled_at
            LEFT JOIN (
                SELECT po_number, asin, MAX(product_name) AS product_name
                FROM amazon_po_lines WHERE product_name IS NOT NULL AND product_name != ''
                GROUP BY po_number, asin
            ) pn ON pn.po_number = l.po_number AND pn.asin = l.asin
        SQL);

        DB::statement('DROP VIEW IF EXISTS v_po_import_lines_latest');
        DB::statement(<<<'SQL'
            CREATE VIEW v_po_import_lines_latest AS
            SELECT pil.id, pil.import_id, pil.line_index, pil.po_number, pil.amazon_sku, pil.cin7_sku,
                   pil.asin, pil.product_name, pil.ship_to_location, pil.window_start, pil.window_end,
                   pil.requested_qty, pil.accepted_qty, pil.cost, pil.is_caddy
            FROM po_import_lines pil
            WHERE pil.po_number IS NULL OR pil.po_number = ''
            UNION ALL
            SELECT t.id, t.import_id, t.line_index, t.po_number, t.amazon_sku, t.cin7_sku,
                   t.asin, t.product_name, t.ship_to_location, t.window_start, t.window_end,
                   t.requested_qty, t.accepted_qty, t.cost, t.is_caddy
            FROM (
                SELECT pil.*,
                       ROW_NUMBER() OVER (
                           PARTITION BY pil.po_number, pil.amazon_sku
                           ORDER BY pi.imported_at DESC, pil.import_id DESC, pil.id DESC
                       ) AS rn
                FROM po_import_lines pil
                JOIN po_imports pi ON pi.id = pil.import_id
                WHERE pil.po_number IS NOT NULL AND pil.po_number != ''
            ) t
            WHERE t.rn = 1
        SQL);

        DB::statement(<<<'SQL'
            CREATE VIEW v_po_stats_source AS
            SELECT
                vc.po_number,
                COALESCE(vc.sku, vc.asin) AS amazon_sku,
                vc.asin,
                vc.product_name,
                vc.ship_to_location,
                vc.order_date,
                vc.window_start,
                vc.window_end,
                vc.requested_quantity AS requested_qty,
                COALESCE(pil.accepted_qty, vc.accepted_quantity) AS accepted_qty,
                vc.cost,
                CASE WHEN pil.accepted_qty IS NOT NULL OR vc.source = 'seed_csv' THEN 1 ELSE 0 END AS has_confirmed_acceptance
            FROM amazon_po_lines_latest vc
            LEFT JOIN v_po_import_lines_latest pil
                ON pil.po_number = vc.po_number AND pil.amazon_sku = vc.sku
        SQL);
    }

    /** The old app's warehouse list (its seed migration, unchanged): Amazon's public FC addresses. */
    private function seedWarehouses(): void
    {
        $warehouses = [
            ['code' => 'YEG1', 'company' => 'AMAZON - NISKU', 'last' => 'YEG1 - Nisku, AB', 'bulk_last' => 'YEG1 Nisku, AB', 'address1' => '1440 39 Ave', 'city' => 'Leduc', 'province' => 'AB', 'postal_code' => 'T9E 0B4'],
            ['code' => 'YXU1', 'company' => 'AMAZON - ST THOMAS', 'last' => 'YXU1 - St Thomas, ON', 'bulk_last' => 'YXU1 St Thomas, ON', 'address1' => '11884 Sunset Dr.', 'city' => 'St. Thomas', 'province' => 'ON', 'postal_code' => 'N5P 0G9'],
            ['code' => 'YVR4', 'company' => 'AMAZON - TSAWWASSEN', 'last' => 'YVR4 - Tsawwassen, BC', 'bulk_last' => 'YVR4 Tsawwassen, BC', 'address1' => '4189 SALISH SEA WAY', 'city' => 'TSAWWASSEN', 'province' => 'BC', 'postal_code' => 'V4M 0B9'],
            ['code' => 'YYC4', 'company' => 'AMAZON- CALGARY', 'last' => 'YYC4 - CALGARY, AB', 'bulk_last' => 'YYC4 CALGARY, AB', 'address1' => '6635 106 AVE SE', 'city' => 'CALGARY', 'province' => 'AB', 'postal_code' => 'T2C 5X1'],
            ['code' => 'YYC6', 'company' => 'AMAZON - CALGARY SE', 'last' => 'YYC6 - Calgary, AB', 'bulk_last' => 'YYC6 Calgary, AB', 'address1' => '9705 68 ST SE', 'city' => 'Calgary', 'province' => 'AB', 'postal_code' => 'T2C 5V8'],
            ['code' => 'YHM1', 'company' => 'AMAZON - MOUNT HOPE', 'last' => 'YHM1 - MOUNT HOPE, ON', 'bulk_last' => 'YHM1 MOUNT HOPE, ON', 'address1' => '110 Aeropark Blvd', 'city' => 'MOUNT HOPE', 'province' => 'ON', 'postal_code' => 'L0R 1W1'],
            ['code' => 'YYZ7', 'company' => 'AMAZON - BOLTON', 'first' => 'Tannu YYZ7', 'last' => 'Bolton, ON', 'bulk_last' => 'YYZ7 Bolton, ON', 'address1' => '12724 Coleraine Drive', 'city' => 'Bolton', 'province' => 'ON', 'postal_code' => 'L7E 4L8'],
            ['code' => 'YOW3', 'company' => 'AMAZON- NEPEAN', 'last' => 'YOW3 - NEPEAN, ON', 'bulk_last' => 'YOW3 NEPEAN, ON', 'address1' => '222 Citigate Drive', 'city' => 'NEPEAN', 'province' => 'ON', 'postal_code' => 'K2J 7C7'],
            ['code' => 'YYZ4', 'company' => 'AMAZON - BRAMPTON', 'last' => 'YYZ4 - Brampton, ON', 'bulk_last' => 'YYZ4 Brampton, ON', 'address1' => '8050 HERITAGE ROAD', 'city' => 'Brampton', 'province' => 'ON', 'postal_code' => 'L6Y 0C9'],
            ['code' => 'YVR2', 'company' => 'AMAZON - DELTA', 'last' => 'YVR2 - Delta, BC', 'bulk_last' => 'YVR2 Delta, BC', 'address1' => '450 Derwent PL', 'city' => 'Delta', 'province' => 'BC', 'postal_code' => 'V3M 5Y9'],
            ['code' => 'YEG2', 'company' => 'AMAZON- ACHESON', 'last' => 'YEG2 - Acheson, AB', 'bulk_last' => 'YEG2 Acheson, AB', 'address1' => '27383 92 Ave', 'city' => 'Acheson', 'province' => 'AB', 'postal_code' => 'T7X 2X2'],
            ['code' => 'XYY4', 'company' => 'AMAZON - MILTON', 'first' => 'Tannu XYY4', 'last' => 'Milton, ON', 'bulk_last' => 'XYY4 Milton, ON', 'address1' => '10725 Louis St Laurent Ave', 'city' => 'Milton', 'province' => 'ON', 'postal_code' => 'L9E 2C7'],
        ];

        $rows = [];
        foreach ($warehouses as $w) {
            $rows[] = [
                'code' => $w['code'], 'is_bulk' => false, 'company' => $w['company'],
                'first_name' => $w['first'] ?? 'Tannu', 'last_name' => $w['last'],
                'address1' => $w['address1'], 'address2' => null, 'city' => $w['city'],
                'province' => $w['province'], 'postal_code' => $w['postal_code'], 'country' => 'CA',
            ];
            $rows[] = [
                'code' => $w['code'], 'is_bulk' => true, 'company' => $w['company'],
                'first_name' => 'BULK BUY -', 'last_name' => $w['bulk_last'],
                'address1' => $w['address1'], 'address2' => null, 'city' => $w['city'],
                'province' => $w['province'], 'postal_code' => $w['postal_code'], 'country' => 'CA',
            ];
        }

        DB::table('warehouse_locations')->insertOrIgnore($rows);

        // The old app's later fix (2026-11-02): a bulk buy contact's first name carries the location code, as in Cin7.
        foreach (DB::table('warehouse_locations')->where('is_bulk', true)->where('first_name', 'BULK BUY -')->get() as $row) {
            if (str_starts_with((string) $row->last_name, $row->code.' ')) {
                DB::table('warehouse_locations')->where('id', $row->id)->update([
                    'first_name' => 'BULK BUY - '.$row->code,
                    'last_name' => substr($row->last_name, strlen($row->code) + 1),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_po_stats_source');
        DB::statement('DROP VIEW IF EXISTS v_po_import_lines_latest');
        DB::statement('DROP VIEW IF EXISTS amazon_po_lines_latest');
        DB::statement('CREATE VIEW amazon_po_lines_latest AS SELECT l.* FROM amazon_po_lines l INNER JOIN (SELECT po_number, asin, MAX(id) AS max_id FROM amazon_po_lines GROUP BY po_number, asin) m ON m.max_id = l.id');
        foreach (['warehouse_locations', 'po_holiday_calendar', 'po_overrides', 'po_line_classification', 'po_classification_params', 'po_sku_checks', 'po_import_forecast', 'po_import_lines', 'po_imports'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
