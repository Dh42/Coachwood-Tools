<?php

namespace App\Legacy;

use App\Amazon\Ingestion\IngestionParams;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Phase 1 gate (spec 13): matched ASIN-period rows the new app pulled
 * itself agree with the old app's within the tolerance (0.5%,
 * `ingestion_params`). Rows copied from the old app are left out, since
 * they'd match by construction. Only settled periods count: those ending
 * before the provisional window, which Amazon may still restate.
 *
 * - sales_weekly: the new daily facts summed per Sunday-to-Saturday week
 *   (all 7 days pulled) against the old app's weekly sales report
 * - weekly_costs, weekly_traffic, weekly_subscriptions: against the old
 *   app's nrp_cost_current, vc_traffic_current, vc_replenishment_current
 * - forecast: each generation's latest revision against the old snapshots
 * - purchase_orders: each PO line's latest state against the old app's
 *
 * Counts and percentages only, never values.
 */
final class AmazonDataComparison
{
    public const FAMILIES = ['sales_weekly', 'weekly_costs', 'weekly_traffic', 'weekly_subscriptions', 'forecast', 'purchase_orders'];

    private float $tolerance;

    private string $settledBefore;

    private string $since;

    public function __construct(private readonly int $weeks = 8)
    {
        $params = IngestionParams::current();
        $this->tolerance = $params->gateTolerancePct;
        $this->settledBefore = CarbonImmutable::today()->subDays($params->provisionalDays)->format('Y-m-d');
        $this->since = CarbonImmutable::today()->subWeeks($weeks)->format('Y-m-d');
    }

    /** @return array<string, array{matched: int, within: int, outside: int, max_diff_pct: ?float, status: string, only_new: int, only_old: int, fields: array<string, int>, examples: list<string>}> */
    public function run(): array
    {
        return [
            'sales_weekly' => $this->salesWeekly(),
            'weekly_costs' => $this->weekly('costs', 'nrp_cost_current', [
                'shipped_units' => 'shipped_units', 'shipped_revenue' => 'shipped_revenue', 'shipped_cogs' => 'shipped_cogs',
                'contra_cogs' => 'effective_contra_cogs', 'asp' => 'average_selling_price', 'net_ppm' => 'net_ppm',
            ]),
            'weekly_traffic' => $this->weekly('traffic', 'vc_traffic_current', [
                'glance_views' => 'glance_views', 'lost_featured_offer_pct' => 'lost_featured_offer_pct', 'sourceable_roos_pct' => 'sourceable_roos_pct',
            ]),
            'weekly_subscriptions' => $this->weekly('subscriptions', 'vc_replenishment_current', [
                'active_subscriptions' => 'active_subscriptions', 'subscription_units' => 'shipped_subscription_units', 'subscription_revenue' => 'total_subscriptions_revenue',
            ]),
            'forecast' => $this->forecast(),
            'purchase_orders' => $this->purchaseOrders(),
        ];
    }

    /** Stores today's result per family (Data Reliability shows the run of passing days). */
    public static function record(array $results): void
    {
        $today = CarbonImmutable::today()->format('Y-m-d');
        foreach ($results as $family => $r) {
            DB::table('amazon_reconciliation_runs')->updateOrInsert(['run_date' => $today, 'family' => $family], [
                'matched_rows' => $r['matched'], 'within_tolerance' => $r['within'], 'outside_tolerance' => $r['outside'],
                'max_diff_pct' => $r['max_diff_pct'], 'status' => $r['status'],
                'details_json' => json_encode(['only_new' => $r['only_new'], 'only_old' => $r['only_old'], 'fields' => $r['fields']]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * Consecutive passing days per family, counting back from the latest run.
     *
     * @return array<string, int>
     */
    public static function streaks(): array
    {
        $out = [];
        foreach (self::FAMILIES as $family) {
            $streak = 0;
            $expected = null;
            foreach (DB::table('amazon_reconciliation_runs')->where('family', $family)->orderByDesc('run_date')->limit(60)->get(['run_date', 'status']) as $run) {
                $date = CarbonImmutable::parse($run->run_date);
                if ($run->status !== 'pass' || ($expected !== null && ! $date->eq($expected))) {
                    break;
                }
                $streak++;
                $expected = $date->subDay();
            }
            $out[$family] = $streak;
        }

        return $out;
    }

    private function salesWeekly(): array
    {
        $fields = ['ordered_units', 'ordered_revenue', 'shipped_units', 'shipped_revenue', 'shipped_cogs'];
        $old = DB::connection('legacy')->table('amazon_vendor_sales')->where('period_type', 'week')->where('distributor_view', 'MANUFACTURING')
            ->where('period_start', '>=', $this->since)->where('period_end', '<', $this->settledBefore)
            ->get(array_merge(['asin', 'period_start'], $fields))
            ->keyBy(fn ($r) => $r->asin.'|'.substr((string) $r->period_start, 0, 10));

        // Weeks the new app has all seven days of, from its own pulls.
        $days = DB::table('amazon_ingestion_coverage')->join('amazon_report_requests', 'amazon_report_requests.id', '=', 'amazon_ingestion_coverage.request_id')
            ->where('metric_family', 'sales_daily')->where('source_system', '!=', 'legacy_import')->whereNotNull('published_at')
            ->whereBetween('period_start', [$this->since, $this->settledBefore])->distinct()->pluck('period_start')
            ->map(fn ($d) => substr((string) $d, 0, 10))->flip();
        $weeks = $old->map(fn ($r) => substr((string) $r->period_start, 0, 10))->unique()->filter(function (string $start) use ($days) {
            for ($i = 0; $i < 7; $i++) {
                if (! isset($days[CarbonImmutable::parse($start)->addDays($i)->format('Y-m-d')])) {
                    return false;
                }
            }

            return true;
        });

        $new = collect();
        foreach ($weeks as $start) {
            $end = CarbonImmutable::parse($start)->addDays(6)->format('Y-m-d');
            DB::table('amazon_asin_daily_facts')->whereBetween('fact_date', [$start, $end])->whereNotNull('sales_request_id')
                ->groupBy('asin')->selectRaw('asin, '.implode(', ', array_map(fn ($f) => "SUM({$f}) AS {$f}", $fields)))->get()
                ->each(function ($r) use ($new, $start) {
                    $new->put($r->asin.'|'.$start, $r);
                });
        }
        $old = $old->filter(fn ($r) => $weeks->contains(substr((string) $r->period_start, 0, 10)));

        return $this->compare($new, $old, array_combine($fields, $fields));
    }

    /** @param  array<string, string>  $columns  new => old */
    private function weekly(string $family, string $oldTable, array $columns): array
    {
        $new = DB::table('amazon_asin_weekly_metrics')
            ->join('amazon_report_requests', 'amazon_report_requests.id', '=', "amazon_asin_weekly_metrics.{$family}_request_id")
            ->where('amazon_report_requests.source_system', '!=', 'legacy_import')
            ->where('week_start', '>=', $this->since)->where('week_end', '<', $this->settledBefore)
            ->get(array_merge(['amazon_asin_weekly_metrics.asin', 'week_start'], array_map(fn ($c) => "amazon_asin_weekly_metrics.{$c}", array_keys($columns))))
            ->keyBy(fn ($r) => $r->asin.'|'.substr((string) $r->week_start, 0, 10));
        $weeks = $new->map(fn ($r) => substr((string) $r->week_start, 0, 10))->unique()->values()->all();
        $old = DB::connection('legacy')->table($oldTable)->whereIn('period_start', $weeks)
            ->get(array_merge(['asin', 'period_start'], array_values($columns)))
            ->keyBy(fn ($r) => $r->asin.'|'.substr((string) $r->period_start, 0, 10));

        return $this->compare($new, $old, $columns);
    }

    private function forecast(): array
    {
        $generations = DB::table('amazon_forecast_vintages')->join('amazon_report_requests', 'amazon_report_requests.id', '=', 'amazon_forecast_vintages.request_id')
            ->where('source_system', '!=', 'legacy_import')->where('generation_date', '>=', $this->since)->distinct()->pluck('generation_date')
            ->map(fn ($d) => substr((string) $d, 0, 10))->all();
        $fields = ['mean_units' => 'mean_forecast_units', 'p70_units' => 'p70_forecast_units', 'p80_units' => 'p80_forecast_units', 'p90_units' => 'p90_forecast_units'];

        $new = DB::table('amazon_forecast_vintages as v')->whereIn('v.generation_date', $generations)
            ->whereRaw('v.revision_number = (SELECT MAX(x.revision_number) FROM amazon_forecast_vintages x WHERE x.generation_date = v.generation_date AND x.asin = v.asin AND x.target_week_start = v.target_week_start)')
            ->get(['v.asin', 'v.generation_date', 'v.target_week_start', 'v.mean_units', 'v.p70_units', 'v.p80_units', 'v.p90_units'])
            ->keyBy(fn ($r) => $r->asin.'|'.substr((string) $r->generation_date, 0, 10).'|'.substr((string) $r->target_week_start, 0, 10));
        $old = DB::connection('legacy')->table('mkt_amazon_forecast_snapshots')->whereIn('generation_date', $generations)
            ->get(['asin', 'generation_date', 'period_start', ...array_values($fields)])
            ->keyBy(fn ($r) => $r->asin.'|'.substr((string) $r->generation_date, 0, 10).'|'.substr((string) $r->period_start, 0, 10));

        return $this->compare($new, $old, $fields);
    }

    private function purchaseOrders(): array
    {
        $new = DB::table('amazon_po_lines_latest')->where('source', 'api')->whereNull('legacy_id')->where('order_date', '>=', $this->since)
            ->get(['po_number', 'asin', 'requested_quantity', 'cost'])->keyBy(fn ($r) => $r->po_number.'|'.$r->asin);
        $numbers = $new->pluck('po_number')->unique()->values();
        $old = collect();
        foreach ($numbers->chunk(500) as $chunk) {
            DB::connection('legacy')->table('vc_po_lines as l')->where('l.source', 'api')->whereIn('l.po_number', $chunk->all())
                ->whereRaw('l.id = (SELECT MAX(x.id) FROM vc_po_lines x WHERE x.po_number = l.po_number AND x.asin = l.asin AND x.source = l.source)')
                ->get(['l.po_number', 'l.asin', 'l.requested_quantity', 'l.cost'])
                ->each(fn ($r) => $old->put($r->po_number.'|'.$r->asin, $r));
        }

        return $this->compare($new, $old, ['requested_quantity' => 'requested_quantity', 'cost' => 'cost']);
    }

    /**
     * @param  Collection<string, object>  $new
     * @param  Collection<string, object>  $old
     * @param  array<string, string>  $columns  new => old
     */
    private function compare(Collection $new, Collection $old, array $columns): array
    {
        $onlyOld = $old->keys()->diff($new->keys());
        $result = ['matched' => 0, 'within' => 0, 'outside' => 0, 'max_diff_pct' => null, 'status' => 'no_data',
            'only_new' => $new->keys()->diff($old->keys())->count(), 'only_old' => $onlyOld->count(),
            // An ASIN absent here whose old row is all zeros is not a gap (spec 6.1: inactive ASINs are legitimately left out).
            'only_old_all_zero' => $onlyOld->filter(fn ($key) => collect($columns)->every(fn ($oldColumn) => (float) ($old[$key]->{$oldColumn} ?? 0) == 0.0))->count(),
            'fields' => [], 'examples' => [], 'by_period' => [], 'by_side' => []];

        foreach ($new as $key => $n) {
            $o = $old[$key] ?? null;
            if ($o === null) {
                continue;
            }
            $result['matched']++;
            $worst = 0.0;
            foreach ($columns as $newColumn => $oldColumn) {
                $diff = self::diffPct($n->{$newColumn}, $o->{$oldColumn});
                $worst = max($worst, $diff);
                if ($diff > $this->tolerance) {
                    $result['fields'][$newColumn] = ($result['fields'][$newColumn] ?? 0) + 1;
                    $side = self::side($n->{$newColumn}, $o->{$oldColumn});
                    $result['by_side'][$side] = ($result['by_side'][$side] ?? 0) + 1;
                    if (count($result['examples']) < 10) {
                        $result['examples'][] = sprintf('%s %s off by %s%% (%s)', $key, $newColumn, $diff >= 1000 ? '>1000' : number_format($diff, 2), $side);
                    }
                }
            }
            if ($worst > $this->tolerance) {
                $result['outside']++;
                // The period part of the key (after the ASIN or PO number).
                $period = (string) (explode('|', (string) $key, 2)[1] ?? '');
                $result['by_period'][$period] = ($result['by_period'][$period] ?? 0) + 1;
            } else {
                $result['within']++;
            }
            $result['max_diff_pct'] = max($result['max_diff_pct'] ?? 0, min($worst, 999999));
        }
        ksort($result['by_period']);

        if ($result['matched'] > 0) {
            $result['status'] = $result['outside'] === 0 ? 'pass' : 'fail';
        }

        return $result;
    }

    /** Which side a difference is on, in words, never values. */
    public static function side(mixed $new, mixed $old): string
    {
        $empty = fn ($v) => $v === null || (float) $v == 0.0;

        return match (true) {
            $new === null => 'none here',
            $old === null => 'none in old app',
            $empty($new) && ! $empty($old) => 'zero here',
            $empty($old) && ! $empty($new) => 'zero in old app',
            (float) $new > (float) $old => 'higher here',
            default => 'lower here',
        };
    }

    /** How far apart two values are, as a percentage of the old one. Both empty or both zero: 0. */
    public static function diffPct(mixed $new, mixed $old): float
    {
        if ($new === null && $old === null) {
            return 0.0;
        }
        if ($new === null || $old === null) {
            return 100.0;
        }
        $n = (float) $new;
        $o = (float) $old;
        if (abs($n - $o) < 0.000001) {
            return 0.0;
        }

        return $o == 0.0 ? 100.0 : abs($n - $o) / abs($o) * 100;
    }
}
