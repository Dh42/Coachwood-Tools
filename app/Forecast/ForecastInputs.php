<?php

namespace App\Forecast;

use App\Amazon\Ingestion\Coverage;
use App\Amazon\Ingestion\Source;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the old forecast tools pulled from Amazon on every run, read from
 * this app's data instead (Phase 3, batch 4). Nothing here calls Amazon.
 *
 * - Sales: Phase 1's daily facts (`vendor-sales-daily`, the same Reports API
 *   report the old tools pulled), RETAIL in the MANUFACTURING view.
 * - Inventory: the daily facts' sellable on-hand units (`vendor-inventory-daily`).
 * - Open POs: `amazon_open_po_lines`, Amazon's open orders from the latest pull.
 *
 * B.1: missing data blocks a run. `missingSalesDays()` lists the days in a
 * window whose sales aren't usable in the ledger, and the tools refuse to
 * run, rather than dividing a short total by the full window.
 */
final class ForecastInputs
{
    /**
     * Ordered units per ASIN over the days [from, to].
     *
     * @return array<string, int>
     */
    public function orderedUnits(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return DB::table('amazon_asin_daily_facts')
            ->whereBetween('fact_date', [$from->toDateString(), $to->toDateString()])
            ->where('selling_program', 'RETAIL')->where('distributor_view', 'MANUFACTURING')
            ->whereNotNull('sales_observed_at')
            ->groupBy('asin')->selectRaw('asin, SUM(ordered_units) AS units')
            ->pluck('units', 'asin')->map(fn ($u) => (int) $u)->all();
    }

    /**
     * Days in [from, to] whose sales aren't usable (missing, quarantined or
     * never pulled).
     *
     * @return list<string>
     */
    public function missingSalesDays(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_keys(Coverage::blocking('sales_daily', Source::DAY, $from, $to));
    }

    /**
     * The freshest sellable on-hand units per ASIN with a fact in [from, to],
     * as the old tools took the freshest row of a 7-day inventory report.
     *
     * @return array<string, array{units: int, asOf: string}>
     */
    public function inventory(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('amazon_asin_daily_facts')
            ->whereBetween('fact_date', [$from->toDateString(), $to->toDateString()])
            ->where('selling_program', 'RETAIL')->where('distributor_view', 'MANUFACTURING')
            ->whereNotNull('inventory_observed_at')->whereNotNull('sellable_on_hand_units')
            ->orderBy('fact_date')
            ->get(['asin', 'fact_date', 'sellable_on_hand_units']);

        $out = [];
        foreach ($rows as $r) {
            $out[$r->asin] = ['units' => (int) $r->sellable_on_hand_units, 'asOf' => substr((string) $r->fact_date, 0, 10)];
        }

        return $out;
    }

    /**
     * Amazon's own average vendor lead time per ASIN, the latest reported in
     * [from, to] (spec 9.3 change 2: seeded from Amazon's reported lead time).
     *
     * @return array<string, float>
     */
    public function vendorLeadTimeDays(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('amazon_asin_daily_facts')
            ->whereBetween('fact_date', [$from->toDateString(), $to->toDateString()])
            ->where('selling_program', 'RETAIL')->where('distributor_view', 'MANUFACTURING')
            ->whereNotNull('vendor_lead_time_days')->where('vendor_lead_time_days', '>', 0)
            ->orderBy('fact_date')->get(['asin', 'vendor_lead_time_days']);

        $out = [];
        foreach ($rows as $r) {
            $out[$r->asin] = (float) $r->vendor_lead_time_days;
        }

        return $out;
    }

    /**
     * When the open POs were last published: the latest open-PO pull that
     * passed, or a quarantined one a person released. Read from the ledger,
     * not the table, so a pull that found no open POs still counts.
     */
    public function openOrdersPulledAt(): ?string
    {
        $at = DB::table('amazon_ingestion_coverage')->where('metric_family', 'open_purchase_orders')
            ->whereIn('status', Coverage::USABLE)->whereNotNull('published_at')->max('published_at');

        return $at === null ? null : substr((string) $at, 0, 19);
    }

    /**
     * Amazon's open POs as incoming events per ASIN, arriving the ship window's
     * end plus $arrivalDays (the old Stock Forecast's PO_LEAD_TIME_DAYS). Lines
     * with no ship window or no units are left out, as the old tool did.
     *
     * @return array<string, list<array{date: string, units: int}>>
     */
    public function openOrderArrivals(int $arrivalDays): array
    {
        $out = [];
        foreach (DB::table('amazon_open_po_lines')->whereNotNull('window_end')->where('requested_quantity', '>', 0)
            ->orderBy('id')->get(['asin', 'window_end', 'requested_quantity']) as $r) {
            $out[$r->asin][] = [
                'date' => CarbonImmutable::parse($r->window_end)->addDays($arrivalDays)->toDateString(),
                'units' => (int) $r->requested_quantity,
            ];
        }

        return $out;
    }
}
