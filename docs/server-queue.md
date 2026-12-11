# Server queue

Everything waiting to run on the server, in order. Claude adds to it as work is built. Lesley runs the whole queue in one go after a deploy, pastes the output back, and Claude moves the finished items to `docs/context.md` and clears them here.

The block below starts by setting `$PHP`, so paste it whole into a fresh shell. It runs artisan as the site's owner, not root, so the log files stay writable by the app.

## Commands, in order

After the deploy that includes the Stock Forecast change (migration `2026_12_20_000001`) and Lost Sales for Canadian Protein (migrations `2026_12_21_000001` and `_000002`, run by the deploy). Steps 1 to 3 need nothing set up. Steps 4 to 8 need the Canadian Protein Shopify app first: see "Before steps 4 to 8" below.

```bash
cd /var/www/vhosts/tools.coachwoodgroup.com/httpdocs
PHP="sudo -u $(stat -c %U .) /opt/plesk/php/8.4/bin/php artisan"

# 1. Optional: save Stock Forecast's new verdict now, instead of waiting for the 11:15 UTC run.
#    It prints how many products are on the forecast and how many on the 30-day average.
$PHP stock-forecast:run

# 2. Why are there no Deal Funding demand events? Prints two counts, nothing else.
$PHP tinker --execute='echo DB::table("deal_funding_asks")->count(), " asks, ", DB::table("demand_events")->where("source", "deal_funding")->count(), " events\n";'

# 2b. Retailer prices, now from both Shopify stores and from Well.ca and Costco.ca. Takes about 2 minutes.
#     Prints listing and price counts per source, and matches suggested.
#     If Well.ca or Costco.ca says "blocked", the site refuses requests from the server: tell Claude, don't retry.
#     If it says Shopify refused the Canadian Protein read, that token lacks read_products: tell Claude.
$PHP pricing:retail-prices

# 3. Which tools still run in the old app? Steps 7 and 8 need "lost-sales" to have moved.
$PHP cutover:status

# --- Canadian Protein Lost Sales: only after "Before steps 4 to 8" ---

# 4. One sweep, to prove the new Shopify app can read stock. Prints pages and rows.
$PHP stockout:snapshot-inventory --store=CP

# 5. Days out of stock, from Shopify's own history. Prints chunks and rows.
$PHP stockout:import-shopifyql-history --store=CP --since=2026-01-01

# 6. Daily sales, the same way.
$PHP stockout:import-shopifyql-sales-history --store=CP --since=2026-01-01

# 7. Stockout periods. Refuses until lost-sales has moved (step 3).
$PHP stockout:derive-intervals --store=CP

# 8. The estimates the page shows. Prints counts only.
$PHP stockout:estimate-lost-sales --store=CP
```

### Before steps 4 to 8

1. In the Canadian Protein Shopify store, create a custom app the same way as BioSteel's Lost Sales app, with read access to products, inventory, locations and reports.
2. Add its client ID and secret to the server `.env` as `STOCKOUT_CP_SHOPIFY_CLIENT_ID` and `STOCKOUT_CP_SHOPIFY_CLIENT_SECRET`. Leave `STOCKOUT_CP_SHOPIFY_ACCESS_TOKEN` out.
3. Run `$PHP optimize` so the app reads them.

Afterwards, to keep collecting: switch on "Lost Sales Inventory Snapshot (CP)" in Admin > Scheduler, and give people access to the new tool in Admin > Users.

Save the output as it runs, in case the terminal closes: add `2>&1 | tee -a ~/queue-output.txt` to each command.

## Then, in the app

These are reviews, not commands.

- **Deductions Tracker > Categories:** add a rule for each large "no rule matches" description.
- **Pricing Intelligence > Retailer prices > Matches:** verify or reject the 95 suggested matches. A pair you reject isn't suggested again.
- **Pricing Intelligence > Retailer prices > Matches:** after `pricing:retail-prices`, Canadian Protein suggestions appear here too, and the Well.ca and Costco.ca listings are under "Found on retailer sites, not matched yet". Match each to its Amazon product with "Add a match by hand".
- **Pricing Intelligence > Retailer prices > Costco:** enter the Costco items, warehouse and Costco.ca. This tab is admin only.
- **Canadian Protein Shopify Lost Sales:** after step 8, look at the top rows. Tell Claude which products shouldn't count (samples, merch, bundles), and they'll be excluded like BioSteel's.
- **Stock Forecast:** after the run above, check the line under the date names the forecast and says how many products use the 30-day average. Forecast Accuracy Lab > Stock risk lists the products where the two verdicts differ.
