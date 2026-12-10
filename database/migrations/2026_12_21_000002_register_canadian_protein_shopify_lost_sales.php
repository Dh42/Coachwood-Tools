<?php

use App\Scheduling\TaskRegistry;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * Canadian Protein Shopify Lost Sales: the BioSteel tool for the second
 * store (decision D7). New here; the old app never had it.
 *
 * The sweep is registered switched off: it needs the store's own Shopify
 * app (STOCKOUT_CP_SHOPIFY_CLIENT_ID and _SECRET) and would fail every 15
 * minutes without it. Lesley switches it on in Admin > Scheduler. The
 * existing clean-up (`stockout:prune-snapshots`) covers both stores.
 */
return new class extends Migration
{
    private const SWEEP = 'stockout:snapshot-inventory --store=CP';

    public function up(): void
    {
        ToolRegistry::register([
            'slug' => 'canadian-protein-shopify-lost-sales',
            'name' => 'Canadian Protein Shopify Lost Sales',
            'description' => "Gross revenue lost to stockouts on the Canadian Protein Shopify store, reconstructed from Shopify's own historical inventory and sales data and ranked by dollar impact.",
            'group' => 'Canadian Protein Shopify',
            'icon' => 'trend-down',
            'url' => '/tools/canadian-protein-shopify-lost-sales',
        ]);

        TaskRegistry::register([
            'command' => self::SWEEP,
            'name' => 'Lost Sales Inventory Snapshot (CP)',
            'description' => 'Sweeps current inventory quantities for every tracked Canadian Protein variant into inventory_snapshots. Off until the store\'s Shopify app is set up.',
            'cron_expression' => '7-59/15 * * * *',
            'enabled' => false,
        ]);
    }

    public function down(): void
    {
        TaskRegistry::unregister(self::SWEEP);
        ToolRegistry::unregister('canadian-protein-shopify-lost-sales');
    }
};
