<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Marketplace Forecast's settings, versioned. The old app's blend weights,
 * in-stock censor floor and band width are gone: nothing read them (B.1).
 */
class MktForecastParams extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'effective_from', 'owner', 'overstock_suppression_days',
        'eol_no_po_weeks_threshold', 'is_confirmed', 'reason', 'changed_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime',
            'is_confirmed' => 'boolean',
        ];
    }
}
