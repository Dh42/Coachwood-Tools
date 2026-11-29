# Phase 3, batch 1: the PO tools

Status: **built in one pass and moved, 2026-11-29** (Lesley: "lets start with batch 1"). Phase 3 is built in four batches: PO tools, margin, sales views, forecast. Each batch moves from the old app when it's done.

## What is built

| Tool | Route | Ported from | Changes from the old app |
| --- | --- | --- | --- |
| PO Classification | `/tools/po-classification` | `PoClassificationController`, `PoClassificationService` | **B.2:** a PO with a review-queue line and no bulk buy line is "review", not algorithmic (`PoClassificationService::poType`, `rollupType`) |
| PO Stats | `/tools/po-stats` | `PoStatsController` | **12.5:** POs with no known accepted quantity are counted and shown as unknown. They were already left out of the figures |
| PO Checker | `/tools/po-checker` | `PoCheckerController`, Cin7, parsers and exporters | **12.5:** each SKU card shows the Amazon.ca price drop the PO follows, if any (an all-provinces event still open, or opened in the 30 days before the upload) |

- **Code:** the old code is copied unchanged under its old namespaces: services in `App\Services\PurchaseOrders` and models `Po*`, `VcPoLine*`, `WarehouseLocation`.
- **Tests:** ported, with tests added for each change.
- **Pages:** restyled onto the new design.
- **Data source:** the PO lines are Phase 1's `amazon_po_lines`, pulled daily at 10:40 UTC. They replace the old `po:snapshot`. `amazon_po_lines_latest` now uses the old app's rule for the latest line (latest pull per PO and ASIN, product name from any pull), so the classifier sees what the old one saw.
- **Tables:** the PO tools' own tables are copied from the old app by `legacy:import-purchase-orders`, daily at 10:50, until the move. `po_line_classification` isn't copied: `po:classify` computes it here at 11:00. The platform import keeps that time whatever the old app's schedule is.

## Cutover group `purchase-orders`

`cutover:move purchase-orders` runs:
1. `legacy:import-purchase-orders`
2. `compare:purchase-orders`, which hashes every copied table, then runs this app's classifier on the **old app's** latest lines and checks it line by line against the old app's stored classification

**Leave the old app's `po:snapshot` and `po:classify` on:** its PO Forecasting (batch 4) still reads them.

## Verified locally (restored copy, counts only)

- **Import:** 8 tables in 7 s, 83 MB:
  - 54 uploaded files, 6,342 lines
  - 3,364 forecast rows, 931 Cin7 checks
  - 279 overrides, 24 warehouses
- **`compare:purchase-orders`:** everything matches, including all 20,289 classified lines. It took 36 s with a peak of 173 MB under the 256M limit.
- **`po:classify`:** gives 3,737 bulk buy, 15,927 algorithmic and 625 review lines, the same as the old app. At PO level, 259 POs are now "review" that the old app counted as algorithmic (B.2).

## Not doing

- **Over-forecast check from a stored forecast** (spec 12.5): dropped by Lesley on 2026-11-29. PO Checker keeps using the forecast file uploaded with each PO.

## Needs from Lesley

- `CIN7_API_KEY` and `CIN7_BRANCH_ID` in this app's server `.env`, for PO Checker's live stock check. These are the values the old app uses.
