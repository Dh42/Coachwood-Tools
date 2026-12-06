<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * The forecast engine's parameters (spec 9.1, 9.7), versioned: a change
 * saves a new row, and runs and backtests record the row they used.
 */
class ForecastParams extends Model
{
    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime',
            'event_depth_pct' => 'float', 'availability_floor' => 'float', 'availability_min' => 'float',
            'min_instock_weeks' => 'integer', 'min_history_weeks' => 'integer', 'seasonal_shrink' => 'float',
            'trend_cap_low' => 'float', 'trend_cap_high' => 'float', 'e13_decay' => 'float', 'damped_phi' => 'float',
            'damped_beta' => 'float', 'blend_amazon_weight' => 'float', 'large_event_factor' => 'float',
            'horizon_weeks' => 'integer', 'backtest_min_history_weeks' => 'integer',
            'gate_overall_pct' => 'float', 'gate_lead_time_pct' => 'float', 'gate_no_harm_pct' => 'float',
            'gate_bias_portfolio_pct' => 'float', 'gate_bias_family_pct' => 'float', 'gate_big_sellers_pct' => 'float',
            'major_family_revenue_pct' => 'float', 'gate_stability_runs' => 'integer', 'gate_po_pct' => 'float',
            'po_arrival_days' => 'integer', 'stock_horizon_days' => 'integer',
        ];
    }

    public static function current(): self
    {
        return static::query()->where('effective_from', '<=', now())->orderByDesc('effective_from')->orderByDesc('id')->first()
            ?? throw new RuntimeException('No forecast engine parameters: the batch 5 migration inserts the first row.');
    }

    /** @return list<float> */
    public function dampedAlphas(): array
    {
        return array_values(array_map('floatval', array_filter(array_map('trim', explode(',', (string) $this->damped_alphas)), 'is_numeric')));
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
