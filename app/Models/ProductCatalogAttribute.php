<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['asin', 'parent_asin', 'is_parent', 'brand', 'product_type', 'servings_per_unit', 'status', 'first_seen_at', 'last_seen_at'])]
class ProductCatalogAttribute extends Model
{
    protected $table = 'product_catalog_attributes';

    protected $primaryKey = 'asin';

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'is_parent' => 'boolean',
            'servings_per_unit' => 'decimal:2',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'asin', 'asin');
    }
}
