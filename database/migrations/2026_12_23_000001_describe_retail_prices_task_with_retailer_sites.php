<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `pricing:retail-prices` now also reads retailers' public sites (decision
 * 2026-12-10: Well.ca and Costco.ca). Only the task's description in
 * Admin > Scheduler changes; its schedule and on/off switch are left alone.
 */
return new class extends Migration
{
    private const BEFORE = 'Reads the BioSteel and Canadian Protein Shopify stores\' variant prices (read-only) for Pricing Intelligence\'s retailer prices, and suggests matches from SKUs and barcodes. Daily.';

    private const AFTER = 'Reads retailer prices for Pricing Intelligence: the BioSteel and Canadian Protein Shopify stores, and the public sites of Well.ca and Costco.ca (read-only, one slow pass). Suggests matches and lists new listings to match. Daily.';

    public function up(): void
    {
        DB::table('scheduled_tasks')->where('command', 'pricing:retail-prices')->update(['description' => self::AFTER]);
    }

    public function down(): void
    {
        DB::table('scheduled_tasks')->where('command', 'pricing:retail-prices')->update(['description' => self::BEFORE]);
    }
};
