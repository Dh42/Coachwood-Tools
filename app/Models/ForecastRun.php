<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One demand model's weekly run (spec 9.1); results in forecast_result_asins and forecast_result_weeks. */
class ForecastRun extends Model
{
    const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'origin_date' => 'date', 'is_live' => 'boolean',
            'source_versions_json' => 'array', 'model_settings_json' => 'array',
        ];
    }

    public function params(): BelongsTo
    {
        return $this->belongsTo(ForecastParams::class, 'params_id');
    }
}
