<?php

namespace App\Services\PurchaseOrders;

use App\Models\PoForecastParams;
use Carbon\CarbonImmutable;

/**
 * What PoForecastService::compute() worked out, before anything is saved.
 *
 * `rows` is keyed by ASIN, one per ASIN, in the shape of a
 * `po_forecast_results` row without `run_id` (and with
 * `algorithmic_events_json` as a plain array): the old app's columns plus
 * `open_po_units` and `lead_time_days`, which only the corrected simulator
 * fills. `inference` is the coverage-target inference run() saves for a live
 * run: ASIN => inferred weeks (null when unreliable) and the event count.
 */
final readonly class PoForecastComputation
{
    /**
     * @param  array<string, array<string, mixed>>  $rows
     * @param  array<string, array{inferred_weeks: ?float, inferred_from_events: int}>  $inference
     */
    public function __construct(
        public string $simulator,
        public CarbonImmutable $today,
        public PoForecastParams $params,
        public array $rows,
        public array $inference,
    ) {}

    /** ASINs with a forecast (no fetch_error): the run's `asin_count`, as the old app counted it. */
    public function asinCount(): int
    {
        return count(array_filter($this->rows, fn (array $row) => $row['fetch_error'] === null));
    }
}
