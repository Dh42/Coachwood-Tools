<?php

use App\Scheduling\TaskRegistry;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 1 (docs/phase-1-plan.md): the two new tools and the ingestion tasks.
 *
 * Every task only reads from Amazon, so they run now, beside the old app's
 * own pulls (shadow running). Times are UTC and start at 10:00, after the
 * old app's SP-API work (00:00 to 08:30), the listings audit (08:30) and
 * the offers scan (09:10, 09:30): spec 14.2, stagger the two apps.
 */
return new class extends Migration
{
    private const TASKS = [
        ['command' => 'amazon:ingest vendor-sales-daily', 'name' => 'Amazon data: daily sales', 'description' => 'Daily sales per ASIN for the 13 days ending 3 days ago, re-read every day so restated days are picked up.', 'cron_expression' => '0 10 * * *'],
        ['command' => 'amazon:ingest vendor-inventory-daily', 'name' => 'Amazon data: daily inventory', 'description' => 'Daily inventory per ASIN (on hand, open PO, aged, rates) for the 7 days ending 3 days ago.', 'cron_expression' => '20 10 * * *'],
        ['command' => 'amazon:ingest purchase-orders', 'name' => 'Amazon data: purchase orders', 'description' => 'A snapshot of every PO line created in the last 14 days. Unknown quantities stay unknown.', 'cron_expression' => '40 10 * * *'],
        ['command' => 'amazon:ingest amazon-forecast', 'name' => 'Amazon data: Amazon\'s forecast', 'description' => 'Amazon\'s current demand forecast. Daily, since a missed one can never be fetched later; a corrected forecast is kept as a new revision.', 'cron_expression' => '0 11 * * *'],
        ['command' => 'amazon:ingest vendor-sales-weekly', 'name' => 'Amazon data: weekly sales report', 'description' => 'Amazon\'s own weekly sales report for the last 6 weeks, to check the daily totals against.', 'cron_expression' => '20 11 * * 1'],
        ['command' => 'amazon:ingest weekly-costs', 'name' => 'Amazon data: weekly costs', 'description' => 'Weekly shipped COGS, contra-COGS, discounts, ASP and net PPM for the last 5 weeks (Data Kiosk).', 'cron_expression' => '40 11 * * 1'],
        ['command' => 'amazon:ingest weekly-traffic', 'name' => 'Amazon data: weekly traffic', 'description' => 'Weekly glance views, lost featured offer, out-of-stock rate and sell-through for the last 5 weeks (Data Kiosk).', 'cron_expression' => '10 12 * * 1'],
        ['command' => 'amazon:ingest weekly-subscriptions', 'name' => 'Amazon data: weekly Subscribe & Save', 'description' => 'Weekly Subscribe & Save metrics for every active product, last 5 weeks.', 'cron_expression' => '40 12 * * 1'],
        ['command' => 'catalog:refresh', 'name' => 'Catalog: refresh ASIN list', 'description' => 'Records every ASIN seen in sales, inventory, forecasts, POs and the price monitor, for Catalog Reconciliation.', 'cron_expression' => '30 13 * * *'],
        ['command' => 'compare:amazon-data --record', 'name' => 'Amazon data: compare with the old app', 'description' => 'Phase 1 gate: checks this app\'s Amazon data against the old app\'s (0.5%) and records the result for Data Reliability.', 'cron_expression' => '0 14 * * *'],
    ];

    public function up(): void
    {
        ToolRegistry::register([
            'slug' => 'data-reliability',
            'name' => 'Data Reliability',
            'description' => 'Whether each Amazon data feed is complete and up to date: last good period, failures, quarantined periods, restatements, scanner health and the match with the old app.',
            'group' => 'Amazon · Data',
            'icon' => 'inbox',
            'url' => '/tools/data-reliability',
        ]);
        ToolRegistry::register([
            'slug' => 'catalog-reconciliation',
            'name' => 'Catalog Reconciliation',
            'description' => 'Every ASIN from every Amazon source, and where it is missing: forecast, catalog, unit spec, family or cost. Unit specs are edited here.',
            'group' => 'Amazon · Data',
            'icon' => 'file',
            'url' => '/tools/catalog-reconciliation',
        ]);

        foreach (self::TASKS as $task) {
            TaskRegistry::register($task);
        }
    }

    public function down(): void
    {
        foreach (self::TASKS as $task) {
            TaskRegistry::unregister($task['command']);
        }
        ToolRegistry::unregister('catalog-reconciliation');
        ToolRegistry::unregister('data-reliability');
    }
};
