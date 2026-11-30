<?php

namespace App\Legacy;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Geo Sales Intelligence's tables from the old app (Phase 3, batch 3), IDs
 * preserved, until the `sales` group moves:
 *
 * - the lookups and seasonality index: mirrored exactly
 * - `geo_sales_current` (about half a million rows): copied by `pulled_at`.
 *   The old app only ever inserts or updates a row in place (same id, newer
 *   pulled_at) and never deletes one, so each run copies just the rows
 *   pulled since the newest one here. The first run copies them all.
 *
 * Not copied: `geo_sales_snapshots`, the old app's raw pulls. This app keeps
 * its own from its first pull; `geo_sales_current` is what the page reads.
 */
final class GeoSalesImporter
{
    /** Small tables with an id, mirrored exactly. */
    public const MIRRORED = [
        'geo_city_lookup' => ['id', 'province_code', 'city_raw', 'city_normalized'],
        'geo_seasonality_index' => ['id', 'province_code', 'month_of_year', 'seasonal_index', 'based_on_months', 'computed_at'],
    ];

    /** Small tables keyed by a name, replaced whole. */
    public const REPLACED = [
        'geo_province_lookup' => ['province_name_raw', 'province_code', 'population'],
        'geo_backfill_state' => ['grain', 'earliest_pulled', 'target_start', 'last_run_at', 'last_error'],
    ];

    public const CURRENT_COLUMNS = ['id', 'dedup_key', 'grain', 'source_view', 'schema_version', 'query_hash', 'asin',
        'ship_to_country_code', 'ship_to_province_raw', 'ship_to_province_code', 'ship_to_city_raw', 'ship_to_city_normalized',
        'ship_to_fsa_raw', 'ship_to_fsa_valid', 'period_start', 'period_end', 'units', 'revenue_amount', 'revenue_currency', 'pulled_at'];

    private const CHUNK = 2000;

    /** @return array<string, array{read: int, new: int, updated: int, removed: int}> */
    public static function run(bool $dryRun = false): array
    {
        $legacy = DB::connection('legacy');
        $db = DB::connection();
        $db->beginTransaction();
        try {
            $report = (new TableMirror($legacy, $db, 0))->mirror(self::MIRRORED);
            foreach (self::REPLACED as $table => $columns) {
                $report[$table] = self::replace($legacy, $db, $table, $columns);
            }
            $report['geo_sales_current'] = self::current($legacy, $db);
        } catch (\Throwable $e) {
            $db->rollBack();

            throw $e;
        }
        $dryRun ? $db->rollBack() : $db->commit();

        return $report;
    }

    /** @param  list<string>  $columns */
    private static function replace(ConnectionInterface $legacy, ConnectionInterface $db, string $table, array $columns): array
    {
        $rows = $legacy->table($table)->get($columns)->map(fn ($r) => (array) $r)->all();
        $before = $db->table($table)->count();
        $db->table($table)->delete();
        foreach (array_chunk($rows, 500) as $chunk) {
            $db->table($table)->insert($chunk);
        }

        return ['read' => count($rows), 'new' => max(0, count($rows) - $before), 'updated' => min($before, count($rows)), 'removed' => max(0, $before - count($rows))];
    }

    private static function current(ConnectionInterface $legacy, ConnectionInterface $db): array
    {
        $since = $db->table('geo_sales_current')->max('pulled_at');
        $report = ['read' => 0, 'new' => 0, 'updated' => 0, 'removed' => 0];

        $legacy->table('geo_sales_current')->select(self::CURRENT_COLUMNS)
            ->when($since !== null, fn ($q) => $q->where('pulled_at', '>=', $since))
            ->chunkById(self::CHUNK, function ($rows) use ($db, &$report) {
                $ids = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
                $existing = $db->table('geo_sales_current')->whereIn('id', $ids)->count();
                $db->table('geo_sales_current')->upsert(
                    $rows->map(fn ($row) => (array) $row)->all(),
                    ['id'],
                    array_values(array_diff(self::CURRENT_COLUMNS, ['id'])),
                );
                $report['read'] += count($ids);
                $report['updated'] += $existing;
                $report['new'] += count($ids) - $existing;
            });

        return $report;
    }
}
