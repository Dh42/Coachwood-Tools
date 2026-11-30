<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Versioned, never edited in place — the latest row per rate_key (by effective_from) is the current rate. See NrpService::currentRates(). */
class NrpDeductionRate extends Model
{
    protected $table = 'nrp_deduction_rates';

    public $timestamps = false;

    protected $fillable = ['rate_key', 'rate_pct', 'base_type', 'display_order', 'effective_from', 'reason', 'changed_by'];

    protected function casts(): array
    {
        return ['effective_from' => 'datetime'];
    }
}
