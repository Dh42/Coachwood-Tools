<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * algorithmic_events_json is array-cast — when writing it (Phase 2's
 * forecast engine), assign a plain PHP array, never json_encode() it
 * first. This exact mistake (pre-encoding before an array-cast setter,
 * which then encodes it *again*) was a real, long-standing bug in
 * ListingAudit::audited_attributes — see
 * listings:repair-double-encoded-audited-attributes and the context.md
 * entry documenting it.
 */
class PoForecastResult extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'run_id', 'asin', 'baseline_weekly_velocity', 'current_inventory_units', 'open_po_units', 'lead_time_days', 'coverage_weeks_used',
        'coverage_source', 'algorithmic_events_json', 'bulk_buy_units_in_horizon',
        'total_units_low', 'total_units_mid', 'total_units_high', 'total_dollars_mid',
        'is_overstock_suppressed', 'fetch_error',
    ];

    protected function casts(): array
    {
        return [
            'algorithmic_events_json' => 'array',
            'is_overstock_suppressed' => 'boolean',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PoForecastRun::class, 'run_id');
    }
}
