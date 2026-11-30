<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One run of the backtest harness (spec 9.6); scores in forecast_backtest_scores and forecast_po_scores. */
class ForecastBacktest extends Model
{
    const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['origin_from' => 'date', 'origin_to' => 'date', 'context_json' => 'array', 'damped_alpha' => 'float'];
    }

    public function params(): BelongsTo
    {
        return $this->belongsTo(ForecastParams::class, 'params_id');
    }

    public static function latestOk(): ?self
    {
        return static::query()->where('status', 'ok')->orderByDesc('id')->first();
    }
}
