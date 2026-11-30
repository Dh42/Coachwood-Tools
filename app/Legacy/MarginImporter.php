<?php

namespace App\Legacy;

use Illuminate\Support\Facades\DB;

/**
 * The margin tools' own tables from the old app (Phase 3, batch 2), IDs
 * preserved, an exact copy until the `margin` group moves: Net Realized
 * Price's deduction rates and settings, Net PPM's settings and cost
 * scenarios, and Deal Funding's logged asks.
 *
 * Not copied: the old app's nrp_cost_snapshots / nrp_cost_current, which
 * Phase 1's weekly costs replace. `product_cost_changes` is copied
 * separately (COST_CHANGES), because it belongs to Marketplace Forecast and
 * keeps being copied after the margin tools move, until batch 4.
 */
final class MarginImporter
{
    /** table => columns, id first */
    public const TABLES = [
        'nrp_deduction_rates' => ['id', 'rate_key', 'rate_pct', 'base_type', 'display_order', 'effective_from', 'reason', 'changed_by'],
        'nrp_params' => ['id', 'effective_from', 'owner', 'unit_basis', 'lump_sum_allocation_method', 'variance_threshold_pct', 'below_cogs_alert_enabled', 'reason', 'changed_by'],
        'ppm_params' => ['id', 'effective_from', 'owner', 'ppm_warning_threshold_pct', 'ppm_critical_threshold_pct', 'unsupported_ppm_critical', 'decline_rate_threshold_pct', 'min_shipped_units_window', 'reason', 'changed_by'],
        'ppm_cost_scenarios' => ['id', 'asin', 'proposed_new_cost', 'effective_from', 'is_active', 'reason', 'changed_by'],
        'deal_funding_asks' => ['id', 'asin', 'event_name', 'event_date', 'deal_price', 'funding_per_unit', 'cost_at_time', 'notes', 'created_by', 'created_at', 'updated_at'],
    ];

    public const COST_CHANGES = [
        'product_cost_changes' => ['id', 'asin', 'old_cost', 'new_cost', 'effective_date', 'expected_demand_impact', 'is_active', 'created_by', 'created_at'],
    ];

    /**
     * @param  array<string, list<string>>  $tables
     * @return array<string, array{read: int, new: int, updated: int, removed: int}>
     */
    public static function run(array $tables, bool $dryRun = false): array
    {
        $db = DB::connection();
        $db->beginTransaction();
        try {
            $report = (new TableMirror(DB::connection('legacy'), $db))->mirror($tables);
        } catch (\Throwable $e) {
            $db->rollBack();

            throw $e;
        }
        $dryRun ? $db->rollBack() : $db->commit();

        return $report;
    }
}
