<?php

namespace App\Pricing\Alerts;

use App\Models\User;

/**
 * Who gets Pricing Intelligence's new alerts (Phase 2 plan, step 7). Until
 * the pricing group moves these are shadow alerts for review (decision
 * 2026-11-24: alerts go only to the super admin): PRICING_ALERTS_TO if set,
 * otherwise every active admin.
 */
final class Recipients
{
    /** @return list<string> */
    public static function emails(): array
    {
        $configured = array_values(array_filter(array_map('trim', explode(',', (string) config('pricing.alerts_to')))));
        if ($configured !== []) {
            return $configured;
        }

        return User::role('admin')->whereNull('disabled_at')->orderBy('email')->pluck('email')->all();
    }
}
