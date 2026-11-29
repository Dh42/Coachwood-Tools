<?php

namespace App\Legacy;

use App\Services\PriceMonitor\Categorizer;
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
 * Page figures (step 3): for every scan run, the dashboard's category
 * counts (Categorizer), worked out from the old app's price_checks and
 * products and from this app's observations and products. One run at a time.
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

        $out[] = $this->compare('dashboard figures, every run',
            self::figures('legacy', 'price_checks', 'status', fn ($q) => $q),
            self::figures(null, 'price_observations', 'evaluation', fn ($q) => $q->where('price_observations.source', 'old_app')));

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

    /**
     * Each run's count per dashboard category, as one hash: rows are runs.
     *
     * @param  callable(Builder): Builder  $scope
     * @return array{int, string}
     */
    private static function figures(?string $connection, string $table, string $statusColumn, callable $scope): array
    {
        $db = DB::connection($connection);
        $context = hash_init('sha256');
        $runs = 0;
        $runIds = $db->table('scan_runs')->orderBy('id')->pluck('id');
        if ($connection === null) {
            $runIds = $db->table('scan_runs')->where('source', 'old_app')->orderBy('id')->pluck('id');
        }

        foreach ($runIds as $runId) {
            $rows = $scope($db->table($table)->join('products', 'products.id', '=', "{$table}.product_id")->where("{$table}.scan_run_id", $runId))
                ->get(["{$table}.province_code", "{$table}.{$statusColumn} as status", "{$table}.price", "{$table}.seller", "{$table}.delivery_days", "{$table}.over_cost_pct", 'products.asin']);

            $products = [];
            foreach ($rows as $row) {
                $products[$row->asin]['cells'][$row->province_code] = [
                    'status' => $row->status,
                    'price' => $row->price !== null ? (float) $row->price : null,
                    'seller' => $row->seller,
                    'delivery_days' => $row->delivery_days !== null ? (int) $row->delivery_days : null,
                    'over_cost_pct' => $row->over_cost_pct !== null ? (float) $row->over_cost_pct : null,
                ];
            }
            $counts = array_fill_keys(array_keys(Categorizer::TREND_CATEGORIES), 0);
            foreach ($products as $product) {
                foreach (Categorizer::categoriesFor(Categorizer::computeFlags($product)) as $category) {
                    $counts[$category]++;
                }
            }
            hash_update($context, json_encode([(int) $runId, count($products), $counts])."\n");
            $runs++;
        }

        return [$runs, substr(hash_final($context), 0, 12)];
    }

    /** @param  array{int, string}  $old @param  array{int, string}  $new */
    private function compare(string $section, array $old, array $new): array
    {
        return ['section' => $section, 'old_rows' => $old[0], 'new_rows' => $new[0], 'old_hash' => $old[1], 'new_hash' => $new[1], 'match' => $old === $new];
    }
}
