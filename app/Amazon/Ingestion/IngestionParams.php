<?php

namespace App\Amazon\Ingestion;

use Illuminate\Support\Facades\DB;

/**
 * The ingestion thresholds in force (versioned in `ingestion_params`, spec 6.3).
 */
final class IngestionParams
{
    private function __construct(
        public readonly int $id,
        public readonly float $quarantineChangePct,
        public readonly float $quarantineMinUnits,
        public readonly int $provisionalDays,
        public readonly float $gateTolerancePct,
    ) {}

    public static function current(): self
    {
        $row = DB::table('ingestion_params')->where('effective_from', '<=', now())->orderByDesc('effective_from')->orderByDesc('id')->first()
            ?? DB::table('ingestion_params')->orderBy('effective_from')->first();

        return new self(
            (int) ($row->id ?? 0),
            (float) ($row->quarantine_change_pct ?? 20),
            (float) ($row->quarantine_min_units ?? 50),
            (int) ($row->provisional_days ?? 7),
            (float) ($row->gate_tolerance_pct ?? 0.5),
        );
    }
}
