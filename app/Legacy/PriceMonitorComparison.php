<?php

namespace App\Legacy;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * `compare:price-monitor` (Phase 2 plan, step 2): whether the copy is
 * complete and lossless. Each copied observation is turned back into the
 * old `price_checks` row it came from and hashed against the original, a
 * chunk at a time (about 190,000 rows a year). Scan runs and the alert
 * tables are compared whole. Only rows copied from the old app are
 * compared. Counts and hashes only.
 *
 * Step 3 adds the page figures, once the pages are ported.
 */
final class PriceMonitorComparison
{
    /**
     * @return list<array{section: string, old_rows: int, new_rows: int, old_hash: string, new_hash: string, match: bool}>
     */
    public function run(): array
    {
        $out = [];

        $out[] = $this->compare('scan_runs',
            self::hash('legacy', fn ($db) => $db->table('scan_runs')->select(PriceMonitorImporter::SCAN_RUNS)),
            self::hash(null, fn ($db) => $db->table('scan_runs')->where('source', 'old_app')->select(PriceMonitorImporter::SCAN_RUNS)));

        $out[] = $this->compare('price_checks',
            self::hash('legacy', fn ($db) => $db->table('price_checks')->select(PriceMonitorImporter::PRICE_CHECKS)),
            self::hash(null, fn ($db) => $db->table('price_observations')->where('source', 'old_app')
                ->select(['id', 'scan_run_id', 'product_id', 'province_code', 'observed_at', 'price', 'page_list_price', 'seller', 'status', 'evaluation', 'delivery_text', 'delivery_days', 'discount_pct', 'over_cost_pct']),
                PriceMonitorImporter::asOldCheck(...)));

        foreach (PriceMonitorImporter::ALERTS as $table => $columns) {
            $out[] = $this->compare($table,
                self::hash('legacy', fn ($db) => $db->table($table)->select($columns)),
                self::hash(null, fn ($db) => $db->table($table)->select($columns)));
        }

        return $out;
    }

    /**
     * @param  callable(ConnectionInterface): Builder  $query
     * @param  ?callable(array<string, mixed>): array<string, mixed>  $transform
     * @return array{int, string}
     */
    private static function hash(?string $connection, callable $query, ?callable $transform = null): array
    {
        $context = hash_init('sha256');
        $count = 0;
        $query(DB::connection($connection))->chunkById(2000, function ($rows) use ($context, $transform, &$count) {
            foreach ($rows as $row) {
                $row = (array) $row;
                hash_update($context, json_encode(RowHasher::normalise($transform ? $transform($row) : $row))."\n");
                $count++;
            }
        });

        return [$count, substr(hash_final($context), 0, 12)];
    }

    /** @param  array{int, string}  $old @param  array{int, string}  $new */
    private function compare(string $section, array $old, array $new): array
    {
        return ['section' => $section, 'old_rows' => $old[0], 'new_rows' => $new[0], 'old_hash' => $old[1], 'new_hash' => $new[1], 'match' => $old === $new];
    }
}
