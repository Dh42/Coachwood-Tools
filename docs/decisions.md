# Decisions

Each entry records a decision that replaces or adds to a default in `docs/build-spec.md`. Where this file and the spec differ, this file wins. Newest first.

## 2026-12-10: reading retailers' public sites

Decided by Lesley: "Reading the public site is the only way", daily, for Walmart.ca, Costco.ca, healthyplanet.ca, Well.ca and nationalnutrition.ca, with others to follow; the crawler finds products itself and flags new ones. The crawler's manners below are Claude's defaults.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Automated collection | Retailer prices are read from retailers' public sites, daily, by `pricing:retail-prices` | D1 "no automated collection from third-party retailer sites"; the spec's "only after Lesley confirms the method with counsel". Lesley's message doesn't mention counsel |
| Manners | The crawler says it is a bot, obeys robots.txt, pauses between requests, has a page ceiling, and stops when a site refuses it. It does not disguise itself, solve bot checks or sign in | New |
| Blocked sites | Walmart.ca, healthyplanetcanada.com and nationalnutrition.ca refuse automated readers (tried 2026-12-10), so they aren't collected. Their prices stay manual or CSV unless the retailer or a data vendor offers a feed | New |
| New products | A product a retailer adds becomes a listing on the next run and is listed under Matches until a person matches it. Nothing counts as evidence until then | New |
| Use | Unchanged: retailer prices are evidence only, with no workflow for pressuring retailers on price | Spec, kept |

## 2026-12-10: Lost Sales for Canadian Protein

Lesley: "lets go ahead with your next suggestion", the first of the three later items. These are defaults Claude chose; Lesley can change any of them.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Second store | Canadian Protein Shopify Lost Sales is the BioSteel tool for the second store: its own tool, URL (`/tools/canadian-protein-shopify-lost-sales`) and permission, in the "Canadian Protein Shopify" group. Same method and page. Every Lost Sales table has a `store` column (`BS` or `CP`) | D7 "a version for the other brand will follow" |
| Shopify app | The store needs its own custom app, like BioSteel's, with `STOCKOUT_CP_SHOPIFY_CLIENT_ID` and `_SECRET`. No other tool's token is reused | New |
| What counts | Nothing is excluded for Canadian Protein yet (BioSteel excludes merch and samples), and there is no RTD-to-PET rule. Exclusions go in `config/stockout.php` once the first results are seen | New |
| Sweep | The 15-minute sweep for Canadian Protein is registered switched off. Nothing reads its rows yet, as for BioSteel | New |
| Before the move | `stockout:derive-intervals` and `stockout:estimate-lost-sales` refuse another store until `cutover:move lost-sales`, because the old-app import copies those two tables whole | New |
| Retailer prices | Canadian Protein's Shopify store is a second retailer price source in Pricing Intelligence (`shopify_cp`, "Canadian Protein Shopify"), read daily by `pricing:retail-prices` with the ASP Tracker's token. Matches are suggested from SKUs and barcodes and need a person to verify them, as for BioSteel | Phase 2 plan "BioSteel only for now" |

## 2026-12-10: Stock Forecast's verdict, and no Slack

Lesley, answering the two questions left open on 2026-12-05 and 2026-12-02: "no digest to slack, we do not use it. but yes on the stock risks".

| Topic | Decision | Replaces |
| --- | --- | --- |
| Stock Forecast's verdict (spec 9.4) | **The forecast engine's walk replaces the 30-day average.** Status, stock-out date, days of stock and next PO come from the live demand model's forecast, crediting only POs Amazon has acknowledged. The Control Centre's stock-out rule and product cards follow, since they read the same rows | Decision 2026-11-29: "Stock Forecast moves as is"; the 2026-12-05 default (in shadow on the Lab) |
| Daily digest on Slack | **No.** The company doesn't use Slack. The digest stays email only, and nothing for Slack is built | Phase 4 plan question 1; spec 17 "by email and Slack" |

## 2026-12-01: Phase 4 scope (exceptions and deductions)

Lesley, answering four questions before Phase 4 was planned.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Daily digest (spec 11.4) | **Every admin, daily at 7:30 Toronto time, email only,** once an incident type has finished its two weeks in shadow. Recipients and time are settings | Spec 17: "who receives alerts, by email and Slack, and at what time" |
| Who works an incident (spec 11.4) | **Admins only** acknowledge, take or assign ownership, and resolve. Everyone else with access sees incidents but can't change them | Spec 11.4 didn't say who |
| Deduction disputes (spec 12.1) | **Tracked:** each deduction line has a dispute status and a note, and the page shows undisputed lines with their age. Disputes are still filed in Vendor Central | |
| VC Birdseye's nightly AI summary (spec 11.5) | **Kept** on the Control Centre's product cards, as it is | |

## 2026-12-01: the Amazon.ca scanner switch

Lesley, answering one question before the `pricing` group moves.

| Topic | Decision | Replaces |
| --- | --- | --- |
| The old app's VC Birdseye after the scanner switch | **Accept frozen prices.** The switch goes ahead at the end of Phase 3. Birdseye reads the old app's `price_checks`, so its prices stay at the switch day until Birdseye moves in Phase 4. Nothing is built for it now | Phase 2 plan section 6, which listed Birdseye among the old tools that would go stale |

## 2026-11-30: Phase 3 batch 5, the new forecast engine

Lesley, answering four questions before batch 5 was built.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Where demand events come from (spec 9.1 steps 1 and 5) | **Automatic, plus optional entry.** Pricing Intelligence's price events and coupon or deal badges, and Deal Funding's event dates, are filled in automatically. A page lets anyone add a planned event such as Prime Day; nobody has to | Spec 6: `demand_events` filled from manual reason codes and Deal Funding |
| Who confirms a large planned event (spec 9.1 step 5) | **Nobody until a demand model is live.** Shadow runs use unconfirmed events, marked. Once a model is live, its runs leave out a large unconfirmed event, and the events page asks for confirmation | Spec 9.1: "large events need a person to confirm" |
| How a model that passes the gates (spec 9.7) goes live | **An admin switches it** on the Forecast Accuracy Lab, with a reason, and can switch back. It's offered only when every gate passes. Switching back to `flat90` is always allowed | |
| Supply export (spec 9.5) | **Download from the page,** CSV or XLSX. No email | |

## 2026-11-29: Phase 3 batch 4 scope (the forecast tools)

Lesley, answering four questions before batch 4 was planned.

| Topic | Decision | Replaces |
| --- | --- | --- |
| PO Forecasting's simulator fixes (spec 9.3 changes 1–3: inventory position, lead-time pipeline, overstock check at every reorder date) | **Shadow first.** The tool moves with today's numbers; the corrected simulator runs beside it and is switched on only after Lesley compares them | Spec 9.3: the corrected simulator is the live path |
| Marketplace Forecast's Sales-In export | **Fixed, with the split shown.** Bulk-buy units are included, a week crossing a month end is split by day, and the algorithmic, bulk and total columns are shown separately | Old export: approved value only, week assigned to the month it starts in |
| Stock Forecast | **Moves as is**, reading this app's data. The spec 9.4 walk-forward waits for the new engine | Spec 9.4 |
| New forecast engine, Forecast Accuracy Lab, supply export (spec 9.1, 9.5–9.7) | **A separate batch 5**, after the three existing tools have moved | Spec section 13, Phase 3 deliverables in one go |

## 2026-11-29: Net PPM watchlist signals

Lesley: "yes, use those signals and lets start batch 2", answering whether the two new signals from spec 12.5 should put a product on the CRaP watchlist or only show as flags.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Open price event, ship-weight cost proxy | Each puts a product on the CRaP watchlist, like the old flags. The ship-weight one fires at or above a versioned grams-per-dollar-of-ASP threshold (`ppm_watchlist_params`, 100 to start). Confirmed after the local check showed the open price drop adding 49 of 71 products: "yes, keep it"; 100 g/$: "that should work" | Spec 12.5 named the signals but not whether they add products |
| Net Realized Price's actual deduction rates (spec 12.5) | Wait for remittance data (Phase 4, Deductions Tracker) | |

## 2026-11-29: PO Checker keeps the uploaded forecast

Decided by Lesley: "That was never asked for, that is not how our team works."

| Topic | Decision | Replaces |
| --- | --- | --- |
| PO Checker's over-forecast check | Stays on the forecast file uploaded with each PO, as the team works today. It will not switch to a stored forecast, in batch 4 or later | Spec 12.5: "reads the stored forecast, so no spreadsheet upload is needed" |
| Spec items that change how the team works | Asked about before they go into a plan, not carried over from the spec by default | |

## 2026-11-29: Phase 1 built in one pass

Lesley: "lets go ahead with finishing phase 1", while Phase 2's two weeks of shadow alerts run. Built in one pass under the 2026-11-29 way of working. The defaults are in `docs/phase-1-plan.md` section 4, and the questions are in section 6.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Product editing | **Moves to this app** (Lesley, answering question 1). The new Products page (`/tools/products`) ports the old Price Monitor products page and its Vendor Central import unchanged. It is read-only until `cutover:move products`, which copies the product tables one last time and checks them; after that `legacy:import-products` stops copying them. The old app's Amazon tools keep their own copy until Phase 3 | Phase 1 plan default 1 (edited in the old app until Phase 3) |
| Every ASIN gets a row | In a new `catalog_asins` table, with a link to its product when there is one. An untracked ASIN has an "Add product" link | Spec 7.3: rows added to `products` |
| Unit spec CSV | The layout `asin, form, flavour, gtin, unit_basis, units_per_pack, total_servings, total_volume_ml, net_weight_g, ship_weight_g` (Lesley, answering question 2) | |
| Unit specs and shipping weight | In `product_unit_specs`, keyed by ASIN and versioned by date. Edited on Catalog Reconciliation or uploaded as a CSV | Spec 7.3: `ship_weight_g` on `products` |
| Product families | The old app's product groups, copied with the products. The family is the "Product Line" dimension | |
| Daily sales source | The Reports API daily report, the same source as the old app's weekly report. Data Kiosk daily only backfills days the report can't reach | |
| How pulls run | Scheduled commands, not queued jobs. Run history stays in `scheduled_task_runs`, and a failed or quarantined pull emails admins through the scheduler. The `incidents` table waits for Phase 4 | Spec 6.1: "in a queued job", "raises a Data Reliability incident" |
| Schedule | Pulls start at 10:00 UTC, after the old app's SP-API work, and run now, beside the old app's pulls | |

## 2026-11-29: Phase 2 narrowed, and a faster way of working

Decided by Lesley after step 3.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Other sellers (step 5) | Collect the seller IDs on each listing from `getItemOffers`, with no names entered by hand. The IDs are stored for reference | Seller names mapped by hand |
| Retailer prices (step 6) | After Phase 2. Costco, Shopify, manual prices and matching wait. The Phase 2 gate drops "Costco items loaded" and "Shopify matches verified", and attribution uses only what's on Amazon's page and the other sellers | Plan step 6, gate item 3 |
| How the build runs | The remaining steps are built in one pass with no stop between steps. One context entry per session. One list of server runs and reviews at the end, in order. Questions that have a sensible default use it and are listed at the end, instead of stopping the work | One step at a time, each checked on the server before the next |

## 2026-11-29: Phase 2 plan approved

Decided by Lesley, answering section 9 of `docs/phase-2-plan.md`. Recorded under its real date; the entries below dated December were written 27–28 November.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Next phase | Phase 2 (Pricing Intelligence) before Phase 1 | |
| Scanner switch | The old app keeps scanning Amazon.ca until the end of Phase 3, because five old tools read its `price_checks`. Until then Pricing Intelligence runs on an hourly copy, and the new scanner is built and tested on saved pages | Spec 14.2: switch at Phase 2's gate |
| Other sellers' offers | From SP-API `getItemOffers` with the seller token, not from scraped offer pages. Seller names are mapped by hand | Spec 10.2 (page collector) and section 8 (seller APIs out of scope) |
| Saved pages | `pricing:capture-fixtures` may fetch about 15 Amazon.ca pages once, on the server. The cleaned copies are committed as test fixtures | |
| Costco | Lesley keeps the table current. There are three products, all exclusive to Costco, so none is matched to an Amazon product | Spec 10.5 for Costco |
| Shopify provider | BioSteel store only for now | |
| Name | "Pricing Intelligence" at `/tools/pricing-intelligence`. `/tools/price-monitor` redirects, and access is carried over | |
| Unit specs | Not in Phase 2. Equivalent-pack matches store a verified pack ratio | Spec 17: unit specs supplied for Phase 2 |
| Thresholds | The spec's starting values: an event logs at 2%, and alerts at 8% in 24 hours or 10% below the 30-day median. Tier A is the top 30 by revenue, every 4 hours. The daily ceiling is 800 pages | |

## 2026-12-07: tools move one group at a time

| Topic | Decision | Replaces |
| --- | --- | --- |
| Cutover | Tools move from the old app one group at a time (build spec section 14.3), with `cutover:move` and `cutover:undo`. The old app stays live at `tools.biosteel.com` for the tools not rebuilt yet (Phases 2 to 4) and for Combined Shipping Refund. The hostname moves at the final cutover. Plan section 6 is rewritten to match | Plan section 6: one-evening cutover, old app in maintenance mode, hostname moved at Phase 0 |
| External writes | Allowed per group once it has moved, as well as everywhere by `TOOLS_EXTERNAL_WRITES` | One global switch |

## 2026-12-07: Combined Shipping Refund leaves this app

| Topic | Decision | Replaces |
| --- | --- | --- |
| Combined Shipping Refund | Not ported. It belongs in the customer service app and will be rebuilt there. Phase 0 step 13 is dropped, and its found issues (2 and 3) go with it. The shared code this app already has stays: the Shopify GraphQL client and brand settings (ASP Tracker) and the Klaviyo client (Team Sponsorship) | Plan step 13 and section 5.10; build spec section 4 (`/tools/combined-shipping`) |
| Until then | Staff keep using it in the old app, which stays live for it and the tools not rebuilt yet (entry above) | |

## 2026-12-06: Listings Editors

Decided by Lesley while porting the VC and SC Listings Editors.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Rejected submissions (found issue 16) | Stay in the edit history, marked REJECTED with who sent them. Only accepted ones count toward Our Contribution. The page now says every submission is logged | The old help text: "every accepted change is logged" |
| SKUs gone from Seller Central (found issue 15) | After a complete all-listings report, a SKU missing from it is marked `Removed`: it leaves the picker, and its audits and edit history stay. It comes back if a later report has it | Sync only added and updated |
| Daily listings audit until cutover | This app's `listings:audit-run` runs at 08:30 UTC, after the old app's 08:00 run, because both apps share one SP-API rate limit and the old app doesn't retry on 429. The platform import keeps 08:30. At cutover it goes back to 08:00 | Plan section 2, rule 6 (old cron kept) for this task |

## 2026-12-03: CDQ consistency check

Decided by Lesley while porting the CDQ Listing Quality Report.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Unchecked consistency (found issue 13) | Scores and grades stay as the old app computes them (an unchecked listing keeps the provisional 10 of 100), so the two apps still match. The page and detail show consistency as "Not checked", and `cdq:consistency` fails, with the alert email, when Anthropic gives no usable answer | Silent full credit |
| Anthropic key | The new app gets its own `ANTHROPIC_API_KEY`, so the check really runs on Sundays. The old app has none. The import keeps this app's cached Anthropic answers, so unchanged listings aren't paid for again | |

## 2026-12-02: commit straight to main

Decided by Lesley.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Git flow | Everything is committed to `main`: no per-step branches or pull requests. Lesley commits and pushes; Claude leaves changes in the working copy and never commits. CI runs on every push; `.github/workflows/release.yml` moves the `release` branch to a commit only once CI has passed on it, and Plesk deploys `release`. `auto-merge.yml` is removed | One pull request per step (plan, `CLAUDE.md`); branch, auto-merge, deploy `main` |

## 2026-12-02: Lost Sales snapshot clean-up

Decided by Lesley while porting BioSteel Shopify Lost Sales.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Snapshot clean-up | `stockout:prune-snapshots` (keeps 90 days) runs wherever `stockout:snapshot-inventory` runs, in shadow running and after. It is registered enabled, and the platform import gives it the sweep's enabled flag instead of copying the old app's (off). The sweep writes about 333,000 rows a day to a table nothing reads yet | Plan 5.4 "enabled flags copied from the old app" (the old app has the sweep on and the clean-up off) |

## 2026-11-29: tutorial tours

Decided by Lesley while porting BioSteel App Stats.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Tutorial tours | Keep each tool's "Tutorial" tour (intro.js), restyled to the themes. Shared helper `resources/js/tour.js` and `<x-tour-button>`; the invitation email's line about the Tutorial button is back | |

## 2026-11-27: Google-only sign-in

Decided by Lesley during step 3b.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Sign-in | Google only, through the company's internal OAuth client, which only lets people in the org sign in. No password sign-in, password reset, password change, password confirmation, email verification or registration. Google sign-in moves from 3f into 3b | The old app's password sign-in (Breeze), plan section 3 slices 3b and 3f |
| Old passwords | Not imported. Any password hash already in the new database is cleared on the next import | Plan section 3, "Platform import" (`users`) |
| Profile | Name only. The email comes from Google and is read-only. Users can't delete their own account; admins manage accounts (3e) | The old profile page |
| Invitations (3g) | Create the account ahead of the person's first Google sign-in, with no password-set link | The old invitation email with a password link |

## 2026-11-25: Phase 0 plan approved

Decided by Lesley, answering section 8 of `docs/phase-0-plan.md`.

| Topic | Decision | Replaces |
| --- | --- | --- |
| Phase 0 plan | Approved | |
| Bugs in ported tools | Fixed as they are found, in the tool's port pull request, each with a test that fails on the old behaviour first. Listed in `docs/found-issues.md` | Brief: "port unchanged, log found issues" |
| Cutover hostname | `tools.biosteel.com` becomes an alias of the new app at cutover | |
| Webhooks | No Shopify webhooks point at the new app during shadow running. At cutover the database is synced first, then the new app's webhooks are turned on | |
| Final sync | Covers every ported tool. The old app's data wins | |
| Anthropic spend | `cdq:consistency` runs in both apps until cutover; the doubled cost is accepted | |
| Products | Edited in the old app until Phase 1, and synced across | |

## 2026-11-24: answers to the Phase 0 brief review

Decided by Lesley in the Phase 0 review session.

### Scope

| Topic | Decision | Replaces |
| --- | --- | --- |
| Zendesk sidebar | Dropped from the rebuild. Not ported, not imported (`routes/zendesk.php`, `zendesk-app/`, `zendesk_*` tables). It is no longer used | Spec section 5, 14.2, 14.3, 15 |
| D4: port-unchanged list | Confirmed as spec section 5, minus the Zendesk sidebar | D4 default |
| D7: Stockout tool | Renamed "BioSteel Shopify Lost Sales". New URL `/tools/biosteel-shopify-lost-sales` and a matching permission name. The old URL redirects. Existing user access is mapped on import. A version for the other brand will follow | D7 default (name only, slug kept) |
| D1: third-party retailer prices | Automated collection added after launch | D1 default (unchanged in effect) |
| D2: supply plan | Amazon only. No all-channel plan | D2 default confirmed |
| D3: Costco member-value clause | The 20% value guard is not wanted. Costco stays as one retailer in price tracking, with no value check | Spec 10.6, 11.1 Costco row, D3 |
| D8: Seller Central Canada | The account exists and can authorize an app. Its token is in the old `.env` and will be copied across. The probe tests offer lookups on Amazon.ca with it | D8 default (not used) |
| D9: vendor codes | Z3091 (BioSteel) now, and GQ8J9 (Canadian Protein) going forward. Both are under the same Vendor Central account and SP-API authorization | D9 default (one vendor code) |
| Older monolith database | Still running. Not imported. Use the history the current app already imported | Spec 17, "legacy monolith" check |

### Platform and hosting

| Topic | Decision |
| --- | --- |
| Hostname and path | tools.coachwoodgroup.com, at `/var/www/vhosts/tools.coachwoodgroup.com`. The old app is tools.biosteel.com |
| Deploys | Plesk push-to-deploy of `main` |
| `.env` | Placed on the server by Lesley before the first push. Template: `docs/server.env.example` |
| D5: queue | No persistent worker. The scheduler drains the database queue every minute |
| D6: front end | Blade and Vite. Layout from the Claude Design artifact "Coachwood Tools Redesign" |
| Stored connections | Gmail is reconnected in the new app. The old app's encryption key is not shared |
| Access before cutover | Admins only |
| Alerts | Sent only to the super admin (Lesley) |
| Tests | Run on SQLite as the old suite does, and also on MariaDB in CI |

### Data and cutover

| Topic | Decision | Replaces |
| --- | --- | --- |
| Production data for development | Lesley supplied a full export of `tools_db` (2026-11-24). It is restored only into a disposable local database, without `inventory_snapshots` rows or the credential and session tables. It is never committed, and real values never go into fixtures or docs | Spec 14.1 "never given a full dump" |
| Cutover | One cutover at the end, not tool by tool. Before it, a sync command re-pulls anything that changed in the old database. Team Sponsorship, its stats and BioSteel App Stats are the main tools that need it; the Amazon and Shopify stock-out collectors fill their own data once running | Spec 14.3 per-tool sequence |
| Shadow running | After import, the new app runs its own scheduled pulls beside the old app. Duplicate admin emails and API calls until cutover are accepted. `asp:backfill` stays disabled until cutover, because Shopify allows one bulk operation per store at a time. Writes to outside systems stay off (`TOOLS_EXTERNAL_WRITES=false`) | Spec 14.3 |
| Matching platform records on import | Roles, permissions, tools and scheduled tasks are matched by name, not by ID | |
| Proving output matches | One comparison command per tool, run on the server, printing counts and totals only | |

### Amazon probe

| Topic | Decision | Replaces |
| --- | --- | --- |
| Where it lives | In the new app, not the old one. The old app and its database are not modified | Brief step 2, spec section 8 |
| What leaves the server | Only the summary: pass or fail, HTTP and error codes, fields requested and returned, empty-value rates, row counts, field types and ranges. No ASINs, no amounts. Raw responses stay on the server and are deleted after Phase 1 | Spec 8 step 4 |
| Roles | The SP-API app should have all roles. A 403 is still recorded as "role missing" | |
| Running it | Approved by Lesley against the live account, at a quiet hour | |
