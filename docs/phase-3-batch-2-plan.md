# Phase 3, batch 2: the margin tools

Status: **built in one pass, 2026-11-29** (Lesley: "yes, use those signals and lets start batch 2"). Phase 3 is built in four batches: PO tools, margin, sales views, forecast. Each batch moves from the old app when it's done.

## What is built

| Tool | Route | Ported from | Changes from the old app |
| --- | --- | --- | --- |
| Net Realized Price | `/tools/net-realized-price` | `NrpController`, `NrpService` | Reads Phase 1's weekly costs. **Found issue 44:** picking a product in the bulk-buy calculator now fills its cost. Actual deduction rates (spec 12.5) wait for remittance data in Phase 4 |
| Net PPM Monitor | `/tools/ppm-monitor` | `PpmController`, `PpmService` | **12.5:** the CRaP watchlist also lists products with an open price event, or heavy for their price (decision 2026-11-29). **Found issue 43:** its declining flag uses the decline setting |
| Amazon ASP & Deal Funding | `/tools/deal-funding` | `DealFundingController`, `DealFundingService`, `FundingAgreementImporter` | Reads Phase 1's weekly costs and Price Monitor's `price_observations` |

- **Code:** copied under the old namespaces (`App\Services\Nrp`, `Ppm`, `DealFunding`; models `Nrp*`, `Ppm*`, `DealFundingAsk`). The calculations are unchanged.
- **Weekly costs:** the old `nrp:snapshot` Data Kiosk pull, `nrp_cost_snapshots`, `nrp_cost_current` and the backfill are replaced by Phase 1's `weekly-costs` source. `amazon_weekly_costs` is a view over `amazon_asin_weekly_metrics` with the old column names, so the ported queries read it unchanged (B.4: one ingestion path).
- **Below cost and cost changes:** the old tools reused `MarketplaceForecastService::belowCostAsins()` and `costWatchlist()`. Marketplace Forecast is batch 4, so those two methods are ported as `App\Services\Ppm\CostWatchlist`. Below cost reads the latest price scan from `price_observations`; cost changes read `product_cost_changes`, copied from the old app.
- **Tests:** ported, with tests for each change. The ported tests store their old `nrp_cost_current` rows through `Tests\Support\WeeklyCosts`, and their `price_checks` rows through `PriceChecks`.
- **Pages:** restyled onto the new design.

## New watchlist signals

| Flag | When | Shows |
| --- | --- | --- |
| `open_price_event` | An all-provinces Amazon.ca price event for the ASIN is still open (Pricing Intelligence) | the drop's depth and prices |
| `heavy_for_price` | ship weight (current unit spec) ÷ ASP ≥ `ppm_watchlist_params.heavy_grams_per_dollar` | grams per dollar |

The threshold is versioned and edited on the Parameters tab. It starts at 100 g/$: a 6.5 kg ready-to-drink case at $40 is about 160 g/$, a 300 g stick-pack box at $30 is 10 g/$. A product with no ship weight on file isn't flagged; Catalog Reconciliation lists missing unit specs.

## Cutover group `margin`

`cutover:move margin` runs:
1. `legacy:import-margin`: deduction rates, NRP settings, PPM settings, cost scenarios, Deal Funding asks
2. `legacy:import-cost-changes`: `product_cost_changes`
3. `compare:margin`, which hashes every copied table, then checks each ASIN's 13-week weekly cost totals against the old app's within 0.5%

**Leave the old app's `nrp:snapshot` on:** its VC Birdseye (Phase 4) still reads it. `legacy:import-cost-changes` keeps running after the move, until Marketplace Forecast moves in batch 4.

## Verified locally (restored copy, counts only)

- **Import:** 20 deduction rates, 2 NRP settings rows, 1 PPM settings row, 1 cost scenario; no Deal Funding asks or cost changes in the copy.
- **`compare:margin`:** everything matches, 114 ASINs in the weekly cost totals. Under a second, 68 MB under 256M.
- **Watchlist:** on the copy, 71 products are flagged over 13 weeks, 49 of them with an open Amazon.ca price drop. No ship weights are on file yet, so "heavy for its price" flags nothing until unit specs are entered on Catalog Reconciliation.
- **Pages:** all three checked in headless Chrome at 1440 and 390 px wide: no script errors and no sideways scrolling.

## Not doing

- **Actual deduction rates beside the rate boxes** (spec 12.5): needs remittance data, Phase 4.
- **Promotion actuals feeding Deal Funding** (spec 12.2): Phase 4.

## Questions for Lesley

1. Is 100 g per dollar of ASP the right starting point for "heavy for its price"? It can be changed on the Parameters tab at any time.
2. On the restored copy, an open price drop puts 49 products on the watchlist. Keep it as a signal that adds products, or show it only on products already flagged?
