<?php

use App\Pricing\Retail\Crawl\CostcoCaCrawler;
use App\Pricing\Retail\Crawl\WellCaCrawler;

/*
 * Pricing Intelligence (Phase 2, docs/phase-2-plan.md). Starting values
 * marked [A] in the plan; each can be changed here without a code change.
 * The ported Price Monitor's own settings stay in config/price_monitor.php.
 */
return [

    // Price observations older than this are deleted by pricing:prune [A: 3 years].
    'observation_retention_days' => (int) env('PRICING_OBSERVATION_RETENTION_DAYS', 1095),

    // A finished scan's queue rows are only needed while it runs.
    'scan_queue_retention_days' => 14,

    // Scan tiers (spec 10.3; decision 2026-11-29, answer 8) [A].
    'tier_a_size' => (int) env('PRICING_TIER_A_SIZE', 30),
    'tier_a_province' => 'ON',
    'daily_page_ceiling' => (int) env('PRICING_DAILY_PAGE_CEILING', 800),
    'revenue_ranking_days' => 90,

    // Retailer price crawlers (decision 2026-12-10): `pricing:retail-prices`
    // reads these retailers' public sites once a day. See
    // App\Pricing\Retail\Crawl\PageFetcher for how it behaves.
    'crawl' => [
        // One class per retailer, read in this order. Tried 2026-12-10 and
        // not here because the site refuses automated readers: Walmart.ca,
        // healthyplanetcanada.com and nationalnutrition.ca.
        'retailers' => [
            WellCaCrawler::class,
            CostcoCaCrawler::class,
        ],
        // Our brands, as retailers name them.
        'brands' => ['BioSteel'],
        // What the crawler calls itself. It says it is a bot; add a contact
        // address after the name if a retailer should be able to reach us.
        'user_agent' => env('PRICING_CRAWL_USER_AGENT', 'Mozilla/5.0 (compatible; RetailPriceCheck/1.0)'),
        'pause_ms' => (int) env('PRICING_CRAWL_PAUSE_MS', 3000),
        'max_pages' => (int) env('PRICING_CRAWL_MAX_PAGES', 150),   // per run, all retailers together
        'timeout_seconds' => 40,
    ],

    // Offers (step 5): getItemOffers, 0.5 requests a second [D].
    'offers_pause_ms' => 2100,

    // Amazon.ca's own seller ID in the offers API. Verified 2026-11-29: on 13
    // saved listings, the offer with this ID was the buy-box winner exactly
    // where the page said "Amazon.ca".
    'amazon_seller_id' => 'A3DWYIK6Y9EEQB',

    // Who gets the new price alerts (step 7), comma-separated. Empty: every
    // active admin. Shadow alerts until the pricing group moves.
    'alerts_to' => env('PRICING_ALERTS_TO', ''),

    // Parser health (spec 10.1): a scan with more than this share of pages
    // unreadable or without an offer is suspect, and admins are emailed [A].
    'parser_health_max_pct' => 30,

    'offer_retention_days' => (int) env('PRICING_OFFER_RETENTION_DAYS', 1095),

    // Products are edited in the old app until Phase 1 (decision 2026-11-25).
    'old_products_url' => env('PRICING_OLD_PRODUCTS_URL', 'https://tools.biosteel.com/tools/price-monitor/products'),

];
