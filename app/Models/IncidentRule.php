<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One exception rule's state (spec 11.4): every rule starts in shadow, seen
 * by admins only, and notifies (the digest) once an admin switches it on
 * after its shadow days (docs/phase-4-plan.md, assumption 6).
 */
class IncidentRule extends Model
{
    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'shadow_started_at' => 'datetime', 'notifying_since' => 'datetime'];
    }

    public function switchedOnBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'notifying_by');
    }

    public function isNotifying(): bool
    {
        return $this->notifying_since !== null;
    }

    /** Whether an admin may switch it to notifying: its shadow days have passed. */
    public function canStartNotifying(ExceptionParams $params): bool
    {
        return ! $this->isNotifying() && $this->shadow_started_at !== null
            && $this->shadow_started_at->lte(now()->subDays($params->shadow_days));
    }

    /** @return array<string, self> rule key => row, one per known rule, created (in shadow) when missing */
    public static function forKeys(array $keys): array
    {
        $rows = static::whereIn('rule_key', $keys)->get()->keyBy('rule_key');
        foreach ($keys as $key) {
            if (! $rows->has($key)) {
                $rows[$key] = static::create(['rule_key' => $key, 'enabled' => true, 'shadow_started_at' => now()]);
            }
        }

        return $rows->all();
    }
}
