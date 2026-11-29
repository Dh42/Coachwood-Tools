# Saved Amazon.ca pages

Twelve real Amazon.ca product pages and their SP-API offers, saved on the server on 2026-11-29 with `pricing:capture-fixtures --pick` (Phase 2 plan, step 1; decision 2026-11-29), as a guest in Ontario.

- `<ASIN>.html.gz`: the page, cleaned by `App\Pricing\Fixtures\FixtureCleaner` (scripts, styles, session values, session IDs and IP addresses removed) and gzipped. The parse of each cleaned page was checked to be identical to the parse of the raw page.
- `<ASIN>.offers.json`: `getItemOffers` on Amazon.ca with the seller token, as `{status, body}`.

| Kind of page | ASINs |
| --- | --- |
| Sold by Amazon.ca | B077WQVWR5, B07FFFDQ3C |
| Sold by Amazon.ca, picked as discounted | B00U0LMRNC, B0172CTFJU |
| Sold by Amazon.ca, picked as below cost | B0744NCYSK |
| Another seller in the buy box | B079X289CX, B07CBRYNVY, B08HZD587D |
| No buy box | B00AVPI1NW, B07C1D578J |
| Unavailable | B0744NMF5X, B07BZZZQ4B |

The kinds come from the old app's scan the day before. Every buy-box price the parser reads matches the offers API's buy-box price for the same page.

Prices and seller names here are public listing data. Nothing here is from the company's own systems.
