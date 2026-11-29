<?php

namespace App\Pricing\Events;

use Illuminate\Support\Facades\DB;

/**
 * The price event thresholds in force (price_event_params, versioned with
 * effective_from: a change inserts a new row, spec 6.3).
 */
final class PriceEventParams
{
    public function __construct(
        public readonly int $id,
        public readonly float $logDropPct,
        public readonly float $alertDrop24hPct,
        public readonly float $alertMedianPct,
        public readonly float $closeWithinPct,
        public readonly int $maxAgeDays,
        public readonly int $medianWindowDays,
    ) {}

    /** The row in force today: the latest effective_from not in the future. */
    public static function current(): self
    {
        $row = DB::table('price_event_params')->where('effective_from', '<=', today()->toDateString())
            ->orderByDesc('effective_from')->orderByDesc('id')->firstOrFail();

        return new self((int) $row->id, (float) $row->log_drop_pct, (float) $row->alert_drop_24h_pct, (float) $row->alert_median_pct,
            (float) $row->close_within_pct, (int) $row->max_age_days, (int) $row->median_window_days);
    }
}
