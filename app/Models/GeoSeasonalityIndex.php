<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Computed, not raw — one row per (province, month-of-year), index relative to that province's own annual average. Feeds Marketplace Forecast's Sales-Out tab as a cross-check. */
class GeoSeasonalityIndex extends Model
{
    protected $table = 'geo_seasonality_index';

    public $timestamps = false;

    protected $fillable = ['province_code', 'month_of_year', 'seasonal_index', 'based_on_months', 'computed_at'];

    protected function casts(): array
    {
        return ['computed_at' => 'datetime'];
    }
}
