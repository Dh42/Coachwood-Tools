<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MktForecastResult extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'run_id', 'asin', 'layer', 'period_start', 'period_end',
        'system_value', 'adjustment_value', 'approved_value', 'low_value', 'high_value', 'source_detail',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(MktForecastRun::class, 'run_id');
    }
}
