<?php

namespace App\Models;

use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * The Vendor Central (.ca) product list. Copied from the old app by
 * `legacy:import-products` until the `products` cutover group moves; then
 * edited here on the Products page (decision 2026-11-29).
 */
#[Fillable(['asin', 'sku', 'title', 'type', 'list_price', 'cost', 'cogs', 'active'])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'list_price' => 'decimal:2',
            'cost' => 'decimal:2',
            'cogs' => 'decimal:2',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    public function casePackHistory(): HasMany
    {
        return $this->hasMany(ProductCasePackHistory::class, 'asin', 'asin');
    }

    /** The case pack in effect today (latest effective_from not in the future), or null if none was ever set. */
    public function currentCasePack(): ?int
    {
        return $this->casePackHistory()
            ->whereDate('effective_from', '<=', now())
            ->orderByDesc('effective_from')
            ->value('case_pack');
    }

    public function catalogAttributes(): HasOne
    {
        return $this->hasOne(ProductCatalogAttribute::class, 'asin', 'asin');
    }

    public function groupMemberships(): HasMany
    {
        return $this->hasMany(ProductGroupMember::class, 'asin', 'asin');
    }

    public function listingEdits(): HasMany
    {
        return $this->hasMany(ListingEdit::class);
    }

    public function listingAudits(): HasMany
    {
        return $this->hasMany(ListingAudit::class);
    }

    public function latestListingAudit(): HasOne
    {
        return $this->hasOne(ListingAudit::class)->latestOfMany('checked_at');
    }

    public function imageAudits(): HasMany
    {
        return $this->hasMany(ImageAudit::class);
    }

    public function latestImageAudit(): HasOne
    {
        return $this->hasOne(ImageAudit::class)->latestOfMany('checked_at');
    }
}
