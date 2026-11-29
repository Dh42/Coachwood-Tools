<?php

use App\Scheduling\TaskRegistry;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 3, batch 1: PO Checker, PO Stats and PO Classification, with the
 * old app's slugs, so the platform import carries their access across. The
 * old app's po:snapshot is replaced by `amazon:ingest purchase-orders`
 * (Phase 1). po:classify runs after that pull (PlatformImporter keeps it at
 * 11:00 until the purchase-orders group moves).
 */
return new class extends Migration
{
    public function up(): void
    {
        ToolRegistry::register([
            'slug' => 'po-checker',
            'name' => 'PO Checker',
            'description' => 'Upload an Amazon Vendor Central POItemExport, check every SKU against Cin7 stock, adjust accepted quantities, and export the results back to Amazon and Cin7.',
            'group' => 'Amazon · Purchase orders',
            'icon' => 'box',
            'url' => '/tools/po-checker',
        ]);
        ToolRegistry::register([
            'slug' => 'po-stats',
            'name' => 'PO Stats',
            'description' => 'Volume, acceptance and lost-revenue figures across every Amazon Vendor Central PO, for any date range. Only POs with known accepted quantities count toward fill rate.',
            'group' => 'Amazon · Purchase orders',
            'icon' => 'bars',
            'url' => '/tools/po-stats',
        ]);
        ToolRegistry::register([
            'slug' => 'po-classification',
            'name' => 'PO Classification',
            'description' => 'How each Vendor Central PO is classified (bulk buy, algorithmic or review), with manual overrides. Born to Run and manually pushed orders exist only as overrides set here.',
            'group' => 'Amazon · Purchase orders',
            'icon' => 'tag',
            'url' => '/tools/po-classification',
        ]);

        TaskRegistry::register([
            'command' => 'legacy:import-purchase-orders',
            'name' => 'PO tools sync from old app',
            'description' => 'Copies PO Checker uploads, PO overrides, classification settings, holidays and warehouses from the old app until the purchase-orders group moves.',
            'cron_expression' => '50 10 * * *',
        ]);
        TaskRegistry::register([
            'command' => 'po:classify',
            'name' => 'PO Classify',
            'description' => 'Classifies every current PO line as bulk buy, algorithmic or review, from this app\'s PO lines. Runs after the daily purchase-order pull.',
            'cron_expression' => '0 11 * * *',
        ]);
    }

    public function down(): void
    {
        TaskRegistry::unregister('po:classify');
        TaskRegistry::unregister('legacy:import-purchase-orders');
        foreach (['po-classification', 'po-stats', 'po-checker'] as $slug) {
            ToolRegistry::unregister($slug);
        }
    }
};
