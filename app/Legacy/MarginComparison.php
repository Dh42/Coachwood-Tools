<?php

namespace App\Legacy;

use App\Amazon\Ingestion\IngestionParams;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * `compare:margin` (Phase 3, batch 2). Counts, hashes and percentages only.
 *
 * - every copied table, hashed on both sides
 * - the weekly costs the three tools read, per ASIN over the last 13 settled
 *   weeks: this app's `amazon_weekly_costs` against the old app's
 *   `nrp_cost_current`, each total within the Phase 1 gate's tolerance. The
 *   tools' calculations are ported unchanged, so equal inputs give equal
 *   figures (products, PO lines and price scans are compared by their own
 *   groups).
 */
final class MarginComparison
{
    public const WEEKS = 13;

    /** Totals the tools sum, the same column name on both sides. */
    public const TOTALS = ['shipped_units', 'shipped_revenue', 'shipped_cogs', 'effective_contra_cogs', 'effective_sales_discount'];

    /** @return list<array{section: string, old_rows: int, new_rows: int, old_hash: string, new_hash: string, match: bool, note?: string}> */
    public function run(): array
    {
        $out = [];
        foreach (MarginImporter::TABLES + MarginImporter::COST_CHANGES as $table => $columns) {
            [$oldRows, $oldHash] = RowHasher::hashTable('legacy', $table, $columns);
            [$newRows, $newHash] = RowHasher::hashTable(null, $table, $columns);
            $out[] = ['section' => $table, 'old_rows' => $oldRows, 'new_rows' => $newRows, 'old_hash' => $oldHash, 'new_hash' => $newHash, 'match' => $oldHash === $newHash];
        }
        $out[] = $this->weeklyCosts();

        return $out;
    }

    private function weeklyCosts(): array
    {
        $params = IngestionParams::current();
        $settledBefore = CarbonImmutable::today()->subDays($params->provisionalDays)->format('Y-m-d');
        $since = CarbonImmutable::today()->subWeeks(self::WEEKS)->format('Y-m-d');

        $totals = function (?string $connection, string $table) use ($since, $settledBefore) {
            $select = 'asin, '.implode(', ', array_map(fn ($c) => "SUM({$c}) AS {$c}", self::TOTALS));

            return DB::connection($connection)->table($table)
                ->where('period_start', '>=', $since)->where('period_end', '<', $settledBefore)
                ->groupBy('asin')->selectRaw($select)->get()->keyBy('asin');
        };
        $old = $totals('legacy', 'nrp_cost_current');
        $new = $totals(null, 'amazon_weekly_costs');

        $outside = 0;
        $fields = [];
        foreach ($new as $asin => $n) {
            $o = $old[$asin] ?? null;
            if ($o === null) {
                continue;
            }
            $worst = 0.0;
            foreach (self::TOTALS as $column) {
                $diff = AmazonDataComparison::diffPct($n->{$column}, $o->{$column});
                if ($diff > $params->gateTolerancePct) {
                    $fields[$column] = ($fields[$column] ?? 0) + 1;
                }
                $worst = max($worst, $diff);
            }
            if ($worst > $params->gateTolerancePct) {
                $outside++;
            }
        }
        $matched = $new->keys()->intersect($old->keys())->count();
        $onlyOld = $old->keys()->diff($new->keys())->count();
        $onlyNew = $new->keys()->diff($old->keys())->count();

        $note = sprintf('%d ASINs in both, %d outside %s%%', $matched, $outside, rtrim(rtrim(number_format($params->gateTolerancePct, 2), '0'), '.'));
        if ($fields !== []) {
            $note .= ' ('.collect($fields)->map(fn ($n, $f) => "{$f}: {$n}")->implode(', ').')';
        }
        if ($onlyOld + $onlyNew > 0) {
            $note .= ", {$onlyOld} only in the old app, {$onlyNew} only here";
        }

        return [
            'section' => 'weekly costs, last '.self::WEEKS.' settled weeks', 'old_rows' => $old->count(), 'new_rows' => $new->count(),
            'old_hash' => '-', 'new_hash' => '-', 'match' => $matched > 0 && $outside === 0 && $onlyOld + $onlyNew === 0, 'note' => $note,
        ];
    }
}
