<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FactWriter;

/** Writes one family's columns of `amazon_asin_weekly_metrics`. */
final class WeeklyMetrics
{
    public const TABLE = 'amazon_asin_weekly_metrics';

    /** @return array<string, string> */
    public static function scope(string $weekStart): array
    {
        return [
            'marketplace_id' => config('services.sp_api.vendor_marketplace_id') ?: 'A2EUQ1WTGCTBG2',
            'vendor_code' => 'ALL',
            'week_start' => $weekStart,
        ];
    }

    /**
     * @param  'costs'|'traffic'|'subscriptions'  $family
     * @param  list<array{asin: string, values: array<string, mixed>}>  $rows
     */
    public static function publish(string $family, string $weekStart, string $weekEnd, array $rows, int $requestId, ?string $quality, FactWriter $writer): void
    {
        $values = array_map(fn (array $v) => $v + ['week_end' => $weekEnd], DailyFacts::byAsin($rows));
        $writer->upsert(self::TABLE, self::scope($weekStart), $values, [
            'request' => "{$family}_request_id", 'quality' => "{$family}_quality", 'observed' => "{$family}_observed_at",
        ], $requestId, $quality);
    }
}
