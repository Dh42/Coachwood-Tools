<?php

/*
 * Moving tools from the old app one at a time (build spec section 14.3,
 * decision 2026-12-07). Each group moves together: its tools, the tables
 * its imports copy, its scheduled tasks and its external writes. Groups are
 * in the plan's step order, which is also `legacy:sync`'s order.
 *
 * - tools: tool slugs here
 * - imports / compares: the commands that copy and check its tables while
 *   the old app still owns them
 * - task_prefixes: scheduled task commands that belong to it (matched on
 *   the command's name, before any argument)
 * - after_move: steps `cutover:move` lists for after the move
 *
 * Which groups have moved is stored in `tool_cutovers` (cutover:move).
 */
return [
    // Run by legacy:sync whatever has moved: the platform until the final
    // cutover, and the product lists and traffic until Phase 1 rebuilds them.
    'shared_imports' => ['legacy:import-platform', 'legacy:import-products', 'legacy:import-vc-traffic'],

    'groups' => [
        'team-app-stats' => [
            'label' => 'BioSteel App Stats',
            'tools' => ['team-app-stats'],
            'imports' => ['legacy:import-team-app-stats'],
            'compares' => ['compare:team-app-stats'],
            'task_prefixes' => ['team-app-stats:'],
        ],
        'walmart-us' => [
            'label' => 'Walmart US Listing Auditor',
            'tools' => ['walmart-us-listing-auditor'],
            'imports' => ['legacy:import-walmart-us'],
            'compares' => ['compare:walmart-us'],
            'task_prefixes' => ['walmart-us:'],
        ],
        'us-product-reviews' => [
            'label' => 'US Product Reviews',
            'tools' => ['us-product-reviews'],
            'imports' => ['legacy:import-us-product-reviews'],
            'compares' => ['compare:us-product-reviews'],
            'task_prefixes' => ['feedback:'],
        ],
        'lost-sales' => [
            'label' => 'BioSteel Shopify Lost Sales',
            'tools' => ['biosteel-shopify-lost-sales'],
            'imports' => ['legacy:import-lost-sales'],
            'compares' => ['compare:lost-sales'],
            'task_prefixes' => ['stockout:'],
            'after_move' => ['Run `stockout:register-webhook`, check that inventory updates arrive at /webhooks/shopify/inventory-levels-update, then remove the old app\'s subscription in Shopify.'],
        ],
        'cdq-report' => [
            'label' => 'CDQ Listing Quality Report',
            'tools' => ['cdq-report'],
            'imports' => ['legacy:import-cdq-report'],
            'compares' => ['compare:cdq-report'],
            'task_prefixes' => ['cdq:'],
            'after_move' => ['The old app has no Anthropic key, so nothing else changes: `cdq:consistency` already runs here.'],
        ],
        'asp-tracker' => [
            'label' => 'ASP Trackers (Canadian Protein and BioSteel)',
            'tools' => ['asp-tracker', 'asp-tracker-bs'],
            'imports' => ['legacy:import-asp-tracker'],
            'compares' => ['compare:asp-tracker'],
            'task_prefixes' => ['asp:'],
            'after_move' => [
                'Run `asp:register-webhooks CP` and `asp:register-webhooks BS`, check that orders arrive, then remove the old app\'s subscriptions in Shopify.',
                'If a backfill is needed, enable `asp:backfill CP` / `asp:backfill BS` in Admin > Scheduler (they stay off until then).',
            ],
        ],
        'team-sponsorship' => [
            'label' => 'Team Sponsorship and Sponsorship Stats',
            'tools' => ['team-sponsorship', 'team-sponsorship-stats'],
            'imports' => ['legacy:import-team-sponsorship'],
            'compares' => ['compare:team-sponsorship'],
            'task_prefixes' => ['team-sponsorship:'],
            'after_move' => ['Send one real sponsorship and check the draft order, the invoice email and the Klaviyo event.'],
        ],
        // One group: the Image Manager logs to the editors' `listing_edits`,
        // and SC's Sync Products owns `sc_products` once this has moved.
        'listings' => [
            'label' => 'VC and SC Listings Editors, VC Image Manager',
            'tools' => ['vc-listings', 'sc-listings', 'vc-image-manager'],
            'imports' => ['legacy:import-listings', 'legacy:import-image-manager'],
            'compares' => ['compare:listings', 'compare:image-manager'],
            'task_prefixes' => ['listings:'],
            'after_move' => [
                'In Admin > Scheduler, set `listings:audit-run` back to 0 8 * * * (it ran at 08:30 beside the old app).',
                'Make one small real edit in each editor and check it in Seller and Vendor Central.',
                'Before `tools.biosteel.com` moves here, copy the image files (README, VC Image Manager).',
            ],
        ],
        // Decision 2026-11-29: product editing moves here. Until this group
        // moves, legacy:import-products copies the old app's product tables
        // over this app's nightly, and the Products page is read-only.
        'products' => [
            'label' => 'Products (the Vendor Central product list, groups, case packs, catalog attributes)',
            'tools' => ['products'],
            'imports' => ['legacy:import-products'],
            'compares' => ['compare:products'],
            'task_prefixes' => ['products:'],
            'after_move' => [
                'From now on, edit products only here. The old app\'s Amazon tools (POs, forecasts, NRP, PPM, Deal Funding, Geo Sales, Sales Trends, Birdseye) keep reading the old app\'s copy until Phase 3 rebuilds them, so change COGS or cost in both apps if those tools need it.',
                'Tell anyone who edits products to stop using the old app\'s Price Monitor > Manage Products page: its changes no longer reach this app.',
            ],
        ],
        // Phase 3, batch 1. The old app keeps po:snapshot and po:classify on:
        // its PO Forecasting (batch 4) still reads them.
        'purchase-orders' => [
            'label' => 'PO Checker, PO Stats and PO Classification',
            'tools' => ['po-checker', 'po-stats', 'po-classification'],
            'imports' => ['legacy:import-purchase-orders'],
            'compares' => ['compare:purchase-orders'],
            'task_prefixes' => ['legacy:import-purchase-orders'],
            'after_move' => [
                'In Admin > Scheduler here, switch off legacy:import-purchase-orders: it refuses after the move, so each run would fail and email admins.',
                'In the old app, leave po:snapshot and po:classify switched on: its PO Forecasting still reads them until batch 4.',
                'Overrides set here no longer reach the old app\'s PO Forecasting. Set any that matter to it in both apps until batch 4.',
                'Check that CIN7_API_KEY and CIN7_BRANCH_ID are in this app\'s .env, then check one PO in PO Checker.',
            ],
        ],
        // Phase 3, batch 2. The old app keeps nrp:snapshot on: its VC Birdseye
        // (Phase 4) still reads nrp_cost_current. legacy:import-cost-changes
        // ran with this group's move and belongs to the forecast group now.
        'margin' => [
            'label' => 'Net Realized Price, Net PPM Monitor and Deal Funding',
            'tools' => ['net-realized-price', 'ppm-monitor', 'deal-funding'],
            'imports' => ['legacy:import-margin', 'legacy:import-cost-changes'],
            'compares' => ['compare:margin'],
            'task_prefixes' => ['legacy:import-margin'],
            'after_move' => [
                'In Admin > Scheduler here, switch off legacy:import-margin: it refuses after the move, so each run would fail and email admins. Leave legacy:import-cost-changes on until Marketplace Forecast moves (batch 4).',
                'In the old app, leave nrp:snapshot switched on: its VC Birdseye still reads it.',
                'Deduction rates, PPM settings, cost scenarios and funding asks are now edited only here. Tell the people who use them.',
                'Cost changes are still logged in the old app\'s Marketplace Forecast until batch 4; the Net PPM watchlist here picks them up the next morning.',
            ],
        ],
        // Phase 3, batch 3. Sales Trends has nothing to copy: it reads this
        // app's rollups of the daily facts, and its product groups moved with
        // products. Geo Sales is copied until this moves, then pulled here.
        'sales' => [
            'label' => 'Amazon Sales Trends and Geo Sales Intelligence',
            'tools' => ['amazon-sales-tracking', 'geo-sales'],
            'imports' => ['legacy:import-geo-sales'],
            'compares' => ['compare:sales-views'],
            'task_prefixes' => ['geo:', 'legacy:import-geo-sales'],
            'after_move' => [
                'In Admin > Scheduler here, switch off legacy:import-geo-sales (it refuses after the move) and switch on geo:snapshot (Mondays 13:00 UTC).',
                'In the old app, switch off geo:snapshot: only one app needs to pull regional sales.',
                'Run `geo:backfill country_province --restart` and then `geo:backfill province_city 2025-01-01 1 --restart` (one month per request) to pull the history again in Canadian dollars (found issue 45). Until both finish, revenue on Geo Sales shows as "mixed" and is hidden.',
                'Product groups are edited only here now (Amazon Sales Trends > Groups).',
            ],
        ],
        // Phase 3, batch 4. The old app keeps po:forecast-run, stock-forecast:run,
        // po:snapshot and po:classify on: its VC Birdseye (Phase 4) reads them.
        // The forecast runs here read this app's data and pull nothing.
        'forecast' => [
            'label' => 'PO Forecasting, Marketplace Forecast and Stock Forecast',
            'tools' => ['po-forecasting', 'marketplace-forecast', 'stock-forecast'],
            'imports' => ['legacy:import-forecast', 'legacy:import-cost-changes'],
            'compares' => ['compare:forecast'],
            'task_prefixes' => ['po:forecast-run', 'stock-forecast:', 'legacy:import-forecast', 'legacy:import-cost-changes'],
            'after_move' => [
                'In Admin > Scheduler here, switch off legacy:import-forecast and legacy:import-cost-changes (they refuse after the move), and switch on po:forecast-run and stock-forecast:run.',
                'In the old app, leave po:forecast-run, stock-forecast:run, po:snapshot and po:classify switched on: its VC Birdseye still reads them until Phase 4. Its mkt:snapshot can be switched off: this app pulls Amazon\'s forecast daily.',
                'Coverage targets, velocity modifiers, month overrides, bulk-buy scenarios, Marketplace adjustments, ramps, cost changes and the end-of-life queue are now edited only here. Tell the people who use them.',
                'The corrected PO simulator runs in shadow with each PO forecast run. Compare it on PO Forecasting > Shadow before switching (decision 2026-11-29).',
                'The Sales-In export now includes bulk-buy units, with algorithmic, bulk and total columns per month. Tell whoever receives it.',
            ],
        ],
        // Phase 2. Moves at the end of Phase 3, when the old tools that read
        // price_checks have been rebuilt (decision 2026-11-29). Until then the
        // old app scans Amazon.ca and legacy:import-price-monitor copies it hourly.
        'pricing' => [
            'label' => 'Pricing Intelligence (the old Amazon.ca Price Monitor)',
            'tools' => ['pricing-intelligence'],
            'imports' => ['legacy:import-price-monitor'],
            'compares' => ['compare:price-monitor'],
            'task_prefixes' => ['price-monitor:', 'pricing:'],
            'after_move' => [
                'In Admin > Scheduler, switch off `legacy:import-price-monitor` (it refuses now anyway).',
                'Only one app may scan Amazon.ca: check that the old app\'s `price-monitor:scan` is off, then switch on `pricing:scan --tier=A` and `pricing:scan --tier=B` here. Leave this app\'s `price-monitor:scan` off: the two tiers replace it.',
                'Check that the old app\'s `price-monitor:near-cost-alert` is off, then switch on `price-monitor:near-cost-alert` here, so the alert is sent once.',
                'The old app\'s VC Birdseye keeps its prices from the switch day until it moves in Phase 4 (decision 2026-12-01).',
            ],
        ],
        // Phase 4, batch 1. The old VC Birdseye becomes the Control Centre's
        // product cards. Nothing to copy: the cards read this app's tables,
        // and the AI summaries are written afresh. The exception engine isn't
        // in this group: it reads only this app's data and runs from the start.
        'control-centre' => [
            'label' => 'Control Centre (the old VC Birdseye)',
            'tools' => ['control-centre'],
            'imports' => [],
            'compares' => [],
            'task_prefixes' => ['control-centre:'],
            'after_move' => [
                'In the old app, check that vc-birdseye:summarize and the VC Birdseye tool are off, then switch on control-centre:summarize here, so the Anthropic API is called once a night, not twice.',
                'Run `control-centre:summarize` once to write every card\'s summary.',
            ],
        ],
    ],
];
