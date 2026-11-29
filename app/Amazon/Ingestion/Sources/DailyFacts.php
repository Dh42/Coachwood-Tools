<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FactWriter;

/** Writes to `amazon_asin_daily_facts`: one row per ASIN and day, sales and inventory columns filled by separate pulls. */
final class DailyFacts
{
    public const TABLE = 'amazon_asin_daily_facts';

    /** @return array<string, string> */
    public static function scope(string $date): array
    {
        return [
            'marketplace_id' => config('services.sp_api.vendor_marketplace_id') ?: 'A2EUQ1WTGCTBG2',
            'vendor_code' => 'ALL',
            'fact_date' => $date,
            'selling_program' => 'RETAIL',
            'distributor_view' => 'MANUFACTURING',
        ];
    }

    /** @param  list<array{asin: string, values: array<string, mixed>}>  $rows */
    public static function publishSales(string $date, array $rows, int $requestId, string $quality, FactWriter $writer): void
    {
        $writer->upsert(self::TABLE, self::scope($date), self::byAsin($rows), ['request' => 'sales_request_id', 'quality' => 'sales_quality', 'observed' => 'sales_observed_at'], $requestId, $quality);
    }

    /** @param  list<array{asin: string, values: array<string, mixed>}>  $rows */
    public static function publishInventory(string $date, array $rows, int $requestId, string $quality, FactWriter $writer): void
    {
        $values = array_map(fn (array $v) => $v + ['inventory_observed_for_date' => $date], self::byAsin($rows));
        $writer->upsert(self::TABLE, self::scope($date), $values, ['request' => 'inventory_request_id', 'quality' => 'inventory_quality', 'observed' => 'inventory_observed_at'], $requestId, $quality);
    }

    /**
     * Values by ASIN, keeping only the keys a row carries (a key set to null
     * is kept: Amazon sent the field empty). A repeated ASIN: the last row wins.
     *
     * @param  list<array{asin: string, values: array<string, mixed>}>  $rows
     * @return array<string, array<string, mixed>>
     */
    public static function byAsin(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[$row['asin']] = $row['values'];
        }

        return $out;
    }
}
