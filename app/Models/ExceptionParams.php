<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * The exception engine's thresholds and ranking weights (spec 11.1, 11.3),
 * versioned: a change saves a new row, and each incident records the row
 * that opened it.
 */
class ExceptionParams extends Model
{
    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        $casts = ['effective_from' => 'datetime'];
        foreach (['exposure_window_days', 'group_window_days', 'clear_after_days', 'shadow_days', 'completeness_days', 'stock_out_days',
            'po_surge_lookback_days', 'po_shortfall_weeks', 'divergence_weeks', 'feed_grace_hours', 'deduction_baseline_months',
            'deduction_dispute_warn_days', 'deduction_dispute_window_days'] as $int) {
            $casts[$int] = 'integer';
        }
        foreach (['worsened_pct', 'weight_exposure', 'weight_urgency', 'weight_quality', 'weight_irreversibility', 'undercut_pct',
            'other_seller_probability', 'low_margin_warning_probability', 'low_margin_critical_probability', 'po_surge_pct',
            'po_shortfall_po_pct', 'po_shortfall_demand_pct', 'divergence_pct', 'deduction_jump_pct', 'deduction_jump_min_pts', 'deduction_min_amount'] as $float) {
            $casts[$float] = 'float';
        }

        return $casts;
    }

    public static function current(): self
    {
        return static::query()->where('effective_from', '<=', now())->orderByDesc('effective_from')->orderByDesc('id')->first()
            ?? throw new RuntimeException('No exception parameters: the Phase 4 batch 1 migration inserts the first row.');
    }

    /** A new version with $changes, the rest copied. */
    public function revise(array $changes, string $reason, ?int $userId): self
    {
        return static::create(array_merge(
            collect($this->getAttributes())->except(['id', 'created_at', 'updated_at', 'reason', 'changed_by', 'effective_from'])->all(),
            $changes,
            ['reason' => $reason, 'changed_by' => $userId, 'effective_from' => now()],
        ));
    }
}
