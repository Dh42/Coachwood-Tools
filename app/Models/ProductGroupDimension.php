<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['slug', 'name', 'sort_order'])]
class ProductGroupDimension extends Model
{
    public function groups(): HasMany
    {
        return $this->hasMany(ProductGroup::class, 'dimension_id')->orderBy('sort_order');
    }
}
