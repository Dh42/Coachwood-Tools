<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One row per (product, run_date) — upserted daily by stock-forecast:run, never edited otherwise. */
class StockForecast extends Model
{
    protected $table = 'stock_forecast';

    public $timestamps = false;

    protected $fillable = [
        'product_id', 'run_date', 'asin', 'sku', 'avg_daily_sales', 'current_inventory_units',
        'inventory_as_of_date', 'simple_days_of_stock', 'projected_stockout_date', 'next_po_arrival_date',
        'next_po_incoming_units', 'risk_status', 'fetch_error', 'created_at',
        'basis', 'forecast_run_id', 'forecast_daily_units', 'unconfirmed_po_units', 'avg30_risk_status', 'avg30_stockout_date',
    ];

    protected function casts(): array
    {
        return [
            // 'date:Y-m-d', not plain 'date' — confirmed by tracing Laravel's own
            // HasAttributes: a ":format" suffix resolves to the internal
            // 'custom_datetime' cast type, which isDateAttribute() does NOT
            // recognize, so setAttribute()'s normal fromDateTime() conversion is
            // skipped entirely and whatever raw value is assigned is stored
            // completely unprocessed. In practice that means: assign a 'Y-m-d'
            // string (as every write in this codebase already does via
            // ->toDateString()) and it's stored and matched consistently;
            // assign a bare Carbon/Carbon-castable instance instead and it
            // stores as a full 'Y-m-d H:i:s' string via implicit __toString(),
            // silently breaking equality lookups against rows written the other
            // way. Always assign run_date as ->toDateString() — never a bare
            // Carbon instance — anywhere this model is created or queried.
            // (Same underlying quirk exists on ScanRun's own run_date column.)
            'run_date' => 'date:Y-m-d',
            'avg_daily_sales' => 'float',
            'inventory_as_of_date' => 'date',
            'simple_days_of_stock' => 'float',
            'projected_stockout_date' => 'date',
            'next_po_arrival_date' => 'date',
            'created_at' => 'datetime',
            'forecast_run_id' => 'integer',
            'forecast_daily_units' => 'float',
            'avg30_stockout_date' => 'date',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
