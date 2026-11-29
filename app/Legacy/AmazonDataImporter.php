<?php

namespace App\Legacy;

use App\Amazon\Ingestion\FactWriter;
use App\Amazon\Ingestion\IngestionParams;
use App\Amazon\Ingestion\Sources\AmazonForecast;
use App\Amazon\Ingestion\Sources\WeeklyMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Copies the old app's Amazon data into the Phase 1 fact tables (spec
 * 14.1; Phase 1 plan, section 1). Some of it can't be fetched again:
 * Amazon's weekly report reaches back 49 days and its forecast has no
 * history, so the old database is the only copy.
 *
 * - amazon_vendor_sales (weekly and monthly) => amazon_sales_period_reports
 * - nrp_cost_current, vc_traffic_current, vc_replenishment_current => one
 *   family each of amazon_asin_weekly_metrics, whole Sunday-to-Saturday
 *   weeks only (found issue 39)
 * - mkt_amazon_forecast_snapshots => amazon_forecast_vintages
 * - vc_po_lines => amazon_po_lines (old id kept in legacy_id)
 *
 * Each table is one ledger request (source_system legacy_import), with
 * coverage for every period it fills, so the completeness gate sees the
 * history. A period this app has already pulled from Amazon itself is left
 * alone: the import never overwrites the new app's own data. Re-running is
 * safe; a value the old app restated is updated with a revision row.
 *
 * Reads the old database only. Prints counts only.
 */
final class AmazonDataImporter
{
    private const CHUNK = 2000;

    /** Old columns => new weekly metrics columns, per family. */
    public const WEEKLY = [
        'costs' => ['table' => 'nrp_cost_current', 'family' => 'weekly_costs', 'units' => 'shipped_units', 'columns' => [
            'shipped_units' => 'shipped_units', 'shipped_revenue' => 'shipped_revenue', 'shipped_cogs' => 'shipped_cogs',
            'contra_cogs' => 'effective_contra_cogs', 'contra_cogs_per_unit' => 'contra_cogs_per_unit',
            'sales_discount' => 'effective_sales_discount', 'average_sales_discount' => 'average_sales_discount',
            'asp' => 'average_selling_price', 'net_ppm' => 'net_ppm',
        ]],
        'traffic' => ['table' => 'vc_traffic_current', 'family' => 'weekly_traffic', 'units' => 'glance_views', 'columns' => [
            'glance_views' => 'glance_views', 'lost_featured_offer_pct' => 'lost_featured_offer_pct',
            'sourceable_roos_pct' => 'sourceable_roos_pct', 'sell_through_rate_pct' => 'sell_through_rate_pct',
        ]],
        'subscriptions' => ['table' => 'vc_replenishment_current', 'family' => 'weekly_subscriptions', 'units' => 'subscription_units', 'columns' => [
            'active_subscriptions' => 'active_subscriptions', 'subscription_units' => 'shipped_subscription_units',
            'subscription_revenue' => 'total_subscriptions_revenue', 'subscription_revenue_penetration_pct' => 'revenue_penetration_pct',
            'subscription_not_delivered_oos_pct' => 'not_delivered_due_to_oos_pct', 'subscription_oos_lost_revenue' => 'lost_revenue_due_to_oos',
        ]],
    ];

    private readonly ConnectionInterface $legacy;

    public function __construct(private readonly FactWriter $writer)
    {
        $this->legacy = DB::connection('legacy');
    }

    /** @return array<string, array{read: int, written: int, skipped: int, periods: int}> */
    public function run(): array
    {
        $report = ['amazon_vendor_sales' => $this->salesReports()];
        foreach (self::WEEKLY as $family => $spec) {
            $report[$spec['table']] = $this->weekly($family, $spec);
        }
        $report['mkt_amazon_forecast_snapshots'] = $this->forecasts();
        $report['vc_po_lines'] = $this->poLines();

        return $report;
    }

    /** @return array{read: int, written: int, skipped: int, periods: int} */
    private function salesReports(): array
    {
        $requestId = $this->request('amazon_vendor_sales', 'WEEK');
        $own = $this->ownPeriods('sales_weekly_report');
        $counts = ['read' => 0, 'written' => 0, 'skipped' => 0, 'periods' => 0];
        $weekTotals = [];

        $this->legacy->table('amazon_vendor_sales')->orderBy('id')->chunkById(self::CHUNK, function ($rows) use ($requestId, $own, &$counts, &$weekTotals) {
            foreach ($rows->groupBy(fn ($r) => $r->period_type.'|'.substr((string) $r->period_start, 0, 10).'|'.$r->selling_program.'|'.$r->distributor_view.'|'.$r->marketplace_id) as $group) {
                $first = $group->first();
                $start = substr((string) $first->period_start, 0, 10);
                $counts['read'] += $group->count();
                if ($first->period_type === 'week' && isset($own[$start])) {
                    $counts['skipped'] += $group->count();

                    continue;
                }
                $values = [];
                foreach ($group as $r) {
                    $values[$r->asin] = [
                        'period_end' => substr((string) $r->period_end, 0, 10),
                        'ordered_units' => (int) $r->ordered_units, 'ordered_revenue' => (float) $r->ordered_revenue,
                        'shipped_units' => (int) $r->shipped_units, 'shipped_revenue' => (float) $r->shipped_revenue,
                        'shipped_cogs' => (float) $r->shipped_cogs, 'customer_returns' => (int) $r->customer_returns,
                        'currency' => $r->currency,
                    ];
                    if ($first->period_type === 'week' && $first->distributor_view === 'MANUFACTURING') {
                        $weekTotals[$start] = [
                            'end' => substr((string) $r->period_end, 0, 10),
                            'units' => ($weekTotals[$start]['units'] ?? 0) + (int) $r->ordered_units,
                            'rows' => ($weekTotals[$start]['rows'] ?? 0) + 1,
                        ];
                    }
                }
                $this->writer->upsert('amazon_sales_period_reports', [
                    'marketplace_id' => $first->marketplace_id, 'period_type' => $first->period_type, 'period_start' => $start,
                    'selling_program' => $first->selling_program, 'distributor_view' => $first->distributor_view,
                ], $values, ['request' => 'request_id', 'quality' => null, 'observed' => 'observed_at'], $requestId, null);
                $counts['written'] += count($values);
            }
        });

        foreach ($weekTotals as $start => $t) {
            $this->coverage($requestId, 'sales_weekly_report', 'WEEK', $start, $t['end'], $t['rows'], $t['units']);
        }
        $counts['periods'] = count($weekTotals);
        $this->finish($requestId, $counts['read']);

        return $counts;
    }

    /**
     * @param  array{table: string, family: string, units: string, columns: array<string, string>}  $spec
     * @return array{read: int, written: int, skipped: int, periods: int}
     */
    private function weekly(string $family, array $spec): array
    {
        $requestId = $this->request($spec['table'], 'WEEK');
        $own = $this->ownPeriods($spec['family']);
        $counts = ['read' => 0, 'written' => 0, 'skipped' => 0, 'periods' => 0];

        $weeks = $this->legacy->table($spec['table'])->select('period_start')->distinct()->orderBy('period_start')->pluck('period_start')
            ->map(fn ($d) => substr((string) $d, 0, 10));

        foreach ($weeks as $start) {
            $rows = $this->legacy->table($spec['table'])->where('period_start', $start)->get();
            $counts['read'] += $rows->count();
            if (isset($own[$start]) || ! CarbonImmutable::parse($start)->isSunday()) {
                $counts['skipped'] += $rows->count();

                continue;
            }
            // Whole weeks only: the old Subscribe & Save table also holds the
            // current week so far (ending on a weekday), which isn't a week yet.
            $end = CarbonImmutable::parse($start)->addDays(6)->format('Y-m-d');
            $partial = $rows->reject(fn ($r) => substr((string) $r->period_end, 0, 10) === $end);
            $counts['skipped'] += $partial->count();
            $rows = $rows->diffKeys($partial);
            if ($rows->isEmpty()) {
                continue;
            }
            $values = [];
            $units = 0.0;
            foreach ($rows as $r) {
                $v = [];
                foreach ($spec['columns'] as $new => $old) {
                    $v[$new] = $r->{$old} === null ? null : (float) $r->{$old};
                }
                foreach (['shipped_units', 'glance_views', 'active_subscriptions', 'subscription_units'] as $intColumn) {
                    if (array_key_exists($intColumn, $v) && $v[$intColumn] !== null) {
                        $v[$intColumn] = (int) $v[$intColumn];
                    }
                }
                $values[$r->asin] = $v;
                $units += (float) ($v[$spec['units']] ?? 0);
            }
            $rowsForPublish = array_map(fn ($asin, $v) => ['asin' => (string) $asin, 'values' => $v], array_keys($values), $values);
            WeeklyMetrics::publish($family, $start, $end, $rowsForPublish, $requestId, $this->quality($end), $this->writer);
            $this->coverage($requestId, $spec['family'], 'WEEK', $start, $end, count($values), $units);
            $counts['written'] += count($values);
            $counts['periods']++;
        }
        $this->finish($requestId, $counts['read']);

        return $counts;
    }

    /** @return array{read: int, written: int, skipped: int, periods: int} */
    private function forecasts(): array
    {
        $requestId = $this->request('mkt_amazon_forecast_snapshots', 'SNAPSHOT');
        $counts = ['read' => 0, 'written' => 0, 'skipped' => 0, 'periods' => 0];

        $generations = $this->legacy->table('mkt_amazon_forecast_snapshots')->select('generation_date')->distinct()->orderBy('generation_date')->pluck('generation_date')
            ->map(fn ($d) => substr((string) $d, 0, 10));
        foreach ($generations as $generation) {
            $this->legacy->table('mkt_amazon_forecast_snapshots')->where('generation_date', $generation)->orderBy('id')
                ->chunkById(self::CHUNK, function ($rows) use ($requestId, $generation, &$counts) {
                    $counts['read'] += $rows->count();
                    $written = AmazonForecast::writeVintages($rows->map(fn ($r) => [
                        'asin' => $r->asin, 'generation_date' => $generation,
                        'target_week_start' => substr((string) $r->period_start, 0, 10), 'target_week_end' => substr((string) $r->period_end, 0, 10),
                        'mean_units' => (float) $r->mean_forecast_units, 'p70_units' => (float) $r->p70_forecast_units,
                        'p80_units' => (float) $r->p80_forecast_units, 'p90_units' => (float) $r->p90_forecast_units,
                        'pulled_at' => (string) $r->pulled_at,
                    ])->all(), $requestId, now()->format('Y-m-d H:i:s'));
                    $counts['written'] += $written;
                    $counts['skipped'] += $rows->count() - $written;
                });
            $asins = (int) $this->legacy->table('mkt_amazon_forecast_snapshots')->where('generation_date', $generation)->distinct()->count('asin');
            $this->coverage($requestId, 'forecast', 'SNAPSHOT', $generation, $generation, $asins, null);
            $counts['periods']++;
        }
        $this->finish($requestId, $counts['read']);

        return $counts;
    }

    /** @return array{read: int, written: int, skipped: int, periods: int} */
    private function poLines(): array
    {
        $requestId = $this->request('vc_po_lines', 'SNAPSHOT');
        $counts = ['read' => 0, 'written' => 0, 'skipped' => 0, 'periods' => 0];

        $this->legacy->table('vc_po_lines')->orderBy('id')->chunkById(self::CHUNK, function ($rows) use ($requestId, &$counts) {
            $counts['read'] += $rows->count();
            $have = DB::table('amazon_po_lines')->whereIn('legacy_id', $rows->pluck('id')->all())->pluck('legacy_id')->flip();
            $insert = [];
            foreach ($rows as $r) {
                if (isset($have[$r->id])) {
                    $counts['skipped']++;

                    continue;
                }
                // B.2: the API never returns these; the old app wrote 0. Only the CSV seed had real values.
                $known = $r->source !== 'api';
                $insert[] = [
                    'legacy_id' => $r->id, 'source' => $r->source, 'po_number' => $r->po_number, 'asin' => $r->asin, 'sku' => $r->sku,
                    'product_name' => $r->product_name, 'status' => $r->status, 'order_date' => $r->order_date,
                    'window_start' => $r->window_start, 'window_end' => $r->window_end, 'ship_to_location' => $r->ship_to_location,
                    'requested_quantity' => $r->requested_quantity,
                    'accepted_quantity' => $known ? $r->accepted_quantity : null, 'asn_quantity' => $known ? $r->asn_quantity : null,
                    'received_quantity' => $known ? $r->received_quantity : null, 'cancelled_quantity' => $known ? $r->cancelled_quantity : null,
                    'remaining_quantity' => $known ? $r->remaining_quantity : null,
                    'cost' => $r->cost, 'currency' => $r->currency, 'expected_date' => $r->expected_date, 'cancellation_deadline' => $r->cancellation_deadline,
                    'request_id' => $requestId, 'pulled_at' => $r->pulled_at, 'created_at' => $r->created_at,
                ];
            }
            foreach (array_chunk($insert, 500) as $chunk) {
                DB::table('amazon_po_lines')->insert($chunk);
            }
            $counts['written'] += count($insert);
        });
        $this->finish($requestId, $counts['read']);

        return $counts;
    }

    /** The week starts this app has pulled from Amazon itself, for one family. */
    private function ownPeriods(string $family): array
    {
        return DB::table('amazon_ingestion_coverage')
            ->join('amazon_report_requests', 'amazon_report_requests.id', '=', 'amazon_ingestion_coverage.request_id')
            ->where('amazon_ingestion_coverage.metric_family', $family)->where('amazon_report_requests.source_system', '!=', 'legacy_import')
            ->whereNotNull('amazon_ingestion_coverage.published_at')
            ->pluck('amazon_ingestion_coverage.period_start')->mapWithKeys(fn ($d) => [substr((string) $d, 0, 10) => true])->all();
    }

    /** One ledger request per old table, reused on every run. */
    private function request(string $table, string $grain): int
    {
        $key = 'legacy:'.$table;
        $id = DB::table('amazon_report_requests')->where('source_key', $key)->where('source_system', 'legacy_import')->value('id');
        if ($id !== null) {
            DB::table('amazon_report_requests')->where('id', $id)->update(['status' => 'queued', 'submitted_at' => now(), 'updated_at' => now()]);

            return (int) $id;
        }

        return (int) DB::table('amazon_report_requests')->insertGetId([
            'source_key' => $key, 'source_system' => 'legacy_import', 'report_type' => $table, 'requested_grain' => $grain,
            'status' => 'queued', 'parser_version' => 'legacy-v1', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function finish(int $requestId, int $rows): void
    {
        DB::table('amazon_report_requests')->where('id', $requestId)->update(['status' => 'done', 'row_count' => $rows, 'completed_at' => now(), 'updated_at' => now()]);
    }

    /** One coverage row per period and request: replaced on a re-run. */
    private function coverage(int $requestId, string $family, string $grain, string $start, string $end, int $rows, ?float $units): void
    {
        DB::table('amazon_ingestion_coverage')->where('request_id', $requestId)->where('metric_family', $family)->where('period_start', $start)->delete();
        DB::table('amazon_ingestion_coverage')->insert([
            'request_id' => $requestId, 'metric_family' => $family, 'period_start' => $start, 'period_end' => $end,
            'expected_grain' => $grain, 'observed_asins' => $rows, 'valid_row_count' => $rows, 'invalid_row_count' => 0,
            'status' => $this->quality($end), 'reason' => 'Copied from the old app.', 'units_total' => $units,
            'validated_at' => now(), 'published_at' => now(),
        ]);
    }

    private function quality(string $end): string
    {
        return $end >= CarbonImmutable::today()->subDays(IngestionParams::current()->provisionalDays)->format('Y-m-d') ? 'provisional' : 'complete';
    }
}
