# Phase 3, batch 3: the sales views

Status: **built in one pass, 2026-11-29** (Lesley: "lets go ahead with the next pahse"). Phase 3 is built in four batches: PO tools, margin, sales views, forecast. Each batch moves from the old app when it's done.

## What is built

| Tool | Route | Ported from | Changes from the old app |
| --- | --- | --- | --- |
| Amazon Sales Trends | `/tools/amazon-sales-tracking` | `ReportController`, `GroupManagementController`, `SalesAggregationService` | Reads weekly and monthly totals rolled up from Phase 1's daily facts (spec 7.2). Weeks now reach back as far as the daily history, about two years |
| Geo Sales Intelligence | `/tools/geo-sales` | `GeoSalesController`, `GeoSalesService`, `geo:snapshot`, `geo:backfill`, `geo:repair-normalization` | **Found issue 45:** revenue in CAD. **B.3:** availability leaves out pages that couldn't be read |

- **Code:** copied under the old namespaces (`App\Services\Geo`, `App\Services\AmazonSalesTracking`, controllers in `Tools\AmazonSalesTracking`). The calculations are unchanged.
- **Tests:** ported, with tests for each change. The ported Sales Trends tests store their old `amazon_vendor_sales` rows through `Tests\Support\SalesRollupRows`.
- **Pages:** restyled onto the new design.

## Sales Trends data

The old app pulled Amazon's weekly and monthly sales report into `amazon_vendor_sales` (`amazon:vendor-sales-sync`). Here, `amazon:rollup-sales` (daily, 10:45 UTC, after the 10:00 daily pull) builds `amazon_sales_rollups` from the daily facts:
- weeks Sunday to Saturday, calendar months, RETAIL in the MANUFACTURING view
- a period only once every day in it is usable in the ledger, so no week is shown short
- each daily run rebuilds the last 10 weeks and two months, which takes Amazon's restatements; `--all` rebuilds everything
- months before the daily history (it starts 2024-11-28) come from Amazon's own monthly report, copied from the old app, so no month the old page had is lost (`source = amazon_report`)

Product groups moved with products and are edited only on Sales Trends > Groups.

## Geo Sales data

Geo keeps its own tables (spec 7.2), the old app's, unchanged.
- **Until the move:** the old app pulls; `legacy:import-geo-sales` (daily, 11:05) copies the lookups, seasonality index and `geo_sales_current`. The current table is copied by pull time, so after the first full copy only new rows move. `geo_sales_snapshots` (the old raw pulls) isn't copied. `geo:snapshot` is registered off, and the platform import keeps it off (`PlatformImporter::DISABLED_UNTIL_CUTOVER`).
- **After the move:** `geo:snapshot` runs Mondays 13:00 UTC. `geo:backfill country_province --restart` and `geo:backfill province_city 2025-01-01 1 --restart` pull the history again in CAD (one month per request for cities keeps each document small).
- **Revenue currency (found issue 45):** the page labels revenue US$ or CA$. A range with both shows no revenue, with a note, until the CAD re-pull finishes.

## Cutover group `sales`

`cutover:move sales` runs `legacy:import-geo-sales`, then `compare:sales-views`:
- Sales Trends: the rollups against the old `amazon_vendor_sales`, per ASIN and period, shipped units, COGS and ordered revenue within 0.5%, for every period both have
- Geo: every copied table, hashed

After the move: switch off `legacy:import-geo-sales` and switch on `geo:snapshot` here; switch off `geo:snapshot` in the old app; run the two CAD backfills.

## Verified locally (restored copy, counts only)

- **Geo import:** 519,154 rows in 58 s at 88 MB under 256M; a second run copied only the 17,193 rows of the latest pull in 2.5 s. Every Geo table matches.
- **Sales Trends:** there are no daily facts on the local copy, so only the months from Amazon's report could be checked: 26 months, 3,121 ASIN-months, all match. The weekly rollups are first checked on the server.

## Defaults used

1. **Weekly and monthly totals from the daily facts** (spec 7.2), not a monthly report pull. If the server comparison shows they don't reconcile with Amazon's report, Sales Trends can read Amazon's report (`amazon_sales_period_reports`) instead with a one-line change.
2. **Availability (B.3):** blocked, failed and unreadable pages are left out of Geo's availability.
