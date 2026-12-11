# Context log

A dated log of changes, findings and anything verified live, newest first. It continues the old app's log at `CompanyTools/context.md` in the `Dh42/CompanyTools` repository, which stays the reference for history up to 2026-11-24.

Labels follow the old practice:
- **verified live:** seen on the real system or real data
- **from docs:** taken from documentation
- **assumed:** not yet checked

## 2026-12-10: reading Well.ca and Costco.ca; three retailers blocked

### What changed
- **Before this, verified:** Lesley committed the Canadian Protein retailer source as `98ae2f6` and pushed.
- **Why:** Lesley answered the third later item: reading the public site is the only way; Walmart.ca, Costco.ca, healthyplanet.ca, Well.ca and nationalnutrition.ca, with others later; products change, so the crawler must find and flag them; daily; no accounts. Recorded in `docs/decisions.md`, replacing D1.
- **What each site did (verified live from Lesley's computer, a handful of plain requests):**
  - **Well.ca:** readable. Its BioSteel brand page lists every product with its price.
  - **Costco.ca:** readable. The search page is built in the browser, but the sitemap lists product pages, and each page publishes schema.org data with the item number and price.
  - **Walmart.ca:** refused, with a bot-check page.
  - **healthyplanetcanada.com:** refused everything, robots.txt included (HTTP 403, a captcha service).
  - **nationalnutrition.ca:** refused everything (HTTP 403, a "Just a moment" check).
- **Built:** `App\Pricing\Retail\Crawl`: `PageFetcher`, `RobotsTxt`, `JsonLdProduct`, `RetailerCrawler`, `WellCaCrawler`, `CostcoCaCrawler`. They are `RetailPriceProvider`s, so `pricing:retail-prices` stores, retires and suggests as it does for Shopify.
  - The crawler says it is a bot, obeys robots.txt, pauses 3 s, stops at 150 pages, and treats a refusal as "blocked" without retrying. It does nothing to get past a bot check.
  - `--only=<key>` reads one source. Output names new listings to match.
  - Matches tab: a "Found on retailer sites, not matched yet" list.
  - `MatchSuggester`: a Costco.ca listing is suggested for the product its item number matches in the hand-kept Costco table.
  - Migration `2026_12_23_000001` updates the task's description only.
- **Not built:** collectors for the three sites that refuse. Their prices stay manual or CSV.

### Tests
- All 1,622 pass in parallel on SQLite. Pint is clean. No schema change, so no MariaDB run.
- **New:** 10 in `RetailerCrawlTest`, on hand-written pages with made-up products. `RetailerPricesTest` set-up now switches the crawlers off.
- **Verified live:** one real run of each crawler from Lesley's computer into the local database: 32 Well.ca listings and 9 Costco.ca listings, each with a price. The Matches tab wasn't opened in a browser.

### Verified, from docs, assumed
- **Assumed:** the server's address is treated like this computer's. A site can refuse a hosting address it allows from a home one.
- **Assumed:** Well.ca's brand page shows every product on one page, and Costco.ca's products are all in its `_i_` sitemaps.
- **Known limit:** neither site's regular and sale price are told apart, so a sale shows as a price change, not a promotion.

### Open questions
- Should the crawler's name carry a contact address (`PRICING_CRAWL_USER_AGENT`)? It is generic now, so no company detail goes to the retailers.
- The hand-kept Costco table's Costco.ca price column now duplicates what the crawler reads. Keep both, or stop entering it?
- For the three blocked retailers: is manual entry enough, or should Lesley ask them (or a price-data vendor) for a feed?
- Which other retailers come next?

### Next step
- Lesley commits and pushes, runs `docs/server-queue.md`, then matches the new listings under Matches.

## 2026-12-10: Canadian Protein Shopify as a retailer price source

### What changed
- **Before this, verified:** Lesley committed Lost Sales for Canadian Protein as `d5bda7b` and pushed.
- **Why:** Lesley: "lets continue on to the next", the second of the three later items. The Phase 2 plan already said the store "can be added later the same way".
- **`ShopifyRetailPriceProvider` takes a brand.** `BS` is as before (`shopify_bs`, "BioSteel Shopify"); `CP` is new (`shopify_cp`, "Canadian Protein Shopify"). It uses the ASP Tracker's client and token for that store.
- **`pricing:retail-prices` reads both.**
  - A store whose store name or token isn't set is skipped with a line saying so.
  - A store that fails makes the command fail; the other is still read.
  - Listings are retired per store.
- **Page:** the freshness badge uses the latest pull of either store. Nothing else on the page names a store.
- **Migration `2026_12_22_000001`:** changes only the task's description in Admin > Scheduler.

### Tests
- All 1,612 pass in parallel on SQLite. Pint is clean.
- **New:** 3 in `RetailerPricesTest` (skipped when not set up; both stores kept apart; one failing). No existing test changed, except that set-up now blanks the Canadian Protein settings.
- No schema change (the migration edits one row), so no MariaDB run.

### Verified, from docs, assumed
- **Assumed:** the Canadian Protein token can read products. It reads orders for the ASP Tracker (verified live earlier); `read_products` hasn't been tried. The command names the refusal if not.
- **Assumed:** Canadian Protein variants carry SKUs or barcodes that equal a product's SKU or GTIN here. If they don't, no matches are suggested and they are added by hand.

### Open questions
- The third later item, automated collection of other retailers' prices, is not started: the step 6 plan says it waits for D1 (counsel). Has that been answered?

### Next step
- Lesley commits and pushes, then runs `docs/server-queue.md` (now with `pricing:retail-prices`), and reviews the new suggestions under Matches.

## 2026-12-10: Lost Sales for Canadian Protein

### What changed
- **Before this, verified:** Lesley committed the 429 fix and housekeeping as `db07847` and pushed.
- **Why:** Lesley: "lets go ahead with your next suggestion". Taken as the first of the three later items, which decision D7 already promised. Built on defaults, recorded in `docs/decisions.md` (2026-12-10).
- **One tool, two stores:** `App\Services\Stockout\StockoutStore` names the stores. BioSteel (`BS`) keeps its settings at the top of `config/stockout.php`; Canadian Protein (`CP`) has a block under `stockout.stores`.
  - The Shopify client and the six services have `forStore()` (trait `ScopedToStore`). Without it they are BioSteel's, so nothing existing changed.
  - Migration `2026_12_21_000001` adds `store` (default `BS`) to the six Lost Sales tables. The two daily history tables are now unique on store, product and day.
  - Every `stockout:*` command but the clean-up takes `--store`.
- **New tool:** `canadian-protein-shopify-lost-sales`, in the "Canadian Protein Shopify" group, with its own permission. Same page: the RTD-to-PET text shows only for BioSteel.
- **Webhook:** `/webhooks/shopify/inventory-levels-update/cp`, checked against the store's own secret. `stockout:register-webhook --store=CP` is gated like BioSteel's.
- **Sweep:** `stockout:snapshot-inventory --store=CP` is registered switched off.
- **The old-app import:**
  - `legacy:import-lost-sales` and `compare:lost-sales` now touch only `BS` history rows.
  - They still mirror intervals and estimates whole, IDs included. So `derive-intervals` and `estimate-lost-sales` refuse another store until `cutover:move lost-sales`.

### Tests
- All 1,609 pass in parallel on SQLite and on MariaDB 10.11.14 (private server, stopped afterwards; port 33099 free). Pint is clean.
- **New:** 12 in `CanadianProteinLostSalesTest`, 1 in `ImportLostSalesTest`. No existing test was changed.
- **Not done:** the migration's `down()` wasn't run, and the Canadian Protein page wasn't opened in a browser. Its layout is the BioSteel page's.

### Verified, from docs, assumed
- **Assumed:** the Canadian Protein store's ShopifyQL history and catalog behave like BioSteel's. Nothing has run against that store.
- **Assumed:** Shopify IDs don't repeat across stores, so `inventory_item_variants` keeps its one-column key.
- **From docs:** MariaDB 10.3 and later adds a column with a default without rewriting the table, so the change to `inventory_snapshots` should be quick on the server.
- **Not known here:** whether `lost-sales` has moved on the server. `cutover:status` is on the queue.

### Open questions
- Which Canadian Protein products shouldn't count? Nothing is excluded yet.
- Is one stock location right for Canadian Protein? The estimates use Shopify's product-level history, so it doesn't matter yet.
- The other two later items still need scope: Canadian Protein's Shopify store as a retailer price source, and automated collection of other retailers' prices.

### Next step
- Lesley commits and pushes, creates the Canadian Protein Shopify app, then runs `docs/server-queue.md`.

## 2026-12-10: 429 handling in the Amazon client; housekeeping

### What changed
- **Before this, verified:** Lesley committed the Stock Forecast change as `8cc2125` and pushed.
- **Why:** Lesley: "lets do your could build things", the short list offered once the spec was finished.
- **Found issue 21, the last bug marked "to fix":** `SpApiClient::request()` now waits out a 429 on a GET or POST: 2 s, then 5 s, then it returns the 429 as before.
  - A listing PATCH is never sent again by itself, preview or real.
  - `ProbeClient` opts out (`rateLimitWaits()` returns none), because the probe, the history grab, Phase 1 ingestion and the remittance pull wait on their own schedules and need to see the 429.
  - `OfferCollector`'s own single 5 s retry is removed; the client's two tries replace it.
  - **Who gains:** the listing audits, the Listings Editors and Image Manager pages, the CDQ snapshot, US Product Reviews, Geo Sales and the offers scan. One refused call no longer fails an audit row or a page.
- **Housekeeping:**
  - The 20 SQLite files `coachwood_tools_test_test_1` to `_20` are deleted from the repo root. They were leftover parallel-test databases, committed by accident with the Walmart step. `.gitignore` now ignores `/coachwood_tools_test*`.
  - Found issue 25 (README says Google Fonts) is closed: the line is in the old app's README, not this one.
- **Deal Funding demand events (the zero on the server):** read from the code, not a bug. `DemandEventSync` makes one event per `deal_funding_asks` row with no conditions, so zero events means the table has no rows on the server. A count is on the queue to confirm.

### Tests
- All 1,596 pass in parallel on SQLite. Pint is clean.
- **New:** 4 in `SpApiClientTest`: a read that is rate limited twice then answers; a read still limited after two waits; a PATCH sent once; `ProbeClient` sees the 429 at once. The first two fail on the old code.
- No schema change, so no MariaDB run.

### Verified, from docs, assumed
- **Assumed:** 2 s and 5 s are enough for the per-second limits these calls have (the listing calls allow about 5 a second, `getItemOffers` 0.5). Not measured live. A page request can now take up to 7 s longer when Amazon is refusing.
- **From docs:** a 429 means the request wasn't processed, so sending a read again is safe.

### Open questions
- The three "later" items need Lesley's scope before a plan: Lost Sales for the other brand, Canadian Protein's Shopify store as a retailer price source, and automated collection of other retailers' prices.

### Next step
- Lesley commits and pushes. No migration and no server command is needed for the fix.
- `docs/server-queue.md`: the optional `stock-forecast:run`, and one count for Deal Funding.

## 2026-12-10: Stock Forecast's verdict moves to the forecast engine; no Slack

### What changed
- **Decisions (Lesley, 2026-12-10):** "no digest to slack, we do not use it. but yes on the stock risks". Both are in `docs/decisions.md`. Nothing is built for Slack. Phase 4 plan question 1 is closed.
- **Stock Forecast's verdict is now the forecast engine's** (spec 9.4), no longer in shadow:
  - **`stock-forecast:run`** still gathers the same inputs and still refuses when one is missing (B.1). It computes the 30-day average's rows as before, then `StockRisk::verdictRows()` writes the forecast walk's verdict over each row that has one: status, stock-out date, days of stock at the forecast's daily rate, and the next confirmed PO.
  - **New `stock_forecast` columns** (migration `2026_12_20_000001`): `basis` (`forecast` or `average30`), `forecast_run_id`, `forecast_daily_units`, `unconfirmed_po_units`, and the 30-day average's own verdict in `avg30_risk_status` and `avg30_stockout_date`. `avg_daily_sales` stays the 30-day average.
  - **Stock Forecast page:** a line names the forecast run and counts the products on the 30-day average. New "Forecast / Day" column; "not confirmed" units under the next PO; "30-day average" under the status of a row the old calculation decided. The legend and tour are rewritten.
  - **Control Centre:** the `stock_out` rule is version 2. Its lost units use the forecast's daily rate where the row has one, and its evidence records the rate and basis. The product cards read the same rows, unchanged.
  - **Lab > Stock risk:** still built on each view. The comparison column is now "30-day average", read from the `avg30_*` columns of a row saved on the forecast.
- **Page layout, from the screenshots:** with the new column, Status was off-screen at 1440 px (it already was before, with eleven columns). Status moved next to SKU. "Inventory As Of" is now a line under On Hand, and the next PO's units a line under its date. Ten columns; only Next PO needs the table's own scroll at 1440 px.
- **This computer:** set up on 2026-12-10 (`composer install`, `npm ci`, `.env`). It has no Docker; `docs/working-notes.md` now says how to run MariaDB tests without it.

### Tests
- All 1,592 pass in parallel on SQLite (1,585 before). Pint is clean and the build passes.
- **New:** `StockVerdictTest`, 5 tests: the saved verdict with the 30-day average's beside it; a product with no forecast; a forecast of no sales; no forecast run in 14 days; the page. One more in `StockRiskTest` (the Lab compares against `avg30_*`) and one in `ExceptionEngineTest` (the rule uses the forecast's rate).
- **Changed on purpose:** the Lab tab test's wording ("The 30-day average's verdict is from Stock Forecast's … run").
- **MariaDB 10.11.14** (a private `mariadbd` on a scratch data folder, now stopped): the migration ran, rolled back and ran again, and the full suite passed (1,592).

### Verified, from docs, assumed
- **Verified locally:** headless Chrome, made-up rows in the scratch MariaDB, Stock Forecast at 1440 and 390 px and the Lab's Stock risk tab at 1440 px. Screenshots only: no page overflow seen. No clicks were driven and the console wasn't read, since the page's JavaScript didn't change.
- **Assumed `[A]`:**
  1. **No forecast for a product** (the model's status isn't `ok`): the 30-day average decides that row, as it always did, counting every open PO. The row says so.
  2. **No forecast run in 14 days** (`StockRisk::MAX_RUN_AGE_DAYS`; the run is weekly, so two have failed): every product uses the 30-day average, the command warns and the page says so. The run doesn't fail, because `forecast:run`'s own failure already emails admins.
  3. **A forecast of zero** is saved as "No sales data", the status the page already had.
  4. **Days of Stock** is on hand ÷ the forecast's daily rate on forecast rows.
  5. **No switch back** in the app. The 30-day average's verdict is still saved every day, so going back is a small code change, not lost data.
- **Not checked live:** how many products change status on the server. The Lab's "Verdicts differ" tile shows it today, before the deploy.

### Open questions
- None. Both of Lesley's open decisions are answered.

### Next step
- Lesley commits and pushes. The deploy runs the migration. The next 11:15 UTC run saves the new verdict; `docs/server-queue.md` has the one command to do it at once.
- In-app reviews still waiting: Deductions categories, the 95 retailer matches, the Costco items.
- Then operational only: the Control Centre rules' two weeks in shadow, the remaining `cutover:move` groups, the final cutover.

## 2026-12-10: the server queue ran; paging fix holds; registry refilled

### What changed
No code changed. Lesley ran the whole server queue on 2026-12-09 with the paging fix deployed (`release` at `3a2daee`). The terminal closed before the output could be copied, so the results below were read back from the run tables with a read-only `tinker --execute` (statuses, dates and counts only). `docs/server-queue.md` now holds no commands, only the in-app reviews.

### Verified live (Lesley's output, pasted 2026-12-10)
- **`deductions:pull --days=365` (found issue 50's fix):** `finance_pulls` row 26, window 2025-12-10 to 2026-12-09, status `ok`, no error, in 14½ minutes: 455 headers, 377 payments fetched, 3,563 lines, 0 not saved.
  - `remittances` now holds 455 payments and 4,363 lines, dated 2025-12-11 to 2026-12-08: 453 `SUCCESSFUL`, 2 `IN_PROGRESS`.
  - The daily 08:40 UTC pulls on 12-08, 12-09 and 12-10 each finished `ok` in under 30 s (79 or 80 headers, 4 to 7 fetched).
  - No payment came back "not saved", so Amazon's line paging ends in a way the new checks accept. Which check ends it (empty token or the header's line count) wasn't seen: that was in the lost output.
- **`promotions:pull --days=730`:** promotions `ok`, 533 rows, window 2024-12-10 to 2026-12-09. Coupons `empty`, 0 rows, as the probe finds. The daily 08:00 UTC pulls are `ok` (39 rows) and `empty`.
- **`forecast:sync-demand-events`:** `demand_events` has 533 from `amazon_promotion` and 1,020 from `price_monitor`. None from `deal_funding` or `amazon_coupon`.
- **`pricing:retail-prices`:** 463 BioSteel Shopify listings, each with one price, so the token has `read_products`. 95 suggested matches, all `probable`, waiting for review.
- **`pricing:events --all --no-alerts`:** all 1,020 price events are on attribution `a2`.
- **`amazon:probe`,** all 25 capabilities: 22 pass, 1 empty, 1 fail, 1 skipped. It refills `amazon_capabilities`, which the MariaDB switch had emptied.
  - **Against 2026-11-26:** nothing that passed then fails now.
  - **Now passing:** Finance Remittance headers (50 rows) and detail (20 rows). In November the headers gave 403 (role missing) and the detail was skipped.
  - **Same as before:** the coupon report is empty; Data Kiosk 2023 history fails (the two-year limit, expected); the sourcing-view inventory report never fills `unfilledCustomerOrderedUnits`.
  - **Product availability** passed in the full run (656 rows); in November it was rate limited and passed on its own.
  - **Seven Data Kiosk queries** were rate limited on submit and passed on the one retry after 65 s.
  - **Seller offers:** skipped in the full run, because the queue's command gave no `--asin`. Run on its own with `--only` and an ASIN, it passed with 2 rows, as on 2026-11-26. So: 23 pass, 1 empty, 1 expected fail.

### Tests
- Not run: docs only. This computer has no `vendor` yet (fresh clone, 2026-12-07) and no Docker.

### Not known
- Why `demand_events` has no `deal_funding` rows: Deal Funding may hold no asks with event dates on the server. Not checked.
- `summary.json` from the probe wasn't sent; the results are from the command's own table.

### Open questions
- Stock risk replacing Stock Forecast's verdict, and the digest on Slack: both answered later the same day (entry above).

### Next step
- See the entry above.

## 2026-12-06: deductions:pull looped on the server; paging fix

### What changed
- **Verified live:** Lesley started the server queue. The first command didn't run: the queue used `$PHP` without setting it. `docs/server-queue.md` now sets `$PHP` itself (as the site's owner, through `sudo -u`, as in the README) and puts each command on its own line.
- **Verified live, `finance_pulls`:**
  - The 08:40 UTC scheduled `deductions:pull` was the first since the deploy. It ran from 08:40 to 16:21 and failed with `429 QuotaExceeded`, having read 1 payment header and fetched 0.
  - Lesley's `--days=365` run, started 16:15, had saved 0 payments after 2 hours. `remittances` was still empty.
  - The 08:00 scheduled promotion and coupon pulls finished in about 30 s each.
- **Cause (from the code, assumed for Amazon's side):** the line loop asked for another page while Amazon sent any `nextTokenForLineItems`. It had no check for an empty or repeated token or for the header's `lineItemCount`. So Amazon most likely kept sending a token. The real response hasn't been seen: the probe in November recorded only "3 line items for one payment".
- **Fix (found issue 50), in `RemittancePuller` and `deductions:pull`:**
  - Paging stops on an empty token, an empty page, the header's line count or a repeated token, with a 500-page cap. A payment whose paging goes wrong is left unsaved and named in the pull's error, and the rest are still read.
  - Header paging stops the same way; a repeated token there fails the pull.
  - Calls are at least 2 s apart. A 429 or 5xx backs off 5, 10, 20, 40, then 60 s.
  - One pull at a time, through a cache lock (`deductions:pull`, 6 hours). A second run stops at once. A row left `running` by a process that ended is marked `stopped` (amber on the Sources tab).
  - It prints a line per payment (number, payment date, lines, pages, seconds), a line every 25 pages and each back-off. It prints dates and counts only.
- **Queue:** `promotions:pull --days=730` moved ahead of `deductions:pull`. `deductions:pull --days=365` waits for this fix to deploy.

### Tests
- All 1,585 pass in parallel on SQLite. Pint is clean.
- **New:** `RemittancePagingTest`, 5 tests:
  - a token on the last page or an empty token;
  - a repeated token (on the old code this test hangs; stopped at 60 s);
  - the page cap;
  - pacing and back-off;
  - the lock and a dead pull's row.
- No schema change, so no MariaDB run.

### Open questions
- What Amazon actually sends in `nextTokenForLineItems`. The new per-payment lines will show it on the next run.

### Next step: pick up here
Lesley is moving to a new computer. Claude's local memory doesn't travel, so its working practices are now in `docs/working-notes.md`, which `CLAUDE.md` points to.

1. **Deploy this fix.** Lesley commits and pushes. Check that CI passed and that a Release run moved `release` to the commit (see `docs/working-notes.md`).
2. **Server queue.** `docs/server-queue.md` is the full list. Its status on 2026-12-06:
   - `deductions:pull --days=365` was stopped. It needs this fix deployed.
   - The other commands were given to Lesley to run while the fix ships: `promotions:pull --days=730`, `forecast:sync-demand-events`, `pricing:retail-prices`, `pricing:events --all --no-alerts` and `amazon:probe`. Their output hasn't been pasted back yet. Ask Lesley for it, or ask whether they ran.
   - When output comes back, log it here and clear the finished items from the queue.
3. **After the deploy,** run `$PHP deductions:pull --days=365`. It now prints a line per payment.
   - If payments come back "not saved: Amazon repeated a next-page token", Amazon is ignoring the token sent. The line pages need a closer look: the parameter's name or place.
   - The daily 08:40 UTC pull also gets the fix. It will mark this morning's and the stopped manual pull's `running` rows as `stopped`.
4. **In-app reviews** after the queue, listed in the queue file:
   - Deductions categories;
   - retailer matches;
   - the Costco items;
   - the capability registry;
   - the Lab's Stock risk tab.
5. **Lesley's open decisions:**
   - Should Stock risk replace Stock Forecast's verdict? See 2026-12-05.
   - Should the digest also go to Slack?
6. **After that:** every screen in the spec is built.
   - What remains is operational: the Control Centre rules' two weeks in shadow, then switching rules to notifying (2026-12-01 entry), and the remaining `cutover:move` groups and the final cutover (`docs/decisions.md`, "Data and cutover").
   - Nothing new to build is waiting.

## 2026-12-05: stock risk on the forecast engine (spec 9.4), in shadow

### What changed
- **Before this, verified live:** Lesley committed step 6 and the capability registry together as `cc13d73` and pushed. CI passed. The `11ce174` (deductions tracker) CI run passed on 2026-12-02 but no Release run followed it, so `release` stayed on `c583a0a`. The Release run for `cc13d73` then passed, and `release` is now at `cc13d73`, so both commits deploy together.
- **Server queue:** `docs/server-queue.md` is new. It is the one ordered list of server commands and in-app reviews waiting for a deploy. Lesley runs it all at once, and finished items move here. It now holds the deductions tracker's, step 6's and the registry's steps.
- **Why this next:** it is the last unbuilt item in the spec. The screen inventory is complete: the Costco value guard (D3) and the Zendesk sidebar were dropped by decision. The 9.4 walk-forward had been left "until the new engine", and the engine is now built.
- **Stock risk** (`App\Forecast\Engine\StockRisk`; Forecast Accuracy Lab, "Stock risk" tab). It reuses Stock Forecast's walk with three changes from spec 9.4:
  - **demand:** the live model's latest weekly forecast, a week's mean over 7 a day, instead of the 30-day average;
  - **POs:** only confirmed (Acknowledged) POs are credited;
  - **arrival:** the lead time is a parameter.
  It keeps the old rule of dropping POs whose estimated arrival has passed. Stock Forecast's latest verdict sits beside it, with "differs" where one says at risk and the other OK.
- **New settings:** `forecast_params.po_arrival_days` (35) and `stock_horizon_days` (90), versioned with the rest.
- Nothing is stored and nothing is replaced. Stock Forecast and its daily run are unchanged.

### Tests
- All 1,580 pass in parallel on SQLite. Pint is clean and the build passes.
- **New:** `StockRiskTest`, 4 tests: the walk with confirmed, unconfirmed and stale POs; the two settings; no demand and the forecast's end; the tab.
- **MariaDB 10.11.14** (a throwaway container, now stopped):
  - the migration ran, rolled back and ran again;
  - the forecast, Lab and Stock Forecast tests pass (55/55).
- **Query plan (MariaDB, 819,000 made-up forecast week rows):** reading one run's weeks uses the `(run_id, asin, week_start)` index, 3,900 rows; the latest live run uses `(model_key, origin_date)`. `stock_forecast` is read by `run_date`, as its own page already does; it is about 150 rows a day.

### Verified, from docs, assumed
- **Verified locally:**
  - **Headless Chrome:** made-up data in the scratch database, at 1440 and 390 px. The Stock risk, Accuracy and Forecasts tabs showed no page overflow and no JS errors.
  - **Real input:** filtering on "differs" left 7 of 14 rows; sorting and switching tabs worked.
  - **Fixed from the screenshots:** the "Not confirmed" column ran off-screen at 1440 px. It is now a line under confirmed POs.
- **Assumed:**
  - **Confirmed POs:** "confirmed" (spec 9.4) means Amazon's PO state is Acknowledged. New POs aren't credited, and their units are shown separately. Stock Forecast credits both.
  - **Where the walk starts:** on the inventory's own date, not today. The days between that date and the forecast's first week use the first week's rate.
  - **Where it ends:** the walk stops at whichever comes first, the forecast's last week or the horizon.
- **Not checked live:** how many open POs are New rather than Acknowledged on a normal day, so how far the two verdicts differ in practice.

### Open questions
- **Replacing Stock Forecast:** should the walk-forward replace Stock Forecast's verdict, and when? That changes what the team looks at, so it is Lesley's call (rule: ask before workflow changes). Default: it stays in shadow on the Lab until asked.

### Next step
- Lesley commits and pushes. The deploy adds the two settings; there is no new server command.
- **Added to `docs/server-queue.md`:** look at the Lab's Stock risk tab after the queue has run.

## 2026-12-04: the capability registry page

### What changed
- **Why:** the spec's screen inventory (section 14, Data) lists a capability registry screen, and none existed. The registry was only a three-column summary at the bottom of Data Reliability. Lesley: "go ahead with the next step", to be committed together with step 6.
- **Page** (`/tools/data-reliability/capabilities`, under the Data Reliability permission, linked from its registry card):
  - every capability in `ProbeCatalog`, so one never probed here shows as "untested", plus any stored row the catalog has dropped, marked "no longer probed";
  - counts of pass, partial or empty, can't be used, and not tested, with the last probe time;
  - per capability: result, HTTP status and Amazon error code for errors, what relies on it, whether a feed checks it before each pull, and the spec's fallback.
- **Detail page** (`/capabilities/{key}`): the full last result. It shows fields returned with filled, empty and zero rates and ranges, fields rejected or never filled, and the request notes. These are the probe's field stats, which by decision 2026-11-24 carry no ASINs or amounts.
- **`App\Amazon\Probe\CapabilityRegistry`:**
  - merges the catalog with `amazon_capabilities`;
  - `USES` is the hand-written "used by" and fallback list, taken from the code and spec section 8;
  - `gatedKeys()` is derived from each ingestion source's `capabilityKey()`.
- No migration, no new permission, no Amazon call.

### Tests
- All 1,576 pass in parallel on SQLite. Pint is clean and the build passes.
- **New:** `CapabilityRegistryTest`, 4 tests. One keeps `USES` in step with the probe's catalog and with every feed that checks a capability.
- **MariaDB:** the new tests and `DataFoundationPagesTest` pass (10/10) on a throwaway MariaDB 10.11.14 container, now stopped.

### Verified, from docs, assumed
- **Verified locally:**
  - **Headless Chrome:** 26 made-up probe rows in the scratch SQLite database, at 1440 and 390 px. The list, three detail pages and Data Reliability showed no page overflow and no JS errors.
  - **Real input:** typing "remittance" in the filter left 2 of 26 rows; sorting by Result worked; clicking a capability opened its page.
  - **Fixed from the screenshots:** "Used by" and "If it fails" were pushed off-screen at 1440 px, and "HTTP 200" showed under an empty result. The row count moved to the detail page, long cells wrap, and HTTP shows only for errors.
  - Server and Chrome stopped by PID; ports closed.
- **Assumed:**
  - **Access:** the page shares the Data Reliability permission instead of being a separate tool.
  - **"Used by":** a feed, pull or price-drop explanation that reads the same endpoint or fields. Only two feeds actually check the registry before pulling: the daily inventory feed and the two purchase order feeds.
- **Not known: what the server's `amazon_capabilities` holds.**
  - The MariaDB switch emptied it (the "Corrected 2026-12-02" note under step 7).
  - The only probe run logged since is the re-run of `api.seller_marketplaces` and `api.seller_offers_ca`, in the Phase 2 steps 1 to 3 entry. Both returned 403.
  - So the page will most likely show those two as "role missing" and the other 23 as "untested". The 2026-11-26 results are in this log.

### Open questions
- None.

### Next step
Lesley commits this together with step 6 and pushes. Then on the server, after step 6's three steps:
- open the registry. If most rows say "untested", run `$PHP amazon:probe` at a quiet hour (about 25 reads, approved 2026-11-24) to fill it, and paste the summary line.

## 2026-12-03: Phase 2 step 6, retailer prices and attribution a2

### What changed
- **Why now:** Phase 4's rules are in their two weeks in shadow, and Phase 5 waits for that gate. Phase 2 step 6 (retailer prices and matching) was moved "after Phase 2" on 2026-11-29, not dropped, and its choices were made when the Phase 2 plan was approved. Lesley: "continue on with the build, everything is settled".
- **Plan:** `docs/phase-2-step-6-plan.md`, with the `[A]` assumptions.
- **Retailer prices** (spec 10.4):
  - `retailer_listings`, `retailer_product_matches` and `retailer_price_observations`, all behind one `RetailPriceProvider` interface.
  - **BioSteel Shopify:** `pricing:retail-prices` (daily 09:45 UTC, on) reads active variants read-only through the BioSteel token. It stores one row per price state (first seen, last seen), marks gone variants inactive, and suggests matches from SKU and barcode.
  - **Costco:** an admin keeps it on a tab or as a CSV. Warehouse and Costco.ca are separate listings.
  - **Any retailer:** entered by hand with a URL or screenshot, or as a CSV.
- **Retailers page** (`/tools/pricing-intelligence/retailers`): four tabs (prices, match review, Costco, add prices), linked from the dashboard. A suggestion whose pack sizes differ is preselected as an equivalent pack.
- **Attribution `a2`** (spec 10.8), stored on each event as `attribution_version`. Three candidates were waiting on later phases, and all three are now checked:
  - **funded promotions:** Amazon's promotion and coupon reports, and Deal Funding asks;
  - **retailer prices:** verified exact matches, and equivalent packs per unit;
  - **aged inventory:** from the daily inventory facts.

  A candidate now competes only with candidates of another kind.
- **New thresholds:** retailer window, aged share, minimum units and look-back, as `price_event_params` columns.
- **Tests:** one old assertion changed. It expected retailer prices to be "not checked".

### Tests
- All 1,572 pass in parallel on SQLite. Pint is clean and the build passes.
- **New:** 15 tests (7 attribution, 8 sources and page).
- **MariaDB:** all 1,572 pass in parallel on a throwaway MariaDB 10.11.14 container, and the pricing tests again after the last view change.
- **Query plans (MariaDB, made-up rows):**
  - The aged-inventory lookup uses `(fact_date, asin)`: about 2,100 index rows at 150 ASINs over two years, per event.
  - The retailer price lookup uses `(retailer_listing_id, observed_at)`: 1 row.

### Verified, from docs, assumed
- **Verified locally:**
  - **Headless Chrome:** made-up data in a scratch SQLite database, at 1440 and 390 px. Every retailers tab, the Costco edit, events, a timeline and the dashboard: no page overflow and no JS errors.
  - **Real input:** a typed manual price was saved and listed. A suggested match was verified by clicking. That click verified a 12-pack against a 24 as exact, which led to the equivalent-pack preselection.
  - Server and Chrome stopped by PID; ports closed.
- **From docs:** the Shopify `products`/`variants` fields (price and compare-at as decimal strings), and the GraphQL error shape.
- **Assumed:**
  - **Shopify access:** the BioSteel token has `read_products`, since the Team Sponsorship stock card reads variants with it.
  - **Aged-inventory thresholds:** 25% and 10 units.
  - **Strength rule:** a retailer price is strong only when it was seen changing.
- **Not checked live:** the Shopify read itself, and how many variants match a product by SKU or barcode.

### Open questions
- None new. The defaults are in the plan's assumptions.

### Next step
Lesley pushes (the deploy migrates), then on the server:
1. `$PHP pricing:retail-prices`: paste the counts, or the error if the token can't read products;
2. `$PHP pricing:events --all --no-alerts`, so every event gets attribution `a2`;
3. review the suggestions on Retailers > Matches, and enter the Costco items.

## 2026-12-02: Phase 4 batch 2, the Deductions Tracker and promotion actuals

### What changed
- **Before this batch, on the server (verified live, from Lesley):**
  - `incidents:evaluate` ran cleanly (8 rules, 124 signals, 81 incidents, 3.8 s, 38 MB);
  - the scanner switch (`cutover:move pricing`) and the `control-centre` move are done.
- **Sources (from docs):** Amazon's published models, read from `amzn/selling-partner-api-models`:
  - the Finance Remittance API 2026-03-17 (`financeRemittance-2026-03-17.json`);
  - the promotion report (`promotionReport.json`) and the vendor coupon report (`vendorCouponReport.json`).
  - Their fields are listed in `docs/phase-4-plan.md`.
- **Deductions Tracker** (`/tools/deductions-tracker`), spec 12.1:
  - **Pull:** `deductions:pull` reads payments and their lines through the read-only client.
  - **Categories:** each line gets a category from admin-editable rules.
  - **Disputes:** a deduction starts undisputed, except co-op and advertising, which start accepted.
  - **Page:** five tabs, covering rates by month and category, actual against modelled rates, undisputed lines by age, every line, the rules, and the sources.
  - **Upload:** the Vendor Central export is the fallback. Its columns are matched by name, and a file with unknown columns is refused with the columns it has.
- **Promotion actuals** (spec 12.2):
  - `promotions:pull` saves both reports, one row per promotion (or coupon) and ASIN.
  - `forecast:sync-demand-events` writes them as `amazon_promotion` and `amazon_coupon` events. These are not planned sources.
  - Deal Funding counts each funded promotion as an ask.
- **Net Realized Price** (spec 12.5): each rate box shows its actual rate over the last 3 complete months.
- **Control Centre:**
  - **New rule, deduction anomaly:** flags a month's category rate jump and shortages or chargebacks nobody disputed. It starts in shadow.
  - **Data reliability rule, version 2:** also flags the two pulls when they're overdue.
- **Tasks:** `promotions:pull` (08:00 UTC) and `deductions:pull` (08:40 UTC), both on.

### Tests
- All 1,557 pass in parallel on SQLite.
- The new and touched folders (Deductions, Promotions, ControlCentre, Tools, Forecast) also pass on MariaDB.
- Pint is clean and the build passes.
- **New:** 17 tests.

### Verified, from docs, assumed
- **Verified locally:**
  - **Speed at volume:** under 256M, a year of made-up payments (365 payments, 14,600 lines, rolled back) was evaluated in 0.7 s at 56 MB. Re-sorting categories took 0.9 s.
  - **Browser:** headless Chrome, at 1440 and 390 px, with made-up payments that were deleted afterwards. It covered the five tabs, Net Realized Price, Deal Funding and the Control Centre rules: no overflow and no JS errors. A dispute was saved with real input.
- **Assumed** (the plan's batch 2 list):
  - Amazon's line descriptions, so the starting category rules are guesses;
  - a 30-day dispute window;
  - the rate base is the invoices paid;
  - co-op and advertising start as accepted.
- **Not checked live:**
  - the real remittance descriptions and how many lines fall into "other";
  - the size of a year's pull.

### Open questions
- Should the digest also go to Slack? (Unchanged; email only.)

### Next step
Lesley pushes (the deploy migrates), then on the server:
1. `$PHP deductions:pull --days=365`;
2. `$PHP promotions:pull --days=730`;
3. `$PHP forecast:sync-demand-events`;
4. paste the output.

Then look at the Categories tab: add a rule for each large "no rule matches" description.

## 2026-12-01: Phase 4 batch 1, the Control Centre

### What changed
- **Scope:** Lesley's four answers ("2026-12-01: Phase 4 scope" in `docs/decisions.md`):
  - the digest goes to admins at 7:30;
  - only admins work incidents;
  - deduction disputes are tracked (batch 2);
  - the Birdseye AI summary stays.
- **Plan:** `docs/phase-4-plan.md`. Batch 1 is the Control Centre; batch 2 is the Deductions Tracker and promotion actuals.
- **Exception engine:** `App\Incidents`, with eight rules: price event, other seller, low margin, stock-out, PO surge, PO shortfall, forecast divergence, data reliability. Costco isn't one (decision D3).
  - Incidents group by product. Their exposure is the largest signal's, never a sum.
  - A signal that stops being found clears, and the incident resolves itself after 7 clear days.
  - The sales rules wait while the last week of sales isn't complete.
  - Every rule starts in shadow.
- **Price events:** all-province drops only, the same scope as the price digest. On the local copy, counting each province's drop gave 233 signals on 47 products.
- **Control Centre page:** ranked incidents, each incident's evidence, the old VC Birdseye's product cards, and the rules and digest. The `control-centre` cutover group moves the cards and the AI summary. The platform import maps `tool.vc-birdseye` grants to `tool.control-centre`.
- **Tasks:**
  - `incidents:evaluate` (on, daily 11:40 UTC);
  - `incidents:digest` (on, 07:30 Toronto; sends nothing until a rule notifies);
  - `control-centre:summarize` (off until the move).

### Tests
- All 1,540 pass in parallel on SQLite and on MariaDB. Pint is clean and the build passes.
- **New:** 66 tests, 46 of them ported from the old app's Birdseye tests.

### Verified, from docs, assumed
- **Verified locally:**
  - on the local copy under 256M, every rule ran in 1.8 s at 50 MB;
  - the pages render at both widths in headless Chrome.
- **Assumed:** batch 1's assumptions 1 to 9 in the plan. The most visible one: contribution is Net Realized Price's net per unit less COGS, so a product without COGS has no money figure.
- **Not checked live:** how many incidents each rule raises on the server's current data. That is what the 14 days in shadow are for.

### Open questions
- Should the digest also go to Slack? The default is email only.

### Next step
Lesley pushes, then on the server: `$PHP incidents:evaluate`, and pastes the table. Over the next 14 days, review each rule's incidents on the Control Centre; switch a rule to notifying once its false positives are acceptable. To move the product cards, switch off the old app's VC Birdseye and `vc-birdseye:summarize`, then run `$PHP cutover:move control-centre`. Next batch: the Deductions Tracker and promotion actuals.

## 2026-12-01: the scanner switch, ready to run

- **Decision:** Lesley accepts that the old app's VC Birdseye keeps its prices from the switch day until Phase 4 (`docs/decisions.md`, 2026-12-01).
- **What changed:** the `pricing` group's after-move steps in `config/cutover.php`:
  - Switch on both `pricing:scan` tiers, and leave the ported `price-monitor:scan` off.
  - Move the near-cost alert: off in the old app, then on here, so it's sent once.
  - Note the Birdseye freeze.
- **Built already (Phase 2 step 8):** the tiers, the page ceiling, the `pricing` cutover group, and `compare:price-monitor`. **Assumed:** the server's scan works on live Amazon.ca pages. It's only been tested on saved pages.
- **Tests:** cutover tests pass; config only.
- **Next step:** Lesley pushes, then switches the old app's scan, near-cost alert and Price Monitor off, runs `cutover:move pricing`, and then follows the after-move steps it prints. After the first tier A and tier B scans, check Pricing Intelligence's parser health and the scan run counts.

## 2026-11-30: batch 5 CI fix

- **What changed:** the event sync test expected the price event and Deal Funding ask to have id 1. On the CI MariaDB leg, ids keep counting after earlier tests roll back, so the test now uses the inserted ids. A test bug only; the app code is unchanged.
- **Tests:** full suite passes in parallel on SQLite and on MariaDB, 1474 tests.
- **Next step:** Lesley commits and pushes; once CI passes, run the batch 5 server steps below.

## 2026-11-30: Phase 3 batch 5, the new forecast engine

### What changed
- **Scope:** Lesley's four answers ("2026-11-30: Phase 3 batch 5" in `docs/decisions.md`):
  - demand events are automatic plus optional entry
  - nobody confirms anything until a model is live
  - an admin switches the live model once it passes every gate
  - the supply export is a download
- **Built:** `App\Forecast\Engine`, the Forecast Accuracy Lab (`/tools/forecast-accuracy-lab`), and three tasks: `forecast:sync-demand-events` (daily 11:05), `forecast:backtest` (Mondays 11:10) and `forecast:run` (Mondays 11:20). All run in shadow; `flat90` stays live. See `docs/phase-3-batch-5-plan.md` for what's built and the `[A]` assumptions.
- **Corrected PO simulator:** reads the live demand model's weekly forecast and rounds orders up to the case pack (spec 9.3 changes 4 and 5). While `flat90` is live, nothing changes.
- **Migrations:** `2026_12_15_000001` (eight tables) and `000002` (the first `forecast_params` row, the tool and the three tasks, switched on).

### Test status
- The full suite passes, including 21 new tests. The forecast tests also pass on MariaDB. Pint is clean and the assets build.

### Verified locally (made-up data)
- **Under 256M:** 200 products and 2 years of daily sales. `forecast:backtest` took 16 s with a peak of 86 MB; `forecast:run` took 1.2 s.
- **Headless Chrome:** every tab at 1440 and 390 px, with no JS errors and no overflow. Servers stopped by PID; ports closed.

### Assumed or open
- **Availability:** Amazon's out-of-stock rate only reaches back about 8 weeks, so most history has no availability figure and is kept as sold (`[A]` 1). Expect `low_confidence` on many ASINs until a few months of figures exist.
- **Server history depth:** the backtest needs 52 complete weeks before its first origin, and the daily facts' depth on the server decides how many origins there are.
- **Question:** who should hear when a model passes every gate? For now the Lab shows it and nobody is emailed.

### Next step
Lesley deploys, then on the server:
- `forecast:sync-demand-events`
- `forecast:backtest`
- `forecast:run`

Paste the outputs, then look at the Lab. Nothing switches until a model passes every gate and an admin chooses it.

## 2026-11-30: forecast tools, first server run

### What happened (verified live, counts only)
- `amazon:ingest open-purchase-orders` published one provisional period.
- `legacy:import-forecast` copied every table. `compare:forecast` matched every copied table's hash.
- **First compare:** both recomputes were blocked. This app's `vendor-inventory-daily` had never covered the old runs' days, because it only pulls a trailing week.
- **`amazon:ingest vendor-inventory-daily --from 2026-11-01 --to 2026-11-27`:** 4 requests, 810 to 945 rows each, every day complete or provisional. So Amazon has the data; the feed just started later.
- **Second compare:**
  - **Stock Forecast** (old run of 2026-11-19, 132 products): every average matched only the "chunk edges counted twice" reading. Inventory 0 differ; risk 5, stock-out date 12 and next PO 2 differ (next PO from today's open POs). This is found issue 49.
  - **PO Forecasting** (old run of 2026-11-16, 157 ASINs): velocity matched 49 under this app's reading and 56 with edges doubled, so neither explains them all. Inventory 6 differ, errors 5, predicted units 56. 18 rows added for active products with no sales (B.1).
- **The old Stock Forecast has had no inventory since 2026-11-20:** 11 later runs had none (found issue 48).

### What changed
- **`compare:forecast`, PO:** the old run pulled live, so Amazon may not yet have reported its last days. Velocity is now read with edges doubled and the last 0 to 3 days left out, and inventory as the freshest up to 3 to 6 days before. It matches when one reading explains every ASIN. Predicted units are shown, not gated: they also depend on today's PO classification and targets. Errors that differ are listed by kind.
- **`compare:forecast`, Stock:** the run is repeated with the old averages, so the risk and stock-out differences left come from open POs. For a run not from today, next PO is shown, not gated, because open POs are only known for today.
- **Found issue 49** logged (the double count). This app counts each day once, so at the move Stock Forecast averages drop about 10% and PO velocity about 7%.

- **Third compare:** Stock Forecast matched. PO velocity matched at most 60 of 157 under the lag readings. Inventory matched 151, and the other 5 were "no inventory data" here where the old app had a figure.
- **`compare:forecast`, PO, changed again:**
  - The old run asked for 7 chunks and silently dropped any whose report failed or timed out.
  - The check now finds which chunks received, plus which 0 to 3 unreported days, explain the most old velocities. It's one choice for the run, and it names any lost chunk.
  - Inventory is also read the old way, where a row Amazon sent with no on-hand figure counts as 0. Here that figure is unknown.

### Test status
- `ImportForecastTest`: 6 pass, including a test for a lost chunk and an empty inventory figure. Full suite passes. Pint clean.

- **Moved (verified live, Lesley):** `cutover:move forecast` passed its compares, and the forecast tools now run here. The PO compare output wasn't pasted, so which chunk the old run of 11-16 lost isn't recorded.

### Next step
Batch 5: the new forecast engine in shadow, the Forecast Accuracy Lab and the supply export (spec 9.1, 9.5 to 9.7). Questions about team workflow are asked first.

## 2026-11-29: Phase 3 batch 4, the forecast tools

### What changed
- **Scope:** Lesley's four answers ("Phase 3 batch 4 scope" in `docs/decisions.md`):
  - the corrected PO simulator runs in shadow
  - Sales-In includes bulk buys, with the split shown
  - Stock Forecast moves as is
  - the new forecast engine waits for batch 5
- **The tools:** PO Forecasting, Marketplace Forecast and Stock Forecast are ported with their tests. They read this app's data through `App\Forecast\ForecastInputs` and pull nothing from Amazon. See `docs/phase-3-batch-4-plan.md`.
- **New `amazon:ingest open-purchase-orders`** (daily 10:50): Amazon's currently open POs for Stock Forecast, replaced each pull. The daily PO snapshot only re-reads 14 days, so its older POs never show as closed.
- **New `legacy:import-forecast` and `compare:forecast`,** and the cutover group `forecast`. `legacy:import-cost-changes` now stops when this group moves.
- **`po:forecast-run` saves Marketplace Forecast's Sales-In run** (B.1). Before the move, `po:forecast-run` and `stock-forecast:run` stay off here (`PlatformImporter::DISABLED_UNTIL_CUTOVER`), shifted to after this app's pulls.
- **Found issue 47:** a -100% velocity modifier crashed the PO forecast run. Fixed, with a test.
- **Found issue 48, verified on the restored copy (counts only):** the old app saved forecast runs whose inventory pull had failed.
  - 2 of the last 6 PO forecast runs and 7 of the last 30 Stock Forecast runs had no inventory for any product.
  - That includes every Stock Forecast run from 2026-11-20 to 11-24.
  - Here, such a run saves nothing and fails, and the compare skips those old runs.

### Test status
- 1,452 tests pass on SQLite.
- The 180 forecast, open-PO, platform and margin tests also pass on MariaDB.
- Pint is clean and the assets build.

### Verified locally
- **Restored copy, counts only:** `legacy:import-forecast` took 7 s and 79 MB under 256M, and every copied table matches. The recomputed checks can't run locally because there are no daily facts.
- **Headless Chrome:** the three pages at 1440 and 390 px, every tab, with no JS errors and no page overflow. Row expand clicked on PO Forecasting and Marketplace Forecast. Servers stopped by PID; ports closed.

### Assumed or open
- **Possible old double-count:** reading the old code, its 13-day sales chunks may have counted edge days twice, making PO velocity 6 days high and Stock Forecast averages about 10% high. `compare:forecast` reports which reading the old figures match. This app counts each day once. Log it as a found issue if the server run confirms it.
- **Daily inventory feed:** if this app's feed has gaps as the old app's did, the new runs will refuse and email admins. Check that Daily inventory is green on Data Reliability.
- **Questions:** in `docs/phase-3-batch-4-plan.md`: the 21-day lead time fallback, and who receives the Sales-In export.

### Next step
Lesley deploys, then runs:
- `amazon:ingest open-purchase-orders`
- `legacy:import-forecast`
- `compare:forecast`

and pastes the compare output. If it matches, run `cutover:move forecast` and the after-move steps. Then batch 5.

## 2026-11-29: sales views moved

### Verified live (Lesley's server run, counts only)
- **`amazon:rollup-sales --all`:** 103 weeks and 26 months, 12,263 rows.
- **`compare:sales-views`:** everything matches.
  - Weekly: 15 old-app weeks, 1,595 ASIN-weeks in both, none outside 0.5%.
  - Monthly: 26 months, 2,677 ASIN-months in both, none outside 0.5%.
  - All Geo tables match.
- **`cutover:move sales`:** done. Amazon Sales Trends and Geo Sales Intelligence now run here, and product groups are edited only here.
- **Geo backfills in CAD:** both finished in full.
  - `country_province` refreshed 77,839 rows and `province_city` 448,168.
  - Together that is 526,007, the same as the copied table, so every copied key appears to have been replaced. Rows are keyed on `dedup_key`, which leaves out the currency.
  - **Verified live:** the currency count shows only CAD.

### Next step
- Then Phase 3 batch 4 (forecast).

## 2026-11-29: sales views first server run; unknown COGS in the history grab

### Verified live (Lesley's server run, counts only)
- **`amazon:rollup-sales --all`:** 103 weeks and 26 months, 12,192 rows. 2 periods skipped (the week and month around 2024-11-28, where the daily history starts part-way).
- **`legacy:import-geo-sales`:** 526,007 `geo_sales_current` rows. Every Geo table matches.
- **`compare:sales-views`, weekly:** 1,595 ASIN-weeks in both, none outside 0.5%, none with sales only in the old app. The 7,828 "only here" rows were weeks the old app never had (its weekly report starts in August 2026).
- **`compare:sales-views`, monthly:** 2,606 in both. 150 were outside 0.5%, all on shipped COGS and all in 2024-12 and 2025-01 (77 "none here", 72 "lower here", 1 "zero here").
- **`cutover:move sales`:** refused because the compare differed. Nothing moved. Lesley had already switched off the old app's tools and tasks for this group.

### Cause
`HistoryGrabPlan`'s daily query (2024-11-28 to 2025-01-04) asked for sales but not costs, so COGS is unknown on those days. The rollup's `SUM` skipped the unknown days. That left December empty and January short.

### What changed
- **`SalesRollups`:** a sum with an unknown day in it is unknown, never short.
  - A week with unknown COGS takes Amazon's weekly COGS from the costs family (`amazon_asin_weekly_metrics`). The history grab's `weekly.sales_costs` and the old app's NRP data have it.
  - A month with an unknown shipped-units, COGS or ordered-revenue value takes Amazon's monthly report whole, when the report has that month.
- **`SalesAggregationService::groupSeries`:** a period with an unknown value is a gap in the trend chart, not 0.
- **`compare:sales-views`:** "only here" counts only periods the old app has. The note now gives the period count on each side.
- **Tests:**
  - `SalesRollupsTest::test_unknown_cogs_on_a_day_is_never_summed_as_none`
  - `ImportGeoSalesTest::test_weeks_the_old_app_never_had_are_not_differences`
  - `ReportControllerTest::test_a_period_with_unknown_cogs_is_a_gap_in_the_trend_not_zero`
  - All three fail on the code that ran.

### Test status
1,318 tests pass on SQLite. The 21 changed tests pass on MariaDB. Pint is clean.

### Open
- **Assumed:** the weekly costs rows cover the weeks from 2024-12-01. If one is missing, that ASIN-week's COGS shows as a gap.

### Next step
Lesley deploys, then runs `amazon:rollup-sales --all`, `compare:sales-views` and `cutover:move sales`, followed by the after-move steps.

## 2026-11-29: Phase 3 batch 3, the sales views

### What changed
Plan and record: `docs/phase-3-batch-3-plan.md`.
- **Ported:** Amazon Sales Trends (reports and group management) and Geo Sales Intelligence (page, `geo:snapshot`, `geo:backfill`, `geo:repair-normalization`), with their tests. Two subagents restyled the pages in parallel.
- **Sales Trends data:** `amazon:rollup-sales` (daily 10:45) builds `amazon_sales_rollups`, weekly and monthly totals from the daily facts, only for periods whose every day is usable in the ledger. Months before the daily history come from Amazon's monthly report. Replaces the old `amazon:vendor-sales-sync`.
- **Geo data:** its own tables, as the old app's. `legacy:import-geo-sales` (daily 11:05) copies them until the `sales` group moves, `geo_sales_current` by pull time. `geo:snapshot` is registered off and kept off by the platform import until the move.
- **Found issue 45:** Geo's Data Kiosk query never asked for CAD, so every stored revenue figure is US dollars. Fixed; revenue is labelled with its currency and hidden when a range has both. `geo:backfill --restart` re-pulls the history in CAD after the move.
- **Found issue 46:** the Phase 1 copies of the product group tables have no foreign keys, so deleting a group would have left its members. Deleting a group now deletes them.
- **B.3 in Geo:** availability leaves out blocked and failed pages.
- **Shared CSS:** `.table td.wrap-badges` lets long status badges wrap in their column (Net PPM watchlist, Geo's read column).
- **Tests:** several ported fixtures used 11-character ASINs or over-long keys, which SQLite accepts and MariaDB rejects; shortened.

### Test status
- 1,315 tests pass on SQLite; the 60 batch 3 tests pass on local MariaDB. Pint is clean, `npm run build` succeeds.

### Verified locally (restored copy, counts only)
- Geo import: 519,154 rows, 58 s, 88 MB under 256M; a second run copied 17,193 rows in 2.5 s. Every Geo table matches.
- Sales Trends: no daily facts on the local copy, so only the months from Amazon's report could be checked: 3,121 ASIN-months over 26 months, all match. Weekly totals are first checked on the server.
- Pages checked in headless Chrome at 1440 and 390 px: no script errors, no sideways page scroll.

### Assumed
- Sales Trends reads rollups of daily facts (spec 7.2), not Amazon's report; if the server comparison doesn't reconcile, switching to Amazon's report is a one-line change.
- Geo pulls Mondays 13:00 UTC after the move.

### Next step
Lesley pushes, then on the server: `amazon:rollup-sales --all`, `legacy:import-geo-sales`, `compare:sales-views`, and if it matches, `cutover:move sales`, then the two CAD backfills.

## 2026-11-29: Margin tools moved

### Verified live (Lesley's server run)
Lesley pushed and ran `legacy:import-margin`, `legacy:import-cost-changes`, `compare:margin` and `cutover:move margin`: "all looks correct". The margin tools now run here.

### Answered
- The open price drop keeps putting products on the watchlist ("yes, keep it").
- 100 g/$ stays as the heavy-for-price threshold ("that should work").

Recorded in `docs/decisions.md` and the batch 2 plan. No code changed; tests unchanged (1,255 passing).

### Next step
- Lesley switches off `legacy:import-margin` in Admin > Scheduler here; `legacy:import-cost-changes` stays on until batch 4.
- Phase 3 batch 3: the sales views (Geo Sales, Sales Trends).

## 2026-11-29: Phase 3 batch 2, the margin tools

### What changed
Plan and record: `docs/phase-3-batch-2-plan.md`.
- **Ported:** Net Realized Price, Net PPM Monitor and Amazon ASP & Deal Funding, with their services, models and tests. Three subagents restyled the pages in parallel, one per page.
- **Data:** the tools read Phase 1's weekly costs through a new `amazon_weekly_costs` view with the old `nrp_cost_current` column names. The old `nrp:snapshot` pull isn't ported. Below-cost and cost-change state comes from `App\Services\Ppm\CostWatchlist`, a port of the two old Marketplace Forecast methods, reading `price_observations` and `product_cost_changes`.
- **New (spec 12.5, decision 2026-11-29):** two CRaP watchlist signals that put a product on the list: an open all-provinces price drop, and ship weight per dollar of ASP at or above a versioned threshold (`ppm_watchlist_params`, 100 g/$), editable on the Parameters tab.
- **Found issue 43:** the watchlist's declining flag used a fixed 20%; it now uses the decline setting, like the alerts.
- **Found issue 44:** picking a product in the bulk-buy calculator never reached the server; fixed.
- **Import and comparison:** `legacy:import-margin` (10:55), `legacy:import-cost-changes` (10:57, runs until batch 4), and `compare:margin` (table hashes, plus 13-week weekly cost totals per ASIN within 0.5%). Cutover group `margin`.
- **Platform CSS:** a form field in a flex row can now shrink below its widest select option, so long product names no longer push forms past the card.

### Test status
- 1,255 tests pass on SQLite, and Pint is clean. `npm run build` succeeds.
- The 76 batch 2 tests also pass on local MariaDB (a disposable `coachwood_tools_test`). One ported test assumed ids start at 1, which MariaDB doesn't guarantee after a rollback; fixed in the test.

### Verified locally (restored copy, counts only)
- Migrations ran on the local dev database. Both imports and `compare:margin` matched everything, 114 ASINs, under a second and 68 MB under 256M.
- The three pages were checked in headless Chrome at 1440 and 390 px: no script errors and no sideways scrolling once the field and badge fixes were in.

### Assumed
- The "Stale" badge on all three pages appears when the latest week ended more than 17 days ago.
- The 100 g/$ starting threshold.

### Open questions
- Is 100 g/$ the right starting point?
- An open price drop puts 49 of 71 watchlist products on the list on the copy. Keep it as a signal that adds products?

### Next step
Lesley pushes, then on the server: `legacy:import-margin`, `legacy:import-cost-changes`, `compare:margin`, and if it matches, `cutover:move margin`. Then switch off `legacy:import-margin` in the scheduler here. Leave the old app's `nrp:snapshot` on.

## 2026-11-29: PO tools moved; stored-forecast change dropped

### Verified live (Lesley's server run)
- **Before the move:** `legacy:import-purchase-orders` copied 8 tables. `po:classify` gave 3,737 bulk buy, 15,927 algorithmic and 625 review lines. `compare:purchase-orders` matched on every table and on all 20,289 classified lines.
- **The move:** `cutover:move purchase-orders` ran, and its final import and comparison matched again. The PO tools now run here.

### What changed
- **Dropped:** Lesley turned down the spec 12.5 plan to switch PO Checker's over-forecast check to a stored forecast: "That was never asked for, that is not how our team works." PO Checker keeps the uploaded forecast file. This is recorded in decisions, along with the rule to ask before planning spec items that change how the team works.
- **Cutover note added:** switch off `legacy:import-purchase-orders` here after the move. It refuses once the group has moved, so each run would fail and email admins.

### Next step
- Lesley switches off `legacy:import-purchase-orders` in Admin > Scheduler here.
- Lesley checks one PO in PO Checker, which needs the Cin7 keys in `.env`.

## 2026-11-29: Phase 3 batch 1, the PO tools

### What changed
Plan and record: `docs/phase-3-batch-1-plan.md`.
- **Ported unchanged:** PO Classification, PO Stats and PO Checker, with their services, parsers, exporters, the Cin7 client, models and tests. The pages are restyled; three subagents ported the views in parallel, one per page.
- **Data:** the tools read Phase 1's PO lines. `amazon_po_lines_latest` now uses the old app's rule for the latest line. New tables match the old app's: PO imports, lines, forecasts, Cin7 checks, classification, overrides, holidays and warehouses.
- **Changes from the old app:**
  - **B.2:** a PO with a review line and no bulk buy is "review", not algorithmic.
  - **12.5:** PO Stats counts and shows POs with unknown accepted quantities.
  - **12.5:** a PO Checker SKU card shows the Amazon.ca price drop the PO follows.
  - **Batch tags (found issue 40):** expired and under-120-day batches are told apart.
- **Platform fix, found issue 41:** toasts disappeared after 4 ms, because the CSS build minifies `4000ms` to `4s`.
- **Import and comparison:** `legacy:import-purchase-orders` runs daily at 10:50. `compare:purchase-orders` hashes the copied tables and runs this app's classifier on the old app's own lines.
- **Cutover group `purchase-orders`.**
- **`po:classify`:** daily at 11:00. `PlatformImporter::SHIFTED_UNTIL_CUTOVER` pins that time.
- **Config:** `services.cin7` added.
- **Test fixes:**
  - `ToolRegistryTest` used "PO Checker" as its made-up example, which now really exists, so it uses a made-up name.
  - The PO pull test now moves the clock between its two pulls, since the latest line is now chosen by pull time.

### Test status
- 1,177 tests pass on SQLite, and Pint is clean.
- 103 PO, ingestion and import tests pass on local MariaDB.
- `npm run build` succeeds.

### Verified locally (restored copy, counts only)
- **Import:** 7 s, 83 MB. Every table matches.
- **`compare:purchase-orders`:** all 20,289 classified lines match the old app's (36 s, 173 MB under 256M).
- **`po:classify`:** 3,737 bulk buy, 15,927 algorithmic and 625 review lines, the same as the old app. At PO level, 259 POs are now "review" instead of algorithmic (B.2).
- **Pages:** all three render on the restored data with no sideways scroll at 1440 px or 390 px. The PO Stats province tiles now abbreviate large totals.
- **PO Checker:** its port agent drove the batched check, re-check, autosave and supply cap in headless Chrome against a stub server.

### Assumed
- The server `.env` has `CIN7_API_KEY` and `CIN7_BRANCH_ID` (in `docs/server.env.example`). Not checked.

### Next step
After the deploy, Lesley runs:
- `legacy:import-purchase-orders`
- `po:classify`
- `compare:purchase-orders`

If everything matches, Lesley checks the three pages, then runs `cutover:move purchase-orders`. The old app's `po:snapshot` and `po:classify` stay on.

## 2026-11-29: Phase 1 data matches the old app

### Verified live (Lesley's server run, counts only)
- **`amazon:reprocess data-kiosk-daily`:** re-read all 23 saved documents with the fixed parser. Every period is complete.
- **`compare:amazon-data`:**
  - `sales_weekly`: 753 of 753 rows within 0.5%, largest gap 0.00%. **Pass.**
  - `forecast`: 13,008 of 13,008 rows match. **Pass.**
  - The 138 old-only rows are all zeros: ASINs with no activity that week.
- **Still waiting for their first scheduled pulls:** weekly costs, traffic and Subscribe & Save (Monday) and purchase orders (daily, 10:40 UTC).

### Next step
- The gate runs by itself: `compare:amazon-data --record` daily at 14:00 UTC. Data Reliability counts the days, and the gate needs 14 in a row for every feed with data.
- Lesley checks Data Reliability after Monday's pulls. The weekly feeds and POs should show green there.

## 2026-11-29: products moved; the second form of "nothing shipped"

### Verified live (Lesley's server run)
- **Products moved:** `cutover:move products` ran. The final import and `compare:products` matched on all 6 tables. Products are now edited only here, and `legacy:import-products` skips them.
- **`amazon:reprocess data-kiosk-daily`:** re-read 23 saved documents, the history grab plus 22 backfill windows. Every period came back complete.
- **What the reprocess changed:**
  - Shipped COGS now matches.
  - The same 49 rows are still "none here" on shipped units and revenue. Data Kiosk leaves those out in a different form from a null block: either the block is missing, or units are sent as null.

### What changed
- **`DataKioskDaily`:** every daily query asks for ordered and shipped units. So on a row Amazon sent, ordered or shipped units missing in any form now means 0, with 0 revenue. Revenue stays unknown only when units came without it.
- **The test now covers all three forms:** a null block, no block at all, and units sent as null. It fails on the parser that was deployed.

### Test status
1,098 tests pass, and Pint is clean.

### Next step
After the deploy, Lesley runs:
- `amazon:reprocess data-kiosk-daily`
- `compare:amazon-data`

## 2026-11-29: Data Kiosk "nothing shipped" read as zero; `amazon:reprocess`

### Verified live (Lesley's server run, counts only)
- **`compare:products`:** all 6 product tables match (200 products, 554 group members, 200 catalog attributes).
- **Forecast:** 13,008 matched rows, all within 0.5%. The gate passes for it.
- **`sales_weekly`:** 49 rows are outside 0.5%, spread over the weeks of 2026-10-04 to 11-08. Every difference is on the shipped fields, and all 147 are "none here".
- **The cause, checked in the local copy:** the old app's weekly report has 0 shipped for those rows. Data Kiosk sends `shippedOrders: null` on a day with orders but no shipments, and the first parser stored that as unknown. Both sides mean nothing shipped, so no figure was wrong.
- **Old-only rows:** all 138 are all zeros. These are ASINs with no activity that week, which Data Kiosk leaves out. They aren't gaps.

### What changed
- **`DataKioskDaily`:** a block Amazon sends as null on a row it did send (orders, shipped orders, shipped COGS, returns) is stored as 0. A block that wasn't asked for stays unknown.
- **`WeeklyCosts`:** missing shipped units become 0, as in the old NRP pull.
- **New `amazon:reprocess <source>`:** reads the saved documents again with the current parser, oldest first, as new ledger requests. It calls nothing at Amazon. Changing unknown to 0 isn't a restatement, so it writes no revision.
- **Test:** `test_a_data_kiosk_block_sent_empty_is_zero_and_saved_documents_can_be_read_again`. It fails on the old parser.

### Test status
1,098 tests pass, and Pint is clean.

### Next step
After the deploy, Lesley runs:
- `amazon:reprocess data-kiosk-daily`, which covers the 22 backfill documents and the history grab
- `compare:amazon-data`, where `sales_weekly` should now pass
- `cutover:move products`

## 2026-11-29: Phase 1 server run; comparison detail and forecast confirmation

### Verified live (Lesley's server run, counts only)
- **Products import:** it ran on the deploy before "adding product editing", so it listed 4 product tables, not 6. It needs running again.
- **`legacy:import-amazon-data`:**
  - `amazon_vendor_sales` 5,005 rows
  - `nrp_cost_current` 8,700 rows
  - traffic 3,707 rows
  - Subscribe & Save 1,609 rows, with 98 partial-week rows skipped
  - forecast 186,432 rows
  - PO lines 55,861 rows
- **History grab:** daily sales 2,651 rows over 38 days; weekly costs 359 rows and traffic 798 rows, 5 weeks each. All complete.
- **`vendor-sales-daily`:** 1,365 rows for 2026-11-14 to 11-26 (8 complete days, 5 provisional).
- **`amazon-forecast`:** 13,008 rows, all identical to the old app's copy.
- **`amazon-backfill-daily`:** 678 days in 22 Data Kiosk requests, all usable. Daily sales now run from 2024-11-28 to 2026-11-26 with no gaps.
- **`catalog:refresh`:** 322 ASINs, 122 not in products.
- **`compare:amazon-data`, `sales_weekly`:**
  - 753 matched rows: 704 within 0.5% and 49 outside
  - the 49 are all shipped units, revenue and COGS, each off by 100%
  - every example is in the week of 2026-10-04
  - 138 rows are only in the old app
  - every other family had no data yet

### What changed
- **`compare:amazon-data` says more about each difference.** It now prints:
  - the rows outside 0.5%, by period
  - which side each difference is on: zero here, zero in the old app, none here, higher or lower here
  - how many old-only rows are all zeros, since an ASIN with no activity is legitimately absent
- **Forecast confirmation.** A forecast pull that matches the old app's copy exactly wrote nothing, so the gate saw no rows to compare. Old-app rows it confirms unchanged are now marked as this app's pull. Test: `test_a_forecast_pull_that_matches_the_old_copy_is_compared_and_differences_say_which_side`. It fails without the fix.

### Test status
1,097 tests pass on SQLite, and Pint is clean.

### Open question
Week 2026-10-04's shipped figures differ completely for 49 ASINs. That week came from the Data Kiosk backfill, and the old app's row was last pulled on 2026-11-23 (local copy). The other weeks from the same Data Kiosk request match. The new output will show which side is empty.

### Next step
After the deploy, Lesley runs:
- `legacy:import-products`
- `compare:products`
- `amazon:ingest amazon-forecast`
- `compare:amazon-data`

## 2026-11-29: product editing moves here; unit spec CSV approved

### What changed
Lesley answered the Phase 1 questions:
1. Move product editing here.
2. The unit spec CSV layout works.

Decisions: "Phase 1 built in one pass" now holds both answers.
- **Products page** (`/tools/products`, tool `products`): the old Price Monitor products page, ported:
  - add, edit and retire products
  - case packs
  - the Vendor Central import, with catalog attributes and group seeding
  - `products:import-mrp-cogs`
- **Old code copied unchanged:**
  - `VendorCentralCatalogImportParser`, `MrpCogsImporter`
  - `GroupSeeder`, `CatalogImportService`
  - the product group, catalog attribute and case pack models
  - their tests: 28 unit tests, the import feature test, and the 5 products-page tests now in `ProductsPageTest`. Only route names changed, plus marking the group moved.
- **New package:** `phpoffice/phpspreadsheet` ^5.9, the old app's version.
- **New tables:** `product_catalog_attributes` and `product_case_pack_history`, as in the old app.
- **Cutover group `products`:**
  - The page is read-only until `cutover:move products`, which runs `legacy:import-products` once more, then `compare:products`.
  - Once the group has moved, `legacy:import-products` skips `products`, the group tables, case packs and catalog attributes.
  - The COGS import refuses to save before the move.
- **`/tools/price-monitor/products`** now redirects to `/tools/products`.
- **Links:**
  - The Pricing dashboard links to Products once the group has moved.
  - An untracked ASIN in Catalog Reconciliation gets an "Add product" link.
- **Bug fixed before release:** the PO view migration now drops the view first. `migrate:fresh` drops tables but not views, so a second fresh migrate on MariaDB failed. The local MariaDB test run caught it.

### Test status
1,095 tests pass on SQLite (parallel), and Pint is clean. The 94 Phase 1 and products tests pass on local MariaDB 10.11, including a re-migrate over an existing view.

### Verified locally (restored copy, counts only)
- **`legacy:import-products`:** 0.3 s, 69 MB under 256M:
  - 200 products
  - 5 dimensions
  - 85 groups
  - 554 members
  - 200 catalog attributes
  - 0 case packs
- **`compare:products`:** everything matches.
- **Pages:** Products and a product page render, with no sideways scroll at 1440 px or 390 px.

### Open questions
None.

### Next step
1. Lesley commits and pushes, then runs the server list in the reply.
2. Once the products page has been checked, Lesley runs `cutover:move products`.
3. After that, products are edited only here.

## 2026-11-29: Phase 1 (data foundation) built in one pass

### What changed
Plan and defaults: `docs/phase-1-plan.md`. Decision: "Phase 1 built in one pass". Nothing calls Amazon except through the read-only `ProbeClient`, which now also allows the Subscribe & Save metrics search.

- **Ledger and pipeline** (`app/Amazon/Ingestion/`):
  - `IngestionPipeline`, `Source` and nine sources in `Sources/`, plus `AmazonFetcher`, `FactWriter` and `Coverage`
  - tables `amazon_report_requests`, `amazon_ingestion_coverage`, `amazon_fact_revisions`, `ingestion_params` and `amazon_reconciliation_runs`
- **Fact tables:**
  - `amazon_asin_daily_facts`
  - `amazon_asin_weekly_metrics`
  - `amazon_forecast_vintages`
  - `amazon_po_lines`, plus the view `amazon_po_lines_latest`
  - `amazon_sales_period_reports`
- **Catalog:** `catalog_asins` and `product_unit_specs`. The product group tables are now copied by `legacy:import-products`.
- **Commands:**
  - `amazon:ingest <source>`
  - `amazon:ingest-release`
  - `amazon:backfill-daily`
  - `amazon:load-history-grab`
  - `legacy:import-amazon-data`
  - `compare:amazon-data [--record]`
  - `catalog:refresh`
- **Pages:** Data Reliability and Catalog Reconciliation. Catalog Reconciliation includes unit spec editing and CSV upload.
- **Scheduled tasks** (migration `2026_12_10_000004`, all on, from 10:00 UTC):
  - daily: sales, inventory, POs, Amazon's forecast
  - Mondays: the weekly sales report, costs, traffic, Subscribe & Save
  - `catalog:refresh` at 13:30
  - `compare:amazon-data --record` at 14:00
- **Pricing Intelligence:** the tier A revenue ranking now reads this app's own sales: daily facts first, then Amazon's weekly report, then the old database.
- **Found issue 39, fixed:** the old Subscribe & Save table holds the current week so far. The import now copies whole weeks only.

### Test status
1,050 tests pass on SQLite (parallel), and Pint is clean. The 50 Phase 1 and products-import tests also pass on local MariaDB 10.11 (a disposable `coachwood_tools_test`). Migrations ran on the local dev database.

The gate's two test items are covered:
- `test_a_failed_request_records_missing_and_blocks_those_periods`
- `test_a_restated_value_is_published_with_a_revision_row`

### Verified locally (restored copy, counts only)
- **Import under 256M:** `legacy:import-amazon-data` took 25 s with a peak of 85 MB:
  - `amazon_vendor_sales` 4,879 rows
  - `nrp_cost_current` 8,602 rows
  - Subscribe & Save 1,510 rows, with 99 partial-week rows skipped
  - forecast 173,424 rows
  - PO lines 54,796 rows
- **Re-run:** writes nothing new and records 0 revisions.
- **`catalog:refresh`:** 322 ASINs, 122 not in products.
- **Catalog gaps on that data:**
  - 20 active, not in the forecast
  - 160 in the forecast, not active
  - 28 selling, not in the catalog
  - 132 with no unit spec
  - 132 with no family
  - 53 with no cost
- **Pages:** both render in under 0.1 s on that data.

### Assumed (not verified live)
- Field names in the daily inventory report (`inventoryByAsin`) are taken from Amazon's schema and the probe's weekly run. The probe only ran the WEEK grain.
- Replenishment answers each mid-week date with that Sunday-to-Saturday week, as the old app's calls did.
- The Reports API daily sales report matches the old weekly report closely enough for the 0.5% gate. The first `compare:amazon-data` run will show this.

### Open questions (defaults in use)
1. Products: edited in the old app until Phase 3 (default), or moved here now?
2. Unit specs: who fills them in, and does the CSV layout suit?
3. Shopify sales history as a seasonal prior: left for Phase 3.

### Next step
1. Lesley commits and pushes. The deploy runs the migrations.
2. Lesley runs the server list in the reply, in order, and sends the output.
3. Then the gate runs by itself: 14 days in a row of `compare:amazon-data` passing, shown on Data Reliability.
4. In parallel: Phase 2's shadow alerts, and the 6 offer failures from Monday's run.

## 2026-11-29: Phase 2 steps 4, 5, 7 and 8 in one pass

Lesley found the step-by-step flow too slow ("the most inefficient build I have ever worked on"). Decided (`docs/decisions.md`):
- step 5 collects seller IDs only
- step 6 moves after Phase 2
- the rest is built in one pass, with one list of server runs at the end

### What changed
- **Migrations:**
  - `2026_12_09_000004` adds `price_event_params` (the plan's thresholds, versioned), `price_events`, `price_event_progress` and `offer_observations`.
  - `2026_12_09_000005` registers the tasks. `pricing:events`, both offers scans and `pricing:digest` are on. Both `pricing:scan` tiers are off.
- **Step 4, price events:**
  - **Detection:** `App\Pricing\Events\PriceEventDetector` is pure, with rules from spec 10.7. One addition: the new price must also be below the median by more than the 2% close band, so a return from a brief spike isn't a drop.
  - **Sync:** `PriceEventSync` replays each product with new observations and keeps rows keyed by (product, scope, first new time).
  - **Series:** Amazon.ca's own `ok` prices per province, plus ALL, which is each scan's highest province price, so it only falls when every province fell.
  - **Command and pages:** `pricing:events [--all] [--no-alerts]`, the events list, and the product timeline (a stepped chart with event bands, and a "sellers on this listing" section).
- **Step 5:** `SpApiClient::getItemOffers` (a read), `App\Pricing\Offers\OfferCollector` and `pricing:offers-scan --tier=A|all`. Rows are stored with seller IDs. Amazon's own offer is `pricing.amazon_seller_id`, verified on the 13 saved listings.
- **Step 7:**
  - **Attribution:** `App\Pricing\Events\Attribution`, rated strong, moderate or weak, recomputed on each pass. The evidence is a promotion on the page, or another seller (offers API or page buy box). Retailer prices and aged inventory are "not checked".
  - **Change alert:** `EventAlerts` (alert-level ALL events from the last 48 hours only) with `PriceEventsChangedNotification`.
  - **Digest:** `Digest` and `PriceDigestNotification`, run by `pricing:digest`.
  - **Recipients:** `Recipients`, which is `PRICING_ALERTS_TO`, or else every active admin.
- **Step 8:**
  - **Scan:** `PricingScanCommand` (`pricing:scan --tier=A|B`) extends the ported scan through small hooks. The old daily behaviour is unchanged, and its tests pass.
  - **Ranking:** `RevenueRanking` reads the old app's weekly sales until Phase 1 and falls back to product order.
  - **Ceiling:** a daily page ceiling shared by both tiers.
  - **Failures:** a throttled run fails (Appendix B), and parser health marks a run suspect and emails admins.
- **Other changes:**
  - `pricing:prune` also prunes offers.
  - `chartTheme` has `gap`.
  - The dashboard links to price events and each product's timeline.

### Verified on the local restored copy (counts only)
- **Replay:** `pricing:events --all` over the real history (2026-08-16 to 2026-11-25): 135 products and 973 events (195 for all provinces, about the same in each province), in 25 s at 67 MB under 256M.
  - **All-provinces events:** 160 reached alert level, 51 are open, and 135 recovered. 107 were deeper than 20%.
  - **Samples:** they look genuine. For example, $59.99 to $29.47 overnight, then $24.87. Another product was raised to $29.99 for two days, then dropped to $14.39; that's 52% against the old price and 40% against the median.
- **Attribution on history:** 191 unknown and 4 weak, as expected. The old scans didn't read deal badges, and offers start now.
- **In headless Chrome:** the events list (195 rows) and a timeline (chart drawn) load with no console errors. Fixed from the screenshots:
  - the table was too wide
  - a "−0.0%" depth
  - the timeline repeated each event per province (province rows now show only when no all-provinces event started that day)

### Test status
1,014 pass (parallel), Pint is clean, and the assets build. New tests:
- `PriceEventDetectorTest` 9
- `PriceEventsTest` 7
- `OffersAlertsScanTest` 11: offers, the no-offers row, attribution, alerts once and never old, the digest, recipients, tier A's 4-hour cycle, the page ceiling, parser health

### Assumed, and the defaults used
- **Alerts:** they go to every active admin unless `PRICING_ALERTS_TO` is set (decision 2026-11-24: alerts only to the super admin).
- **Tier A ranking:** reads the old app's ordered revenue over 90 days.
- **Digest time:** 07:30 Toronto, after the old app's 07:00 alert.

### Verified live (Lesley, 2026-11-29)
- **Scan tasks:** both `pricing:scan` tiers are off in Admin > Scheduler.
- **`pricing:events --all`:** 135 products and 994 events (725 closed) on the server's fuller history. **Lesley reviewed the price drops: they look correct.** That's the gate's replay item.
- **`pricing:offers-scan --tier=all`:** 126 of 132 listings read, 220 offers stored, 6 failed. The command didn't say why, so it now prints each failure's HTTP status, Amazon's error code and the ASINs (a test in `OffersAlertsScanTest`). The next scheduled run's output in the scheduler run history will show the reason.

### Next step
Check the 6 offer failures in the next scheduled run's output (Monday or Thursday). Then the rest of the Phase 2 gate:
- Lesley reviews the replayed events.
- Two weeks of shadow alerts.
- Tune the thresholds.

## 2026-11-29: Phase 2 plan approved; steps 1 to 3 (parser on real pages, price history import, the ported pages)

### What changed
- **Phase 2 plan approved** (`docs/phase-2-plan.md`, decision 2026-11-29). In summary:
  - The old app keeps scanning until the end of Phase 3.
  - Offers come from SP-API.
  - Costco's three products are exclusive, so none is matched to Amazon.
  - Shopify is the BioSteel store only.
  - The tool is renamed Pricing Intelligence.
  - Unit specs wait for Phase 1.
  - The spec's starting thresholds are kept.
- **Ported from the old app:**
  - **Code:** `App\Services\PriceMonitor`'s `CheckEvaluator`, `DeliveryDateParser`, `PriceProvider`, `AmazonScraperProvider` and `DemoProvider`, and `config/price_monitor.php`. Old names are kept so the tests carry over.
  - **Tests:** `CheckEvaluatorTest` (7) and `DeliveryDateParserTest` (7), unchanged. Both failed first, then passed.
- **`AmazonScraperProvider`:** the fetching and parsing are unchanged. Three things changed:
  - it is no longer `final`
  - `parse()` is public
  - it has a new `fetchHtml()`, which returns the raw pages in the same waves
- **New one-off `pricing:capture-fixtures`** (README, One-time commands). It is read-only, and Lesley runs it on the server:
  - It fetches up to 15 Amazon.ca pages once, with the old scanner's code, plus `getItemOffers` for each with the seller token, through the read-only `ProbeClient`.
  - It saves raw and cleaned copies. `App\Pricing\Fixtures\FixtureCleaner` removes scripts, styles and session, token and CSRF values.
  - `--pick` chooses ASINs by kind from the old app's latest complete scan.
- **Tests:** `CaptureFixturesTest` (5). A stand-in scraper (`Tests\Feature\Pricing\FakeAmazonScraper`) replaces the network calls, and the SP-API is faked.
- **README:** the Shopify webhook commands (previous entry), and the capture command.

### Test status
892 pass on SQLite (parallel), and Pint is clean. Not run on MariaDB, since nothing here touches a query that differs.

**CI failure on commit `5585cbd` (found issue 37).** `ScheduledTaskRegistrationTest` failed with "mkdir(): File exists". Two parallel test processes both found no schedule output folder, and the second `mkdir()` failed. It is a race in ported platform code, not in this step's changes. It depends on timing, which is why it hadn't shown up before (assumed). The fix lets a folder made meanwhile by another process through. A test that failed first is in `ScheduledTaskRegistrationTest`. In production it could only happen when two `schedule:run` processes started together before the folder existed.

### Verified, from docs, assumed
- **Assumed:**
  - Nothing the parser reads is inside a `<script>`. Today's parser reads only HTML elements, but Subscribe & Save or coupon data might live in a script on real pages. The raw pages stay on the server to check this.
  - The old app's scans start on even hours in the server's timezone (task timezone empty).
- **From docs:** `getItemOffers` allows 0.5 requests a second, so the command waits 2.1 s between calls.

### Capture run (verified live, from Lesley's output)
- **Pages:** all 12 pages were saved, one or more of each kind: Amazon selling, discounted, below cost, another seller winning, no buy box, unavailable.
- **The deal, coupon and S&S hint is wrong:** it said yes on every page, so those words are in Amazon's page template. Real detection will come from the saved pages.
- **Offers:** every `getItemOffers` call returned 403 "Access to requested resource is denied". On 2026-11-26 the same call returned 200 with 2 offers (`summary.json`).
- **The probe re-run:** `amazon:probe --only=api.seller_marketplaces --only=api.seller_offers_ca` gave 403 on both. Both had passed on 2026-11-26.
- **What still works:** the token exchange succeeds, and the SC Listings Editor, which uses the same seller token, made a real edit after the move.
- **Fixed (verified live, Lesley):**
  - The vendor and seller accounts were both authorized again, with their roles checked. The new tokens are in this app's `.env`.
  - The probe re-run passed all three: vendor orders (100 rows), seller marketplaces (7), and seller offers on Amazon.ca (2).
  - Which role had gone missing wasn't recorded.
- **Still to check:** the old app's own vendor token. It wasn't changed. Its SP-API tasks run 03:00–08:00 UTC; if they fail, it needs the new vendor token too (assumed that earlier tokens stay valid).
- **New `--offers-only` option:** it fetches only the offers again, for the pages already saved, with no Amazon.ca page requests. Test in `CaptureFixturesTest`. 893 pass, and Pint is clean.

### Saved pages (verified on the real pages)
- **The run:** `--offers-only` returned offers for all 12. The archive was copied down, and the pages and offers are now fixtures in `tests/Fixtures/pricing/amazon-ca/`, gzipped (1.7 MB). The folder's README lists them by kind.
- **Cleaning, second pass:** reading the cleaned pages showed what `FixtureCleaner` still let through:
  - a session ID in `data-sid` and in link paths
  - CSRF tokens in JSON attributes and in meta tags
  - `clientId` values
  - the server's IP address, in an `ipAddress` key

  All of these are removed now, each with a case in `CaptureFixturesTest`. A rescan of the 12 pages found none left. Each page parses the same before and after cleaning.
- **Prices verified:** on all 9 pages with a buy box, the parsed price equals the offers API's buy-box price.
- **Offers API, verified on 12 ASINs:**
  - Amazon's own offer is in the list. The buy-box winner and Amazon's offer agree with the page's seller every time.
  - Unavailable listings return status `NoBuyableOffers` with no offers.
  - A no-buy-box listing can still have offers (3 on one page).
  - Each offer has seller ID, listing price, shipping, FBA, buy-box winner, featured merchant, Prime, feedback and shipping time. The summary adds the list price, lowest prices and buy-box prices.
- **Found issue 38, fixed:** on a page with no list price, the old parser read the per-kilogram price as the list price. The old app's `page_list_price` history has the same fault. Per-unit prices are now skipped. `AmazonPageParserTest` covers all 12 pages, and the fix's case failed first.
- **The page's "list price" isn't Amazon's list price.** On pages sold by Amazon, the page's "List Price" shows the current one-time price. The offers API's list price is different, and higher. So step 1's discount measures should use the API's list price or the product's own, not the page's.
- **For the new fields:**
  - Subscribe & Save tiers are on the pages (for example "-10% $16.22").
  - No "Limited time deal" text and no coupon block appeared on these 12 pages.
  - The capture command's deal/coupon/S&S hint matched words in Amazon's page template, so it was wrong.

### The deal page, and the rest of step 1's parser work
- **The deal page:** Lesley saved B0853D59CM, a page with a Cyber Monday deal, with `--asin`. It was cleaned, rescanned (nothing left) and added to the fixtures, which are now 13 pages.
  - **Badge:** the deal badge reads "Cyber Monday Deal". The "Ends tomorrow" countdown is drawn by a script, so it isn't in the page.
  - **Was price:** $71.99, against the offers API's list price of $94.99. So the page's and the API's list prices differ even when the page shows a "Was".
- **Found issue 38, wider than first seen:** the page has a one-time purchase row and a Subscribe & Save row. When the one-time row had no "Was" or "List Price", the old parser took the S&S row's "One-Time Price" (the price itself) as the list price on 4 of the 13 pages, and the per-unit price on 1. The list price is now read from the one-time row only.
- **`parse()` adds `status`** (spec 10.1). The old keys are unchanged, so `CheckEvaluator` and the old statuses work as before.
  - `ok`
  - `no_offer`: a product page, no featured offer
  - `unavailable`: "currently unavailable" or "out of stock"
  - `parse_failed`: no price and no product title
  - `blocked`
  - `fetch_failed`, set by `fetch()`
  - **One change in meaning:** "temporarily out of stock" was "No buy box" in the old `source`, and is `unavailable` in `status`. The offers API agrees: it has no buyable offer for that page.
- **New fields,** all nullable: `snsPrice`, `availabilityText`, `dealBadge`, `promoText` and `couponText`. `promoText` is a promotion line such as "Save 5% on any 5 qualifying items", seen on one page.
  - **Coupon:** no saved page had a coupon, so `couponText` reads the coupon containers, which were present and empty. Unverified `[A]`.
- **Capture command:** its hint column now uses these parser fields.
- **A mishap, with no harm done:** a scripted edit of `AmazonScraperProvider.php` went wrong (an empty search string inserted text everywhere). It was restored from the last commit, and the edit was re-done with checks.

### Test status
922 pass (parallel), and Pint is clean. Every page case in `AmazonPageParserTest` failed on the committed parser first.

### Step 2: observations and the history import
- **Tables** (migration `2026_12_09_000001`):
  - `provinces`, seeded with the old app's four
  - `province_cookies`
  - `scan_runs`, with `source` and `tier` added
  - `scan_queue`
  - `price_observations`
  - the two alert tables

  **On `price_observations`:**
  - It has the spec 7.4 columns, plus `source`, `evaluation` (the old status, so the ported pages read the same), and the old evaluation's columns (discount and over-cost percentages).
  - `product_id` has no foreign key, because products are copied separately and an observation can arrive first.
  - The migrations are named 2026-12-09 so they sort after the wrongly dated ones.
- **`App\Legacy\PriceMonitorImporter`**, run by `legacy:import-price-monitor`:
  - **Scan runs:** every run is upserted on its ID.
  - **Price checks:** copied to observations, keeping their IDs. Only checks past the highest copied ID are read, or all of them with `--full`.
  - **Alert tables:** mirrored.
  - **Statuses:** split by the old seller column, so `ok`, `fetch_failed`, `unavailable`, `blocked`, or `no_offer`. Old "No buy box" rows include some that were really out of stock, and the old data can't tell them apart.
  - **Safety:** it never touches this app's own runs, and it refuses once the `pricing` group has moved.
- **`compare:price-monitor`:** it turns each copied observation back into its old row and hashes both sides a chunk at a time. It also compares scan runs and the alert tables. The page figures come in step 3.
- **`pricing:prune`:** it deletes observations past `pricing.observation_retention_days` (1,095 `[A]`) and the queue rows of scans more than 14 days old, in batches. `config/pricing.php` is new.
- **Tasks registered:** `legacy:import-price-monitor` hourly at :45, which is between the old app's scans, and `pricing:prune` daily at 03:25.
- **New cutover group `pricing`:**
  - tools `pricing-intelligence`
  - tasks `price-monitor:` and `pricing:`
  - `legacy:sync` now runs its import and comparison

  It moves at the end of Phase 3.
- **Tests:** `ImportPriceMonitorTest` (7):
  - the status mapping
  - the incremental and `--full` runs
  - this app's own rows left alone
  - a dry run
  - the refusal after the move
  - the prune
  - the task registration

### Verified on the local restored copy (counts only)
- **Import:** 102 runs and 52,360 checks in 11 s, with 79 MB peak under a 256M limit. `compare:price-monitor` matched all four sections.
- **Hourly re-run:** 0.3 s, nothing new read. The "highest copied ID" query uses the `(source, id)` index (`EXPLAIN`: "Select tables optimized away").
- **Statuses:** 33,417 ok, 8,686 unavailable, 5,367 no offer, 4,671 fetch failed and 219 blocked.

### Test status
929 pass (parallel), and Pint is clean.

### Verified live (Lesley's output, 2026-11-29)
On the server, the first `legacy:import-price-monitor` copied 106 scan runs, 54,472 price checks, 3 alert recipients and 1 settings row. `compare:price-monitor` matched all four sections.

### Step 3: the ported pages
- **The tool:** Pricing Intelligence at `/tools/pricing-intelligence`, permission `tool.pricing-intelligence` (migration `2026_12_09_000003`).
  - `/tools/price-monitor/*` redirects with its query. `/products` goes to the dashboard, which links to the old app's products page (`pricing.old_products_url`).
  - `PlatformImporter::RENAMED_TOOLS` moves the old grants, order and active flag.
- **Ported:**
  - **Code:** `Categorizer` and `AlertMatcher`, unchanged apart from reading `price_observations` (a cell's status is the observation's `evaluation`).
  - **Pages:** the dashboard, trends and alert settings controllers.
  - **Email:** the near-cost alert command and its notification with the `price-alert` mail theme.
  - **Scan:** `price-monitor:scan`. It writes observations with the parser's status and new fields, and ignores runs copied from the old app (a new test).
  - **Models:** `PriceObservation` replaces `PriceCheck`. `ScanRun` gains `source` and `tier`, and the rest are copied.
- **Pages rebuilt on the design system:**
  - tally tiles that filter
  - Flagged/All
  - CSV export and copy ASINs
  - date navigation
  - trend charts through `themedChart`, coloured by tone; `gap` was added to `chartTheme`
  - a drilldown
  - a table view
  - alert settings forms with a confirm dialog

  Each page has its tutorial. The old colours map to the existing tones (bad, warn, near, gap, info, good).
- **The scan and the near-cost alert are registered off,** and `PlatformImporter::DISABLED_UNTIL_CUTOVER` keeps them off until the `pricing` group moves.
  - **Why the scan:** only one app may scan Amazon.ca.
  - **Why the alert:** the old app still sends it, and the import would otherwise have switched it on here.
  - **Plan change:** the plan said the alert would go to Lesley only in shadow; it's off instead, and "Send test" shows its content. Recorded in the plan.
- **`compare:price-monitor`** gained "dashboard figures, every run": each run's category counts, worked out from the old app's `price_checks` and `products` and from this app's observations and products.
- **Tests:** 46 old tests carried over:
  - `PriceMonitorTest` 8: its 5 products-page tests wait for Phase 1
  - `CategorizerTest` 13, unchanged
  - `PriceMonitorAlertSettingsTest` 15
  - `PriceMonitorNearCostAlertCommandTest` 11
  - `PriceMonitorScanCommandTest` 5

  **What changed in them:**
  - the route and tool names
  - `PriceCheck::create` became the `Tests\Support\PriceChecks` helper, which maps an old row the way the import does
  - the real seeded recipients became made-up ones

  New tests:
  - the redirects
  - the dashboard's "scanned by the old app" and the products link
  - two scan tests
  - the platform import keeping both tasks off and moving the grants
  - the figures catching a change of category

  The plan counted 41 tests for this step; with the near-cost alert's 11 moved here from step 7, and the 5 products tests left out, it's 46.
- **A local mishap:** I ran `migrate:fresh --env=testing` with no `.env.testing`, so it reset the local development database (`coachwood_tools` in the Docker container). That database is disposable, and the restored old copy (`tools_db`) was untouched. It was rebuilt with `legacy:sync` from the restored copy: every import ran and every comparison matched.

### Verified on the local restored copy (counts only)
- **`compare:price-monitor`:** all five sections matched, including "dashboard figures, every run" for 102 runs, in 5.3 s at 70 MB under a 256M limit.
- **Pages, rendered as an admin from the real data:**
  - **Dashboard:** 132 products, 82 flagged. The flagged CSV has the same 82 rows plus its header.
  - **Trends:** "all time" draws 9 charts.
  - **Alert settings:** renders.
- **In headless Chrome with real clicks** (no console errors):
  - Flagged/All shows 82 or 132 rows. The Below cost tile shows the 38 its count says.
  - A click on a trend point opens its drilldown, and the table view lists 102 runs.
  - The old URL redirects.
- **Fixed after the screenshots:**
  - Long product titles pushed the price columns out of view. Titles now wrap to two lines.
  - The trend charts' solid fills were heavy. They are lines now.

### Test status
987 pass (parallel), Pint is clean, and the assets build.

### Verified live (Lesley's output, 2026-11-29, after step 3 deployed)
- **`legacy:import-platform`:** it moved 10 grants from `tool.price-monitor` to `tool.pricing-intelligence` (10 new, 10 removed), and updated the tool's order and active flag. It copied 36 scheduled tasks and changed none.
- **`compare:price-monitor`:** all five sections matched, including the dashboard figures for 106 runs.
- **Admin > Scheduler:** `price-monitor:scan` and `price-monitor:near-cost-alert` are off in this app. Both stay on in the old app.

## 2026-11-28: `legacy:sync` rehearsed on the server, Phase 0 signed off, every group moved

A note on dates: the entries below dated 2026-12-01 to 2026-12-08 were written on 2026-11-27 and 2026-11-28 (see the git history). They were dated wrongly, and so were the migration file names of the same steps. The migration names are left alone, since the server has already run them.

### What happened (verified live, from Lesley's output)
- **The memory fix works:** the full `legacy:sync` ran to the end on the server, at its 256 MB limit, with each step in its own process.
- **Run time:** 786.6 s in total. The ASP import (505.6 s) and comparison (177.9 s) are 87% of it. Every other step took under 32 s.
- **All 21 steps ran.** Every import completed. Every comparison matched except ASP's, below.

### The ASP difference (explained)
- **What differs:** 4 sales lines and 4 line discounts, all from one order. The old app has the order's lines; this app has none of them. The daily rollups matched.
- **Why:** the old app saved those lines at 17:35:06 UTC, after the ASP import had already read the sales lines. The import took 505.6 s and finished just before the comparison started at 17:35 (its cutoff is 3 days before that). So the old app, which still runs the ASP tasks, wrote the order between the import and the comparison. The comparison's own note says this: a save after the import started is the two apps both running.
- **Assumed:** it was an order the old app had held as pending and then processed. The import copied 4 pending orders new this run.
- **Why it won't happen at the move:** `cutover:move asp-tracker` asks for the old app's ASP tasks to be switched off first, so nothing writes between its import and its comparison.

### Phase 0 gate (plan section 7): signed off
1. Every carried-over test passes on SQLite and MariaDB: yes (870).
2. Every comparison matches after an import, on the server: yes, apart from the ASP order explained above.
3. Every write path sends nothing while writes are off: shown by tests. The three server preview runs were not done separately. Lesley chose to move every group now, so each write path is checked for real by its after-move step instead.
4. Probe results recorded and reviewed: done in step 2.
5. `legacy:sync` rehearsed on the server, with its run time: done, 786.6 s.
6. Lesley signs off: **yes, 2026-11-28.** Lesley has compared the data, accepts the one ASP order, and calls the switch now. Every group moves, all writes come from this app, and bugs are fixed as they are found.

### The move (verified live, from Lesley)
- **All eight groups have moved** to this app, with their tools and tasks switched off in the old app. Every write now comes from this app.
- **ASP:** the move's final comparison found differences twice, so the group did not move on the first try. Lesley moved it after that. The differences were not looked at further: Lesley accepted them. The nightly `asp:catch-up` refetches orders updated in the last 48 hours.
- **Webhooks:** the new app registers its Shopify subscriptions with `stockout:register-webhook` and `asp:register-webhooks CP|BS`. Shopify writes are refused until a group has moved.
- **The after-move text was wrong:** it said to remove the old app's subscriptions "in Shopify", but subscriptions made through the API don't show in the Shopify admin. They still deliver to the old app. They have to be deleted through the API before `tools.biosteel.com` points here, because both apps use the same paths and every event would then arrive twice (build spec 14.2: one URL per store).

### Lost Sales webhook rejected (verified live, from Lesley's output)
- **What happened:** every `inventory_levels/update` delivery to this app got a 401. ASP's deliveries got 200, and the old app's inventory deliveries got 200.
- **Cause:** the server `.env` had `STOCKOUT_SHOPIFY_ACCESS_TOKEN` filled in. The old app's is blank. With a token set, the client uses it instead of logging in as the Lost Sales app, so the subscription belonged to the app that token came from, and Shopify signed with that app's secret. `STOCKOUT_SHOPIFY_CLIENT_SECRET` is the same in both apps.
- **Fix (Lesley, on the server):** deleted that subscription with the same token, blanked the token, then registered again. The new subscription (created 2026-11-29 00:14 UTC) belongs to the Stockout app, beside the old app's (2026-09-28). Deliveries started passing (200). The 401s straight after it are assumed to be Shopify retrying the deliveries that failed earlier, to be confirmed.

- **Delivery counts (Lesley):** from 00:15 UTC, 100 deliveries accepted and 88 rejected, and 25 webhook events saved in the hour before. The rejections are assumed to be retries; to be checked hourly.
- **Found issue 36:** `stockout:register-webhook` now prints the Shopify app it is acting as, and warns when `STOCKOUT_SHOPIFY_ACCESS_TOKEN` is set. Two new tests in `LostSalesFixesTest`. 872 pass on SQLite. Not re-run on MariaDB, since it touches no queries. Pint is clean.

### Old app's subscriptions deleted (verified live, from Lesley's output, 2026-11-29)
- **How:** through tinker on the server, using this app's clients, since the same Shopify apps own both apps' subscriptions. Every delete returned its ID with no errors.
- **Lost Sales:** the `tools.biosteel.com` `INVENTORY_LEVELS_UPDATE` subscription (from 2026-09-28) was deleted. Only this app's subscription is left.
- **ASP:** the four `tools.biosteel.com` subscriptions on each of CP and BS were deleted (`ORDERS_CREATE`, `ORDERS_UPDATED`, `ORDERS_CANCELLED`, `REFUNDS_CREATE`). The four `tools.coachwoodgroup.com` subscriptions on each store are untouched.
- **The ASP tokens' apps:** the CP token acts as the app "Canadian Protein: Eesel - Ai", and the BS token as "BioSteel: TeamSponsorship". The ASP subscriptions belong to those apps. Uninstalling either app, or rotating its secret, stops ASP's webhooks for that store.
- **Consequence:** the old app no longer gets these events. That's fine, since those tools are off there. A `cutover:undo` of either group would need the old app's subscriptions registered again from the old app.
- `tools.biosteel.com` can now point here without events arriving twice.
- **ASP deliveries since:** 1,104, all accepted (200).

### After-move checks: done (from Lesley)
- **Lost Sales 401s stopped:** the last one was in the 08:00 hour of the log, and only 200s since. All 55 came from `Shopify-Captain-Hook`, so these were Shopify's retries of the earlier failures dying out, as assumed. The log had rotated, so it held nothing before 06:00.
- **The rest:** one real sponsorship, one real edit in each listings editor, and `listings:audit-run` set back to `0 8 * * *` in Admin > Scheduler.

### Answered (Lesley, 2026-11-29)
- **The wrongly dated entries:** left as they are.
- **No `shopify:webhooks` command.** The tinker commands for listing and deleting subscriptions are in the README instead (Moving tools from the old app > Shopify webhook subscriptions).

### Next step
The after-move checks are done. Lesley chose Phase 2 (2026-11-29). The draft plan is `docs/phase-2-plan.md`, waiting for the answers to its section 9 before step 1.
- **The plan's main finding:** five tools still in the old app read `price_checks`. Moving the scanner at Phase 2's gate, as spec 14.2 says, would freeze their prices until Phase 3. The plan recommends leaving the old app scanning until then, and running Pricing Intelligence on an hourly copy.
- **Facts the plan relies on:**
  - The old `deal_funding_asks` table is empty.
  - `price_checks` holds 52,360 rows from 2026-08-16, in 102 complete runs, over 132 active products.
  - The seller column separates the old `nooffer` rows into failed fetches, unavailable and no buy box.

  All three were read from the local restored copy. Counts only. Phase 2 (Pricing Intelligence) is recommended over Phase 1 (Data foundation), and it starts with a written plan for Lesley to approve.

## 2026-12-08: `legacy:sync` on the server ran out of memory

### What happened (verified live, from Lesley's output)
- **On the server:** `cutover:status` listed all eight groups in the old app. `legacy:sync --dry-run` completed (363.4 s).
- **The real `legacy:sync` failed:** it imported and matched App Stats, Walmart, US Product Reviews and Lost Sales, then stopped in `compare:cdq-report` with "Allowed memory size of 268435456 bytes exhausted" in `RowHasher`. Nothing after it ran: the ASP, Team Sponsorship and listings imports and comparisons.
- **The imports themselves are unaffected:** each runs in its own transaction, and the CDQ import had completed.

### Cause (found issue 35)
- Every step ran in the one `legacy:sync` process, and memory built up across the steps.
- `CdqComparison` loaded each table whole on both sides, then encoded it all at once. Found issue 34 (step 11) made this worse: text is no longer cut to 19 characters.
- Reproduced locally: the same groups in one process, at the server's 256 MB, fail at the same place. On its own, the CDQ comparison passed at 256 MB.
- The local PHP CLI has no memory limit, which is how this got through. Long commands are now tested at 256 MB.

### What changed
- **Separate processes:** `legacy:sync` and `cutover:move` run each import and comparison as its own PHP process (`App\Console\Concerns\RunsStepsInOwnProcess`, Laravel's `Process`), streaming its output, with the environment passed through.
- **Chunked hashing:** `RowHasher::hashTable()` hashes a table a chunk at a time. `CdqComparison` and `ListingsComparison` use it.
- **Tests:** `CutoverTest` now fakes the processes and checks the steps run, and in order.

### Test status
870 pass on SQLite and on MariaDB 10.11, and on a clean-copy CI replay. Pint is clean.

### Verified
A full `legacy:sync` from the local copy into a fresh scratch MariaDB, with every process (children included) capped at 256 MB: every import and comparison matched, in 770.5 s.

### Next step
Lesley deploys and runs `legacy:sync` on the server again (no dry run needed), for the gate's run time. Then the gate sign-off.

## 2026-12-07: per-group cutover, and step 14 (cutover rehearsal)

### What changed
- **Decision (Lesley):** tools move from the old app one group at a time (build spec 14.3), and the old app stays live for the tools not rebuilt yet. The old plan's one-evening cutover would have taken twelve tools (rebuilt in Phases 2 to 4) and Combined Shipping Refund offline. Plan section 6 is rewritten; `decisions.md` records it.
- **Cutover groups:** `config/cutover.php` defines eight groups, each with its tools, imports, comparisons, task prefixes and after-move steps. `App\Cutover\Cutover` reads them and the new `tool_cutovers` table, which records which groups have moved. A database that can't be read counts as nothing moved.
- **Writes per group:** `ExternalWrites::allowed($group)` is true once that group has moved, or everywhere with `TOOLS_EXTERNAL_WRITES`. Every write names its group:
  - Team Sponsorship's draft order and Klaviyo event (`KlaviyoClient` takes the caller's group)
  - the listing PATCH (listings)
  - ASP's bulk operation and webhook registration
  - Lost Sales' webhook registration
- **Imports stop for moved groups:**
  - the nine per-tool `legacy:import-*` commands refuse (`StopsAfterCutover`), since they would overwrite this app's data
  - `legacy:import-platform` leaves a moved group's tool and task settings alone, because the old app switches them off at the move
  - `legacy:import-products` stops copying `sc_products` once the listings group has moved
- **Commands:**
  - `cutover:status`
  - `cutover:move <group>`: asks first; runs the group's imports one last time and its comparisons; records the move only if they all match; then lists its tasks here and its next steps
  - `cutover:undo <group>`
  - `legacy:sync`: shared imports, then each group still in the old app (imports, then comparisons), skipping moved groups, with each step's time; `--dry-run` and `--group`
- **README:** "Moving tools from the old app", and the external writes paragraph.

### Test status
- 870 pass on SQLite and on MariaDB 10.11 (a scratch container, since removed), and on a clean-copy CI replay. Pint is clean.
- **New:** `CutoverTest` (10) and one in `ImportPlatformTest`. No old test changed.
- With no database at all, `cutover:status` lists every group as still in the old app (fails closed).

### Verified
- **Full sync rehearsal (verified on the local copy of the old database, into a fresh scratch MariaDB):** `legacy:sync` ran every import and every comparison, and all matched, in 801.5 s (13.4 min). The main costs:

  | Step | Seconds |
  | --- | --- |
  | ASP import | 570.5 |
  | ASP comparison | 129.9 |
  | CDQ import | 34.5 |
  | Lost Sales import | 24.4 |
  | US Product Reviews import | 11.8 |
  | App Stats import | 10.7 |
  | Listings import | 9.2 |

  Everything else took under 3 s each. The server will differ; its time is the one the gate records.
- **Move and undo (verified on the same scratch copy):**
  - `cutover:move team-sponsorship --force` ran the final import and comparison (matched), recorded the move, and listed `team-sponsorship:refresh-activity` (enabled) and the next step. It took 1.1 s.
  - Afterwards `legacy:import-team-sponsorship` refused, and `legacy:sync --group=team-sponsorship` skipped the group.
  - `cutover:undo` put it back.

### Phase 0 gate (plan section 7)
1. Every carried-over test passes on SQLite and MariaDB: yes, as of this entry.
2. Every comparison matches after an import: yes, all of them in one `legacy:sync` on the local copy (above). It still needs a run on the server.
3. Every write path sends nothing while writes are off: shown by tests. The server preview runs are still to do: Team Sponsorship's Create Order, a listing Validate, an Image Manager upload.
4. Probe results recorded and reviewed: done in step 2.
5. `legacy:sync` rehearsed on the server, with its run time: to do (the local time is above).
6. Lesley signs off.

### Next step
On the server, after this deploys:
- `cutover:status`
- `legacy:sync --dry-run`, then `legacy:sync`, keeping the summary table for the gate
- the three preview checks

Then Lesley decides which group moves first. Team Sponsorship or App Stats are the smallest; the listings group writes to Amazon.

## 2026-12-07: Combined Shipping Refund dropped from Phase 0

### What changed
- **Decision (Lesley):** Combined Shipping Refund is not ported. It was out of place in this app, and moves to the customer service app instead. Recorded in `decisions.md`.
- **Plan:** step 13 is dropped and section 5.10 is marked "not ported"; section 6 notes the cutover dependency (below).
- **Found issues 2 and 3** move with the tool.
- **README and config comments:** they no longer say Combined Shipping comes later.
- **No code removed.** The shared pieces this app already has are used by ported tools: `App\Services\CombinedShipping\ShopifyGraphQlClient` and the brand settings in `config/combined_shipping.php` (ASP Tracker), and `KlaviyoClient` (Team Sponsorship). Two unused Klaviyo event names stay in `config/klaviyo.php`, commented.

### Test status
No code changed: 859 pass.

### Open questions
- **Cutover:** the plan's cutover puts the whole old app into maintenance mode and points `tools.biosteel.com` at this app. While Combined Shipping Refund runs only in the old app, either the customer service app takes it over first, or the old app stays up for that one tool on another hostname.

### Next step
Step 14, the cutover rehearsal: final sync, comparisons, gate.

## 2026-12-07: step 12, VC Image Manager

### What changed
Step 12 of the plan, section 5.9. Uncommitted in the working copy; Lesley commits.

- **Ported unchanged:** `ImageManagerController`, `ImageAuditService`, the `ImageAudit` model, and `Product`'s image audit relations.
- **Table:** `image_audits` in the old app's final shape.
- **Registration:** the tool under "Amazon · Listings", with the old name and description; icon `layers`. No scheduled task (the old app has none).
- **Page rebuilt on the new design:** the products table (now with search and column sort, as on the Listings Editors), the two summaries, the 9-slot grid with live and ours side by side, a Tutorial tour, and `resources/js/tools/image-manager.js`. It uses step 11's inline flash notices, and the grid opens under its row like the listing editor.
- **Added in the port:**
  - Remove asks for confirmation in a dialog first; without JavaScript it posts as before.
  - Upload and Remove buttons are disabled once sent, so a double click can't send twice.
- **Write guard (plan section 2, rule 3):** `SpApiClient::patchListing` already refuses a real PATCH (step 11). While writes are off, Upload, Replace and Remove run Amazon's preview and then stop. Nothing is submitted or logged, the uploaded file is deleted, and the page names what Amazon accepted.
- **Fixes (`ImageManagerFixesTest`; 6 of its 9 tests fail on the old code, the other 3 cover a kept file, an accepted upload and registration):**
  - found issue 22: an uploaded file Amazon won't use is deleted again. That covers the listing not loading, the preview failing or being rejected, writes being off, and a submission that isn't accepted. It is kept if the submission call itself fails, since Amazon may have taken it.
  - 21, Image Manager part: the no-JavaScript audit pauses between products (`ImageAuditService::auditAll`, through `Sleep`, so the test needn't wait). The `SpApiClient` part stays open: `amazon:probe` and the history grab rely on seeing a 429 themselves.
- **Import:** `legacy:import-image-manager` mirrors `image_audits` with IDs. `compare:image-manager` hashes it and the page's figures. It also counts the image files the old app's accepted submissions point at and how many are on this app's disk.
- **Tokens:** `--image-backdrop` (white in every theme) in `tokens.css`, since only that file may hold colours.

### Test status
- 859 pass on SQLite and on MariaDB 10.11 (a scratch container, since removed), and on a clean-copy CI replay. Pint is clean and `npm run build` is OK.
- **Carried over:** all 24 old tests (`ImageManagerTest` 14, `ImageAuditServiceTest` 10). `ImageManagerTest` turns writes on in setup, with a comment, as in steps 9 to 11.
- **New:** 11 tests in `ImageManagerFixesTest` (9) and `ImportImageManagerTest` (2).

### Verified
- **Real data (verified on the local copy of the old database):**
  - The import copied 104 audits; a second run changed nothing, and `compare:image-manager` matched all 3 sections. `compare:listings` still matches.
  - The old database has no image submissions in `listing_edits` at all. No image was ever uploaded through the old tool, so no live Amazon URL depends on a file in the old app's storage.
- **Page (verified in headless Chrome with real input):** run on the imported data, with step 11's stand-in SP-API, which now also serves a made-up image.
  - **Table:** search narrows the table and says so, and "Not Ours" sorts.
  - **Grid:** the arrow opens the 9 slots under the row and updates the URL; the live images load, and the occupied slots have Remove.
  - **Remove:** the confirmation dialog names the slot, and Cancel sends nothing.
  - **Upload:** a made-up file uploaded to Main is validated, and the notice says nothing was sent. 0 real PATCHes reached the stand-in, and no file was left in `storage/app/public`.
  - **Tour and audit:** the tour starts, and Audit Images shows progress.
  - **Layout:** no sideways scroll at 390 or 1440 px, and no script errors.
- **Assumed:**
  - The real PATCH works unchanged once writes are on.
  - Amazon can fetch the image from this app's public URL. That needs `APP_URL` and `storage:link` on the server (a deploy action already).
  - The old app's storage path for the cutover copy is `/var/www/vhosts/tools.biosteel.com/httpdocs/storage/app/public`. Check it before running the rsync in the README.

### Open questions
None. Found issue 21's `SpApiClient` part is still open, as noted.

### Next step
Lesley deploys and tests the page, then runs `legacy:import-image-manager` and `compare:image-manager` on the server. Then step 13, Combined Shipping Refund (since dropped; see the entry above).

## 2026-12-06: step 11, VC and SC Listings Editors

### What changed
Step 11 of the plan, section 5.8. Uncommitted in the working copy; Lesley commits.

- **Ported unchanged:**
  - `VendorListingController` and `SellerListingController` (`App\Http\Controllers\Tools\Listings`)
  - `AttributeEngine`, `ListingAuditService`, `NutritionFormBuilder`
  - the eight listing models
  - `listings:audit-run` and `listings:repair-double-encoded-audited-attributes`

  `SpApiClient` and `ListingChannel` came across in step 2. `Product` and `ScProduct` gained their listing relations.
- **Tables:** the eight `*listing_*` tables in the old app's final shape, in one migration.
- **Registration:** both tools under "Amazon · Listings", with the old app's names and descriptions; icons `edit` and `globe`.
- **Schedule:** the daily audit runs at 08:30 UTC until cutover (below).
- **Pages rebuilt on the new design:** one shared view for both channels (`tools/listings/_page`), the editor partial, the row partial, and `resources/js/tools/listings.js`. The script does search, filter buttons, column sort (a row and its open editor move together), opening the editor under a row, Audit Listings in batches, Export All (VC) and Sync Products (SC). Each page has a Tutorial tour.
- **Long messages stay on screen:** the old page kept Amazon's validation messages up, but this app's toasts vanish after 4 s. `<x-layouts.app :flash-inline="true">` now skips the toasts and the page shows them with `<x-flash-notices />`.
- **Write guard (plan section 2, rule 3):**
  - `SpApiClient::patchListing` refuses a real PATCH (`ExternalWritesDisabled`); the preview still goes.
  - While writes are off, Submit runs Amazon's `VALIDATION_PREVIEW` and then stops: nothing is submitted or logged, and the page names what Amazon accepted.
  - The page says submissions are off, and the button reads "Validate only".
- **Fixes (`ListingsEditorFixesTest`; 6 of its 9 tests fail on the old code, the other 3 cover the write switch and registration):**
  - found issue 9: changing the audit columns needs the admin role
  - 15: Sync marks SKUs missing from a complete report as `Removed`. A report without `seller-sku` now fails instead of reading the first column as SKUs, which together with the new step would have marked every real SKU removed.
  - 16: kept, as Lesley decided. Rejections stay in the history; the page text now says every submission is logged.
- **This app's own bugs, fixed:**
  - 34: `RowHasher` cut every text value to 19 characters, so the `compare:*` commands were blind after that. Now only date-times are cut. Every earlier compare was re-run on real data and still matches (below). Test: `RowHasherTest`.
  - `.table-wrap` wasn't positioned, so `.sr-only` labels in table cells escaped its scroll box and widened the whole page. It is now `position: relative`.
- **Import:** `legacy:import-listings` (`ListingsImporter`) mirrors the six tables with IDs through `TableMirror`, and the two attribute catalogs on `attribute_key`. `compare:listings` hashes all eight tables a chunk at a time and each page's figures from the latest audits.
- **Products import:** the SC Sync Products writes `sc_products` here too. So `legacy:import-products` now clears rows holding a SKU the old app has under another ID before the mirror. Step 10's clash clearing moved into `MirrorImports::run` (`$uniqueKeys`), and `TeamSponsorshipImporter` uses it unchanged.

### Decisions (Lesley, 2026-12-06; in `decisions.md`)
- Found issue 16: keep logging rejected submissions.
- Found issue 15: mark SKUs gone from the report `Removed`.
- This app's `listings:audit-run` runs at 08:30 UTC until cutover. Both apps share one SP-API rate limit, and the old app doesn't retry on 429. `PlatformImporter::SHIFTED_UNTIL_CUTOVER` keeps 08:30 through the platform import (`ImportPlatformTest`).

### Test status
- 824 pass on SQLite and on MariaDB 10.11 (a scratch container, since removed), and on a clean-copy CI replay. Pint is clean and `npm run build` is OK.
- **Carried over:** all 101 old tests (Vendor 43, Seller 19, AttributeEngine 16, ListingAuditService 15, NutritionFormBuilder 7, the repair command 1).
  - **Changed on purpose:** `VendorListingTest` and `SellerListingTest` turn writes on in setup, with a comment, as in steps 9 and 10.
  - `test_editor_shows_the_listing_issues_panel_expanded_...` checked Bootstrap's `accordion-collapse collapse show`. It now checks the new design's open `<details>`, with a comment.
- **This app's own tests changed:**
  - `SpApiClientTest::test_patch_listing_omits_preview_mode_for_a_real_submission` turns writes on.
  - `ProbeClientTest`'s listing-submission test turns writes on, to show the probe refuses even then.
- **New:** 17 tests in `ListingsEditorFixesTest` (9), `ImportListingsTest` (4), `RowHasherTest` (3) and `ImportPlatformTest` (1).

### Verified
- **Real data (verified on the local copy of the old database):**
  - The import copied 24,712 rows (14,872 VC and 9,284 SC audits, 164 and 154 edits, 9 column settings, 142 and 87 catalog keys) in about 9 s. A second run changed nothing.
  - `compare:listings` matched all 10 sections.
  - With the stricter `RowHasher`, these compares still match after a fresh import: Team Sponsorship, US Product Reviews, CDQ, Lost Sales, and ASP Tracker (1.4 million sales lines).
- **Pages (verified in headless Chrome with real input):** both pages ran on the imported data, with a stand-in SP-API on 127.0.0.1 that returned made-up listings and reports. The access token was pre-cached, so nothing reached Amazon.
  - **Search and filters:** search narrows the table and says so. Each filter button narrows it and shows as pressed.
  - **Sort:** the Images column sorts both ways.
  - **Editor:** the arrow and the title open the editor under the row and update the URL, and clicking again closes it. The weight unit is a dropdown from the schema, and the browse node's name shows.
  - **Validate:** with writes off, Validate shows the "preview accepted, nothing sent" notice, and the editor reopens. The stand-in got 0 real PATCHes out of 1,433 requests.
  - **Audit and export:** Audit Listings shows progress and swaps rows. Export All downloaded 132 rows by 150 columns, every row full width, with no fetch errors.
  - **Sync:** SC Sync Products polled, reloaded, and listed only the report's 2 active SKUs; the others were marked Removed. A report with no `seller-sku` column (the stand-in's first try) was refused and changed nothing.
  - **Tours and layout:** both tours start. No sideways page scroll at 390, 768 or 1440 px after the two layout fixes above. No script errors.
- **Assumed:** the real PATCH works unchanged once writes are on. That code is ported unchanged, but it can't be exercised before cutover.

### Open questions
- Found issue 21 (no 429 retry in `SpApiClient`) is still open. The 08:30 shift avoids the two daily audits overlapping, but a person running Audit Listings or Export All in both apps at once can still be throttled.

### Next step
Lesley deploys, then runs `legacy:import-platform`, `legacy:import-products`, `legacy:import-listings` and `compare:listings` on the server. Then step 12, the VC Image Manager, which writes `listing_edits` too.

## 2026-12-05: step 10 on the server, and the Shopify API version

### What changed
- Lesley deployed step 10 (commit `4b68e32`) and ran `legacy:import-team-sponsorship` on the server.
- **Found issue 4 decided:** Lesley keeps the Shopify REST API pinned at 2024-01 for the time being. Its status in `found-issues.md` is now `keep for now`, with the check to run whenever it does move. No code changed.

### Test status
No code changed since the step 10 entry: 706 pass.

### Verified
- **Reported by Lesley:** the server import is done. The compare output wasn't shared here.

### Open questions
None for step 10.

### Next step
Step 11, the VC and SC Listings Editors.

## 2026-12-05: step 10, Team Sponsorship and Sponsorship Stats

### What changed
Step 10 of the plan, section 5.7. Uncommitted in the working copy; Lesley commits.

- **Ported unchanged:**
  - `TeamSponsorshipController`
  - `App\Services\Shopify\ShopifyClient`, `App\Services\Klaviyo\KlaviyoClient`
  - `KlaviyoSponsorshipNotifier`, `TeamActivityClient`, the `TeamSponsorshipActivity` model
  - `team-sponsorship:refresh-activity` and `team-sponsorship:backfill-order-items`
  - `config/team_sponsorship.php` and `config/klaviyo.php`
  
  Pint only reformatted the controller. One comment in `TeamActivityClient`, and one in the ported test, named a real coach's email; both now describe it instead. `Order`, `OrderItem` and their tables came across in step 4.
- **Table:** `team_sponsorship_activity` in the old app's final shape (`emails_count`, not `registered_players`).
- **Registration:** both tools under "BioSteel Teams", with the names and descriptions the old admins last set. Icons are `trophy` and `pie`. The nightly refresh is at 01:00 UTC; its description now says "email reach", since the old one still said "registered-player count".
- **`services.shopify` was missing from `config/services.php`.** The old app had it; this one didn't. The ported tests set it themselves, so only the browser check showed it: with `SHOPIFY_STORE` set, the page still said "not configured". Added, with a test that the settings come from the environment.
- **Write guard (plan section 2, rule 3):**
  - `ShopifyClient::createSponsorshipDraftOrder` refuses (`ExternalWritesDisabled`) before any Shopify call.
  - `KlaviyoClient::sendEvent` returns its usual "not sent" result, since it never throws.
  - While writes are off, the page shows a notice. Create Order answers with what the order would have contained (`ShopifyClient::sponsorshipLineItems`, which makes no call) and saves nothing.
- **Fixes, each with a test that fails on the old code (`TeamSponsorshipFixesTest`):**
  - found issue 1: a team that already has an order is refused on the server
  - 32: a Shopify or BioSteel Teams timeout, or a blank Shopify store, shows a message instead of a 500
  - 33: the Stats CSV keeps formula-like team names and emails as text (`App\Support\CsvCell`)
- **Found issue 4 (Shopify API version 2024-01) needs Lesley's answer.** It is kept for now; the proposal is in `found-issues.md`.
- **Pages rebuilt on the new design:** search, stock, team cards, the order dialog, the Stats tiles, three charts on the shared theme, the products table, recent sponsorships with paging and export. Both pages have Tutorial tours and the Stats page shows when activity was last refreshed.
- **Dialogs were pinned to the top-left corner app-wide.** Tailwind's reset zeroes the margin the browser uses to centre an open `<dialog>`; this affected the ASP drill-down too. Fixed in the shared `.modal` style, which now also scrolls when taller than the screen.
- **Import:** `legacy:import-team-sponsorship` mirrors `orders`, `order_items` and `team_sponsorship_activity` with their IDs (`TeamSponsorshipImporter`). Rows here holding a second unique key the old app has under another ID are cleared first. `compare:team-sponsorship` hashes the three tables and the Stats page's figures.

### Test status
- 706 pass on SQLite and on MariaDB 10.11, and on a clean-copy CI replay. Pint is clean.
- **Carried over:** 55 of the 58 old tests.
  - **Not ported:** the 3 in `TeamSponsorshipToolRegistrationTest`. They tested one-off migrations that repaired a tool row created by hand under the wrong slug, which can't arise when tools are registered and imported by slug. `TeamSponsorshipRegistrationTest` replaces them.
  - **Changed on purpose:** `TeamSponsorshipTest`, `ShopifyClientTest` and `KlaviyoSponsorshipNotifierTest` turn writes on in setup, with a comment, as in step 9.
  - **Also changed:** `test_index_shows_hockey_puck_stock_in_the_inventory_snapshot`. Setup's catch-all fake answers before the test's own, so its stock of 25 was never served. The old page passed only because "25" appeared elsewhere in its HTML. It now checks that the puck variant is fetched.
- **New:** 14 tests in `TeamSponsorshipFixesTest`, `TeamSponsorshipRegistrationTest` and `ImportTeamSponsorshipTest`.
- **One of this app's own tests changed:** `ToolRegistryTest` assumed the registered tools' order stayed below 7.

### Verified
- **Real data (verified on the local copy of the old database):** the import copied 866 orders, 2,745 items and 866 activity rows in about 1 s. A second run changed nothing, and `compare:team-sponsorship` matched all four sections.
- **Pages (verified in headless Chrome with real input):** both pages ran on the imported data, with a stand-in BioSteel Teams API that returned made-up teams.
  - **Search:** typing an email and clicking Get Teams shows the teams, with sport, events, the possible-fraud flag and the Sent state.
  - **Order dialog:** it opens with the bottle count and the hockey note. Submitting with writes off lists 18 bottles, 18 sample packs, 3 towels and 18 pucks.
  - **Errors:** a bad email shows the field error, and an unreachable Shopify shows the stock message.
  - **Tours and charts:** both Tutorial tours start, every step has its element, and the three charts show tooltips on hover.
  - **Layout:** no sideways scroll at 390 px, and no script errors.
- **Assumed:** the live draft order and invoice keep working unchanged. That code is ported unchanged, but it can't be exercised until writes are on.

### Open questions
- Found issue 4: when to move off Shopify API version 2024-01 (proposal: at cutover). Decided in the next entry: keep it for now.

### Next step
Lesley deploys and runs the import and compare on the server. Then step 11, the VC and SC Listings Editors.

## 2026-12-04: ASP comparison on the server, and a per-order breakdown

### What changed
- **Server run (verified live):** the platform import and `legacy:import-asp-tracker` ran cleanly, with 1,443,107 lines, 929,180 discounts and 9 queued orders. `compare:asp-tracker` matched both rebuilt rollup tables, through the day before the cutoff. The line and discount sections differed: the old app had 17 more lines and 34 more discounts for orders placed before the cutoff. Because the rollups match, the differing orders are all from the last day before the cutoff, which the rollup check leaves out. The old app was saving orders throughout: its queue grew from 6 to 9 between the dry run and the import. That fits orders it saved after the import read them, but this is **assumed**, not shown.
- **`compare:asp-tracker` now breaks a difference down by order.** While hashing, it also sums rows into 4,093 groups by order ID. It then re-reads only the groups that differ (at most 64), finds the orders whose lines or discounts differ, and sorts them by their newest line save time (`updated_at`, which the import copies). It prints counts and save times only. The groups use a prime because Shopify order IDs are all multiples of 2,048 (**verified** on the local copy): with 4,096 groups every order landed in 2 of them, and one difference took 880 s and 405 MB.
- `MultisetHash` gained `rowHash`, `combine` and `addHash`; `add` is unchanged.

### Test status
- 637 tests pass on SQLite, including a new `ImportAspTrackerTest` case that covers three of the five kinds of difference and a re-import that clears them. Pint is clean.
- **Verified on the full local copy,** in a scratch MariaDB that has since been removed:
  - With no differences, the compare still matches, in 137 s (114 s before).
  - With made-up differences inside a rolled-back transaction, it found both orders and sorted them correctly, in 149 s and 83 MB.

### Open questions
- What the 17 lines are. Lesley re-runs the import and compare once this deploys. The breakdown will show whether they were saved in the old app after the copy (expected) or something else.

### Next step
Step 10, Team Sponsorship and Team Sponsorship Stats, once the ASP compare is explained.

## 2026-12-04: step 9, ASP Tracker (Canadian Protein and BioSteel)

### What changed
Step 9 of the plan, section 5.6. Uncommitted in the working copy; Lesley commits.

- **Ported unchanged:** the ten `App\Services\AspTracker` classes, `AspIngestLog`, the five `asp:*` commands, `AspTrackerController`, the webhook controller, `config/asp_tracker.php`, and the shared `CombinedShipping\ShopifyGraphQlClient`. `config/combined_shipping.php` has only the shared brands and API version; the rest comes with Combined Shipping. `tests/Support/AspOrderFixtures.php` was copied too.
- **Tables:** one migration creates the six tables in the old app's final shape: BioSteel added, `kept_order_discount`, `is_draft` renamed to `is_excluded`, and the incident index on `asp_ingest_log`.
- **Registration:** one tool per store, at the old URLs and permissions. Canadian Protein is in a new "Canadian Protein Shopify" sidebar group; BioSteel sits beside Lost Sales in "BioSteel Shopify". Icon `tag`. Four tasks per store at the old schedules and timezones; `asp:backfill` is registered disabled.
- **Routes:** both stores' pages, drill-down and CSV, and both webhook receivers (`/webhooks/shopify/asp/cp` and `/bs`). Nothing points at the receivers before cutover.
- **Guards (plan section 5.6, "not run in the new app until cutover"):**
  - The backfill's `bulkOperationRunQuery` goes through `ExternalWrites`, checked before any Shopify call.
  - So does `asp:register-webhooks`' `webhookSubscriptionCreate`, checked after the read-only list.
  - Tests: `AspTrackerSafetyTest`.
- **Bug fixed in this app:** `PlatformImporter::DISABLED_UNTIL_CUTOVER` compared the whole command, but the old tasks are `asp:backfill CP` and `asp:backfill BS`. The import would have copied the old app's "enabled" onto them. It now matches the command's name. The test (in `ImportPlatformTest`) failed first. It couldn't have happened yet, since no ASP task existed here before this step.
- **Page:** rebuilt on the design.
  - Filters with product search, date presets, six headline figures, the key and the discount mix.
  - Price and units charts on the shared themed chart: product ASP dotted and list ASP dashed, so the lines are told apart without colour. Clicking a point, bar or period row opens the drill-down (now a native dialog).
  - By variant / product and by period tables as link tabs (`?tab=periods`), with CSV.
  - "How this is calculated", data status, and the Tutorial tour.
  - The empty state now says history comes from the import, since the backfill is off until cutover.
  - The script moved to `resources/js/tools/asp-tracker.js`.
  - New CSS: link segmented buttons, `.chart-box-short`, clickable rows (`.row-link`, keyboard too), `.modal-wide`, `.scope-list-flush`.
- **`legacy:import-asp-tracker` (new):**
  - 1,000 orders per batch, each in its own short transaction with a pause.
  - Lines are upserted per order, and lines this app has for an imported order but the old app doesn't are removed. Discounts are synced as a multiset, so a re-run writes nothing.
  - The queue is upserted and the ingest log mirrored. Both stores' rollups are then rebuilt with the tool's own `DailyRollup`.
  - `--dry-run` writes nothing, because rolling back a transaction this size would be heavy on the shared server.
- **`compare:asp-tracker` (new):** compares lines, discounts and both rollup tables for orders older than 3 days, as order-independent set hashes (`App\Legacy\MultisetHash`).

### Test status
636 tests, 2,130 assertions, passing on SQLite (parallel) and MariaDB 10.11.14 (a throwaway container). Pint clean. `npm run build` passes. Both new migrations roll back and re-apply on MariaDB. CI's steps were replayed on a clean copy without `.env`.

- **Carried over (33).** Two tests changed on purpose, each with a comment:
  - `AspTrackerIngestTest` turns external writes on in its setup.
  - Its rollup snapshot selected `is_draft`, the column's old name. SQLite read the unknown name as a plain string, so it compared nothing; MariaDB caught it.
- **Moved here:** the `asp_ingest_log` half of a Lost Sales test.
- **New:** `AspTrackerSafetyTest` 3, `ImportAspTrackerTest` 4, and 1 in `ImportPlatformTest`.

### Verified locally
- **Against the restored `tools_db` copy** (into a throwaway MariaDB; the `legacy` settings scoped to each command):
  - `legacy:import-platform`: both backfills disabled, the other six ASP tasks enabled.
  - `legacy:import-asp-tracker`: 1,434,312 lines, 918,438 discounts, 3 queued orders and 54,160 log rows, in 9.5 minutes, at most 118 MB of memory. A second run added and removed nothing.
  - `compare:asp-tracker`: all four sections matched, including the rollups rebuilt here (402,012 daily-sales rows and 385,705 daily-discount rows, the same as the old app's). It took about 2 minutes.
- **In headless Chrome, with made-up data:** the page at desktop and phone widths. The six headline figures wrapped onto two rows at desktop width; fixed with `.stat-row-tight`.
- **The page script, with real input over the DevTools protocol:**
  - Hovering the price chart showed the tooltip ("ASP: …"), and the units chart responded too.
  - Clicking a period row opened the drill-down dialog for that week.
  - Typing in the product search narrowed the list.
- **Not verified:** the drill-down's data inside that dialog in the browser, since the static snapshot isn't signed in. The endpoint itself is covered by the ported test.

### Next step
- Lesley commits and pushes.
- **On the server:** `legacy:import-platform` (registers the ASP task settings), `legacy:import-asp-tracker --dry-run`, then `legacy:import-asp-tracker` (about 10 minutes), then `compare:asp-tracker`. The catch-up and queue tasks start on their own; the backfills stay off.
- Then step 10: Team Sponsorship and Team Sponsorship Stats.

## 2026-12-03: step 8, CDQ Listing Quality Report

### What changed
Committed straight to `main` (decision 2026-12-02). Step 8 of the plan, section 5.5.

- **Ported unchanged:** the nine CDQ models and `VcTrafficCurrent`, the three `App\Services\Cdq` classes, `App\Services\Anthropic\AnthropicClient`, the five `cdq:*` commands (including `cdq:probe`), `CdqReportController`, and the three CDQ seeders (for tests and local use; production data is imported). The `services.anthropic` config block was added. `SpApiClient` already had every call CDQ needs.
- **Tables:** one migration creates the nine `cdq_*` tables in the old app's final shape, plus `vc_traffic_current`. One column is new: `cdq_score.consist_checked_at`.
- **Registration:** the tool under "Amazon · Listings" (icon `check`), its four Sunday tasks at the old times, and a daily `legacy:import-vc-traffic` (00:40 UTC). That makes plan section 5's "imported as is" for `vc_traffic_current` automatic.
- **Found issue 13 fixed (decision 2026-12-03).**
  - **What the old data showed:** the old app's consistency check has never run. There are no CONSIST defects and the Anthropic cache is empty; the old task description says it no-ops "until ANTHROPIC_API_KEY is set". So every scored listing got 10 of 100 points unchecked.
  - **What changes:** scores and grades are unchanged, so the apps still match. `consist_checked_at` records a real check (`cdq:score` clears it whenever it writes the provisional 10). The page shows a notice and "Not checked" in the CONSIST column; the detail page shows "Not checked" with the provisional value.
  - **The task now fails (alert email)** when Anthropic gives no usable answer, where it used to pass silently.
  - Lesley is adding an Anthropic key to this app only.
- **Found issue 14 fixed:** the work-queue CSV goes through `fputcsv`, so an ASIN, SKU or title with a comma or quote can't break a row.
- **`legacy:import-cdq-report` (new):**
  - Mirrors the eight tables with IDs. Snapshots go 100 rows per batch and schemas 5, to stay under the server's packet limit.
  - Then clears `consist_checked_at`: every score left is the old app's, which was never checked.
  - Adds old cache entries without ever deleting this app's, so the Sunday Anthropic answers survive imports and aren't paid for twice.
- **`compare:cdq-report` (new):** hashes the eight tables in ID order, large documents by md5.
- **Page:** rebuilt on the design. Grade counts on one row, the score histogram on the shared themed chart, week-over-week movement, top defects, and a sortable, filterable table with Copy ASINs. Grades are labelled badges and the work-queue CSV link is kept. The detail page shows the dimension scores and a defects table with severity badges. The old pages had no Tutorial tour, so none was added.
- **New CSS:** `.truncate-cell-sm`, and `.stat-row-tight` for five or six short numbers on one line.

### Test status
595 tests, 1,908 assertions, passing on SQLite (parallel) and MariaDB 10.11.14 (a throwaway container). Pint clean. `npm run build` passes. Both new migrations roll back and re-apply on MariaDB. CI's steps were replayed on a clean copy without `.env`.

- **Carried over (61):** 55 CDQ and 6 `AnthropicClientTest`. Two fixtures were changed on purpose, each with a comment: `CdqReportServiceTest` and `CdqScoringServiceTest` used made-up ASINs of 11 to 13 characters, longer than the 10-character `asin` column. Only SQLite let them through; the MariaDB run caught them.
- **New:** `CdqFixesTest` 6, `ImportCdqReportTest` 6.

### Verified locally
- **Against the restored `tools_db` copy** (into a throwaway MariaDB; the `legacy` settings were scoped to each import command, never exported):
  - `legacy:import-vc-traffic`: 3,510 rows.
  - `legacy:import-cdq-report`: 9 schemas, 1,510 snapshots, 1 config version with 22 checks, 85,275 defects, 1,509 scores, 34 search-critical attributes and 5 title bands, in about 34 seconds. A second run added and removed nothing.
  - `compare:cdq-report` matched in all eight sections. All 1,509 imported scores show as not checked.
- **In headless Chrome, with made-up data:** the summary and detail pages. The first screenshots caught the CONSIST column running off the table and the grade tiles wrapping onto two rows. Both were fixed and checked again.
- **Verified live:** Lesley ran the imports on the server: 3,510 traffic rows and the same CDQ counts as locally. `compare:cdq-report` matched in all eight sections, with the same hashes as the local run.
- **Not verified:** a live run of the CDQ tasks or of Anthropic. That needs the server's settings; the first scheduled run is Sunday 04:00 UTC.

### Open questions
- The plan says the check config versions v1 to v4 are data in production. The old database has one version (with 22 checks), and it is imported as is.

### Next step
- Lesley commits and pushes.
- **On the server:** add `ANTHROPIC_API_KEY` to `.env`, then run `optimize`, `legacy:import-vc-traffic`, `legacy:import-cdq-report` (`--dry-run` first) and `compare:cdq-report`.
- Then step 9: ASP Tracker, Canadian Protein and BioSteel.

## 2026-12-02: Lost Sales comparison order, and a hole in the test safeguards

### What changed
Branch `fix/lost-sales-compare-order`, from `main` after #21 (step 7) merged.

- **`compare:lost-sales` reported two false differences on the server.**
  - Lesley ran the step 7 imports on the server; the four tables were imported in full. The comparison then said `inventory_history_daily` and `sales_history_daily` differed, with equal row counts.
  - The old app's hashes were the same as on the local copy. Locally, building this app's database with a byte-order collation (`utf8mb4_bin`) gave exactly the server's two new hashes. So the rows are identical: the two databases sorted the product titles differently (the old one ignores case).
  - **Fix:** those two tables are now sorted in PHP before hashing (`RowHasher::sorted`), so the database's sorting can't matter. Checked on the real data under both collations: all four sections match, with the same hashes.
  - The intervals and estimates are compared in ID order and already matched.
- **The test safeguards didn't stop exported shell variables.**
  - While checking the above, I ran the suite in a shell where `LEGACY_TOOLS_DB_*` was exported for the local import. The tests reached the local restored copy of the old database (the `coachwood-legacy-db` container, not production), and the import tests' set-up dropped and recreated tables in it.
  - **Cause:** `phpunit.xml`'s `<env force="true">` sets `getenv()` and `$_ENV` but not `$_SERVER`, which Laravel reads first. So the forced values only ever beat `.env`. The same gap applied to `TOOLS_EXTERNAL_WRITES`, though `Http::preventStrayRequests()` would still have blocked any call.
  - **Fix:** matching `<server force="true">` entries, and `Tests\TestCase` now sets the legacy connection to in-memory SQLite and external writes off directly, whatever the environment says.
  - `TestSafeguardsTest` (written first and seen failing) runs PHPUnit in a child process with hostile values exported and checks that they don't reach a test. The full suite also passes with them exported.
  - The production old database can't be dropped through this app's legacy user, which has only `SELECT, SHOW VIEW`.
  - The local copy was rebuilt from the 2026-11-24 export.
- **README:** the Lost Sales settings now say either `STOCKOUT_SHOPIFY_ACCESS_TOKEN` or the client ID and secret. The old app uses the access token.

### Test status
522 tests passing on SQLite (parallel), and on MariaDB 10.11.14 with both `utf8mb4_unicode_ci` and `utf8mb4_bin`. Pint clean. New: `TestSafeguardsTest` 2, and 1 in `ImportLostSalesTest` (an old table that sorts ignoring case).

### Verified
- **Verified live:** Lesley ran the step 7 imports on the server, and after this fix `compare:lost-sales` matched in all four sections.
  - `legacy:import-platform` moved 6 grants to the new permission (6 new, 6 removed).
  - `legacy:import-lost-sales` copied 53,697, 22,150, 258 and 414 rows.
  - Intervals and estimates matched; the two history tables were the false differences above.
- **Local:** the cause was reproduced exactly (same hashes) and the fix was checked on the real data.

### Open questions
- **Corrected 2026-12-02:** the byte-order sorting wasn't a MariaDB collation. A check on the server showed this app's default connection there is SQLite (`database/database.sqlite`), which compares text by bytes. The plan assumes MariaDB, and the `coachwood_tools` MariaDB database exists. Confirmed: the server `.env` had `DB_CONNECTION=sqlite` and no other `DB_*` lines, unlike `docs/server.env.example`, so since the first deploy the app has run on a 24 MB SQLite file. Plan agreed: switch `.env` to MariaDB, migrate, re-run every import and comparison, and reconnect Gmail. **Done and verified live:** Lesley switched `.env`, all 39 migrations ran on MariaDB (`coachwood_tools`), all six imports ran, and all four comparisons matched (App Stats 6/6, Walmart 4/4, US Product Reviews 7/7, Lost Sales 4/4). The `cache` failure in `optimize:clear` came before the migrations had created the table, and is harmless. The SQLite file is kept as `database/database.sqlite.before-mariadb` for a week. History grab's output is in storage, not the database, so it's unaffected. What starts fresh is only this app's own extras: scheduler run history, theme preferences, sessions, the Gmail connection, `amazon_capabilities` (the probe's findings are in this log), and App Stats rows collected only by this app (the old app's replace them anyway). The comparison fix stands either way: `compare:lost-sales` matched on the server after it.

### Git flow changed (decision 2026-12-02)
Lesley doesn't work with git from the command line, and the per-step pull requests weren't their flow. From now on:
- Everything is committed to `main`. Lesley commits and pushes; Claude leaves changes uncommitted.
- `release.yml` moves a `release` branch to each commit that passes CI, and Plesk deploys `release`.
- `auto-merge.yml` is removed. `CLAUDE.md`, the plan and the README are updated.
- The merged local branches were deleted.
- **Lesley, once, after this push:** in Plesk > Git, set the deployed branch to `release`. Until then, Plesk still deploys `main` on every push.

### Next step
Lesley switches Plesk to `release`, then re-runs `compare:lost-sales` on the server (no new import needed). Then step 8: CDQ Listing Quality Report.

## 2026-12-02: step 7, BioSteel Shopify Lost Sales

### What changed
Branch `phase-0/biosteel-shopify-lost-sales`, from `main` after #20 (step 6) merged. Step 7 of the plan, section 5.4.

- **Ported unchanged:**
  - `config/stockout.php` and `App\Support\HttpRetry`.
  - The seven `App\Services\Stockout` classes and three models.
  - The seven `stockout:*` commands.
  - The webhook controller and `VerifyShopifyWebhook` (alias `verify.shopify-webhook`; `webhooks/*` is exempt from CSRF).
  - `StockoutController`. Its class name stays, as the plan's rename scope says.
- **Tables:** one migration creates the six tables in the old app's final shape, including the `inv_snap_item_time_variant` index from the 2026-11-16 incident and `inventory_item_variants`.
- **Renamed (decision D7):** the tool is now `biosteel-shopify-lost-sales`, under a new "BioSteel Shopify" sidebar group with the `trend-down` icon. `/tools/stockout` redirects with a 301, keeping the date range.
- **Platform import:**
  - `PlatformImporter::RENAMED_TOOLS` moves the old slug's order and active flag to the new slug, and turns `tool.stockout` grants into `tool.biosteel-shopify-lost-sales`. The old permission is not created here.
  - `ENABLED_WITH` gives `stockout:prune-snapshots` the sweep's enabled flag.
- **Lesley's decision (2026-12-02):** the snapshot clean-up runs wherever the sweep runs. In the old app the sweep is on and the clean-up is off. Recorded in `decisions.md`, and plan 5.4 is updated.
- **Page:** rebuilt on the design.
  - Date range with server-side preset links, replacing the old inline script.
  - Totals, with the confidence counts as labelled badges.
  - "How this is calculated" as a collapsible card.
  - A sortable, filterable table with CSV export.
  - The RTD→PET rows say "PET cover" and show the note in the row, where the old page had a hover-only icon.
  - The Tutorial tour is kept.
- **Found issue #20 (Lost Sales part) fixed:** a malformed date returned a 500. It is now ignored: that side of the range has no bound, as when it's left blank. Tests written first and seen failing.
- **`stockout:register-webhook` now goes through `ExternalWrites`** before `webhookSubscriptionCreate`. Plan 5.4 says it isn't run here until cutover. The list query, a read, still runs.
- **`legacy:import-lost-sales` (new):**
  - Daily history is upserted on (product title, day).
  - Intervals and estimates are mirrored with their IDs.
  - Snapshots are not copied.
- **`compare:lost-sales` (new):** compares the four tables by hash. The normalising and hashing moved to `App\Legacy\RowHasher`, now shared with `compare:us-product-reviews`.

### Test status
519 tests, 1,689 assertions, passing on SQLite (parallel) and MariaDB 10.11.14 (a throwaway container). Pint clean. `npm run build` passes. Both new migrations roll back and re-apply on MariaDB. CI's steps were replayed on a clean copy without `.env`.

- **Carried over (85).** Pint reformatted the copied code; behaviour is unchanged. Four tests were changed on purpose, each with a comment:
  - `StockoutTest`: the new slug and route name.
  - `StockoutPruneSnapshotsCommandTest`: the `asp_ingest_log` index check moves to the ASP Trackers step, and the clean-up is registered enabled, like the sweep.
  - `StockoutRegisterWebhookCommandTest`: external writes are turned on in its setup.
- **New:** `LostSalesFixesTest` 5, `ImportLostSalesTest` 6, and 2 in `ImportPlatformTest`.

### Verified locally
- **Against the restored `tools_db` copy** (into a throwaway MariaDB, since removed):
  - `legacy:import-platform`: 6 users' `tool.stockout` grants became `tool.biosteel-shopify-lost-sales`, with no `tool.stockout` permission created. The tool took the old order (22) and active flag. Both tasks are enabled.
  - `legacy:import-lost-sales`: 53,697 inventory days, 22,150 sales days, 258 intervals and 414 estimates (two batches), in about 25 seconds. A second run added and removed nothing.
  - `compare:lost-sales` matched in all four sections.
- **In headless Chrome, with made-up data:** the page at desktop and phone widths, with the card open and closed. The first screenshots caught doubled spacing between sections and an unstyled "How this is calculated" heading. Both were fixed and checked again.
- **Not verified:** a live sweep. It needs the server's `STOCKOUT_SHOPIFY_*` settings; the first scheduled run after deploy shows it.

### Open questions
- The old app's local copy has no `inventory_snapshots` rows (0). That doesn't matter here, because snapshots aren't imported.
- **Verified live (step 6):** Lesley ran the step 6 imports and comparison on the server: all seven sections matched, with the same hashes as the local copy.

### Next step
- Lesley pushes the branch; it merges itself.
- **On the server:**
  - Check `SHOPIFY_STORE`, `STOCKOUT_SHOPIFY_CLIENT_ID` and `STOCKOUT_SHOPIFY_CLIENT_SECRET` are in `.env`.
  - Run `legacy:import-platform` (moves access and settings to the new name), then `legacy:import-lost-sales` (`--dry-run` first), then `compare:lost-sales`.
  - Then Run Now on "Lost Sales Inventory Snapshot" in Admin > Scheduler, as the live check of the sweep.
- Then step 8: CDQ Listing Quality Report.

## 2026-12-01: step 6, US Product Reviews

### What changed
Branch `phase-0/us-product-reviews`. Step 6 of the plan, section 5.3. The chart tooltips fix merged as #19; this branch was started on it while it waited for CI, then moved onto `main`.

- **Backend, ported unchanged:** the six `feedback_*` tables (one migration, including the LONGBLOB raw-response columns), the six models, `FeedbackService`, `FeedbackController`, and `feedback:collect` and `feedback:collect-trends`. `SpApiClient` already had the two Customer Feedback calls from step 2.
- **One change to the service:** an optional database connection, used only by `getLatestSummary()`, so the comparison can run the summary query against the old database. The default is this app's.
- **Shared product lists:**
  - New `products` and `sc_products` migrations in the old app's final shape, plus `Product` (with its factory) and `ScProduct`. The models' relations to unported tools come back with those tools.
  - `legacy:import-products` mirrors both with their IDs, and is registered as a daily 00:30 UTC task, so the collectors' ASIN lists stay current without anyone running it. This is plan section 5, "Shared tables", made automatic.
- **Registration:** the tool under "Amazon · Listings" (icon `star`, as in the design's sidebar), with its two Sunday collectors at the old schedules.
- **Pages:** rebuilt on the design.
  - Catalog and pull status are labelled badges.
  - The scope notes are a collapsible card, open on the summary and closed on a detail page.
  - Each topic card says Positive or Negative, with a matching coloured edge.
  - The Tutorial tour is kept (decision 2026-11-29).
  - The summary table sorts, filters, exports CSV and copies ASINs.
- **`App\Legacy\TableMirror` (new):** makes tables here an exact copy of the old app's, IDs included: upsert on `id`, parents first, then delete rows the old app doesn't have, children first. Used by `legacy:import-products` and `legacy:import-us-product-reviews`.
- **Plan change:** the plan said the reviews import preserves IDs and "must run before the collectors first run, to avoid ID clashes". That holds only for the first run: during shadow running both apps keep adding rows and their IDs would collide. Mirroring makes every run safe, and matches the plan's own rule that the old app's rows replace this app's shadow rows. Plan section 5.3 is updated.
- **`compare:us-product-reviews`:** runs the summary query against both databases and hashes every row of the six tables, raw responses included (by md5). Counts and hashes only.

### Test status
421 tests, 1,439 assertions, passing on SQLite (parallel) and MariaDB 10.11.14 (a throwaway container). Pint clean. `npm run build` passes. The four new migrations roll back and re-apply on MariaDB. CI's steps were replayed on a clean copy without `.env`.

- **Carried over unchanged (15):** `FeedbackTest` 6, `FeedbackServiceTest` 9.
- **New:** `ImportProductsAndReviewsTest` 8, `UsProductReviewsPageTest` 3.

### Verified locally
- **Against the restored `tools_db` copy** (into a throwaway MariaDB, since removed):
  - `legacy:import-products`: 200 products and 200 SC products.
  - `legacy:import-us-product-reviews`: 3,286 raw snapshots, 3,394 topics, 3,434 subtopics, 4,753 snippets, 3,127 trend snapshots and 17,431 trend points, in about 13 seconds. A second run added and removed nothing.
  - `compare:us-product-reviews` matched in all seven sections, including the summary page (239 ASINs).
- **In headless Chrome, with made-up data:** the summary and detail pages. The detail screenshot caught the topic cards' coloured edge not showing: the rule was earlier in the stylesheet than `.card`. Fixed with a more specific selector, then checked again.
- **Not verified:** a live collector run (it needs the server's SP-API seller token; the first scheduled run is Sunday 01:00 UTC).

### Next step
- Lesley pushes the branch; it merges itself.
- **On the server:** `legacy:import-platform`, `legacy:import-products`, `legacy:import-us-product-reviews` (`--dry-run` first), then `compare:us-product-reviews`. Run the reviews import before Sunday 01:00 UTC if possible. Either way, re-running it later replaces whatever this app collected.
- Then step 7: BioSteel Shopify Lost Sales (renamed from Stockout; decision D7, the old URL redirects).

## 2026-11-30: chart tooltips on hover

### Verified live (Lesley)
- The line-chart scale fix (#18) works: the users and teams lines show the daily growth again.
- Google Analytics not loading was a typo in the key file's name. Fixed by Lesley; `team-app-stats:check` was available to confirm it.
- **New report:** the charts showed no tooltips on hover. They need them.

### What changed
Branch `fix/chart-tooltips`, in the shared chart helper (`resources/js/chart-theme.js`), so every chart in every tool gets it:
- **Hover anywhere along the axis** shows that point's tooltip (`interaction: index`, `intersect: false`). Chart.js's default needs the pointer on the point itself, and the line charts draw no points, so it almost never fired. Horizontal bar charts use the vertical axis. A dot marks the hovered point.
- **Tooltips are styled from the theme tokens** (surface, text, border), so they read well in all four themes. Numbers show with thousands separators.

### Verified locally
Headless Chrome driven over the DevTools protocol with real mouse moves, a page of made-up App Stats data:
- users, teams and growth charts: tooltip with that day's value (for example "27,180")
- sport bars: hovering the row shows "SOCCER 1,117"
- ads chart: both series ("Ad requests: 1,500 / Impressions: 1,000")

### Test status
395 tests passing; JavaScript only, so no PHP test changed. Pint clean. `npm run build` passes.

### Next step
- Lesley pushes the branch; it merges itself.
- Then step 6: US Product Reviews.

## 2026-11-30: App Stats chart scale, connection check; steps 4 and 5 verified live

### Verified live (Lesley, on the server)
- **`legacy:import-platform`, `legacy:import-team-app-stats` and `legacy:import-walmart-us` ran.**
  - App Stats: 3,598 snapshots, 16,401 sport rows, 142 ad days, 1,956 and 1,975 social rows, and the backups, all new. None was "updated", so the new app's own hourly snapshot hadn't recorded an hour yet (assumed: the BioSteel Teams login had only just been added).
  - Walmart: 27 items, 79 audits, 440 issues, 85 catalog scores. The old app still has the same 79 audits from 2026-10-06, which confirms found issue 11 live.
- **`compare:team-app-stats`** (2026-10-28 to 2026-11-26) matched in all six sections. **`compare:walmart-us`** (2026-09-28 to 2026-11-26) matched in all four.
- **Lesley compared the App Stats page side by side with the old one and found two problems:**
  - The users and teams lines looked flat. The values were the same (27,210 users, 3,727 teams, +242 and +25 over 7 days), but my line charts started the y-axis at zero; the old charts scaled to the data.
  - Google Analytics and the QR campaign didn't load ("Couldn't load ...").

### What changed
Branch `fix/team-app-stats-charts-and-check`.
- **Line charts** (users and teams over time) no longer start at zero, as in the old app, so a few dozen a day on a 27,000 total is visible. Bar charts still start at zero.
- **`team-app-stats:check` (new):** checks each outside connection in turn and says which step fails:
  - the key file (set, present, readable by the site user, a service-account key)
  - Google's token exchange for Analytics and for Ad Manager
  - a one-day `runReport` on each GA4 property, showing Google's error status (for example `PERMISSION_DENIED`) if it fails
  - the BioSteel Teams login

  It prints the service account's address, which is needed to grant access, and nothing else: no keys, no tokens, no data.

### Test status
395 tests passing on SQLite. Pint clean. `npm run build` passes. New: `TeamAppStatsCheckCommandTest` (4). The chart change is JavaScript and isn't covered by PHP tests.

### Next step
- Lesley pushes the branch; it merges itself. Then run `team-app-stats:check` on the server and share the table, which says why GA4 doesn't load.
- Then step 6: US Product Reviews.

## 2026-11-30: step 5, Walmart US Listing Auditor

### Step 4 on the server (reported by Lesley)
- The App Stats settings are in place. For `GOOGLE_TEAM_APP_STATS_KEY_FILE`, Lesley asked whether the sign-in client ID and secret would do; they won't (a service account is needed), so the old app's key file was copied. Lesley reports the set-up is done. The `compare:team-app-stats` output hasn't been shared yet; log it when it is.

### What changed
Branch `phase-0/walmart-us-auditor`. Step 5 of the plan, section 5.2.
- **Backend, ported unchanged:** `config/walmart.php` (US, plus the unused CA block), the six table migrations, the six models, `InteractsWithWalmartApi`, `WalmartUsApiClient`, the catalog, report, listing-audit and audit-report services, the `walmart-us:listing-audit` command, the controller and its two routes.
- **Registration:** the tool under a new "Walmart" group (icon `cart`), with the old name and description, and its 06:00 UTC task.
- **Pages:** rebuilt on the design. Each score shows its band in words (Good 80+, Fair 50+, Poor below), and the SKU table sorts and exports by the number. The catalog rollup shows how fresh it is. The trend uses the shared themed chart. The old page had no tour, so none was added.
- **Fixes** (`docs/found-issues.md`), each test failing on the old code first:
  - **11:** the report download now checks its HTTP status, and a report with no SKU rows also falls back to the Insights endpoints. Before, Walmart's 520 error body was read as an empty report, so the run audited 0 SKUs and still wrote a catalog score. **The old app's data shows this:** 82 daily catalog scores, but SKU audits on only three days, the last on 2026-10-06. Every run since has audited nothing.
  - **23, in the scheduler:** `ScheduledTask::registerAllOnto` registers tasks shortest first, by their last finished run. Laravel runs the tasks due in one minute one after another, so the 10 to 20 minute Walmart audit at 06:00 held up the rest. Running tasks in the background was not used, because it would break the run-history tracking (`before`/`after` run in different processes).
- **Not ported:** `WalmartUsAuditParamsSeeder`, which had to be run by hand. Nothing reads the params yet, and the import copies the one row.
- **`legacy:import-walmart-us`:** see the README table. Audits and scores this app records itself keep their own `run_at` and are left alone.
- **`compare:walmart-us`:** matches rows on their natural keys and counts this app's own nightly rows as "only here" rather than as a difference. Every number is normalised to 4 places, because MariaDB returns `70.0000` where SQLite returns `70`; the MariaDB test run caught this.

### Test status
391 tests, 1,331 assertions, passing on SQLite (parallel) and MariaDB 10.11.14 (a throwaway container). Pint clean. `npm run build` passes. The seven new migrations roll back and re-apply on MariaDB.
- **Carried over unchanged (30):** `WalmartUsAuditTest` 6, `WalmartUsListingAuditCommandTest` 4, `WalmartUsAuditReportServiceTest` 8, `WalmartUsApiClientTest` 4, `WalmartUsListingAuditServiceTest` 4, `WalmartUsCatalogServiceTest` 4.
- **New:** `WalmartUsFixesTest` 2, `ScheduledTaskOrderTest` 1, `WalmartUsPageTest` 3, `ImportWalmartUsTest` 6.

### Verified locally
- **Against the restored `tools_db` copy** (into a throwaway MariaDB, since removed): the import copied 27 items, 79 snapshots, 79 audits, 440 issues, 82 catalog scores and 1 params row. A second run added and removed nothing. `compare:walmart-us` for 2026-09-01 to 2026-11-26 matched in all four sections.
- **In headless Chrome, with made-up data:** the index page.
- **Not verified:** a live Walmart run (it needs the server's credentials). After the first nightly run, check that Admin > Scheduler shows SKUs processed and `source=report` or `source=insights` in the run output.

### Next step
- Lesley pushes the branch; it merges itself.
- **On the server:** add `WALMART_US_CLIENT_ID`, `WALMART_US_CLIENT_SECRET` and `WALMART_US_ENVIRONMENT=production` to `.env` (copy from the old app), then `php artisan optimize`. Then run `legacy:import-platform`, then `legacy:import-walmart-us` (`--dry-run` first), then `compare:walmart-us`.
- Then step 6: US Product Reviews.

## 2026-11-29: step 4, BioSteel Teams App Stats (first tool)

### Verified live (3h, reported by Lesley)
- The `schedule:run` cron entry and `SCHEDULER_PHP_CLI_BINARY` are in place. Admin > Scheduler shows the heartbeat succeeding, and Run Now works. 3h merged as #15 after the CI fix (found issue 31).

### What changed
Branch `phase-0/team-app-stats`. Step 4 of the plan, section 5.1.

- **Backend, ported unchanged:**
  - `BioSteelTeamsClient` (shared with Team Sponsorship, step 10)
  - `GoogleServiceAccountAuth`, `AdManagerClient`, `Ga4Client`, `SocialInsightsClient`, `TeamAppStatsService`
  - the three commands, the controller and its seven routes, `config/team_app_stats.php`
  - the five models
  - `Order` and `OrderItem` with their two empty tables, since the client needs `Order::normalizeTeamName()`
- **Registration** (`ToolRegistry`, `TaskRegistry`): the tool, under the "BioSteel Teams" group with the design's `phone` icon, uses the name and description the old app's admins last set. Its three tasks are registered with the old schedules. The social task runs in America/Toronto.
- **Page:** rebuilt on the design tokens and shared components, keeping every element ID, `data-raw` attribute and `mult-*` class the old page and tests use. The script moved from inline to its own Vite entry, `resources/js/tools/team-app-stats.js`.
  - Charts use the shared chart theme and recolour in place.
  - GA4 charts are created once and fed new data, never rebuilt.
  - html2canvas and jsPDF load only when PDF export is clicked.
  - Changes use `hidden` instead of inline display styles, and a toast instead of `alert()`.
  - Gains and losses show their sign as well as their colour.
- **Tours (decision 2026-11-29, Lesley: keep them):** `resources/js/tour.js` (intro.js 8.5.0, styled from the tokens) and `<x-tour-button>`. The invitation email's "Tutorial button" line, left out in 3g, is back.
- **Shared fixes found while building this:**
  - `themedChart` coloured datasets after creating the chart and then refreshed with `update('none')`, which left bar charts Chart.js's default grey. The 3a gallery only had a line chart. Datasets are now coloured before creation, and a theme change does a full update.
  - Cards in a grid could be pushed wider than the screen by a chart canvas on a phone; `.card` now has `min-width: 0`.
- **Fixes** (`docs/found-issues.md`, each test failing on the old code first):
  - **12:** the social snapshot is stamped with the Toronto date it ran on, not the UTC date (already the next day at 23:55 Toronto). Rows the old app wrote keep their dates.
  - **20 (App Stats part):** malformed date filters fall back to the default range instead of a 500, and a backwards range is swapped. The Lost Sales part waits for step 7.
- **Not ported:** the old team-totals correction migration (2026-09-30) and its 5 tests. The imported data is already corrected, and its source CSV holds real daily figures that must not be committed. Its two backup tables are created and copied, so the original values are kept.
- **`legacy:import-team-app-stats`:**
  - snapshots upserted on `captured_at`, with the old app's reading winning for an hour both apps captured
  - sport rows brought in line and re-mapped to the new snapshot IDs
  - ads on `date`, social rows on (`captured_at`, period, rank), and the backups re-mapped
  - chunked with pauses, `--dry-run`, counts only
- **`compare:team-app-stats`:** runs `TeamAppStatsService` (now able to take a connection) against both databases for a fixed period. Sections: hourly and daily series, sport breakdown, ads, and both social leaderboards. Counts and hashes only; it exits non-zero on any difference.

### Test status
349 tests, 1,203 assertions, passing on SQLite (parallel) and MariaDB 10.11.14 (a throwaway container). Pint clean. `npm run build` passes, and the page's own script is about 15 kB. The six new migrations roll back and re-apply on MariaDB. CI's steps were replayed on a clean copy without `.env` before handing over.

- **Carried over (64):** `BioSteelTeamsClientTest` 20, `TeamAppStatsTest` 21, `Ga4ClientTest` 5, `SocialInsightsClientTest` 5, the three command tests 3 + 3 + 4, and `AdManagerClientTest` 3. The social command test's "today" is now the Toronto date (fix 12); nothing else changed.
- **New:** `TeamAppStatsFixesTest` 3, `TeamAppStatsPageTest` 4, `ImportTeamAppStatsTest` 8. `SchedulerPagesTest` now checks that the two platform tasks are present, rather than that they are the only ones.

### Verified locally
- **Against the restored `tools_db` copy** (into a throwaway MariaDB, since removed): the import copied 3,536 snapshots, 15,719 sport rows, 139 ad days, 1,892 and 1,900 social rows, and 2,188 and 20,277 backup rows, in about 13 seconds. A second run added nothing. `compare:team-app-stats` for 2026-10-01 to 2026-11-23 matched in all six sections.
- **In headless Chrome, with made-up numbers:** the page at 1280px and at 390px, with the charts coloured, the GA4 and social error notices (no credentials locally) and the phone layout.
- **Not verified:** live GA4, Ad Manager and Social Insights calls (they need the server's credentials), the tour, and PDF export in a real browser.

### Next step
- Lesley pushes the branch; it merges itself.
- **On the server**, in `.env`:
  - `BIOSTEEL_TEAMS_USERNAME` and `BIOSTEEL_TEAMS_PASSWORD`. **Rotate the password first** (the open security item about the exposed BioSteel Teams credential), then update it in the old app's `.env` too.
  - `GOOGLE_TEAM_APP_STATS_KEY_FILE`, with the key file copied to that path outside `httpdocs/` and readable by the site user.
  - Then `php artisan optimize`.
- **Then on the server:** `legacy:import-platform` (to copy the tool's order and task settings), `legacy:import-team-app-stats --dry-run`, the import itself, then `compare:team-app-stats`.
- Then step 5: Walmart US Listing Auditor.

## 2026-11-29: step 3h, scheduler (platform complete)

### What changed
Branch `phase-0/scheduler`. Slice 3h, the last of the platform (plan section 3). 3g merged as #14.

- **Database scheduler:** the old `scheduled_tasks` and `scheduled_task_runs` tables, models, `routes/console.php` registration, `schedule:execute-run`, `scheduler:heartbeat`, the failure email, `BackgroundProcessLauncher` and `config/scheduler.php`, all ported. The heartbeat registration migration is the old one.
- **Admin > Scheduler** (`/admin/schedules`): the old controller and routes. The list shows the schedule, the last run's status and the next run. The edit form, the enable/disable buttons, and Run Now with the run history (status, duration, who started it, output in a collapsible block) are all there. The sidebar links it (new `calendar` and `play` icons).
- **`App\Scheduling\TaskRegistry`:** the registration convention for tasks, matching `ToolRegistry`. It is insert-only.
- **Fixes** (`docs/found-issues.md`), each test failing on the old code first:
  - **17:** a Run Now whose command throws is now closed as failed, with the error in its output, and the admins are emailed. Before, it stayed "running" until it went stale, with no email.
  - **18:** `scheduled_tasks.command` is unique, so registrations are idempotent, and failure emails skip disabled admins.
  - **30:** `activitylog:clean --force` runs daily at 03:15 UTC. `--force` is needed because Spatie's command asks for confirmation in production and gives up when nobody answers.
  - **New:** a failure email that can't be sent (for example, Gmail not connected) is logged instead of breaking the run record. `App\Scheduling\FailureAlert` sends for both the cron path and Run Now.
- **CI fix (found issue 31):** the first push failed CI (run #20: Pint and both test jobs). The old `routes/console.php` queried `scheduled_tasks` on every Artisan command. CI's `composer install` runs `artisan package:discover` before any database exists, so the install failed. Registration moved to `withSchedule` in `bootstrap/app.php`, which runs only for scheduler commands. `ArtisanWithoutDatabaseTest` runs a real `artisan package:discover` against a missing database; it failed before the fix. Local runs never caught it, because the local `.env` points at a live database. CI's steps were then replayed on a clean copy without `.env`: install, Pint and tests all pass, and `schedule:list` still lists both tasks.
- **Import:** `legacy:import-platform` copies each old task's enabled flag, schedule and timezone onto tasks registered here, matched by command. `asp:backfill` always stays disabled (plan section 2, rule 6). Tasks not ported yet are not created, and run history is not copied (plan section 3). Today only the heartbeat matches, and its settings are the same, so nothing changes.

### Test status
270 tests, 960 assertions, passing on SQLite (parallel) and MariaDB 10.11.14 (a throwaway container). Pint clean. `npm run build` passes. The four new migrations roll back and re-apply on MariaDB.

- **Carried over (16):** `ScheduleManagementTest` 6, `ScheduleExecuteRunCommandTest` 3, `BackgroundProcessLauncherTest` 4, `ScheduledTaskRegistrationTest` 2, `SchedulerHeartbeatRunHistoryTest` 1. In two of them the setup now removes the heartbeat row the migration registers before adding its own, because `command` is unique (fix 18). The assertions are unchanged.
- **New:**
  - `SchedulerFixesTest` (6): five failed on the old code first. The sixth, "clean-up keeps 365 days", already passed, since Spatie's command works; it was simply never scheduled.
  - `SchedulerPagesTest` (7)
  - one `ImportPlatformTest` case, plus a `scheduled_tasks` row in the two count-table cases

### Verified locally
- On a throwaway MariaDB: after the real import, `schedule:list` showed both tasks, a real `schedule:run` ran the heartbeat, and its run was recorded as succeeded with its output.
- In headless Chrome: the scheduler list and the heartbeat's run history.

**Not verified:** Run Now under the server's PHP-FPM. It needs `SCHEDULER_PHP_CLI_BINARY`, which `docs/server.env.example` already sets.

### Platform status
All eight platform slices (3a to 3h) are done, and `legacy:import-platform` covers every platform table in plan section 3.

### Next step
- Lesley pushes the branch; it merges itself.
- **On the server:** check the one cron entry exists (README, Deploying), running every minute as the site owner:
  ```
  /opt/plesk/php/8.4/bin/php /var/www/vhosts/tools.coachwoodgroup.com/httpdocs/artisan schedule:run
  ```
  Then check `.env` has `SCHEDULER_PHP_CLI_BINARY=/opt/plesk/php/8.4/bin/php`. Within 5 minutes Admin > Scheduler should show a successful heartbeat. Run Now on the heartbeat checks the background launcher.
- Then step 4: the first tool, BioSteel App Stats (plan section 5.1).

## 2026-11-29: step 3g, mail and invitations

### What changed
Branch `phase-0/mail-invitations`. Slice 3g of the platform (plan section 3). It was started from the 3f commit while 3f waited for CI, and moved onto `main` once 3f merged.

- **Gmail transport:** the old `GmailApiTransport`, `gmail_connections` table and `GmailConnection` model. The refresh token is encrypted with `APP_KEY`, as before. `Mail::extend('gmail_api')` is in `AppServiceProvider`, and the `gmail_api` mailer is in `config/mail.php`. The old connection is not imported (plan section 3), so it must be reconnected.
- **Admin > Mail** (`/admin/settings/mail`): the old controller and routes. Connect asks Google for `gmail.send` only, offline, with consent. Reconnect and Send Test Email are there too. The sidebar links it (new `mail` icon).
- **Invitations (Google only, decision 2026-11-27):**
  - Only addresses on a company domain can be invited; others get a form error naming Admin > Google Sign-In.
  - Every invitation is the old "Sign in with Google" email, without its "Tutorial button" line (the new pages have no tutorial).
  - `UserInvitationNotification` (the password link) is not ported.
  - Resend invite is refused, with a message, for a pending address outside the company domains (an imported external account).
  - A failed send still leaves the person set up and says why, as before.
- **Users list:** an Invite User button, and Resend invite on rows for people who haven't signed in yet.
- **Fixes** (`docs/found-issues.md`):
  - **19:** the test-email button showed a 500 when Gmail failed; it now shows the error. A rejected (401) cached access token is dropped and the send retried once, instead of failing for up to 55 minutes. Both tests failed on the old code first.
  - **10:** gone, since there is no invitation link to expire.

### Test status
239 tests, 873 assertions, passing on SQLite (parallel) and MariaDB 10.11.14 (a throwaway container). Pint clean. `npm run build` passes. The `gmail_connections` migration rolls back and re-applies on MariaDB.

**`UserInvitationTest`** (ported):
- **Unchanged:** the two company-domain invite cases, the company resend, the resend failure, the two permission-cache cases and the admin-only case.
- **Changed on purpose:**
  - "invite an external user" became "invite a colleague with tools and teams" (company address, Google email).
  - "resend regenerates token" became "resend sends again" with a company address.
  - The failed-invitation case uses a company address.
- **Removed:** "set a password via the emailed link".
- **Added:** "an outside address can't be invited" and "resend to an outside address explains why not".

The old assertions that the password-link notification was not sent are kept.

**`ActivityLogTest`:** the invitation case uses a company address. All four old cases are now ported.

**New:** `MailSettingsTest` (11), with every Google request faked.

### Verified locally
In headless Chrome: Admin > Mail with nothing connected, and the invite form.

**Not verified:** a real Gmail connection and send. That needs the server's OAuth client.

### Next step
- Lesley pushes the branch; it merges itself.
- **On Google Cloud:** add `https://tools.coachwoodgroup.com/admin/settings/mail/callback` as an authorised redirect URI on the OAuth client, and make sure the Gmail API is enabled in its project.
- **On the site:** Admin > Mail > Connect Gmail as the sending account, then Send Test Email.
- Then 3h: the database scheduler, run history, Run Now, failure emails, heartbeat, and the scheduled `activitylog:clean` (found issue 30).

## 2026-11-28: step 3f, Admin > Google Sign-In

### What changed
Branch `phase-0/google-domains`. Slice 3f of the platform (plan section 3). Google sign-in itself came in 3b, so this is the domain list only.

- **Admin > Google Sign-In** (`/admin/settings/google-domains`): the old controller, routes and names unchanged. You can list, add and remove domains. Domains are normalised to lower case, duplicates are rejected regardless of case, and adding or removing one is logged. The sidebar's Admin group links it (new `globe` icon).
- **Warnings for the 3b behaviour:**
  - With no domain, the page says nobody can sign in, admins included. The old page warned that any Google account was accepted, which stopped being true with found issue 28.
  - Removing the last domain opens a dialog that says it locks everyone out. Removing one of several names who is affected.
  - There is no server-side block on removing the last domain. The old tests remove the only domain directly, and people already signed in stay signed in, so an admin can add it back.

### Test status
215 tests passing on SQLite. Pint clean. `npm run build` passes. No migrations in this step.

- **Carried over (8):** `GoogleDomainTest`. Seven cases are unchanged. The empty-state case now expects "Nobody can sign in with Google" instead of "accepts any Google account", because the behaviour changed on purpose in 3b.
- **New:** `GoogleDomainPageTest` (5).

### Verified locally
In headless Chrome: the page with no domain (the red warning) and with two domains.

### Next step
- 3e (#12) was pushed and was waiting for CI when this started. This branch was started from it and moved onto `main` once it merged.
- Lesley pushes this branch; it merges itself.
- Then 3g: the Gmail transport, Admin > Mail settings and invitations (without password links, decision 2026-11-27).

## 2026-11-28: step 3e, Admin > Users, Teams and Activity

### What changed
Branch `phase-0/admin-users-teams`. Slice 3e of the platform (plan section 3). 3d merged as #11.

- **Admin > Users:** the old controller's index, edit, update, deactivate, activate and delete, with the same routes and names. A sortable, filterable table shows a status badge for each person ("Active", "Deactivated" or "Not signed in yet"). Deactivate and delete each ask for confirmation in a dialog. Inviting people (`create`, `store`, `resend-invitation`) moves to 3g with mail; until then a person appears after their first Google sign-in.
- **Admin > Teams:** the old controller unchanged: create, edit, delete, add and remove members. The `teams` and `team_user` migrations are the old ones. `User::teams()` is back.
- **Admin > Activity:** the old viewer, filtered by category, 25 a page, with a new `<x-pagination>` component. Entries logged in the same second are now ordered by ID; the old viewer showed them in an arbitrary order.
- **`/admin`** redirects to Users, as before. The sidebar's Admin group has Users, Teams, Tools and Activity.
- **Fixes** (`docs/found-issues.md`):
  - **6:** Lesley chose to list every tool, inactive ones marked. The edit form now does that, and saving changes only `tool.*` permissions, so access to an inactive tool survives and comes back when the tool is switched on, and other permissions are never dropped.
  - **7:** an admin can't deactivate their own account (403) or remove their own admin role (form error).
  - **26:** the Teams page says no tool uses teams yet.
- **Wording fix:** the old role hint said the admin role "does not grant tool access by itself". `Gate::before` gives admins every tool, so the hint now says so.
- **Import:** `legacy:import-platform` copies teams (IDs preserved) and brings each imported team's members in line with the old app. Unchanged memberships keep their rows. A team name already used by a different ID here stops the import. The old app has no teams and no non-tool direct permissions, so neither the teams import nor fix 6 changes live data today.

### Test status
202 tests, 755 assertions, passing on SQLite (parallel) and MariaDB 10.11.14 (a throwaway container). Pint clean. `npm run build` passes. The two team migrations roll back and re-apply on MariaDB.

- **Carried over unchanged (10):** `UserManagementTest` 5, `TeamManagementTest` 3, and the deactivation and viewer cases of the old `Admin\ActivityLogTest`. Only the invitation case of that file remains, for 3g.
- **New:**
  - `UserAccessFixesTest` (5): four failed on the old code first. The fifth (saving with an inactive tool ticked keeps it) already passed, because the old bug was only that the form never offered that tool.
  - `AdminPagesTest` (11)
  - two `ImportPlatformTest` cases, plus `teams` and `team_user` rows in the two count-table cases

### Verified locally
- Against the restored `tools_db` copy (into a throwaway MariaDB, since removed): `teams` 0 and `team_user` 0, and a re-run changed nothing.
- In headless Chrome, with made-up people: Admin > Users and a user's edit page, with an inactive tool marked.

### Next step
- Lesley pushes the branch; it merges itself. No server command is needed (the old app has no teams).
- Then 3f: Admin > Google Sign-In (the domain list). Google sign-in itself came in 3b.

## 2026-11-28: step 3d, tools registry and launcher

### What changed
Branch `phase-0/tools-registry`. Slice 3d of the platform (plan section 3). 3c merged as #10 and is deploying.

- **`tools` table:** the old app's three migrations folded into one, plus a new nullable `group` column. The design groups the sidebar and launcher ("Amazon · Pricing", "BioSteel Teams"); the old table had no grouping. Tools without a group show under "Tools".
- **Icons:** a tool's `icon` can be an `App\View\Icons` name (the design's stroke icons) or any other text, such as the old app's emoji. `<x-tool-icon>` draws one or shows the other. New icons: `chevron-up`, `chevron-down`, `grip`.
- **Self-registration (`App\Tools\ToolRegistry`):**
  - `register()` inserts the tool and its `tool.<slug>` permission and never overwrites an existing row. A new tool goes to the end of the order.
  - `unregister()` removes the tool, its permission and its grants.
  - It uses the query builder, so old migrations keep working as the models change.
  - The old app wrote raw inserts in each tool's migration.
- **Launcher (`/dashboard`):** the design's "All tools" section, grouped. It shows an empty state for someone with no tools. The design's "Needs attention" and KPI rows come later, from the tools themselves.
- **Sidebar:** Home, then the user's tools by group (the current one marked), then Admin for admins.
- **Admin > Tools:** the old controller, routes and names, plus `group`, with the old SortableJS drag reordering. New: Move up and Move down buttons that work from the keyboard, with a screen-reader announcement and a toast. A failed save puts the rows back. Deleting a tool uses `<x-modal>`.
- **Spatie middleware aliases** (`role`, `permission`, `role_or_permission`), as in the old app. `/admin/*` is behind `role:admin`.
- **Import:** `legacy:import-platform` copies each old tool's order and active flag onto tools registered here, matched by slug. It does not create tools that aren't ported yet, because their links would lead nowhere in this app. All 26 old tools are active.

### Test status
174 tests, 660 assertions, passing on SQLite (parallel) and MariaDB 10.11.14 (a throwaway container). Pint clean. `npm run build` passes. The tools migration rolls back and re-applies on MariaDB.

- **Carried over unchanged (16):** `ToolManagementTest` 10, `ToolPermissionGatingTest` 5, and the tool case of the old `Admin\ActivityLogTest`. That file gains its other cases in 3e and 3g.
- **New:** `ToolRegistryTest` (13) and one `ImportPlatformTest` case. A `tools` row is added to the two import count-table cases.

### Verified locally
In headless Chrome, with made-up tools: the launcher with four groups (including an emoji-icon tool under "Tools") and Admin > Tools.

**Not verified:** dragging and the Move buttons in a real browser. The reorder endpoint is covered by the ported tests; the script is not.

### Next step
- Lesley pushes the branch; it merges itself.
- There are no tools here yet, so the launcher shows its empty state until the first tool is ported (step 4). Admins can try Admin > Tools now.
- Then 3e: Admin > Users, Teams and Activity.

## 2026-11-28: step 3c, activity log; 3b live

### Verified live (3b, reported by Lesley)
- **#9 (Google-only sign-in) deployed.** Google sign-in works on tools.coachwoodgroup.com.
- **`tools_legacy_ro` fixed.** It had `SELECT, SHOW VIEW` on `coachwood_tools` (the new app's database) and nothing on `tools_db`, so the import was refused (1044). Lesley moved the grant. `SHOW GRANTS` now lists only `USAGE` and `SELECT, SHOW VIEW` on `tools_db`. The security item "confirm `tools_legacy_ro` is SELECT only" is closed.
- **Password rotated.** The account's password hash was pasted into the chat, so Lesley changed the password.
- **`legacy:import-platform` run on the server:** 2 roles, 26 permissions, 4 domains, 20 users, 20 role grants, 145 permission grants. The counts match the local test against the restored copy. It was re-run under #9 so that no password hashes remain.

### What changed
Branch `phase-0/activity-log`. Slice 3c of the platform (plan section 3).
- **Package:** `spatie/laravel-activitylog` 4.12.3, the same version as the old app. Its three table migrations and `config/activitylog.php` (365 days) are copied unchanged.
- **`auth` log lines:**
  - The old Google sign-in lines are back: `Login succeeded`, `Google account created`, `Login blocked - domain not allowed` and `Login blocked - account disabled`.
  - New, for the 3b fixes: `Login blocked - no domain configured`, `Login blocked - linked to a different Google account` (logged against the account it tried to reach) and `Signed out - account disabled` (from the middleware).
  - `Logged out` is new and fixes found issue 24.
- **`activity_log.legacy_id` (new column):** `legacy:import-platform` now copies the old activity log, matched on the old row's ID. The plan said to preserve the IDs. That would collide, because this app logs sign-ins from its first deploy, and nothing points at an activity ID. The plan is updated.
- **Found issue 30 (new):** the old app's 365-day retention was never applied, because `activitylog:clean` is never scheduled. It will be fixed in 3h with the scheduler. Nothing is near 365 days old yet.
- **Plan change:** the 4 old `ActivityLogTest` cases test Admin > Tools, invitations, deactivation and the viewer. Each moves to its own slice (3d, 3g, 3e, 3e).

### Test status
144 tests, 581 assertions, passing on SQLite (parallel) and MariaDB 10.11.14 (a throwaway container). Pint clean. The four new migrations roll back and re-apply on MariaDB.

`AccountDeactivationTest` (3) is ported. Its cases signed in with a password, so they now go through the Google callback, and they assert the same activity-log rows. The failed case asserts the old Google controller's line, `Login blocked - domain not allowed`, instead of the password `Login failed`. New tests:
- `Platform\ActivityLogTest` (7)
- one `ImportPlatformTest` case
- an `activity_log` row in the two count-table cases

### Verified locally
The real import from the restored `tools_db` copy into a throwaway MariaDB (since removed): 431 activity rows copied, a re-run added none, and no passwords were left.

### Next step
- Lesley pushes the branch; it merges itself. Then re-run `legacy:import-platform` on the server to copy the activity log.
- Then 3d: the tools registry, the home launcher, Admin > Tools with drag ordering, and self-registration.

## 2026-11-27: step 3b, users, Google sign-in, profile, roles

### What changed
Slice 3b of the platform (plan section 3), in two pull requests:
- `phase-0/users-and-login` (#8, merged and deployed) ported password sign-in.
- `phase-0/google-only-sign-in` replaces it after Lesley's decision below. Until it deploys, the live site still has the password pages.

**Decision (Lesley):** sign-in is Google only, through the org's internal OAuth client (`docs/decisions.md`, 2026-11-27). Google sign-in moves here from 3f.

- **Users:** the old app's columns (`google_id`, nullable `password`, `disabled_at`) added by a new migration, since the users table is already deployed. `User` gains `HasRoles`, `isDisabled()` and `isPending()`. `teams()` waits for 3e. `password` stays as a nullable column but nothing uses it.
- **Roles and permissions:** `spatie/laravel-permission` 8.5.1 (the old app is on ^8.3, same config and table migration). The `admin` and `user` roles are created by a migration instead of the old hand-run `RoleSeeder`. `Gate::before` makes admins pass every check, as before.
- **Google sign-in:** `laravel/socialite` 5.33. `GoogleAuthController` ported, with fixes (below). Routes: `GET /login` (the sign-in page, a Google button only), `auth/google/redirect`, `auth/google/callback`, `POST /logout`. `/` sends visitors to `/login` and signed-in users to `/dashboard`. The password, reset, confirmation, verification and registration routes are gone.
- **Google Workspace domains:** table, model and `App\Support\GoogleWorkspace` ported. The allowed domains come only from this table; `GOOGLE_ALLOWED_DOMAIN` is no longer read and is removed from `docs/server.env.example`.
- **Profile:** name only. The email is shown read-only, as it comes from Google. Self-delete is removed.
- **Views:** sign-in and profile rebuilt on the 3a tokens. New `<x-form-field>` component (linked label, `aria-invalid`, error with an icon). The Google "G" is `public/images/google-g.svg`, since its brand colours can't be tokens. The sidebar's user chip links to the profile and has a log-out button.
- **Per-user theme (new):** `users.theme` and `users.font_size`. Picking one while signed in also saves it to the user (`PUT /preferences`). A saved choice wins over the cookie.
- **`legacy:import-platform` (new):** copies users (IDs preserved), roles and permissions (by name), user and role grants (re-mapped, replaced each run) and the workspace domains. It copies no password hashes or remember tokens, and clears any already here. Re-runnable; `--dry-run` rolls back; counts only. It stops before writing if an old user would overwrite a different person here (same email on another ID, or same ID with a different email and Google ID).

**Bug fixes** (`docs/found-issues.md`, each test failing on the old code first; the 9 ported Google tests passed on the old code unchanged):
- **28 (new):** with no domain configured, any Google account got in. Now nobody does.
- **29 (new):** without the Workspace `hd` claim, the check fell back to the email's domain, which a consumer Google account can also have. `hd` is now required.
- **8:** an email already linked to a different Google ID is refused instead of signed in to that account; the profile email is read-only; self-delete removed.
- **5:** `SignOutDisabledUsers` middleware signs a disabled user out on their next request, remember-me cookie or not.
- **27:** new Google users are marked verified (`forceFill`).

**Left for 3c:** the old activity-log lines in Google sign-in ("Login succeeded", "Login blocked - …", "Google account created"), with the activity log itself.

### Test status
133 tests, 547 assertions, passing on SQLite (parallel). Pint clean. `npm run build` passes. The password version (#8) also passed on MariaDB 10.11.14 (a throwaway container), and its migrations rolled back and re-applied; this version adds no migrations.

- **Carried over unchanged (16):** `GoogleAuthenticationTest` 9, `GoogleWorkspaceTest` 5, and in `AuthenticationTest` the screen and logout cases.
- **Changed on purpose (Google-only decision):**
  - `AuthenticationTest`: the two password cases became "no password sign-in" and "no reset, change, confirm, verify or register routes".
  - `ProfileTest` (6): name-only update, email can't change, no self-delete, and the Google notice for everyone. The Google-only notice case is unchanged.
- **Dropped:** `PasswordResetTest`, `PasswordUpdateTest`, `PasswordConfirmationTest`, `EmailVerificationTest`.
- **Moved to 3c:** `AccountDeactivationTest` (asserts activity-log rows). Disabled accounts are covered here by `GoogleAuthenticationTest` and `GoogleSignInSecurityTest`.
- **New:** `GoogleSignInSecurityTest` 6, `SignInTest` 7, `RolesTest` 4, `PreferencesTest` 7, `ImportPlatformTest` 12, two `ComponentsTest` cases. `ShellTest` now signs in and uses `/dashboard`.

### Verified
- **Locally, against the restored copy of `tools_db`** (the #8 importer, into a throwaway MariaDB, since removed): read 2 roles, 26 permissions, 4 workspace domains, 20 users, 20 role grants, 145 direct permission grants, 0 role permissions. A second run added and removed nothing. 3 admins, 1 disabled user.
- **Locally, in headless Chrome:** the sign-in page and the profile page.
- **Not verified:** a real Google sign-in (needs the server's OAuth credentials), and the theme save from the sidebar in a real browser.

### Open questions
- None blocking. `docs/server.env.example` says the redirect URI for this hostname is already on the OAuth client; confirm on the first sign-in.

### Next step
- Lesley pushes the branch; it merges itself when CI passes.
- On the server: check `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` and `INITIAL_ADMIN_EMAIL` in `.env`; confirm `tools_legacy_ro` has `SELECT` only; run `legacy:import-platform --dry-run`, then without it; then sign in with Google.
- Then 3c: activity log (365-day retention), with `AccountDeactivationTest` and the sign-in log lines.

## 2026-11-27: history grab complete, merge-on-push verified

### Verified live
- **History grab complete.** `weekly.traffic` saved with 798 rows over 5 weeks (2024-12-01 to 2025-01-04), with no fields rejected. All nine queries are now saved in `storage/app/private/amazon/history-2024/` on the server. Traffic has about twice as many rows as the sales queries, presumably because ASINs with glance views but no sales still appear (assumed, not checked).
- **Merge-on-push works.** Lesley pushed `phase-0/platform-shell` without opening a pull request. After CI passed, `auto-merge.yml` opened #6 and merged it (`0c0006c`).

### Next step
- Lesley checks the new shell on tools.coachwoodgroup.com: switching themes and text size.
- Then 3b: users, password login, profile, roles and Spatie permissions.

## 2026-11-27: step 3a, page shell and design tokens

### What changed
Branch `phase-0/platform-shell`. Slice 3a of the platform (plan section 3).
- **Tokens:** `resources/css/tokens.css` holds the type scale, spacing, sizes, radii, elevation and four themes, taken from the Claude Design canvas "Coachwood Tools Redesign" (Themes and Home artboards):
  - Midnight (default), Graphite, Daylight, Evergreen
  - each theme sets `color-scheme`, so charts and native controls know if it's light or dark
- **Chart palette:** not in the design. I added a six-colour series palette based on Okabe-Ito, which stays distinguishable for colour-blind users, adjusted per theme.
- **Tailwind CSS 4** through `@tailwindcss/vite`. The canvas is titled "Laravel + Tailwind", and decision D6 is Blade and Vite with the design's layout. Component classes are in `resources/css/app.css`; the tokens are mapped to Tailwind utilities.
- **Layouts:**
  - `<x-layouts.app>`: the design's sidebar with brand, grouped navigation, theme swatches, text size and user chip. Below 56rem it collapses to a top bar with a menu button.
  - `<x-layouts.guest>`: for sign-in and errors.
  - Both include a skip link.
- **Navigation:** `App\View\Navigation` has only Home until the tools registry (3d).
- **Theme and text size:**
  - Stored in plain cookies (`theme`, `font_size`), excluded from cookie encryption, so the first response has the right theme. The old app kept the theme in localStorage and font size in a cookie.
  - Changing the theme dispatches `theme-changed`, as before, with `detail.theme` and `detail.scheme`.
  - 3b adds a per-user theme, as the design asks.
- **Components (spec section 15):**
  - page header, card, stat row and tile, status badge, freshness badge
  - notice, empty state, data state (the five states), filter bar, tabs
  - data table and `x-th`: sort, filter, CSV export, copy ASINs
  - modal (native dialog), toasts (including session flashes)
  - chart card, incident card, tool tile, icon
- **Chart helper:** `resources/js/chart-theme.js`. `themedChart()` colours and recolours charts from the tokens. The old app built a palette on each chart page.
- **500 page:** ported with its wording unchanged, on the guest layout. The old `ErrorPageTest` is carried over unchanged and passes.
- **Home** (`/`): the new shell with an empty state until 3b and 3d.
- **Gallery:** `/dev/components` shows every component with made-up values. Local and testing only.
- **Tests:** `Tests\TestCase` calls `withoutVite()`, because CI's test jobs don't build assets.

### Test status
71 tests, 317 assertions, passing on SQLite (parallel). Pint clean. `npm run build` passes.

New tests:
- `ShellTest`: theme and text-size cookies, fallbacks, the gallery, flash toasts
- `ComponentsTest`: badge labels, No data instead of zero, freshness, the five states, tabs, table tools, icon accessibility
- `TokensOnlyTest`: no hard-coded colours or pixel sizes in views or `app.css`

### Verified
- **Locally, in headless Chrome:**
  - the gallery in Midnight and Daylight at 1440px
  - the home page at 390px, where the sidebar collapses to the top bar
  - the chart draws with the series palette
- **Not verified:** theme switching and the `theme-changed` recolour in a real browser, and the modal, toast, copy and CSV buttons. They aren't covered by PHP tests.

### Decided by default (Lesley to confirm)
- Tailwind CSS 4 for utilities, as the design's title says.
- Fonts (Inter and JetBrains Mono) from fonts.bunny.net, as the old app loaded its font.
- The six-colour chart palette above.
- The ⌘K search in the design waits for the tools registry (3d).

### Next step
- Lesley pushes the branch; it should merge itself, which is the first live test of merge-on-push.
- Then 3b: users, password login, profile, roles and Spatie permissions (26 old tests).

## 2026-11-27: history grab run, traffic re-run

### What changed
Branch `phase-0/history-grab-traffic`.
- **Plan:** `weekly.traffic_availability` is now `weekly.traffic`, with glance views and lost featured offer only. Amazon keeps weekly inventory (`productAvailability`) for only 8 weeks, so late-2024 availability can't be fetched.
- **Bug fix, FATAL error text:** Amazon's error document is a bare GraphQL errors array, not `{"errors": [...]}`. The runner saved it as raw JSON. It now reads either shape. The feature test's fake now returns the live shape; it failed before the fix.
- **README:** the fetch list says traffic, not traffic and availability.
- **Merge on push.** Lesley asked for branches to merge themselves once CI passes, as in the other projects, without opening a pull request by hand.
  - **CI:** `ci.yml` now runs on a push to any branch. The `pull_request` trigger is gone, so CI doesn't run twice.
  - **Merging:** `auto-merge.yml` acts on a passing push run. It opens the pull request if the branch has none, then merges it and deletes the branch. The pull request is still the record of each step.
  - **Skipped:** `wip/` branches, a draft pull request, the `hold` label, a branch behind `main`, and a commit that's no longer the branch head.
  - **Repo setting needed:** "Allow GitHub Actions to create and approve pull requests". Without it, `gh pr create` fails.
  - This is in the same pull request as the traffic fix, so only one pull request has to be opened by hand.

### Test status
52 tests, 253 assertions, passing on SQLite (parallel). Pint clean. The workflow YAML parses; the new auto-merge flow isn't verified live yet. It runs from `main`'s copy, so the first branch pushed after this merges tests it.

### Verified live
**First run on the server, 2026-11-27.** Amazon accepted dates from 2024-11-28. Eight of nine queries saved:

| Query | Rows | Periods |
| --- | --- | --- |
| `daily.sales` | 2651 | 38 (2024-11-28 to 2025-01-04) |
| `weekly.sales_costs` | 359 | 5 |
| `weekly.orders` | 376 | 5 |
| `weekly.sourcing` | 381 | 5 |
| `weekly.customer_returns` | 83 | 5 |
| `weekly.vendor_codes` | 390 | 5 |
| `weekly.geo_province` | 3285 | 5 |
| `weekly.geo_city` | 18227 | 5 (over 5 minutes to run) |

- **Failed:** `weekly.traffic_availability` ended FATAL: "Weekly Inventory data is only available for 8 weeks, including the current week."
- **Black Friday 2024 is saved,** in `daily.sales`. 2024-11-24 to 2024-11-27 had already aged out.
- **Phase 1 note:** Data Kiosk weekly inventory can't be backfilled past 8 weeks. Inventory history must come from our own saved snapshots.

### Open questions
- None new. The manifest keeps the old failed `weekly.traffic_availability` entry; `weekly.traffic` replaces it.

### Next step
- Lesley turns on the repo setting. The last pull request opened by hand merges (auto); from then on, pushing a branch is enough. Lesley re-runs the command; only `weekly.traffic` is fetched. Week 2024-12-01 ages out around 2026-12-02.
- Then step 3, the platform.

## 2026-11-27: finance role, auto-merge confirmed, history grab

### What changed
Branch `phase-0/history-grab`.
- **New command, `amazon:history-grab`,** a one-off. It saves Data Kiosk history from before 2024-12-29 while Amazon's two-year limit still allows it. Lesley chose this on 2026-11-26 (open question 2 of the probe results).
- **What it fetches:** nine queries, run one at a time:
  - daily sales from the earliest day allowed (Black Friday 2024 is included if it runs by 2026-11-28 UTC)
  - weekly from 2024-12-01: sales and costs, orders, traffic and availability, sourcing, returns, vendor codes, province, city
- **Overlap:** both grains end on 2025-01-04, so the week of 2024-12-29 overlaps the old app's data and Phase 1 can check them against each other.
- **Fields:** every query uses fields the old app or the probe has run successfully.
- **Storage:**
  - raw documents, gzipped, in `storage/app/private/amazon/history-2024/`
  - a manifest of queries, statuses and counts
  - nothing in the database
  - a re-run fetches only what failed
- **Code:** `App\Amazon\Backfill\HistoryGrabPlan` and `HistoryGrabRunner`. They reuse the probe's read-only `ProbeClient` and `DataKioskQuery`. `ProbeClient`'s refusal message no longer names `amazon:probe`.
- **README:** a "One-time commands" entry.

### Test status
51 tests, 199 assertions, all passing on SQLite and on local MariaDB 10.11.14 (parallel). Pint clean. The command hasn't run against Amazon yet.

### Verified live
- **Auto-merge works.** The `docs/probe-follow-up` pull request passed CI, and `github-actions[bot]` merged it and deleted the branch, with no clicks. The previous docs commit went to `main` directly, because a branch I created tracked `origin/main`. Branches are now created with `--no-track`.
- **Finance and Accounting role.** Amazon approved it for the developer profile, and it's on the Listing Optimizer app under Sellers and Vendors. Lesley re-authorized the vendor account, and the new refresh token is in the `.env` of both apps.
- **Finance Remittance passes** (2026-11-27 00:38 UTC):
  - **`getRemittanceHeaders`:** 50 rows dated 2026-10-22 to 2026-11-25. Asked for 90 days, so 50 is probably one page and Phase 1 must page through. 62% of payment amounts are zero.
  - **`getRemittance`:** 3 line items for one payment, with invoice number, type, date, totals, net paid, two breakdown types and related identifiers. Amounts can be negative. Withholding is always zero.
- **Result:** the Deductions Tracker can use the API (spec 12.1). The upload stays as the fallback.

### Assumed
- Each Data Kiosk query finishes in one to two minutes, as in the probe.
- The city grain stays a manageable size over five weeks. The old app notes that geography rows are close to order level.

### Next step
- Merge (auto). Then Lesley runs `amazon:history-grab` on the server by Saturday 2026-11-28 UTC and sends back `manifest.json`.
- Then step 3, the platform.

## 2026-11-26: Amazon probe results

### What changed
- **The probe ran on the server** at 2026-11-26 15:16 UTC, covering all 25 capabilities. Earlier the same day, a run with `--only=report.traffic` also passed. Data Kiosk product availability was rate limited in the full run and passed on its own at 23:51 UTC.
- **Results:** 21 pass, 1 empty, 1 fail, 1 role missing, 1 skipped. They are in the server's `amazon_capabilities` table and in `summary.json`. The summary is not committed.
- **First deploy confirmed:** the site serves the placeholder home page. `APP_KEY` was generated on the server with `key:generate --force`.
- No code changed.

### Test status
Unchanged: 40 tests passing.

### Verified live on the account
**Passed:**
- Vendor reports:
  - weekly inventory, both views
  - weekly traffic
  - net PPM
  - promotions
  - all three real-time reports
  - Brand Analytics market basket and search terms (search terms checked for readiness only, not downloaded)
- Data Kiosk:
  - daily grain
  - orders
  - sourcing in both views
  - forecasting
  - customer returns
  - grouping by vendor code
- Other APIs:
  - Vendor Orders
  - seller marketplace participations
  - seller offers on Amazon.ca

**`procurableProductOOS` works under `sourcing`.** This settles the old app's 2026-08-27 failure: the field lives in `Sourcing`, not `ProductAvailability`.

**Inventory report.** All the extra fields the spec wanted return data in the manufacturing view:
- open PO units
- aged 90+ day units
- unhealthy units
- confirmation rate
- receive fill rate
- lead time
- unfilled customer ordered units

Differences between views and fields:
- The sourcing view leaves both out-of-stock rates and unfilled units empty, so collectors use the manufacturing view.
- `uft` is empty in both views.
- `procurableProductOutOfStockRate` and `sourceableProductOutOfStockRate` are 0–1 fractions.

**Value ranges to allow for:**
- `receiveFillRate` reaches 2, so it must not be capped at 1.
- `sellThroughRate` runs from about −0.04 to 3.5.
- These can be negative:
  - `openPurchaseOrderUnits` and Data Kiosk `openPurchaseOrderQuantity`
  - Data Kiosk ordered units and ordered revenue
  - real-time ordered units and revenue
  - net PPM
- Data Kiosk `overallVendorLeadTime` matches the report's `averageVendorLeadTimeDays`. Both run 0 to 136.83 days.

**Data Kiosk:**
- **Daily grain** works. The latest day was 3 days before the run. One row in 1,249 had no ASIN.
- **Forecasting** returns only the current forecast, 48 weeks per ASIN, whatever date range is asked for. Past forecasts can't be fetched later, so they must be saved every week, as the old app's `mkt_amazon_forecast_snapshots` does.
- **Vendor codes.** Grouping by vendor code returns Z3091, GQ8J9 and `UNKNO`. `UNKNO` was 99 of 500 rows: shipped units Amazon doesn't attribute to either code. Totals per ASIN must include it.
- **History limit.** Amazon refuses any start date more than two years back ("Start date must be no more than two years ago"). The window moves forward every week.

**Vendor Orders.** Both vendor codes come back under one authorization (D9 confirmed). There were at least 100 purchase orders in 60 days; the probe read only the first page.

**Seller token:**
- It participates in 7 marketplaces, Amazon.ca among them, so D8 is confirmed.
- One marketplace reports `hasSuspendedListings: true`.

### Not passed
| Capability | Result | Meaning |
| --- | --- | --- |
| Finance Remittance headers | 403 Unauthorized | The app lacks the Finance and Accounting role. The spec expected this (section 8). |
| Finance Remittance detail | skipped | It needs an ID from the headers call. |
| Data Kiosk 2023 history | fail | The two-year limit. |
| Coupon performance report | empty | The report works, but there were no coupons in 12 months. |

### Product availability (re-run, verified live)
- 648 rows, 162 ASINs, 4 weeks. No fields rejected.
- **`sourceableROOS` is a 0–1 fraction:** range 0 to 1, zero on 91% of rows. The old code's unverified assumption was right.
- **`ultraFastTrack` is 0 on every row,** so it carries no signal for this account.
- **In-transit inventory works.** `sellableInTransitInventory` and `unsellableInTransitInventory` are filled on 80% of rows, the same rows as on-hand inventory.
- `sellThroughRate` matches the inventory report: −0.04 to 3.5.

### Assumed
- `UNKNO` is Amazon's placeholder for an unattributed vendor code. Not confirmed with Amazon.
- The vendor-code query returned exactly 500 rows. That's probably chance; Phase 1 compares its totals with the ASIN-only query.

### Probe quirk
In `summary.json`, when an object such as `shippedOrders` is null on some rows, its own entry shows `empty_rate: 1`. The rates on its child fields are the accurate ones. This affects nothing outside the summary.

### Open questions for Lesley
1. **Finance and Accounting role.** Lesley wants it (2026-11-26). The app's role list (Listing Optimizer) doesn't offer it under Vendors or Sellers, so the developer profile has to request it from Amazon first. Then:
   - tick it on the app
   - re-authorize the vendor account, which issues a new vendor refresh token
   - put that token in both apps' `.env`
   - re-run the two Finance Remittance checks

   Until then, the Deductions Tracker uses the remittance upload (spec 12.1).
2. **History before 2024-12-29.** The old database's weekly data starts on 2024-12-29. Data Kiosk can still return:
   - the four weeks from 2024-12-01 to 2024-12-28, the run-up to Christmas 2024
   - Black Friday and Cyber Monday 2024, at daily grain only, for a few more days

   The two-year limit drops a day each day. The first of those weeks goes on 2026-12-01 and the last in late December 2026. Grabbing them needs a small one-off read-only command that saves the raw documents for Phase 1.
3. **Suspended listings:** answered. They are on the Amazon.ca seller account, which BioSteel doesn't really use (Canada sells through Vendor Central, the US through Seller Central). No action needed.

### Next step
- Lesley requests the Finance and Accounting role.
- Decide on the December 2024 history grab (question 2).
- Then step 3, the platform.

## 2026-11-25: auto-merge

### What changed
- **New workflow,** `.github/workflows/auto-merge.yml` (PR #2, merged by hand). When CI passes on a pull request, it merges the pull request with a merge commit and deletes the branch. Plesk then deploys `main` as usual.
- **When it doesn't merge:**
  - the pull request is a draft
  - it has the `hold` label
  - its branch has moved past the commit CI tested
  - it comes from a fork
- **Step 2 went straight to `main`** (commit `fac9861`) without a pull request, so the probe is already deployed.
- **README** has an "Auto-merge" note under Tests.

### Test status
No application code changed. CI passed on PR #2.

### Verified
- PR #2 was merged by hand. A `workflow_run` workflow only runs from the copy on `main`, so it can't merge the pull request that adds it. **Verified live.**
- This entry's pull request is the first one auto-merge should handle. **Assumed** until it merges itself.

### From docs
- Merges made with `GITHUB_TOKEN` don't start other workflows, so CI doesn't run again on `main` after a merge. Repository webhooks still fire, so the Plesk deploy still runs.

### Next step
Lesley runs `amazon:probe` on the server (README "One-time commands") and sends back `summary.json`.

## 2026-11-25: step 2, Amazon capability probe

### What changed
Branch `phase-0/amazon-probe`:
- **Ported unchanged** from the old app:
  - `App\Services\Amazon\SpApiClient`
  - `App\Services\AmazonListings\ListingChannel`
  - the `sp_api` config block, plus `vendor_codes` (D9)
  - `SpApiClientTest`, which passes all 12 tests unchanged, including with `Http::preventStrayRequests()` on
- **New registry:** the `amazon_capabilities` table and the `AmazonCapability` model, with `isUsable()` and `fieldReturned()` for later collectors.
- **The `amazon:probe` command** (`app/Amazon/Probe/`) tries 25 capabilities: 11 reports, 9 Data Kiosk field groups, Finance Remittance headers and detail, Vendor Orders per vendor code, seller marketplace participations, and seller offers on Amazon.ca. It:
  - submits everything first, then polls every 30 s for up to 45 min
  - resubmits a Data Kiosk query once without the fields Amazon rejected
  - retries once after a 429
- **Read-only by construction.** `ProbeClient` refuses every non-GET except creating a report or a Data Kiosk query, before anything is sent. A test proves `patchListing()` sends nothing.
- **Output rules.** The summary describes fields without values:
  - type, how often empty or zero, and whether any are negative
  - ranges only for rate-like fields, and dates
  - counts per value only for currency, vendor code and marketplace
  - Amazon error messages masked for ASINs, long IDs and the `--asin` value

### Test status
40 tests, 126 assertions, all passing on SQLite and on local MariaDB 10.11.14 (parallel). Pint clean. The probe has not run against Amazon yet.

### From docs (Amazon's public models, read 2026-11-25), not yet verified on this account
- Data Kiosk field names come from `schemas/data-kiosk/analytics_vendorAnalytics_2024_09_30.graphql`. It explains the old app's 2026-08-27 failure: `procurableProductOOS` exists, but in the `Sourcing` group, not `ProductAvailability`, where the old query asked for it. The probe requests it under `sourcing`.
- The schema has `groupByKey.vendorCode`, which is how the probe checks both vendor codes.
- `ProductAvailability` also has `sellableInTransitInventory` and `unhealthyInventory`.
- Report options and row fields come from `schemas/reports/*.json`. The inventory report has `openPurchaseOrderUnits`, `aged90PlusDaysSellableInventoryUnits`, `unhealthyInventoryUnits`, `vendorConfirmationRate` and `averageVendorLeadTimeDays`.
- The Finance Remittance API exists as `financeRemittance-2026-03-17`, with `getRemittanceHeaders` and `getRemittance`.

### Assumed
- Vendor reports lag about three days, so the probe's weekly window ends on the last Saturday at least three days back.
- The real-time report options (`currencyCode` for sales, none for inventory and traffic) follow the schemas. A wrong option shows up as `fail` with Amazon's message.

### Old app's SP-API schedule (from the local restore, UTC)
- **Daily:** `amazon:vendor-sales-sync` 04:00, `stock-forecast:run` 05:00, `po:snapshot` 06:00, `listings:audit-run` 08:00.
- **Sunday:** `geo`, `mkt`, `nrp`, `vc-traffic` and `cdq` run from 00:00 to 05:15.
- So the probe should run on a weekday between 10:00 and 22:00 UTC.

### Next step
Merge, deploy, then Lesley runs the probe on the server and sends back `summary.json`.

## 2026-11-25: step 1, skeleton

### What changed
Branch `phase-0/skeleton`:
- **App:** Laravel 13.44.1 on PHP 8.4 (`"php": "^8.4"`), with ParaTest and Pint. Tailwind was removed; styling arrives with the platform and the Redesign.
- **`legacy` connection** in `config/database.php`, for the old `tools_db`. It defaults to the `tools_legacy_ro` user. `phpunit.xml` forces it to in-memory SQLite.
- **`TOOLS_EXTERNAL_WRITES` switch:** `config/tools.php` and `App\Support\ExternalWrites`. Only a real `true` turns writes on, and tests force it off.
- **`Tests\TestCase`** turns on `Http::preventStrayRequests()`, so a test fails on any unfaked request.
- **Home page:** the starter welcome page is replaced with a plain "Coachwood Tools" page. It loads no Vite assets.
- **CI** (`.github/workflows/ci.yml`): Pint, the Vite build, and the suite on SQLite and on MariaDB 10.11.14.
- **Docs:** `README.md` covers setup, tests and the Plesk deploy steps. `CLAUDE.md` carries the working rules.
- **Plan change.** Ported code keeps its old namespaces so its tests carry over unchanged. Domain folders (spec 6.2) start with Phase 1 code. Recorded in `docs/phase-0-plan.md`.

### Test status
9 tests, 22 assertions. All pass:
- on SQLite, serial and parallel
- on local MariaDB 10.11.14, serial and parallel

Pint is clean and `npm run build` succeeds.

### Verified
- On the local restore, the `tools_legacy_ro` user (`SELECT` on `tools_db`) gets error 1142 when it tries `CREATE TABLE`. **Verified locally.** The same grant must be set on the server.
- CI has not run yet. It runs when the branch is pushed.

### From Lesley
- The old site's Plesk deploy actions run in this order: Composer install, `npm ci`, `npm run build`, `migrate --force`, `storage:link`, `optimize`. Each one first puts `/opt/plesk/node/26/bin` and `/opt/plesk/php/8.3/bin` on PATH.
- `README.md` copies them for the new site with PHP 8.4 in place of 8.3. CI builds with Node 26 to match the server.

### Next step
Lesley prepares the server (README "Deploying") and merges. The first deploy proves the pipeline. Then step 2: `amazon:probe`.

## 2026-11-25: Phase 0 plan approved

### What changed
- Lesley approved `docs/phase-0-plan.md` and answered its six questions; recorded in `docs/decisions.md`.
- Bugs in ported code are now fixed as found, not ported unchanged. `docs/found-issues.md` marks 25 as `to fix` and 2 as `needs input`:
  - #3: the confirmed Canadian Protein thresholds
  - #6: what reactivating a tool should restore
- Cutover now registers the Shopify webhooks at the new hostname after the final sync.

### Test status
No code yet. Unchanged from 2026-11-24.

### Verified
- The OAuth callbacks the new hostname needs in Google Cloud are `/auth/google/callback` and `/admin/settings/mail/callback`. **From code**, old app `routes/auth.php` and `routes/admin.php`.
- The old app ignores `public/build`, so assets are built on the server by the Plesk deploy actions. **From code.**

### Next step
Step 1, the skeleton, as the first pull request.

## 2026-11-24: brief review, decisions and Phase 0 plan

### What changed
- Reviewed the brief against the spec and the old code. Lesley answered the open questions; they are recorded in `docs/decisions.md`. The main ones:
  - the Zendesk sidebar is dropped
  - one cutover at the end
  - the probe goes in the new app
  - both vendor codes are in scope
- Added:
  - `docs/build-spec.md`, exported from the spec doc
  - `docs/decisions.md`
  - `docs/server.env.example`, the production `.env` template
  - `docs/found-issues.md`, 27 issues in the old code, all open
  - `docs/phase-0-plan.md`, a draft awaiting approval
- No application code yet.

### Test status
- Old app, run on a copy with SQLite: 1,296 tests, 1,296 passed, 3,411 assertions, 46 s (**verified**).
- The old app has no ParaTest, so `php artisan test --parallel` fails there.
- About 694 of these tests belong to the Phase 0 tools and platform. That count comes from reading the test files.

### Verified against real data
Checked on a local restore of the 2026-11-24 production export (MariaDB 10.11.14, 147 tables).

| Data | History |
| --- | --- |
| `nrp_cost_current` and `geo_sales_current` | 98 weekly periods, 2024-12-29 to 2026-11-14 |
| `mkt_amazon_forecast_snapshots` | 14 generation dates, 2026-08-16 to 2026-11-15 |
| Largest restored tables | `asp_sales_lines` 1.43M rows, `geo_sales_snapshots` 1.26M |

- The restore leaves out the `inventory_snapshots` rows and the cache, session, job and credential tables.
- The old app's `routes/console.php` queries `scheduled_tasks` on every artisan start, so artisan fails without a database connection.

### From reading code (not executed)
Inventories of the platform and the ten port-unchanged tools are summarised in `docs/phase-0-plan.md` section 5. Coupling found:
- Four ported tools read `products`, which the Price Monitor (rebuilt later) maintains.
- CDQ reads `vc_traffic_current`.
- Team Sponsorship's `Order` model is needed by App Stats.
- The Combined Shipping GraphQL client is needed by the ASP Tracker.

### Incident: tokens exposed during the first restore
- **What happened.** The first restore attempt filtered out only the first line of multi-line `INSERT` statements. The orphaned `cache` rows failed, and the database client echoed them into a local log.
- **What was exposed.** Part of that log was printed into the working session. It included:
  - a long-lived BioSteel Teams API token
  - short-lived Gmail and SP-API access tokens
  - two staff email addresses
- **What was done.** Lesley was told the same day.
  - The restore was re-run with whole statements skipped and error lines cut to 160 characters.
  - The BioSteel Teams token needs revoking by whoever runs that API.
  - Lesley removes the two local files that hold the values.
- **Lesson.** Treat the production export as a secret. Filter dumps by whole statements, and never print a database client's error output unclipped.

### Open questions for Lesley
These are in `docs/phase-0-plan.md` section 8, each with the default built to:
1. cutover through the old hostname
2. no extra webhooks during shadow running
3. syncing every tool at cutover
4. porting found issues unchanged
5. shadow Anthropic spend
6. where products are edited before Phase 1

### Next step
Lesley approves or amends `docs/phase-0-plan.md`. Then step 1, the skeleton, as the first pull request.
