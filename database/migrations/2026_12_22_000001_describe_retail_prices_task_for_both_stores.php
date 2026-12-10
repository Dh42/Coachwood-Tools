<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `pricing:retail-prices` now reads Canadian Protein's Shopify store as
 * well as BioSteel's (decision 2026-12-10). Only the task's description in
 * Admin > Scheduler changes; its schedule and on/off switch are left alone.
 */
return new class extends Migration
{
    private const BEFORE = 'Reads the BioSteel Shopify store\'s variant prices (read-only) for Pricing Intelligence\'s retailer prices, and suggests matches from SKUs and barcodes. Daily.';

    private const AFTER = 'Reads the BioSteel and Canadian Protein Shopify stores\' variant prices (read-only) for Pricing Intelligence\'s retailer prices, and suggests matches from SKUs and barcodes. Daily.';

    public function up(): void
    {
        DB::table('scheduled_tasks')->where('command', 'pricing:retail-prices')->update(['description' => self::AFTER]);
    }

    public function down(): void
    {
        DB::table('scheduled_tasks')->where('command', 'pricing:retail-prices')->update(['description' => self::BEFORE]);
    }
};
