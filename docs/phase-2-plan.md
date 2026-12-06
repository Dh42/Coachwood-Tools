# Phase 2 plan: Pricing Intelligence

Status: **approved by Lesley on 2026-11-29,** with the answers in section 9.

**Changed 2026-11-29 after step 3** (decision "Phase 2 narrowed, and a faster way of working"):
- Step 5 collects seller IDs only.
- Step 6 (retailer prices) moves after Phase 2.
- Steps 4, 5, 7 and 8 were built in one pass.

Gate item 3 ("Retailers") is dropped. Steps 1 to 5, 7 and 8 are built; what remains is the gate (section 7).

**Step 6 built 2026-12-03,** with attribution version `a2`: see `docs/phase-2-step-6-plan.md`.

Phase 2 replaces the Amazon.ca Price Monitor with Pricing Intelligence (build spec section 10). The old monitor reports each product's state once a day. Pricing Intelligence keeps that view and adds four things:
- every Amazon price change recorded as an event
- the other sellers on BioSteel's listings
- retailer prices (Costco, BioSteel's own Shopify store, and anything entered by hand)
- for each event, the evidence for what Amazon may have matched

Phase 2 doesn't depend on Phase 1 (spec section 13), and it addresses the top business problem: why Amazon dropped a price.

Sources:
- `docs/build-spec.md` sections 10, 13 and 14.2, and Appendices A and B
- `docs/decisions.md`
- the old code at `~/PhpstormProjects/CompanyTools` (`app/Services/PriceMonitor`, `PriceMonitorScanCommand`, `PriceMonitorNearCostAlertCommand`, the four Price Monitor controllers)
- the probe results (context entry 2026-11-26)
- counts from the local restored copy (counts only)

## 1. What has changed since the spec was written

| Spec says | Now | Source |
| --- | --- | --- |
| Costco value guard (10.6), with a 20% check and a banner | **Dropped.** Costco is one retailer in price tracking, with no value check | Decision 2026-11-24 (D3) |
| Costco prices are compared with Amazon's through product matches (10.5) | **Costco's three products are exclusive,** so none matches an Amazon product. The Costco table is tracked on its own, and plays no part in attribution | Lesley, 2026-11-29 |
| Other sellers' offers come from the page collector (10.2). Seller pricing APIs aren't available to a vendor account | **The seller token's offers API works on Amazon.ca.** Probe capability `api.seller_offers_ca` passed for one ASIN. Offers come from SP-API instead of extra page loads (answer 2) | Probe, verified live 2026-11-26 |
| Funded promotions come from Deal Funding records or the promotion reports | **The old `deal_funding_asks` table is empty.** The promotions report passed the probe, but loading it is Phase 1 and Phase 4 work. In Phase 2 the evidence of a promotion is the deal badge and coupon text on the page itself (section 4, step 6) | Local copy; probe |
| "At the gate, disable the old scan task and enable the new one" (14.2) | **Five tools still in the old app read `price_checks`.** If the old app stops scanning, they go stale until Phase 3. So the old app keeps scanning until the end of Phase 3 (section 6) | Old code, `[C]`; Lesley, 2026-11-29 |
| Products are edited in the Price Monitor's products page | **Products are edited in the old app until Phase 1.** The new app copies them across with `legacy:import-products` | Decision 2026-11-25 |

## 2. What exists today

- **Old scan:** `price-monitor:scan` runs every two hours. It builds one queue a day, of every active product × four provinces, and stops once the day's queue is done. It has a 25-minute cap per run and stops after 5 blocked pages in a row `[C]`.
  - **History:** 52,360 `price_checks` rows from 2026-08-16 to 2026-11-25, in 102 runs, all complete (local copy).
  - **Active products:** 132, so about 528 pages a day.
- **Old statuses:** `ok`, `discounted`, `belowcost`, `nooffer`, `blocked`, `nodata`. A failed fetch and a parser miss are both stored as `nooffer` (Appendix B).
  - **The seller column tells them apart:** `Fetch failed`, `Unavailable`, `No buy box`, `Bot check`, or a seller's name. So the history can be split into the new statuses on import.
- **Old alert:** `price-monitor:near-cost-alert` runs daily at 07:00 Toronto time. Recipients and categories are set in Alert settings, and there is a test-send box. The alert lists the products in each chosen category from the latest completed run.
- **Other old tools that read `price_checks` or `scan_runs`:**
  - VC Birdseye (latest run's average, minimum and maximum price)
  - Deal Funding (Amazon.ca prices)
  - Marketplace Forecast (below-cost list)
  - Geo Sales (latest prices)
  - the PPM watchlist tests

  All five are Phase 3 rebuilds.
- **New app:** no pricing tables yet. It already has:
  - `products`, copied from the old app
  - `SpApiClient`, with the vendor and seller tokens
  - the BioSteel and Canadian Protein Shopify clients (ASP Tracker)
  - the scheduler and Gmail
  - the cutover commands

## 3. Order of work

Lowest risk first. Nothing is scraped from the new app until step 8, and step 8's switch happens at the end of Phase 3 (section 6).

| Step | Work | Calls outside | Tests carried over |
| --- | --- | --- | --- |
| 1 | Saved pages and the collector: a one-off capture command, the scraper ported verbatim, parser tests on saved pages, then split statuses and the new fields | Capture only: about 15 Amazon.ca pages and 15 offer calls, once, on the server | 14 (`CheckEvaluatorTest`, `DeliveryDateParserTest`) |
| 2 | Observations and the history import: `price_observations` and the scan tables; `legacy:import-price-monitor`, run hourly while the old app scans; `compare:price-monitor` | No | 0 |
| 3 | The ported pages on the new tables: dashboard by province, trends, CSV export, alert settings; the near-cost alert in shadow | Emails to Lesley only | 41 (`PriceMonitorTest` 8, `CategorizerTest` 13, `PriceMonitorAlertSettingsTest` 15, `PriceMonitorScanCommandTest` 5) |
| 4 | Price events: open, deepen and close; the 30-day median; replay over the imported history; events list and product timeline | No | 0 |
| 5 | Offers on BioSteel listings: the SP-API offers collector, `offer_observations`, the other-sellers page | SP-API reads (seller token) | 0 |
| 6 | Retailer prices and matching: `RetailPriceProvider` with Costco, Shopify and manual/CSV providers; listings and matches; match review | Shopify reads | 0 |
| 7 | Attribution and alerts: candidates and strength on each event, event detail, change-based emails, the daily digest, parser health | Emails to Lesley only | 11 (`PriceMonitorNearCostAlertCommandTest`) |
| 8 | Scan tiers and the switch: tiered scanning under a daily request ceiling, then the old scan off and the new one on, in one change | Amazon.ca pages | 0 |
| 9 | Gate (section 7) | | |

That makes 66 of the old Price Monitor's 93 tests. The other 27 cover the products page and the product imports, which stay in the old app until Phase 1: `PriceMonitorProductImportTest`, `MrpCogsImporterTest`, `VendorCentralCatalogImportParserTest`, and the 5 product cases in `PriceMonitorTest`.

Each step goes to `main` (decision 2026-12-02) with:
- its tests
- its registration migration, where it adds a tool or task
- its `docs/context.md` entry

## 4. The steps

### Step 1: saved pages and the collector

- **`pricing:capture-fixtures`** is one-off and read-only, and Lesley runs it on the server. It fetches the product pages of about 15 named ASINs, once each, with the Ontario cookie. It aims to cover:
  - Amazon.ca selling
  - a third-party seller in the buy box
  - no buy box
  - unavailable
  - a deal badge
  - a coupon
  - Subscribe & Save
  - a strikethrough list price
  - and, if one turns up, a bot-check page

  It also saves the offers API response for the same ASINs. The cookie handshake isn't saved: its response is the session itself.
  - **Cleaning:** the command strips cookies, session IDs and CSRF tokens before saving.
  - **Fixtures:** pages are public, so the cleaned files become test fixtures, committed. Raw files stay on the server.
- **Port `AmazonScraperProvider` verbatim** (spec 10.1): XPaths, cookie handshake with three retries, bot-check strings, user agents, wave size and delays. Also port `CheckEvaluator` and `DeliveryDateParser` with their tests. Then add a parser test per saved page.
- **Then change, with tests that fail first:**
  - **Statuses:** `ok`, `no_offer`, `unavailable`, `fetch_failed`, `parse_failed`, `blocked`. The price judgements (discounted, below cost, near cost) become flags beside the status, not statuses.
  - **New fields,** nullable and best effort: coupon text, deal badge, Subscribe & Save price, availability text.

### Step 2: observations and the history import

- **Tables** (spec 7.4): `price_observations`, plus `scan_runs`, `scan_queue`, `provinces` (seeded with ON, BC, AB, QC) and `province_cookies`.
  - Each observation also keeps `legacy_id`, the old `price_checks` ID.
  - Each scan run gets `source` (`old_app`, `new_app`) and `tier`.
- **`legacy:import-price-monitor`:**
  - It copies `scan_runs` and `price_checks` incrementally, by ID, mapping each old row to the new statuses through its seller column (section 2). It also copies the alert recipients and settings.
  - It is idempotent and runs in chunks.
  - It runs hourly while the old app scans, so the new pages and events stay current, and it is in `legacy:sync`.
- **`compare:price-monitor`:** for a fixed set of past runs, it compares what both apps compute: counts per status and per category, flagged rows, and the latest run used. It prints counts and hashes only.
- **Retention:** observations are kept 3 years `[A]`. `pricing:prune` deletes older ones in batches. The data is about 190,000 rows a year now, and about 260,000 with tier A.

### Step 3: the ported pages

- **Routes:** the tool becomes **Pricing Intelligence** at `/tools/pricing-intelligence`. `/tools/price-monitor/*` redirects, and `tool.price-monitor` access is mapped on import, as Lost Sales was (answer 6).
- **Ported pages:** dashboard by province (tally, flagged rows, CSV export), trends with drilldown, and alert settings (recipients, categories, send time, test send). The products page stays in the old app until Phase 1. Here, a read-only product list links to the old page.
- **Near-cost alert:** `price-monitor:near-cost-alert` is ported, but stays off here until the move: the old app still sends it to the same recipients, and the platform import would otherwise switch it on. The page's "Send test" sends what it would contain to one address. (Changed while building step 3; the plan first said it would go to Lesley only.)
- **The run used:** every page and email says which run it used, and whether that run was complete, throttled or partial (Appendix B).

### Step 4: price events

- **Event rules** (spec 10.7):
  - **Open:** a fall of at least 2% is logged. It alerts at 8% in 24 hours, or 10% against the product's 30-day median `[A]`.
  - **Interval:** each event stores the last time the old price was seen and the first time the new price was seen.
  - **Deepen** on a further fall. **Close** within 2% of the prior median, or after a maximum age `[A: 60 days]`.
  - **Scope:** per province, plus an "all provinces" event when every province moved.
  - **Parameters:** thresholds are parameters with defaults, versioned with `effective_from`. Each event stores its `algorithm_version`.
- **Observations that don't count:** only `ok` observations open, deepen or close an event. A failed fetch, a parser miss, a block or "unavailable" never reads as a price change.
- **`pricing:events-rebuild`** replays the history from scratch. It is how the gate's replay is run, and how a rule change is applied.
- **Pages:** an events list (filters for open, closed, depth and product) and a product price timeline (Chart.js, one series per province, events shaded).
- **Demand events:** spec 10.7 says each event also writes a `demand_events` row for the forecast. That table belongs to Phase 3, which can read `price_events` directly, so Phase 2 doesn't create it.

### Step 5: offers on BioSteel listings

- **`pricing:offers-scan`** calls Product Pricing `getItemOffers` on Amazon.ca with the seller token. It is read-only and goes through `SpApiClient`'s existing retry and backoff.
  - **Fields:** seller ID, price, shipping, fulfilment (FBA or merchant), buy-box winner, and whether the seller is Amazon.
  - **Storage:** `offer_observations` (spec 7.4).
  - **Rate:** the documented limit is 0.5 requests a second `[D]`, so about 5 minutes for every active ASIN.
  - **Schedule:** tier A daily, the rest twice a week (spec 10.3).
- **Seller names:** the API gives seller IDs, not names `[D]`. A small `amazon_sellers` table maps an ID to a name. Names are filled by hand from the seller page, or from the buy-box seller name the scraper already reads.
- **Page:** other sellers on a listing. It shows the current offers, each one's history, and when a third-party offer was at or below Amazon's price.
- **Before building:** the step starts by checking the saved offers responses. The probe passed for one ASIN only. If the API doesn't list Amazon's own offer, or leaves out fields this needs, the step stops and asks.

### Step 6: retailer prices and matching

- **Tables** (spec 7.3, 7.4):
  - `retailer_listings`
  - `retailer_product_matches`, with the classes exact, equivalent pack and related. An equivalent-pack match also stores the pack ratio the person verified, such as 0.5 for a 12-pack against Amazon's 24. Phase 1's unit specs replace the ratio.
  - `retailer_price_observations`, with provider, evidence type, URL and who entered it
  - `product_unit_specs` waits for Phase 1. The only matches in Phase 2 are BioSteel Shopify variants, and a person verifies each one.
- **Providers** (`RetailPriceProvider`):
  - **Costco:** Lesley maintains it, with an edit screen and a CSV import. There are three products, all exclusive to Costco, so they have no matches.
    - It holds item number, pack, warehouse regular price, warehouse promotion price and dates, and the Costco.ca price.
    - Warehouse and Costco.ca prices are stored separately.
    - There is no value check (D3).
  - **Shopify:** BioSteel only for now, and read-only. It reads each variant's price and compare-at price through the ASP Tracker's client. A person matches variants to ASINs on the match review page, helped by the variant's SKU and barcode. The step first checks that the store's app can read products. The Canadian Protein store can be added later the same way.
  - **Manual and CSV:** any retailer. Each entry needs a URL or a screenshot as evidence.
- **Match review page:** probable matches wait for a person. Only verified exact and equivalent-pack matches are used in attribution. Related matches are shown as context, never as an alert.

### Step 7: attribution and alerts

- **Candidates for each event** (spec 10.8). The engine checks them in order and keeps every one that qualifies:
  1. **Promotion on the page:** a deal badge or coupon seen on the product page in the event's window. Promotion reports join in Phase 4.
  2. **Another seller** on the listing at or below Amazon's new price, seen in the 48 hours before the event.
  3. **An exact-match retailer price** within the larger of $0.50 or 2% of Amazon's new price, observed before the event and at most 72 hours earlier.
  4. **An equivalent-pack retailer price** that matches per unit, through the match's pack ratio.
  5. **Aged inventory:** waits for Phase 1's inventory facts. It is shown as "not checked", not left out silently.
  6. **Unknown.**

  Each candidate is marked strong, moderate or weak, using the spec's table. The wording is "consistent with", never "caused by", and no probabilities are shown.
- **Event detail page:** the price interval, depth, the candidates with their evidence and how old each observation was, and the algorithm version.
- **Alerts** (spec 10.9):
  - **Change emails:** sent when an event opens, deepens or closes.
  - **Daily digest:** keeps the state view, with days in state for each product.
  - **The run used:** each email names the run it used and says if it was throttled or incomplete.
  - **Recipients, categories and send time** stay admin-editable.
- **Parser health:** if more than 30% `[A]` of a run is `parse_failed` or `no_offer`, the run is marked suspect and Lesley is emailed. The Data Reliability page comes in Phase 1 and picks this up.

### Step 8: scan tiers and the switch

- **`pricing:scan`:**
  - **Tier A:** the top 30 ASINs by trailing 90-day revenue, Ontario only, every 4 hours `[A]`.
  - **Tier B:** every active ASIN, in all four provinces, daily.
  - It works inside one daily request ceiling `[A: 800 pages]`, and keeps the 25-minute cap, the resume-from-queue behaviour and the 5-block stop.
  - Revenue for the ranking comes through an interface. Until Phase 1 it reads the old app's sales through the read-only `legacy` connection, and Phase 1 swaps in the new fact tables.
- **Volume:** about 708 pages a day, against 528 today (+34%).
- **The switch:** it runs as a cutover group, `pricing`:
  - It covers the tool, the `price-monitor:` and `pricing:` tasks, the import, and the comparison.
  - `cutover:move pricing` runs after the old app's scan task and tool are switched off.
  - In the same change, the new scan task is switched on.
  - Rollback is `cutover:undo pricing`, then the old task back on.
- **When:** tiers and the cutover group are built in Phase 2 and tested on saved pages. The switch itself happens at the end of Phase 3 (section 6).

## 5. Rules for every step

1. **Tests first,** as in Phase 0: the old tests carry over unchanged unless a name, URL or bug fix changes them, and each change is called out.
2. **No live requests from development.** Parsers are built on saved pages only (spec 16, rule 10). Nothing loops against Amazon.ca to test.
3. **Every outside call is a read.** Phase 2 writes nothing to Amazon, Shopify or anyone else. The only things sent are emails, and before the move they go to Lesley only.
4. **Dashboards never fetch.** Viewing a page never triggers a scrape or an API call.
5. **Thresholds are parameters** with defaults, versioned where they judge an event. Starting values are marked `[A]` here.
6. **Large-table queries** get an index that fits, checked with `EXPLAIN` on MariaDB. Long commands are tested under the server's 256M memory limit.
7. **Five page states:** every page handles loading, empty, complete, partial and error, shows how fresh its data is, and has a tutorial.

## 6. The scanner switch and the old tools

Only one app may scrape Amazon.ca (spec 4, rule 6), because both apps share one IP address. Today that is the old app.

Five tools still in the old app read its `price_checks`: VC Birdseye, Deal Funding, Marketplace Forecast, Geo Sales and the PPM watchlist. The new app can't write to the old database. So once the old scan stops, those five show prices frozen at the day of the switch, until Phase 3 rebuilds them on the new tables.

**Decided (Lesley, 2026-11-29): switch at the end of Phase 3, not at Phase 2's gate.**
- **Until then:** the old app keeps scanning, and Pricing Intelligence runs on its copied observations (step 2). Events, offers, retailer prices, attribution and alerts all work, on daily data. The new scanner is built and tested on saved pages, ready to switch on.
- **What waits:** only tier A's 4-hourly scans.
- **Phase 2's gate** then reads "only one app is scraping: the old one".

**Not chosen: switch at Phase 2's gate.**
- **Gained:** tier A's 4-hourly data from then on.
- **Cost:** the five old tools' prices freeze until Phase 3. They would need a banner, or staff told not to rely on them.

## 7. Phase 2 gate

From spec section 13, adjusted for the decisions above:

1. **Tests:** the 66 carried-over tests pass, and the parser tests pass on every saved page.
2. **Replay:** replaying the copied history (2026-08-16 onwards) produces events Lesley reviews as sensible. The review uses a list of events with depth, interval and candidates, and the counts by threshold.
3. ~~**Retailers**~~: after Phase 2 (decision 2026-11-29).
4. **Shadow alerts:** two weeks of shadow alerts are reviewed, and the thresholds tuned.
5. **Comparison:** `compare:price-monitor` matches the old app's dashboard figures for the same runs.
6. **One scraper:** only one app is scraping (section 6).

## 8. Not in Phase 2

- **Automated retailer collectors:** after D1, which needs counsel.
- **Promotion and coupon reports, and Deal Funding records:** Phase 4, with promotion actuals.
- **The Data Reliability page:** Phase 1. Phase 2 emails parser-health failures instead.
- **The aged-inventory candidate:** Phase 1.
- **`demand_events`:** Phase 3.
- **Product unit specs:** Phase 1.

## 9. Answers from Lesley (2026-11-29)

| Question | Answer |
| --- | --- |
| 1. When the scanner switches | At the end of Phase 3. The old app keeps scanning until then (section 6) |
| 2. Offers from SP-API | Yes, with the seller token. Seller names are mapped by hand |
| 3. Saved pages | Yes: `pricing:capture-fixtures` may fetch about 15 Amazon.ca pages once, on the server, and the cleaned copies are committed as fixtures |
| 4. Costco | Lesley keeps the table current. There are three products |
| 5. Shopify stores | BioSteel only for now |
| 6. Name and address | "Pricing Intelligence" at `/tools/pricing-intelligence`, with the old address redirecting and access carried over |
| 7. Unit specs | Not needed: the Costco products are exclusive, so none matches. Equivalent-pack Shopify matches store a pack ratio instead (step 6) |
| 8. Starting thresholds | Kept: an event logs at 2%, and alerts at 8% in 24 hours or 10% below the 30-day median. Tier A is the top 30 by revenue, every 4 hours. The daily ceiling is 800 pages |
