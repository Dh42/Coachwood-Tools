<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Versioned classifier config — never edited in place; "current" = latest row whose effective_from has passed. */
class PoClassificationParams extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'discount_threshold_pct', 'lead_days_threshold', 'replenishment_weekday',
        'standard_cost_window_days', 'standard_cost_min_lines', 'reason', 'changed_by', 'effective_from',
    ];

    protected function casts(): array
    {
        return ['effective_from' => 'datetime'];
    }

    public function changedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
