<?php

use App\Scheduling\TaskRegistry;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pricing Intelligence, rebuilt from the Amazon.ca Price Monitor (Phase 2
 * plan, step 3; decision 2026-11-29: renamed, new URL and permission, the
 * old URL redirects, access carried over by the platform import).
 *
 * The old app's two tasks are registered switched off, and the platform
 * import keeps them off until the `pricing` group moves
 * (PlatformImporter::DISABLED_UNTIL_CUTOVER):
 * - price-monitor:scan: only one app may scan Amazon.ca, and until the end
 *   of Phase 3 that is the old app
 * - price-monitor:near-cost-alert: the old app still sends it; a second copy
 *   would email the same people twice. The page's "Send test" previews it.
 *
 * The alert settings row is the old app's seed (near cost only); the import
 * replaces it with the old app's row.
 */
return new class extends Migration
{
    public function up(): void
    {
        ToolRegistry::register([
            'slug' => 'pricing-intelligence',
            'name' => 'Pricing Intelligence',
            'description' => "BioSteel's Amazon.ca prices and delivery estimates by province, from a scan of every listing, with trends and a daily price alert. Rebuilt from the Amazon.ca Price Monitor.",
            'group' => 'Amazon · Pricing',
            'icon' => 'tag',
            'url' => '/tools/pricing-intelligence',
        ]);

        TaskRegistry::register([
            'command' => 'price-monitor:scan',
            'name' => 'Amazon.ca Price Monitor Scan',
            'description' => 'Scans Amazon.ca prices and delivery estimates for every active product in each province, once a day; runs every 2 hours to resume a run cut short. Off until the pricing group moves: the old app scans until then.',
            'cron_expression' => '0 */2 * * *',
            'enabled' => false,
        ]);
        TaskRegistry::register([
            'command' => 'price-monitor:near-cost-alert',
            'name' => 'Price Monitor: Near-Cost Alert',
            'description' => 'Emails the alert recipients every product in the chosen categories from the latest complete scan. Off until the pricing group moves: the old app sends it until then.',
            'cron_expression' => '0 7 * * *',
            'timezone' => 'America/Toronto',
            'enabled' => false,
        ]);

        DB::table('price_monitor_alert_settings')->insertOrIgnore([
            'id' => 1, 'categories' => json_encode(['nearcost']), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        TaskRegistry::unregister('price-monitor:scan');
        TaskRegistry::unregister('price-monitor:near-cost-alert');
        ToolRegistry::unregister('pricing-intelligence');
    }
};
