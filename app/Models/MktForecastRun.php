<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MktForecastRun extends Model
{
    public $timestamps = false;

    protected $fillable = ['run_at', 'parameter_version_id', 'asin_count'];

    protected function casts(): array
    {
        return ['run_at' => 'datetime'];
    }

    public function parameterVersion(): BelongsTo
    {
        return $this->belongsTo(MktForecastParams::class, 'parameter_version_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(MktForecastResult::class, 'run_id');
    }
}
