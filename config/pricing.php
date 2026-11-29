<?php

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

    // Products are edited in the old app until Phase 1 (decision 2026-11-25).
    'old_products_url' => env('PRICING_OLD_PRODUCTS_URL', 'https://tools.biosteel.com/tools/price-monitor/products'),

];
