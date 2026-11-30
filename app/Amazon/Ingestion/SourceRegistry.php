<?php

namespace App\Amazon\Ingestion;

use App\Amazon\Ingestion\Sources\AmazonForecast;
use App\Amazon\Ingestion\Sources\DataKioskDaily;
use App\Amazon\Ingestion\Sources\OpenPurchaseOrders;
use App\Amazon\Ingestion\Sources\PurchaseOrders;
use App\Amazon\Ingestion\Sources\VendorInventoryDaily;
use App\Amazon\Ingestion\Sources\VendorSalesDaily;
use App\Amazon\Ingestion\Sources\VendorSalesWeekly;
use App\Amazon\Ingestion\Sources\WeeklyCosts;
use App\Amazon\Ingestion\Sources\WeeklySubscriptions;
use App\Amazon\Ingestion\Sources\WeeklyTraffic;
use InvalidArgumentException;

/** Every ingestion source, by key (Phase 1 plan, section 2). */
final class SourceRegistry
{
    public const SOURCES = [
        VendorSalesDaily::class,
        VendorInventoryDaily::class,
        PurchaseOrders::class,
        OpenPurchaseOrders::class,
        AmazonForecast::class,
        VendorSalesWeekly::class,
        WeeklyCosts::class,
        WeeklyTraffic::class,
        WeeklySubscriptions::class,
        DataKioskDaily::class,
    ];

    /** How often each family is expected, in hours, for the freshness check. */
    public const CADENCE_HOURS = [
        'sales_daily' => 26,
        'inventory_daily' => 26,
        'purchase_orders' => 26,
        'open_purchase_orders' => 26,
        'forecast' => 26,
        'sales_weekly_report' => 7 * 24 + 2,
        'weekly_costs' => 7 * 24 + 2,
        'weekly_traffic' => 7 * 24 + 2,
        'weekly_subscriptions' => 7 * 24 + 2,
    ];

    /** Plain names for the pages. */
    public const FAMILY_LABELS = [
        'sales_daily' => 'Daily sales',
        'inventory_daily' => 'Daily inventory',
        'purchase_orders' => 'Purchase orders',
        'open_purchase_orders' => 'Open purchase orders',
        'forecast' => "Amazon's forecast",
        'sales_weekly_report' => "Amazon's weekly sales report",
        'weekly_costs' => 'Weekly costs and net PPM',
        'weekly_traffic' => 'Weekly traffic',
        'weekly_subscriptions' => 'Weekly Subscribe & Save',
    ];

    public static function get(string $key): Source
    {
        foreach (self::all() as $source) {
            if ($source->key() === $key) {
                return $source;
            }
        }

        throw new InvalidArgumentException("Unknown ingestion source \"{$key}\". Known: ".implode(', ', self::keys()).'.');
    }

    /** @return list<Source> */
    public static function all(): array
    {
        return array_map(fn (string $class) => app($class), self::SOURCES);
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_map(fn (Source $s) => $s->key(), self::all());
    }
}
