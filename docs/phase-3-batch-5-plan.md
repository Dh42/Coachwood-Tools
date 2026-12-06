# Phase 3, batch 5: the new forecast engine

Status: **built in one pass, 2026-11-30**. Scope is set by "2026-11-30: Phase 3 batch 5" in `docs/decisions.md`, after the forecast group moved. Spec sections 9.1, 9.5, 9.6 and 9.7, plus 9.3 changes 4 and 5 for the corrected PO simulator.

## What is built

| Part | Where | Spec |
| --- | --- | --- |
| Weekly history: net ordered units, Sunday to Saturday, a week with a day not usable in the ledger unknown | `HistoryLoader`, `History` | 9.1 target |
| Cleaning: event weeks left out, stock-out correction with imputation, few usable weeks shrunk toward the family | `DemandEngine::prepare` | 9.1 steps 1, 2 |
| Seven models behind one key each | `DemandEngine::models` | 9.1 step 3 |
| Family seasonality, 12 monthly factors, shrunk and normalised | `DemandEngine::seasonality` | 9.1 step 4 |
| Planned events lift future weeks; large unconfirmed ones left out of a live run | `DemandEngine::eventFactors` | 9.1 step 5 |
| Damped trend and seasonal-naive ratio capped at 0.8 to 1.2 | `DemandEngine::cap` | 9.1 step 7 |
| Every active ASIN gets a row: numbers, a new-product ramp, or `insufficient_history` | `ForecastRunner` | 9.1 |
| Ranges from backtest residuals by family and horizon; Amazon's P70, P80 and P90 beside them | `ForecastRunner::ranges` | 9.1 ranges |
| Backtest: weekly origins after 52 weeks, refit on data up to each, 4/8/13/17 weeks scored, 26 shown | `Backtester` | 9.6 |
| PO simulators scored against the algorithmic reorders Amazon placed, and a naive weekly orderer | `PoScorer` | 9.6, 9.7 |
| Gates, each against `flat90` on the same pairs | `Gates` | 9.7 |
| Corrected PO simulator reads the live model's weekly forecast and rounds to the case pack | `PoForecastService::liveDemand`, `simulateCorrectedForecast` | 9.3 changes 4, 5 |
| Supply export, CSV and XLSX | `SupplyExport` | 9.5 |
| Demand events from Pricing Intelligence and Deal Funding, plus manual | `DemandEventSync`, the Lab's Demand events tab | 9.1, decision 2026-11-30 |
| Forecast Accuracy Lab: accuracy, gates and live model, forecasts, events, supply export | `ForecastAccuracyLabController` | 9.6 |

## Assumptions `[A]`

Every number is a `forecast_params` column, versioned like `po_forecast_params`.

1. **Availability unknown:** a week with no availability figure is kept as sold, not imputed. Amazon's out-of-stock rate reaches back only about 8 weeks, so imputing every such week would leave nothing to impute from. An ASIN where most of the last 26 weeks have no figure, or a quarter were imputed, is `low_confidence`.
2. **Availability source:** the price monitor's share of Amazon.ca checks that found an offer, where a week has at least 5 checks; otherwise 1 minus Amazon's weekly out-of-stock rate. The source is kept per ASIN. Where both exist they're compared on the Lab (mean difference and correlation), not assumed equal.
3. **Imputation:** a week below 40% availability is the mean of the usable weeks within 4 either side, deseasonalised, times the week's seasonal factor.
4. **Family fallback:** with fewer than 8 usable weeks, the level is blended with the family's median 13-week level, in proportion to usable weeks over 8.
5. **Seasonality:** from ASINs with 26 or more usable weeks. Each month's mean over the ASIN's mean, averaged in logs across the family, then shrunk with lambda 0.5 and normalised to average 1. A week belongs to the month of its Wednesday. ASINs with no family use the all-ASIN factors.
6. **Event lift:** a family's mean log ratio of event-week sales to the usable weeks within 8 either side, shrunk with lambda 0.5, from at least 3 event weeks; else the all-ASIN lift; else 1. A large event is a factor of 1.5 or more.
7. **Damped trend:** beta 0.1 (the spec gives only alpha and phi). Alpha is chosen from 0.15 to 0.30 by the lowest backtest WAPE.
8. **Blend:** `e13` with 30% Amazon. Where Amazon has no forecast for a week, the run uses `e13` alone and notes it. The backtest scores the blend only where Amazon has one.
9. **Backtest events:** only planned events (Deal Funding, manual) count as known ahead at an origin. Price events and badges are seen as they happen.
10. **Gates:** a "major family" has at least 10% of the last 52 weeks' revenue. "No material regression" on big sellers is 2% worse WAPE at most. "Clearly lower" under-forecast error is at least the lead-time gate's 10%.
11. **PO scoring:** a horizon is scored once it is 14 days past, while PO lines can still change. The PO gate compares the two simulators only on days both ran.
12. **Supply export:** low and high apply the PO run's range to the algorithmic reorders; bulk buys are the same in all three. At least 26 weeks of months, more when the PO horizon is longer.

## Not in this batch

- **Spec 9.4:** Stock Forecast as a walk-forward on the engine. Stock Forecast moved as is (decision 2026-11-29). *Built in shadow on 2026-12-05 as the Lab's Stock risk tab; see `docs/context.md`.*
- **Spec 9.3 changes 6 to 8:** one result for algorithmic, bulk and new-product, the month split and the completeness gate. Sales-In already shows the split and splits weeks by day. PO runs already refuse with missing data (B.1).
- **Spec 9.3 change 10:** low-margin suppression stays a hypothesis.
- **Spec 9.2:** the Shopify history as a seasonal prior isn't used.

## Verified locally

- **Tests:** 21 new tests (engine, run, backtest, gates, PO scorer, supply export, event sync, page). The full suite passes.
- **MariaDB:** the forecast tests pass.
- **Volume, made-up data, under 256M:** 200 products, 15 families, 2 years of daily sales, weekly availability, and 52 generations of Amazon's forecast. `forecast:backtest` took 16 s with a peak of 86 MB (49 origins). `forecast:run` took 1.2 s.
- **Headless Chrome:** every tab at 1440 and 390 px, with no JS errors and no page overflow. The scope selector was changed with real input.

## Questions (defaults in use)

1. **Who should know when a model passes every gate?** The Lab shows it. Nothing emails anyone.
