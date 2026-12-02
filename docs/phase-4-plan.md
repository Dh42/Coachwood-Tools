# Phase 4: exceptions and deductions

Status: **batch 1 built 2026-12-01**. Scope is set by "2026-12-01: Phase 4 scope" in `docs/decisions.md`. Spec sections 11, 12.1, 12.2, 12.5 (Net Realized Price) and 7.6.

## Batches

| Batch | What | Spec |
| --- | --- | --- |
| 1 | **Control Centre:** the exception engine (eight rule types), incidents with their signals, ranking, admin workflow, shadow per type, the daily digest; VC Birdseye's product cards and nightly AI summary moved here | 11, 7.6 |
| 2 | **Deductions Tracker:** Finance Remittance pulls and the Vendor Central upload as a fallback, categories, dispute tracking, actual rates beside Net Realized Price's model; **promotion actuals** from the promotion and coupon reports, into `demand_events` and Deal Funding; the tenth rule, deduction anomaly | 12.1, 12.2, 12.5 |

Batch 1 doesn't need anything from batch 2.

## Batch 1: what is built

| Part | Where |
| --- | --- |
| Tables: `incidents`, `incident_signals`, `incident_rules`, `exception_params` (versioned), `incident_digests`, `control_centre_ai_summaries` | migration `2026_12_16_000001` |
| Rules, one class each, with a version | `app/Incidents/Rules/` |
| Shared inputs: contribution per unit, expected demand and wholesale units, the completeness gate | `App\Incidents\Context` |
| Grouping, exposure (largest signal, never the sum), clearing, ranking | `App\Incidents\Engine`, `Ranking` |
| `incidents:evaluate` (daily) and `incidents:digest` (07:30 Toronto) | commands |
| Control Centre page: ranked incidents, incident detail with evidence, product cards | `ControlCentreController` |
| Product cards and AI summary, ported from VC Birdseye onto this app's tables | `App\Services\ControlCentre\ProductCards`, `control-centre:summarize` |

### The eight rules

Costco value shortfall isn't built (decision D3, 2026-11-29: the value guard isn't wanted).

| Rule | Fires when | Money |
| --- | --- | --- |
| `price_event` | An all-provinces Amazon.ca price event with an alert is open (one province's drop isn't one, as in the price digest) | Gross: Amazon retail sales over the next 4 weeks at the new price. Weighted: none, since Amazon's price is not BioSteel's loss. Amazon's margin impact is in the evidence |
| `other_seller` | Another seller's landed price is at least 2% under Amazon's, or Amazon's offer is gone, on the latest offers scan | Gross: expected wholesale units over 120 days × cost. Weighted: those units × contribution × 0.5 |
| `low_margin` | Net PPM band is warning (≤15%) or critical (≤5%), with at least 30 units shipped in the last 13 weeks (the PPM settings) | Gross: wholesale units over 120 days × cost. Weighted: units × contribution × 0.25 (warning) or 0.5 (critical) |
| `stock_out` | Stock Forecast's stock-out date is within 14 days and no PO arrives before it | Weighted and gross: daily sales × days out of stock (until the next PO, or 14 days) × contribution, and × cost |
| `po_surge` | A PO received in the last 7 days asks for 50% more units than the PO forecast expected for that ASIN in its month, or more than PO Checker found eligible in Cin7 | Weighted: units over the forecast (or over eligible stock) × contribution |
| `po_shortfall` | Over the last 4 weeks, algorithmic PO units are under 60% of the PO forecast from 4 weeks ago, while sales are at least 80% of the demand forecast | Weighted: missing units × contribution |
| `forecast_divergence` | On an ASIN in the 80% of revenue, the live demand forecast and Amazon's forecast for the next 4 weeks differ by more than 30% | Weighted: the unit difference × contribution, marked as decision exposure |
| `data_reliability` | An Amazon feed is overdue by its cadence plus 48 hours, a period is quarantined, or the last Amazon.ca scan failed or stopped on blocks | No figure; marked unverified |

## Assumptions `[A]`

Every number is an `exception_params` column, versioned like `forecast_params`.

1. **Contribution per unit:** Net Realized Price's net per unit over the last 13 weeks, minus `products.cogs`. Without a net figure, `products.cost` minus COGS. Without COGS, the money is unknown and the signal's evidence quality is halved. It is never Amazon's net PPM (spec 11.2).
2. **Expected units:** the live demand model's forecast (`flat90` today) for retail; the live PO forecast run's algorithmic events for wholesale.
3. **Grouping:** a signal joins the ASIN's open or acknowledged incident if that incident's window ended no more than 14 days ago; otherwise it opens a new one. Feed problems group by feed.
4. **Clearing:** a signal not seen on a run is marked cleared. An incident whose signals have all been clear for 7 days is resolved automatically, with a note saying so.
5. **Ranking:** spec 11.3's weights. Urgency, evidence quality and irreversibility are set per rule (in the code, with the reasons).
6. **Shadow:** every rule starts in shadow, seen by admins only. After 14 days, an admin can switch a rule to notifying on the page. The digest only carries notifying rules, so nobody is emailed until an admin has reviewed a rule's false positives (the Phase 4 gate).
7. **Digest:** new incidents, and incidents whose weighted exposure has grown by at least 25% or gained a rule since they were last emailed.
8. **Suppression:** if any of the last 7 days of daily sales isn't usable in the ledger, the sales-based rules (`low_margin`, `po_shortfall`, `forecast_divergence`, `stock_out`) don't fire that day. `data_reliability` always fires.
9. **Owner:** any user with Control Centre access can be the owner; only an admin sets it (decision 2026-12-01).

## Cutover

The engine reads only this app's data and starts at once, in shadow. The product cards and the AI summary move as the `control-centre` group. The old VC Birdseye and its `vc-birdseye:summarize` are switched off there, then `control-centre:summarize` is switched on here, so the Anthropic API isn't called twice.

## Batch 1: verified locally

- **Tests:**
  - Ported from the old app: VC Birdseye's page, service, AI summary, command and formatter tests (46).
  - New: 14 engine tests (each rule, grouping, exposure, the completeness hold, clearing, auto-resolve, ranking, shadow and the digest) and 6 page tests.
  - The full suite passes on SQLite and on MariaDB, in parallel as in CI.
- **On the local copy, under 256M:**
  - `incidents:evaluate` took 1.8 s at 38 MB.
  - With the last week of sales marked complete inside a transaction that was rolled back, every rule ran: 1.8 s, 50 MB.
  - The copy's sales are old, so the stock-out and forecast rules found nothing there.
- **Headless Chrome:** the three tabs and an incident at 1440 and 390 px, with no JS errors and no page overflow. The Below COGS tile was clicked with real input.

## Questions (defaults in use)

1. Should the digest also post to Slack? The default is email only (decision 2026-12-01). It needs a webhook URL in the server's `.env`.
