<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NrpParams extends Model
{
    protected $table = 'nrp_params';

    public $timestamps = false;

    protected $fillable = [
        'effective_from', 'owner', 'unit_basis', 'lump_sum_allocation_method',
        'variance_threshold_pct', 'below_cogs_alert_enabled', 'reason', 'changed_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime',
            'below_cogs_alert_enabled' => 'boolean',
        ];
    }
}
