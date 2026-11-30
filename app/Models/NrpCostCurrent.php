<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Read-only: the `amazon_weekly_costs` view, Phase 1's weekly costs under
 * the old app's nrp_cost_current column names (one row per ASIN and
 * Sunday-to-Saturday week). Replaces the old app's own Data Kiosk pull.
 */
class NrpCostCurrent extends Model
{
    protected $table = 'amazon_weekly_costs';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'pulled_at' => 'datetime',
        ];
    }
}
