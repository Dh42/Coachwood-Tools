<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PoCoverageTarget extends Model
{
    protected $table = 'po_coverage_targets';

    protected $primaryKey = 'asin';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'asin', 'inferred_weeks', 'inferred_from_events', 'computed_at',
        'override_weeks', 'override_reason', 'override_by', 'override_at',
        'overstock_override_days', 'overstock_override_reason', 'overstock_override_by', 'overstock_override_at',
    ];

    protected function casts(): array
    {
        return [
            'computed_at' => 'datetime',
            'override_at' => 'datetime',
            'overstock_override_at' => 'datetime',
        ];
    }
}
