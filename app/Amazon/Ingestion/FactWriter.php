<?php

namespace App\Amazon\Ingestion;

use Illuminate\Support\Facades\DB;

/**
 * Writes one period's facts, keyed by ASIN within a scope (the rest of the
 * table's unique key), and appends an `amazon_fact_revisions` row for every
 * published value that changes (spec 6.1, step 8). The newest pull wins:
 * Amazon restates recent periods (A.1).
 *
 * Only the columns the rows carry are written, so a pull of one metric
 * family never blanks another family's columns on the same row.
 *
 * Matches on raw column values with the query builder, never
 * updateOrCreate on a date-cast column (A.5).
 */
class FactWriter
{
    private const CHUNK = 500;

    /**
     * @param  array<string, string>  $scope  e.g. ['marketplace_id' => ..., 'fact_date' => '2026-11-01', ...]
     * @param  array<string, array<string, mixed>>  $valuesByAsin  asin => column => value
     * @param  array{request: string, quality: ?string, observed: string}  $meta  the row's request id, quality and observed-at columns
     * @return array{inserted: int, updated: int, revisions: int}
     */
    public function upsert(string $table, array $scope, array $valuesByAsin, array $meta, int $requestId, ?string $quality): array
    {
        $counts = ['inserted' => 0, 'updated' => 0, 'revisions' => 0];
        if ($valuesByAsin === []) {
            return $counts;
        }

        $now = now()->format('Y-m-d H:i:s');
        $periodStart = $scope['fact_date'] ?? $scope['week_start'] ?? $scope['period_start'] ?? null;

        foreach (array_chunk($valuesByAsin, self::CHUNK, true) as $chunk) {
            $existing = DB::table($table)->where($scope)->whereIn('asin', array_map('strval', array_keys($chunk)))->get()->keyBy('asin');
            $inserts = [];
            $revisions = [];

            foreach ($chunk as $asin => $values) {
                $asin = (string) $asin;
                $metaValues = array_filter([
                    $meta['request'] => $requestId,
                    $meta['observed'] => $now,
                ] + ($meta['quality'] !== null ? [$meta['quality'] => $quality] : []), fn ($v) => $v !== null);

                $old = $existing[$asin] ?? null;
                if ($old === null) {
                    $inserts[] = $scope + ['asin' => $asin] + $values + $metaValues;

                    continue;
                }

                $previousRequest = $old->{$meta['request']} ?? null;
                foreach ($values as $column => $value) {
                    $was = $old->{$column} ?? null;
                    if ($was !== null && self::differs($was, $value)) {
                        $revisions[] = [
                            'fact_table' => $table,
                            'fact_key_hash' => hash('sha256', $table.'|'.json_encode($scope).'|'.$asin),
                            'asin' => $asin,
                            'period_start' => $periodStart,
                            'field_name' => $column,
                            'old_value' => self::text($was),
                            'new_value' => self::text($value),
                            'previous_request_id' => $previousRequest,
                            'replacement_request_id' => $requestId,
                            'detected_at' => $now,
                        ];
                    }
                }
                DB::table($table)->where('id', $old->id)->update($values + $metaValues);
                $counts['updated']++;
            }

            foreach (array_chunk($inserts, 200) as $batch) {
                DB::table($table)->insert(self::sameKeys($batch));
            }
            foreach (array_chunk($revisions, 200) as $batch) {
                DB::table('amazon_fact_revisions')->insert($batch);
            }
            $counts['inserted'] += count($inserts);
            $counts['revisions'] += count($revisions);
        }

        return $counts;
    }

    /** True when two stored values differ (numbers compared as numbers, to 6 places). */
    public static function differs(mixed $old, mixed $new): bool
    {
        if ($new === null) {
            return $old !== null;
        }
        if (is_numeric($old) && is_numeric($new)) {
            return abs((float) $old - (float) $new) > 0.000001;
        }

        return (string) $old !== (string) $new;
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_float($value) || (is_string($value) && is_numeric($value) && str_contains($value, '.'))) {
            return rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.');
        }

        return mb_substr((string) $value, 0, 60);
    }

    /**
     * A multi-row insert needs every row to name the same columns.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function sameKeys(array $rows): array
    {
        $columns = [];
        foreach ($rows as $row) {
            $columns += array_fill_keys(array_keys($row), null);
        }

        return array_map(fn (array $row) => array_merge($columns, $row), $rows);
    }
}
