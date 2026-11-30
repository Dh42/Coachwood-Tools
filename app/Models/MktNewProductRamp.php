<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MktNewProductRamp extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'asin', 'launch_month', 'initial_monthly_units', 'ramp_profile_source_asin',
        'ramp_period_months', 'steady_state_month', 'is_active', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'launch_month' => 'date',
            'steady_state_month' => 'date',
            'is_active' => 'boolean',
        ];
    }
}
