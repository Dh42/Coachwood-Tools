<?php

use App\Scheduling\TaskRegistry;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 3, batch 3: Amazon Sales Trends and Geo Sales Intelligence, with the
 * old app's slugs, so the platform import carries their access across.
 *
 * - amazon:rollup-sales replaces the old app's amazon:vendor-sales-sync: it
 *   builds the weekly and monthly totals from this app's daily pull (10:00).
 * - geo:snapshot is registered off. The old app pulls until the sales group
 *   moves, and legacy:import-geo-sales copies it; switch it on at the move.
 */
return new class extends Migration
{
    public function up(): void
    {
        ToolRegistry::register([
            'slug' => 'amazon-sales-tracking',
            'name' => 'Amazon Sales Trends',
            'description' => 'Trend Amazon Vendor Central sales by flexible product groups (flavour, format, size, product line) instead of individual ASINs.',
            'group' => 'Amazon · Sales',
            'icon' => 'trend-up',
            'url' => '/tools/amazon-sales-tracking',
        ]);
        ToolRegistry::register([
            'slug' => 'geo-sales',
            'name' => 'Geo Sales Intelligence',
            'description' => 'Regional Amazon.ca sell-through by province and city, shipped units and revenue, read against Pricing Intelligence\'s availability. Canada only.',
            'group' => 'Amazon · Sales',
            'icon' => 'map',
            'url' => '/tools/geo-sales',
        ]);

        TaskRegistry::register([
            'command' => 'amazon:rollup-sales',
            'name' => 'Amazon sales rollups',
            'description' => 'Rolls the daily Amazon sales up into weekly and monthly totals per ASIN for Amazon Sales Trends. Runs after the daily sales pull.',
            'cron_expression' => '45 10 * * *',
        ]);
        TaskRegistry::register([
            'command' => 'geo:snapshot',
            'name' => 'Geo Sales pull',
            'description' => 'Pulls the last five weeks of regional sales (province and city) from Amazon and refreshes Geo Sales Intelligence. Off until the sales group moves.',
            'cron_expression' => '0 13 * * 1',
            'enabled' => false,
        ]);
        TaskRegistry::register([
            'command' => 'legacy:import-geo-sales',
            'name' => 'Geo Sales sync from old app',
            'description' => 'Copies Geo Sales Intelligence\'s regional sales and lookups from the old app until the sales group moves.',
            'cron_expression' => '5 11 * * *',
        ]);
    }

    public function down(): void
    {
        foreach (['legacy:import-geo-sales', 'geo:snapshot', 'amazon:rollup-sales'] as $command) {
            TaskRegistry::unregister($command);
        }
        foreach (['geo-sales', 'amazon-sales-tracking'] as $slug) {
            ToolRegistry::unregister($slug);
        }
    }
};
