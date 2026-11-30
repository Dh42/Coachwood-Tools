<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MktForecastAdjustment extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'asin', 'layer', 'period_start', 'period_end', 'adjustment_type', 'adjustment_value',
        'reason_code', 'note', 'is_active', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'is_active' => 'boolean',
        ];
    }
}
