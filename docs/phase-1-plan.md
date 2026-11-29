# Phase 1 plan: Data foundation

Status: **built in one pass, 2026-11-29** (decision 2026-11-29, "a faster way of working"). Lesley said "lets go ahead with finishing phase 1". The defaults below were used without stopping; the open questions are in section 6.

Phase 1 gives every later tool one place to read Amazon data from (build spec sections 6.1, 7.1 to 7.3, 12.3, 12.4 and 13). Nothing in it changes anything on Amazon, and no old tool moves: the old app keeps its own pulls until its tools are rebuilt in Phase 3.

## 1. What is built

| Part | What it is |
| --- | --- |
| Ledger | `amazon_report_requests`, `amazon_ingestion_coverage`, `amazon_fact_revisions`, versioned `ingestion_params` |
| Pipeline | `App\Amazon\Ingestion\IngestionPipeline`: request, store the raw document gzipped with its SHA-256, validate, record coverage, compare with the previous pull, publish each period in one transaction, record revisions |
| Fact tables | `amazon_asin_daily_facts`, `amazon_asin_weekly_metrics`, `amazon_forecast_vintages`, `amazon_po_lines` (and the `amazon_po_lines_latest` view), `amazon_sales_period_reports` (Amazon's own weekly and monthly sales report, kept to reconcile the daily rollups) |
| Sources | Daily sales, daily inventory, Amazon's weekly sales report, weekly costs, weekly traffic, weekly Subscribe & Save, Amazon's forecast, purchase orders, and Data Kiosk daily sales for backfill |
| History | `legacy:import-amazon-data` copies the old app's sales reports, weekly metrics, forecast snapshots and PO lines. `amazon:load-history-grab` loads the December 2024 files saved on the server. `amazon:backfill-daily` fetches Data Kiosk daily sales back to Amazon's two-year limit |
| Catalog | `catalog_asins` (every ASIN any source has returned), `product_unit_specs`, and copies of the old app's product groups. Product family = the "Product Line" dimension |
| Pages | Data Reliability (`/tools/data-reliability`) and Catalog Reconciliation (`/tools/catalog-reconciliation`), with unit spec editing and a CSV upload |
| Gate | `compare:amazon-data --record` runs daily and stores each family's match against the old app. Data Reliability shows the run of passing days |

## 2. Sources and schedule

All times UTC. The old app's SP-API work runs from 00:00 to 08:30, so these start at 10:00 (spec 14.2: stagger).

| Source key | API | Window | Writes | Schedule |
| --- | --- | --- | --- | --- |
| `vendor-sales-daily` | Reports API `GET_VENDOR_SALES_REPORT`, DAY | 14 days ending 3 days ago, in chunks of at most 13 days | daily facts: ordered and shipped units, revenue, COGS, returns | daily 10:00 |
| `vendor-inventory-daily` | Reports API `GET_VENDOR_INVENTORY_REPORT`, DAY | 7 days ending 3 days ago | daily facts: inventory fields | daily 10:20 |
| `purchase-orders` | Vendor Orders, New, Acknowledged and Closed | created in the last 14 days | `amazon_po_lines`, appended | daily 10:40 |
| `amazon-forecast` | Reports API `GET_VENDOR_FORECASTING_REPORT` | current forecast | `amazon_forecast_vintages`, a new revision only when Amazon's numbers change | daily 11:00 (B.1: daily, not weekly) |
| `vendor-sales-weekly` | Reports API `GET_VENDOR_SALES_REPORT`, WEEK | last 6 whole weeks | `amazon_sales_period_reports` | Mondays 11:20 |
| `weekly-costs` | Data Kiosk, the old NRP query | last 5 whole weeks | weekly metrics: costs, ASP, net PPM | Mondays 11:40 |
| `weekly-traffic` | Data Kiosk, the old traffic query | last 5 whole weeks | weekly metrics: glance views, lost featured offer, out-of-stock rate, sell-through | Mondays 12:10 |
| `weekly-subscriptions` | Replenishment `listOfferMetrics` | last 5 whole weeks | weekly metrics: Subscribe & Save | Mondays 12:40 |
| `data-kiosk-daily` | Data Kiosk, DAY | backfill only (`amazon:backfill-daily`) | daily facts: sales fields | manual |

`catalog:refresh` runs at 13:30 and `compare:amazon-data --record` at 14:00.

## 3. Rules the pipeline enforces

- A failed, timed-out or document-less request records `missing` for every period it covered. It never writes zero.
- A request with no rows is accepted only when that family has never had rows; otherwise it is quarantined.
- A day with no rows inside a multi-day document is `missing` (inventory is fragile this way, A.1).
- A period whose unit total moves more than 20% from the last published pull is quarantined, not published, when the old total was at least 50 units. `amazon:ingest-release` publishes it after a person checks it.
- Rows with a currency other than CAD, a date outside the window or the wrong period length are invalid and counted; a period with invalid rows is `partial`.
- Periods ending in the last 7 days are `provisional` (Amazon restates them).
- Each changed published value appends an `amazon_fact_revisions` row.
- `App\Amazon\Ingestion\Coverage::blocking()` lists the periods that are missing, quarantined or never pulled. The Phase 3 forecast must refuse to run on them.
- A source whose capability failed in the probe is skipped and recorded as `missing`.
- Thresholds are in `ingestion_params`, versioned.

## 4. Defaults used (change any of them)

1. **Products stay edited in the old app** until Phase 3 rebuilds its tools, and keep syncing across. Spec 7.3 wants every ASIN in `products`, but the products copy mirrors the old app and would delete rows added here. So every ASIN goes in `catalog_asins` instead, with a link to its product when there is one. `ship_weight_g` and the unit fields live in `product_unit_specs`, keyed by ASIN.
2. **Vendor code.** The sales and inventory reports don't split by vendor code, so facts store `ALL`. Data Kiosk can split them (Z3091, GQ8J9, `UNKNO`) if Phase 3 needs it.
3. **Daily sales come from the Reports API,** the same source as the old app's weekly report, so the gate compares like with like. Data Kiosk is used only to backfill days the Reports API can't reach.
4. **Jobs.** Each source runs as a scheduled command, not a queued job: run history stays in `scheduled_task_runs` (spec 7.1), and a failed run emails admins through the scheduler.
5. **Incidents.** Spec 6.1 says a failed request raises a Data Reliability incident. The `incidents` table is Phase 4, so for now the run fails (email) and the page lists it.
6. **End-of-life candidates** stay with Marketplace Forecast in Phase 3.
7. **The gate's 0.5%** is checked per field on rows the new app pulled itself, for periods older than the 7-day provisional window.
8. **Raw documents** are kept, gzipped, in `storage/app/private/amazon/raw/`. No pruning yet.

## 5. Gate (spec 13)

| Item | How it's checked |
| --- | --- |
| Matched ASIN-period rows agree within 0.5% for 14 consecutive days | `compare:amazon-data --record` daily; Data Reliability shows each family's streak |
| A simulated failed report yields `missing` and blocks the forecast | Test `test_a_failed_request_records_missing_and_blocks_those_periods` |
| A restated value produces a revision row | Test `test_a_restated_value_is_published_with_a_revision_row` |

## 6. Open questions (defaults in use)

1. Default 1: products edited in the old app until Phase 3. Or move product editing here now?
2. Unit specs: who fills them in, and does the CSV layout suit? (Upload columns: `asin, form, flavour, gtin, unit_basis, units_per_pack, total_servings, total_volume_ml, net_weight_g, ship_weight_g`.)
3. Shopify sales history as a seasonal prior (spec 9.2): left for Phase 3, where the forecast uses it.
