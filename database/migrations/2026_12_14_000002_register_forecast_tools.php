<?php

use App\Scheduling\TaskRegistry;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 3, batch 4: PO Forecasting, Marketplace Forecast and Stock Forecast,
 * with the old app's slugs, so the platform import carries their access.
 *
 * - po:forecast-run and stock-forecast:run read this app's daily facts and
 *   PO lines; they pull nothing from Amazon. They stay off until the
 *   forecast group moves (PlatformImporter::DISABLED_UNTIL_CUTOVER): until
 *   then the old app runs them and legacy:import-forecast copies the runs.
 * - po:forecast-run also saves Marketplace Forecast's Sales-In run (B.1: the
 *   run history was saved only on days someone opened the page) and runs
 *   the corrected simulator in shadow.
 * - amazon:ingest open-purchase-orders (10:50) pulls Amazon's open POs for
 *   Stock Forecast, before stock-forecast:run (11:15).
 * - mkt:snapshot isn't registered: Phase 1's amazon-forecast pulls Amazon's
 *   forecast daily (B.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        ToolRegistry::register([
            'slug' => 'po-forecasting',
            'name' => 'PO Forecasting',
            'description' => 'Predicted algorithmic Amazon reorders per ASIN, with coverage targets, velocity modifiers, month overrides and known bulk-buy scenarios.',
            'group' => 'Amazon · Forecast',
            'icon' => 'calendar',
            'url' => '/tools/po-forecasting',
        ]);
        ToolRegistry::register([
            'slug' => 'marketplace-forecast',
            'name' => 'Marketplace Forecast',
            'description' => 'Sales-In and Sales-Out forecasts beside Amazon\'s own, with reason-coded adjustments, new-product ramps, bulk-buy decision support, a cost watchlist and an end-of-life review queue.',
            'group' => 'Amazon · Forecast',
            'icon' => 'cart',
            'url' => '/tools/marketplace-forecast',
        ]);
        ToolRegistry::register([
            'slug' => 'stock-forecast',
            'name' => 'Stock Forecast',
            'description' => 'Daily stock-out risk per active product: 30 days of Amazon sales against on-hand inventory and every open purchase order, walked forward 90 days. Plus a live Cin7 eligible-stock check.',
            'group' => 'Amazon · Forecast',
            'icon' => 'box',
            'url' => '/tools/stock-forecast',
        ]);

        TaskRegistry::register([
            'command' => 'amazon:ingest open-purchase-orders',
            'name' => 'Amazon data: open purchase orders',
            'description' => 'Amazon\'s open POs (New and Acknowledged) created in the last 180 days, replaced each pull, for Stock Forecast.',
            'cron_expression' => '50 10 * * *',
        ]);
        TaskRegistry::register([
            'command' => 'po:forecast-run',
            'name' => 'PO forecast run',
            'description' => 'Simulates predicted algorithmic reorders per ASIN from this app\'s sales, inventory and PO history, saves Marketplace Forecast\'s Sales-In run, and runs the corrected simulator in shadow. Off until the forecast group moves.',
            'cron_expression' => '30 11 * * 1',
            'enabled' => false,
        ]);
        TaskRegistry::register([
            'command' => 'stock-forecast:run',
            'name' => 'Stock forecast run',
            'description' => 'Stock-out risk per active product from this app\'s sales, inventory and open purchase orders. Off until the forecast group moves.',
            'cron_expression' => '15 11 * * *',
            'enabled' => false,
        ]);
        TaskRegistry::register([
            'command' => 'legacy:import-forecast',
            'name' => 'Forecast tools sync from old app',
            'description' => 'Copies PO Forecasting\'s, Marketplace Forecast\'s and Stock Forecast\'s settings and runs from the old app until the forecast group moves.',
            'cron_expression' => '10 11 * * *',
        ]);
    }

    public function down(): void
    {
        foreach (['legacy:import-forecast', 'stock-forecast:run', 'po:forecast-run', 'amazon:ingest open-purchase-orders'] as $command) {
            TaskRegistry::unregister($command);
        }
        foreach (['stock-forecast', 'marketplace-forecast', 'po-forecasting'] as $slug) {
            ToolRegistry::unregister($slug);
        }
    }
};
