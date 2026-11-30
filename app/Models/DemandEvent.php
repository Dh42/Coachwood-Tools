<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A week or more that isn't normal demand (spec 9.1 steps 1 and 5). */
class DemandEvent extends Model
{
    public const TYPES = ['deal', 'coupon', 'price_event', 'prime_day', 'other'];

    /** Known before they happen, so a forecast may use them (step 5). Price events and badges are only seen. */
    public const PLANNED_SOURCES = ['deal_funding', 'manual'];

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date', 'end_date' => 'date', 'confirmed_at' => 'datetime',
            'depth_pct' => 'float', 'expected_multiplier' => 'float',
        ];
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
