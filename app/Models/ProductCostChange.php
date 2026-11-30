<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Marketplace Forecast's cost-change log, written on its Cost watchlist tab
 * (Phase 3, batch 4) and read by Net Realized Price and the Net PPM watchlist
 * through App\Services\Ppm\CostWatchlist. Until the `forecast` group moves,
 * `legacy:import-cost-changes` copies the old app's table over this one.
 */
class ProductCostChange extends Model
{
    public $timestamps = false;

    protected $fillable = ['asin', 'old_cost', 'new_cost', 'effective_date', 'expected_demand_impact', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
        ];
    }
}
