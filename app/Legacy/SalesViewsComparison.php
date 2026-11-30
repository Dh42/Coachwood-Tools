<?php

namespace App\Legacy;

use App\Amazon\Ingestion\IngestionParams;
use Illuminate\Support\Facades\DB;

/**
 * `compare:sales-views` (Phase 3, batch 3). Counts, hashes and percentages only.
 *
 * - Amazon Sales Trends: this app's weekly and monthly rollups of the daily
 *   facts against the old app's `amazon_vendor_sales` (Amazon's own weekly
 *   and monthly report), per ASIN and period, for every period both have.
 *   Shipped units, shipped COGS and ordered revenue (the page's three
 *   metrics) must agree within the Phase 1 gate's tolerance. Periods the
 *   old app doesn't have (weeks before August 2026) are not differences.
 * - Geo Sales Intelligence: the copied tables. `geo_sales_current` is
 *   compared on its count, totals and a hash of its keys and values.
 */
final class SalesViewsComparison
{
    public const METRICS = ['shipped_units', 'shipped_cogs', 'ordered_revenue'];

    /** @return list<array{section: string, old_rows: int, new_rows: int, old_hash: string, new_hash: string, match: bool, note?: string}> */
    public function run(): array
    {
        return [
            $this->rollups('week'),
            $this->rollups('month'),
            ...$this->geoTables(),
            $this->geoCurrent(),
        ];
    }

    private function rollups(string $type): array
    {
        $tolerance = IngestionParams::current()->gateTolerancePct;
        $new = DB::table('amazon_sales_rollups')->where('period_type', $type)
            ->get(array_merge(['asin', 'period_start'], self::METRICS))
            ->keyBy(fn ($r) => $r->asin.'|'.substr((string) $r->period_start, 0, 10));
        $periods = $new->map(fn ($r) => substr((string) $r->period_start, 0, 10))->unique()->values()->all();
        $old = collect();
        foreach (array_chunk($periods, 50) as $chunk) {
            $old = $old->merge(DB::connection('legacy')->table('amazon_vendor_sales')->where('period_type', $type)
                ->where('selling_program', 'RETAIL')->where('distributor_view', 'MANUFACTURING')
                ->whereIn('period_start', $chunk)->get(array_merge(['asin', 'period_start'], self::METRICS))
                ->keyBy(fn ($r) => $r->asin.'|'.substr((string) $r->period_start, 0, 10)));
        }

        $matched = 0;
        $outside = 0;
        $fields = [];
        $sides = [];
        $outsideByPeriod = [];
        foreach ($new as $key => $n) {
            $o = $old[$key] ?? null;
            if ($o === null) {
                continue;
            }
            $matched++;
            $worst = 0.0;
            foreach (self::METRICS as $m) {
                $diff = AmazonDataComparison::diffPct($n->{$m}, $o->{$m});
                if ($diff > $tolerance) {
                    $fields[$m] = ($fields[$m] ?? 0) + 1;
                    $side = AmazonDataComparison::side($n->{$m}, $o->{$m});
                    $sides[$side] = ($sides[$side] ?? 0) + 1;
                }
                $worst = max($worst, $diff);
            }
            if ($worst > $tolerance) {
                $outside++;
                $period = explode('|', (string) $key, 2)[1];
                $outsideByPeriod[$period] = ($outsideByPeriod[$period] ?? 0) + 1;
            }
        }
        $allZero = fn ($r) => collect(self::METRICS)->every(fn ($m) => (float) ($r->{$m} ?? 0) == 0.0);
        $onlyOld = $old->keys()->diff($new->keys())->filter(fn ($k) => ! $allZero($old[$k]))->count();
        // Only periods the old app has: its weekly report starts in August 2026,
        // the daily facts go back two years.
        $oldPeriods = $old->map(fn ($r) => substr((string) $r->period_start, 0, 10))->unique()->flip();
        $onlyNew = $new->keys()->diff($old->keys())
            ->filter(fn ($k) => $oldPeriods->has(explode('|', (string) $k, 2)[1]) && ! $allZero($new[$k]))->count();

        $note = sprintf('%d period(s) here, %d in the old app, %d ASIN-periods in both, %d outside %s%%', count($periods), $oldPeriods->count(), $matched, $outside, rtrim(rtrim(number_format($tolerance, 2), '0'), '.'));
        if ($fields !== []) {
            $note .= ' ('.collect($fields)->map(fn ($c, $f) => "{$f}: {$c}")->implode(', ').'; '.collect($sides)->map(fn ($c, $s) => "{$s}: {$c}")->implode(', ').')';
        }
        if ($outsideByPeriod !== []) {
            ksort($outsideByPeriod);
            $note .= '; outside by period: '.collect($outsideByPeriod)->map(fn ($c, $p) => "{$p}: {$c}")->implode(', ');
        }
        if ($onlyOld + $onlyNew > 0) {
            $note .= "; with sales only in the old app: {$onlyOld}, only here: {$onlyNew}";
        }

        return ['section' => "Sales Trends {$type}ly totals", 'old_rows' => $old->count(), 'new_rows' => $new->count(), 'old_hash' => '-', 'new_hash' => '-',
            'match' => $matched > 0 && $outside === 0 && $onlyOld + $onlyNew === 0, 'note' => $note];
    }

    /** @return list<array<string, mixed>> */
    private function geoTables(): array
    {
        $out = [];
        $tables = GeoSalesImporter::MIRRORED + GeoSalesImporter::REPLACED;
        foreach ($tables as $table => $columns) {
            $rows = fn (?string $connection) => RowHasher::sorted($this->rows($connection, $table, $columns));
            $old = $rows('legacy');
            $new = $rows(null);
            $out[] = ['section' => $table, 'old_rows' => count($old), 'new_rows' => count($new), 'old_hash' => RowHasher::hash($old), 'new_hash' => RowHasher::hash($new), 'match' => RowHasher::hash($old) === RowHasher::hash($new)];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function rows(?string $connection, string $table, array $columns): array
    {
        return DB::connection($connection)->table($table)->get($columns)->map(fn ($r) => RowHasher::normalise((array) $r))->all();
    }

    private function geoCurrent(): array
    {
        $side = function (?string $connection) {
            $context = hash_init('sha256');
            $count = 0;
            DB::connection($connection)->table('geo_sales_current')
                ->select(['id', 'dedup_key', 'period_start', 'units', 'revenue_amount', 'revenue_currency', 'pulled_at'])
                ->lazyById(5000)->each(function ($row) use ($context, &$count) {
                    hash_update($context, json_encode(RowHasher::normalise((array) $row))."\n");
                    $count++;
                });

            return [$count, substr(hash_final($context), 0, 12)];
        };
        [$oldRows, $oldHash] = $side('legacy');
        [$newRows, $newHash] = $side(null);

        return ['section' => 'geo_sales_current', 'old_rows' => $oldRows, 'new_rows' => $newRows, 'old_hash' => $oldHash, 'new_hash' => $newHash, 'match' => $oldHash === $newHash];
    }
}
