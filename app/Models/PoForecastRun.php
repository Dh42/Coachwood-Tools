<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One PO forecast run. `simulator` is which simulator it used (`current`,
 * the old app's, or `corrected`, spec 9.3); `is_shadow` marks the run made
 * beside the live one for comparison. Pages and Sales-In read live runs only.
 */
class PoForecastRun extends Model
{
    public $timestamps = false;

    protected $fillable = ['parameter_version_id', 'run_at', 'asin_count', 'simulator', 'is_shadow'];

    protected function casts(): array
    {
        return ['run_at' => 'datetime', 'is_shadow' => 'boolean'];
    }

    /** @param  Builder<self>  $query */
    public function scopeLive(Builder $query): void
    {
        $query->where('is_shadow', false);
    }

    /** @param  Builder<self>  $query */
    public function scopeShadow(Builder $query): void
    {
        $query->where('is_shadow', true);
    }

    public function parameterVersion(): BelongsTo
    {
        return $this->belongsTo(PoForecastParams::class, 'parameter_version_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(PoForecastResult::class, 'run_id');
    }
}
