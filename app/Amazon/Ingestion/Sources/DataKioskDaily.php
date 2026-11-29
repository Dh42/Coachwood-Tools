<?php

namespace App\Amazon\Ingestion\Sources;

use App\Amazon\Ingestion\FactWriter;
use Carbon\CarbonImmutable;

/**
 * Daily sales from Data Kiosk, used to backfill days the Reports API can't
 * reach, back to Amazon's two-year limit (spec 9.2: try a deeper backfill
 * in Phase 1), and to load the December 2024 history grab. Same columns
 * and family as vendor-sales-daily; amazon:backfill-daily only asks for days
 * that have no usable coverage, so the two never compete for a day.
 *
 * Shipped COGS and returns are asked for too; a field the live schema
 * rejects is dropped and the query sent again (AmazonFetcher).
 */
class DataKioskDaily extends DataKioskSource
{
    public const WINDOW_DAYS = 31;

    public function key(): string
    {
        return 'data-kiosk-daily';
    }

    public function family(): string
    {
        return 'sales_daily';
    }

    public function grain(): string
    {
        return self::DAY;
    }

    public function unitsField(): ?string
    {
        return 'ordered_units';
    }

    /** Backfill only: no scheduled windows. */
    public function windows(CarbonImmutable $today): array
    {
        return [];
    }

    protected function metrics(): array
    {
        $amount = ['amount', 'currencyCode'];

        return [
            'orders' => ['orderedUnitsWithRevenue' => ['units', 'value' => $amount]],
            'shippedOrders' => ['shippedUnitsWithRevenue' => ['units', 'value' => $amount]],
            'costs' => ['shippedCogs' => $amount],
            'customerSatisfaction' => ['customerReturns'],
        ];
    }

    protected function values(array $m): array
    {
        // A block Amazon returns as null on a row it did send means none that
        // day: the Reports API and the old weekly report show 0 for the same
        // ASIN and week (verified live 2026-11-29, compare:amazon-data). A
        // block not in the query at all is left out, so it stays unknown.
        $values = [];
        if (self::empty($m, 'orders', 'orderedUnitsWithRevenue')) {
            $values += ['ordered_units' => 0, 'ordered_revenue' => 0.0];
        } elseif (self::has($m, 'orders', 'orderedUnitsWithRevenue')) {
            $values['ordered_units'] = self::int($m['orders']['orderedUnitsWithRevenue']['units'] ?? null);
            if (self::has($m, 'orders', 'orderedUnitsWithRevenue', 'value')) {
                $values['ordered_revenue'] = self::amount($m, 'orders', 'orderedUnitsWithRevenue', 'value', 'amount');
            }
        }
        if (self::empty($m, 'shippedOrders', 'shippedUnitsWithRevenue')) {
            $values += ['shipped_units' => 0, 'shipped_revenue' => 0.0];
        } elseif (self::has($m, 'shippedOrders', 'shippedUnitsWithRevenue')) {
            $values['shipped_units'] = self::int($m['shippedOrders']['shippedUnitsWithRevenue']['units'] ?? null);
            $values['shipped_revenue'] = self::amount($m, 'shippedOrders', 'shippedUnitsWithRevenue', 'value', 'amount');
        }
        if (self::empty($m, 'costs', 'shippedCogs')) {
            $values['shipped_cogs'] = 0.0;
        } elseif (self::has($m, 'costs')) {
            $values['shipped_cogs'] = self::amount($m, 'costs', 'shippedCogs', 'amount');
        }
        if (self::empty($m, 'customerSatisfaction', 'customerReturns')) {
            $values['customer_returns'] = 0;
        } elseif (self::has($m, 'customerSatisfaction')) {
            $values['customer_returns'] = self::int($m['customerSatisfaction']['customerReturns'] ?? null);
        }

        return ['values' => $values, 'currency' => $m['shippedOrders']['shippedUnitsWithRevenue']['value']['currencyCode'] ?? $m['orders']['orderedUnitsWithRevenue']['value']['currencyCode'] ?? null];
    }

    /** True when Amazon sent the block, or the field inside it, as null. */
    private static function empty(array $m, string $block, string $field): bool
    {
        return array_key_exists($block, $m) && ($m[$block] === null || (is_array($m[$block]) && array_key_exists($field, $m[$block]) && $m[$block][$field] === null));
    }

    public function publish(string $periodStart, string $periodEnd, array $rows, int $requestId, string $quality, FactWriter $writer): void
    {
        DailyFacts::publishSales($periodStart, $rows, $requestId, $quality, $writer);
    }
}
