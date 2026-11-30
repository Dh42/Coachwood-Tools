# Phase 3, batch 4: the forecast tools

Status: **built in one pass, 2026-11-29**. Scope is set by Lesley's four answers in `docs/decisions.md`, "2026-11-29: Phase 3 batch 4 scope". The new forecast engine, Forecast Accuracy Lab and supply export are batch 5.

## What is built

| Tool | Route | Ported from | Changes from the old app |
| --- | --- | --- | --- |
| PO Forecasting | `/tools/po-forecasting` | `PoForecastController`, `PoForecastService`, `po:forecast-run`, `po:forecast-set-horizon` | Reads this app's data. **B.1:** a run with missing sales days or no inventory saves nothing and fails (found issue 48); every active product gets a row. **Found issue 47:** a -100% velocity modifier no longer crashes the run. **New Shadow tab:** the corrected simulator beside the live one, with the switch |
| Marketplace Forecast | `/tools/marketplace-forecast` | `MarketplaceForecastController`, `MarketplaceForecastService` | Amazon's forecast from `amazon_forecast_vintages` (highest revision of the latest generation). **B.1:** a week split by day across months; the Sales-In run saved by `po:forecast-run`, not on page view; no dead parameters. **Decision:** Sales-In includes bulk buys, with algorithmic, bulk and total per month on the page and in the export |
| Stock Forecast | `/tools/stock-forecast` | `StockForecastController`, `StockForecastService`, `stock-forecast:run` | Reads this app's data. **B.1:** missing sales days, a stale open-PO pull or no inventory saves nothing and fails (found issue 48) |

- **Code:** copied under the old namespaces. The calculations are unchanged apart from the items above.
- **Tests:** the old tests are ported, plus a test for each change. `mkt:snapshot`'s test isn't ported because Phase 1 pulls Amazon's forecast.
- **Pages:** restyled onto the new design.

## Data

`App\Forecast\ForecastInputs` replaces the old tools' SP-API pulls. Nothing in these tools calls Amazon.

| Old pull | Here |
| --- | --- |
| Sales report, chunked by 13 days | Daily facts, ordered units, RETAIL / MANUFACTURING |
| Inventory report, 7 days ending 3 days ago | Daily facts, the freshest sellable on-hand in the same days |
| Open POs (Stock Forecast), live from Vendor Orders | **New:** `amazon:ingest open-purchase-orders` (daily 10:50). It pulls New and Acknowledged POs created in the last 180 days into `amazon_open_po_lines`, replaced each pull. The daily PO snapshot only re-reads 14 days, so its older POs never show as closed. A pull that finds no open POs is quarantined for release on Data Reliability (Phase 1's rule) |
| Amazon's forecast (`mkt:snapshot`, weekly) | Phase 1's `amazon-forecast`, daily, with revisions |

## The corrected PO simulator (shadow)

`po:forecast-run` (Mondays 11:30 UTC, the old weekly cadence) runs the live simulator first, then saves Sales-In, then runs the other simulator as a shadow run. The corrected simulator makes four changes (spec 9.3, changes 1, 2, 3 and 9):
- open POs count toward the starting position
- a predicted order reaches on-hand only after the lead time: Amazon's reported vendor lead time, else 21 days `[A]`
- the overstock check runs on every replenishment day
- the velocity window stops before the 3 unreported days

The Shadow tab compares the latest live and shadow runs per ASIN, and switches the simulator with a reason. Switching saves a new parameter version.

## Cutover group `forecast`

`cutover:move forecast` runs `legacy:import-forecast` and `legacy:import-cost-changes`, then `compare:forecast`:
- **Copied tables:** every one, hashed.
- **PO Forecasting:** the current simulator is rerun here for the day of the old app's latest run that forecast anything. It checks weekly velocity and inventory per ASIN. Rows added for active products with no sales (B.1) are counted apart.
- **Stock Forecast:** rerun here for the old app's latest run with any inventory. It checks average daily sales, inventory and next PO per product, with risk and stock-out date differences counted.
- **Possible old double-count:** reading the old code, its 13-day sales chunks may have counted the days at chunk edges twice. That would be 6 extra days in PO velocity, and Stock Forecast averages about 10% high. Each check says which reading the old figures match, so the server run settles it. This app counts each day once.

**After the move:**
- **Here:** switch off `legacy:import-forecast` and `legacy:import-cost-changes`, and switch on `po:forecast-run` and `stock-forecast:run`.
- **In the old app:** leave `po:forecast-run`, `stock-forecast:run`, `po:snapshot` and `po:classify` on, because its VC Birdseye reads them until Phase 4. `mkt:snapshot` can go off.

## Verified locally (restored copy, counts only)

- **`legacy:import-forecast`:** 7 s and 79 MB under 256M. Every table matches.
- **The recomputed checks:** these can't run locally, because the copy has no daily facts. They report the missing days, counts only.
- **Found issue 48:** in the old app, 2 of the last 6 PO forecast runs and 7 of the last 30 Stock Forecast runs had no inventory for any product. They were saved anyway.

## Defaults used

1. **Lead time:** 21 days `[A]` when Amazon reports none (`po_forecast_params.default_lead_time_days`).
2. **Open-PO freshness:** Stock Forecast refuses a pull older than 30 hours.
3. **Sales-In for a suppressed or unforecast row:** algorithmic blank, bulk still given, total = bulk.
4. **Corrected simulator:** demand while out of stock is lost, and a bulk buy is placed on its expected date and arrives after the lead time.

## Questions (defaults in use)

1. **Lead time default:** is 21 days a reasonable fallback for ASINs where Amazon reports no vendor lead time?
2. **Who receives the Sales-In export?** Its columns change: algorithmic, bulk and total per month.
