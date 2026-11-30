<?php

namespace App\Legacy;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The forecast tools' tables from the old app (Phase 3, batch 4), IDs
 * preserved, an exact copy until the `forecast` group moves: PO
 * Forecasting's settings, overrides, scenarios and runs, Marketplace
 * Forecast's settings, adjustments, ramps, end-of-life queue and runs, and
 * Stock Forecast's runs and Cin7 setting (spec 7.5: kept with full history,
 * so old forecasts can still be scored).
 *
 * Not copied: the old `mkt_amazon_forecast_snapshots` (Phase 1 copies it
 * into `amazon_forecast_vintages`), and the three Marketplace settings
 * nothing read (B.1). `product_cost_changes` has its own import
 * (`legacy:import-cost-changes`), which also stops when this group moves.
 */
final class ForecastImporter
{
    /** table => columns, id first, parents first */
    public const TABLES = [
        'po_forecast_params' => ['id', 'horizon_days', 'overstock_suppression_days', 'velocity_window_days', 'range_width_pct', 'default_coverage_weeks', 'min_events_for_inference', 'reason', 'changed_by', 'effective_from', 'created_at'],
        'po_forecast_runs' => ['id', 'parameter_version_id', 'run_at', 'asin_count'],
        'po_forecast_results' => ['id', 'run_id', 'asin', 'baseline_weekly_velocity', 'current_inventory_units', 'coverage_weeks_used', 'coverage_source', 'algorithmic_events_json', 'bulk_buy_units_in_horizon', 'total_units_low', 'total_units_mid', 'total_units_high', 'total_dollars_mid', 'is_overstock_suppressed', 'fetch_error'],
        'po_bulk_buy_scenarios' => ['id', 'asin', 'expected_date', 'expected_units', 'discount_pct', 'note', 'is_active', 'created_by', 'created_at'],
        'po_velocity_modifiers' => ['id', 'asin', 'adjustment_pct', 'effective_from', 'effective_to', 'reason', 'is_active', 'created_by', 'created_at'],
        'po_month_overrides' => ['id', 'asin', 'month_key', 'override_units', 'reason', 'is_active', 'created_by', 'created_at'],
        'mkt_forecast_params' => ['id', 'effective_from', 'owner', 'overstock_suppression_days', 'eol_no_po_weeks_threshold', 'is_confirmed', 'reason', 'changed_by'],
        'mkt_forecast_runs' => ['id', 'run_at', 'parameter_version_id', 'asin_count'],
        'mkt_forecast_results' => ['id', 'run_id', 'asin', 'layer', 'period_start', 'period_end', 'system_value', 'adjustment_value', 'approved_value', 'low_value', 'high_value', 'source_detail'],
        'mkt_forecast_adjustments' => ['id', 'asin', 'layer', 'period_start', 'period_end', 'adjustment_type', 'adjustment_value', 'reason_code', 'note', 'is_active', 'created_by', 'created_at'],
        'mkt_btr_ramp_profiles' => ['id', 'source_asin', 'label', 'week_number', 'units_pct_of_steady_state'],
        'mkt_new_product_ramps' => ['id', 'asin', 'launch_month', 'initial_monthly_units', 'ramp_profile_source_asin', 'ramp_period_months', 'steady_state_month', 'is_active', 'created_by', 'created_at'],
        'mkt_eol_candidates' => ['id', 'asin', 'detection_signal', 'detail', 'detected_at', 'status', 'reviewed_by', 'reviewed_at', 'successor_asin', 'end_date'],
        'stock_cin7_params' => ['id', 'min_days_to_expiry', 'effective_from', 'reason', 'changed_by'],
        'stock_forecast' => ['id', 'product_id', 'run_date', 'asin', 'sku', 'avg_daily_sales', 'current_inventory_units', 'inventory_as_of_date', 'simple_days_of_stock', 'projected_stockout_date', 'next_po_arrival_date', 'next_po_incoming_units', 'risk_status', 'fetch_error', 'created_at'],
    ];

    /** Keyed by ASIN, not id: replaced whole. */
    public const COVERAGE_TARGETS = ['asin', 'inferred_weeks', 'inferred_from_events', 'computed_at', 'override_weeks', 'override_reason', 'override_by', 'override_at',
        'overstock_override_days', 'overstock_override_reason', 'overstock_override_by', 'overstock_override_at'];

    /** @return array<string, array{read: int, new: int, updated: int, removed: int}> */
    public static function run(bool $dryRun = false): array
    {
        $legacy = DB::connection('legacy');
        $db = DB::connection();
        $db->beginTransaction();
        try {
            $report = (new TableMirror($legacy, $db))->mirror(self::TABLES);
            $report['po_coverage_targets'] = self::coverageTargets($legacy, $db);
        } catch (\Throwable $e) {
            $db->rollBack();

            throw $e;
        }
        $dryRun ? $db->rollBack() : $db->commit();

        return $report;
    }

    /** @return array{read: int, new: int, updated: int, removed: int} */
    private static function coverageTargets(ConnectionInterface $legacy, ConnectionInterface $db): array
    {
        $rows = $legacy->table('po_coverage_targets')->orderBy('asin')->get(self::COVERAGE_TARGETS)->map(fn ($r) => (array) $r)->all();
        $before = $db->table('po_coverage_targets')->pluck('asin')->flip();
        $after = collect($rows)->pluck('asin')->flip();
        $db->table('po_coverage_targets')->delete();
        foreach (array_chunk($rows, 500) as $chunk) {
            $db->table('po_coverage_targets')->insert($chunk);
        }

        return ['read' => count($rows), 'new' => $after->diffKeys($before)->count(), 'updated' => $after->intersectByKeys($before)->count(), 'removed' => $before->diffKeys($after)->count()];
    }
}
