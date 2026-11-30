<?php

use App\Scheduling\TaskRegistry;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 3, batch 2: Net Realized Price, Net PPM Monitor and Deal Funding,
 * with the old app's slugs, so the platform import carries their access
 * across. The old app's nrp:snapshot is replaced by Phase 1's weekly costs
 * (`amazon:ingest weekly-costs`).
 */
return new class extends Migration
{
    public function up(): void
    {
        ToolRegistry::register([
            'slug' => 'net-realized-price',
            'name' => 'Net Realized Price',
            'description' => 'What Amazon actually pays us per unit after PO cost concessions and contra-COGS deductions, from Amazon\'s own weekly cost figures. Includes a buy-type split and a bulk-buy calculator.',
            'group' => 'Amazon · Margin',
            'icon' => 'receipt',
            'url' => '/tools/net-realized-price',
        ]);
        ToolRegistry::register([
            'slug' => 'ppm-monitor',
            'name' => 'Net PPM Monitor',
            'description' => 'Amazon\'s own margin on our products (net PPM), not ours. Position per ASIN, a CRaP watchlist, a PPM-vs-PO-volume test, cost-increase readiness and a margin quadrant against our own numbers.',
            'group' => 'Amazon · Margin',
            'icon' => 'trend-down',
            'url' => '/tools/ppm-monitor',
        ]);
        ToolRegistry::register([
            'slug' => 'deal-funding',
            'name' => 'Amazon ASP & Deal Funding',
            'description' => 'What Amazon.ca actually sold each product for over the last 90 days (unit-weighted), plus a per-SKU funding guide for 15/20/25% off deals.',
            'group' => 'Amazon · Margin',
            'icon' => 'tag',
            'url' => '/tools/deal-funding',
        ]);

        TaskRegistry::register([
            'command' => 'legacy:import-margin',
            'name' => 'Margin tools sync from old app',
            'description' => 'Copies Net Realized Price deduction rates and settings, Net PPM settings and cost scenarios, and Deal Funding asks from the old app until the margin group moves.',
            'cron_expression' => '55 10 * * *',
        ]);
        TaskRegistry::register([
            'command' => 'legacy:import-cost-changes',
            'name' => 'Cost changes sync from old app',
            'description' => 'Copies the old Marketplace Forecast\'s cost-change log, which the Net PPM watchlist reads, until Marketplace Forecast is rebuilt (Phase 3, batch 4).',
            'cron_expression' => '57 10 * * *',
        ]);
    }

    public function down(): void
    {
        TaskRegistry::unregister('legacy:import-cost-changes');
        TaskRegistry::unregister('legacy:import-margin');
        foreach (['deal-funding', 'ppm-monitor', 'net-realized-price'] as $slug) {
            ToolRegistry::unregister($slug);
        }
    }
};
