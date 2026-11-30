<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['dimension_id', 'slug', 'name', 'sort_order'])]
class ProductGroup extends Model
{
    /**
     * Found issue 46: the copies of the group tables (Phase 1) have no
     * foreign keys, so the old app's cascade from a group to its members is
     * done here. Without it a deleted group's members stayed and still
     * counted in Amazon Sales Trends.
     */
    protected static function booted(): void
    {
        static::deleting(fn (ProductGroup $group) => $group->members()->delete());
    }

    public function dimension(): BelongsTo
    {
        return $this->belongsTo(ProductGroupDimension::class, 'dimension_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(ProductGroupMember::class, 'group_id');
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_group_members', 'group_id', 'asin', 'id', 'asin')
            ->withPivot('assigned_by', 'created_at');
    }
}
