# Phase 2 step 6: retailer prices, matching and the rest of attribution

Status: **built 2026-12-03.** Phase 2 step 6 was moved "after Phase 2" on 2026-11-29 (decision "Phase 2 narrowed"), not dropped. Its choices were made when the Phase 2 plan was approved (`docs/phase-2-plan.md` section 4, step 6, and section 9). Spec sections 7.3, 7.4, 10.4, 10.5 and 10.8.

The same change finishes spec 10.8's attribution. Three of its candidates were waiting on later phases, and all three can now be checked:
- funded promotions (Phase 4 batch 2 loaded the promotion and coupon reports);
- retailer prices (this step);
- aged inventory (Phase 1's daily inventory facts carry Amazon's aged 90+ day units, which passed the probe).

## What is built

| Part | Where |
| --- | --- |
| Tables: `retailer_listings`, `retailer_product_matches`, `retailer_price_observations`; attribution columns on `price_event_params`; `attribution_version` on `price_events` | migration `2026_12_18_000001` |
| One interface for every source | `App\Pricing\Retail\RetailPriceProvider` |
| BioSteel Shopify, read-only | `ShopifyRetailPriceProvider`, `pricing:retail-prices` (daily 09:45 UTC) |
| Costco table and manual entries | `CostcoRetailPriceProvider`, `ManualRetailPriceProvider`, the Retailers page |
| Listings, observations, price states | `RetailPriceStore` |
| Match suggestions from SKU and barcode | `MatchSuggester` |
| CSV layouts (Costco, and any retailer) | `RetailCsvParser` |
| Attribution version `a2` | `App\Pricing\Events\Attribution` |
| Retailers page: prices, Costco, add prices, match review | `RetailerPriceController`, `/tools/pricing-intelligence/retailers` |

## How it works

### Sources (spec 10.4)

- **BioSteel Shopify:**
  - Reads every active product's variants: price, compare-at price, SKU and barcode.
  - Uses the BioSteel store's existing GraphQL client and token. It is read-only.
  - A variant on sale (compare-at above price) has its compare-at as the regular price and its price as the promotion price.
  - A variant gone from the store is marked inactive.
- **Costco:**
  - One row per item number, kept on the Costco tab or imported as a CSV.
  - The warehouse and Costco.ca prices are two listings (channels `warehouse` and `online`), so they're stored separately.
  - No value check (D3), and no matches: the three products are exclusive.
- **Manual and CSV:** any retailer. Each entry needs an evidence URL or a screenshot; a CSV row needs a URL.

### Price states

- An automated source writes one row per price *state*: `observed_at` is when that price was first seen, and `last_seen_at` is the latest time it was seen again.
- So a day without a change adds no row, and the age of the evidence is still known.
- A manual or imported entry is always its own row, with its own evidence.

### Matching (spec 10.5)

- **Suggestions:** after each Shopify pull, a variant whose SKU equals a product's SKU, or whose barcode equals an ASIN's GTIN in its current unit spec, is suggested as a probable exact match.
- **Review:** a person verifies a suggestion as exact or equivalent pack, marks it related, or rejects it. A rejected suggestion isn't suggested again.
- **Manual matches:** a match can also be added by hand on the Matches tab.
- **Equivalent pack:** needs the pack ratio, which is the retailer's units ÷ Amazon's units. It's pre-filled from both unit counts when they're known.
- **Use in attribution:** only verified exact and equivalent-pack matches are used. Related matches are context only.

### Attribution `a2` (spec 10.8)

Every candidate that qualifies is kept, in spec order:

1. **Promotion:**
   - a deal badge, coupon or promotion on Amazon's page (as in `a1`);
   - a promotion or coupon from Amazon's reports running across the change (not cancelled);
   - a Deal Funding ask dated within a day of the change.
2. **Other seller:** as in `a1`.
3. **Exact-match retailer price:** a verified exact match whose effective price was within the larger of $0.50 or 2% of Amazon's new price, seen before the change and no more than 72 hours before it.
4. **Equivalent-pack retailer price:** the same test, with the retailer price divided by the pack ratio. It is always weak (spec: "per-unit similarity only").
5. **Aged inventory:** in Amazon's latest daily inventory within 14 days before the change, aged 90+ day units are at least 10 and at least 25% of sellable on-hand units. If there's no figure, it's "not checked".
6. **Unknown.**

Strength:
- **Competing:** a candidate competes only with candidates of a different kind. The kinds are promotion, other seller, retailer and aged inventory. So a deal badge and the promotion report that confirms it no longer mark each other down, and neither do the offers API and the page buy box seeing the same seller. In `a1` any second candidate did.
- **Retailer:**
  - **Strong:** the retailer's price was seen to change to this price before Amazon's last old price, the observation is under 24 hours old, and there's no competing candidate.
  - **Moderate:** the price was seen between Amazon's last old and first new price, or it wasn't seen to change, or there's a competing candidate.
  - **Weak:** older than 24 hours.
- **Funded promotion:** strong alone, moderate with a competing candidate, as for a promotion on the page.
- **Aged inventory:** moderate alone, weak with a competing candidate. It's never strong, because it isn't a price someone else offered.

## Assumptions `[A]`

1. **Who edits:**
   - Anyone with Pricing Intelligence access can add manual prices, import a manual CSV and review matches. Each entry records who made it.
   - Only admins edit the Costco table and import its CSV, since Lesley maintains it (decision 2026-11-29).
2. **Shopify sale dates:** a sale's start is when the sale price was first seen, and its end is when it was last seen. The ASP Tracker's order data isn't used for sale periods.
3. **Shopify access:** `read_products` is assumed on the BioSteel token, because the Team Sponsorship stock card reads variants with the same token. `pricing:retail-prices` reports a clear error if it doesn't have it.
4. **Thresholds:** the retailer window (72 hours), the aged-inventory share (25%), minimum units (10) and look-back (14 days) are new `price_event_params` columns. The 72 hours and the tolerance come from the spec; the aged figures don't.
5. **Screenshots:** stored privately (`storage/app/private/retailer-evidence`) and shown only to users with Pricing Intelligence access. Images or PDF, up to 5 MB.

## Not built

- Automated collectors for other retailers: built 2026-12-10 for Well.ca and Costco.ca (decision of that date replaces D1).
- The Canadian Protein store: added 2026-12-10 as a second Shopify provider (`shopify_cp`).
- The Costco value guard: dropped (D3).
