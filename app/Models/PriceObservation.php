<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Amazon.ca page check for one product in one province (spec 7.4).
 * Replaces the old app's PriceCheck. Until the scanner switches (end of
 * Phase 3), every row is copied from the old app (source = old_app).
 *
 * - status: what the page showed (ok, no_offer, unavailable, fetch_failed,
 *   parse_failed, blocked)
 * - evaluation: the old app's judgement of the price (ok, discounted,
 *   belowcost, nooffer, blocked, nodata), which the ported pages read
 */
class PriceObservation extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'scan_run_id', 'product_id', 'province_code', 'observed_at', 'source', 'status', 'evaluation',
        'price', 'page_list_price', 'seller', 'delivery_text', 'delivery_days', 'discount_pct', 'over_cost_pct',
        'sns_price', 'availability_text', 'deal_badge', 'promo_text', 'coupon_text',
    ];

    protected function casts(): array
    {
        return [
            'observed_at' => 'datetime',
            'price' => 'decimal:2',
            'page_list_price' => 'decimal:2',
            'sns_price' => 'decimal:2',
            'discount_pct' => 'decimal:1',
            'over_cost_pct' => 'decimal:1',
        ];
    }

    public function scanRun(): BelongsTo
    {
        return $this->belongsTo(ScanRun::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
