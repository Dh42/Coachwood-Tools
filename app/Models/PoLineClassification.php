<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PoLineClassification extends Model
{
    protected $table = 'po_line_classification';

    public $timestamps = false;

    protected $fillable = [
        'po_number', 'asin', 'parameter_version_id', 'discount_pct', 'lead_days', 'order_weekday',
        'standard_cost_used', 'standard_cost_confidence', 'line_classification', 'computed_at',
    ];

    protected function casts(): array
    {
        return ['computed_at' => 'datetime'];
    }

    public function parameterVersion(): BelongsTo
    {
        return $this->belongsTo(PoClassificationParams::class, 'parameter_version_id');
    }
}
