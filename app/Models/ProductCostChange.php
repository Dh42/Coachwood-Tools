<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The old Marketplace Forecast's cost-change log. Read-only here: copied
 * from the old app by `legacy:import-cost-changes` until Marketplace
 * Forecast is rebuilt (Phase 3, batch 4).
 */
class ProductCostChange extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
        ];
    }
}
