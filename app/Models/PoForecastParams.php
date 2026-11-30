<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PoForecastParams extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'horizon_days', 'overstock_suppression_days', 'velocity_window_days', 'range_width_pct',
        'default_coverage_weeks', 'min_events_for_inference', 'simulator', 'default_lead_time_days',
        'reporting_lag_days', 'open_po_arrival_days', 'reason', 'changed_by', 'effective_from',
    ];

    protected function casts(): array
    {
        return ['effective_from' => 'datetime'];
    }
}
