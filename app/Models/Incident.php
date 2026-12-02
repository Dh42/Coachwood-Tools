<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One problem on one product (or one feed), built from the signals of every
 * rule that fired on it in the same window (spec 11.2). Its three money
 * figures are each the largest of its open signals', never their sum.
 */
class Incident extends Model
{
    public const STATUSES = ['open', 'acknowledged', 'resolved'];

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'window_start' => 'date', 'window_end' => 'date', 'opened_at' => 'datetime', 'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime', 'all_clear_since' => 'datetime', 'notified_at' => 'datetime',
            'realized_loss' => 'float', 'weighted_exposure' => 'float', 'gross_at_risk' => 'float', 'rank_score' => 'float',
            'notified_exposure' => 'float', 'in_shadow' => 'boolean',
        ];
    }

    public function signals(): HasMany
    {
        return $this->hasMany(IncidentSignal::class)->orderByRaw('cleared_at IS NOT NULL')->orderByDesc('weighted_exposure')->orderBy('id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    /** @param  Builder<self>  $query */
    public function scopeUnresolved(Builder $query): void
    {
        $query->whereIn('status', ['open', 'acknowledged']);
    }

    /** @param  Builder<self>  $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->hasRole('admin')) {
            $query->where('in_shadow', false);
        }
    }
}
