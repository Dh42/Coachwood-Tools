<?php

namespace App\Legacy;

use Illuminate\Support\Facades\DB;

/**
 * The PO tools' own tables from the old app (Phase 3, batch 1), IDs
 * preserved, an exact copy until the `purchase-orders` group moves: the
 * uploaded PO and forecast files and their lines, Cin7 checks,
 * classification parameters, overrides, holidays and warehouses.
 *
 * Not copied: `po_line_classification`, which po:classify computes here
 * from this app's PO lines; and the PO lines themselves, which Phase 1
 * pulls (`amazon_po_lines`).
 */
final class PurchaseOrdersImporter
{
    /** table => columns, parents first */
    public const TABLES = [
        'warehouse_locations' => ['id', 'code', 'is_bulk', 'company', 'first_name', 'last_name', 'address1', 'address2', 'city', 'province', 'postal_code', 'country'],
        'po_holiday_calendar' => ['id', 'holiday_date', 'description', 'created_at'],
        'po_classification_params' => ['id', 'discount_threshold_pct', 'lead_days_threshold', 'replenishment_weekday', 'standard_cost_window_days', 'standard_cost_min_lines', 'reason', 'changed_by', 'effective_from', 'created_at'],
        'po_overrides' => ['id', 'po_number', 'override_type', 'reason', 'changed_by', 'changed_at'],
        'po_imports' => ['id', 'uploaded_by', 'imported_at', 'original_filename', 'is_bulk', 'forecast_date', 'forecast_filename', 'xls_blob', 'forecast_xls_blob', 'created_at', 'updated_at'],
        'po_import_lines' => ['id', 'import_id', 'line_index', 'po_number', 'amazon_sku', 'cin7_sku', 'asin', 'product_name', 'ship_to_location', 'window_start', 'window_end', 'requested_qty', 'accepted_qty', 'cost', 'is_caddy'],
        'po_import_forecast' => ['id', 'import_id', 'asin', 'new_fcst', 'existing_sum', 'notes'],
        'po_sku_checks' => ['id', 'import_id', 'amazon_sku', 'eligible_stock', 'can_fill', 'is_non_batch', 'batches', 'checked_at'],
    ];

    /** The uploaded files are up to a few hundred KB each: small batches keep one upsert under the max packet. */
    private const CHUNK_SIZES = ['po_imports' => 5];

    /** @return array<string, array{read: int, new: int, updated: int, removed: int}> */
    public static function run(bool $dryRun = false): array
    {
        $db = DB::connection();
        $db->beginTransaction();
        try {
            $report = (new TableMirror(DB::connection('legacy'), $db, 250, self::CHUNK_SIZES))->mirror(self::TABLES);
        } catch (\Throwable $e) {
            $db->rollBack();

            throw $e;
        }
        $dryRun ? $db->rollBack() : $db->commit();

        return $report;
    }
}
