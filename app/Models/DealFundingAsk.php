<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DealFundingAsk extends Model
{
    protected $fillable = ['asin', 'event_name', 'event_date', 'deal_price', 'funding_per_unit', 'cost_at_time', 'notes', 'created_by'];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'deal_price' => 'decimal:2',
            'funding_per_unit' => 'decimal:2',
            'cost_at_time' => 'decimal:2',
        ];
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'asin', 'asin');
    }
}
