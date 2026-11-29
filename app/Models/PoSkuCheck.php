<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Current known Cin7 eligibility state for one (import, SKU) — upserted on every check, not versioned. See the table's own migration for why. */
class PoSkuCheck extends Model
{
    protected $table = 'po_sku_checks';

    public $timestamps = false;

    protected $fillable = ['import_id', 'amazon_sku', 'eligible_stock', 'can_fill', 'is_non_batch', 'batches', 'checked_at'];

    protected function casts(): array
    {
        return [
            'eligible_stock' => 'float',
            'can_fill' => 'boolean',
            'is_non_batch' => 'boolean',
            'batches' => 'array',
            'checked_at' => 'datetime',
        ];
    }
}
