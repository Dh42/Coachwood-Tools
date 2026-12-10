# Server queue

Everything waiting to run on the server, in order. Claude adds to it as work is built. Lesley runs the whole queue in one go after a deploy, pastes the output back, and Claude moves the finished items to `docs/context.md` and clears them here.

The block below starts by setting `$PHP`, so paste it whole into a fresh shell. It runs artisan as the site's owner, not root, so the log files stay writable by the app.

## Commands, in order

After the deploy that includes the Stock Forecast change (migration `2026_12_20_000001`). It reads this app's data and writes only this app's `stock_forecast` table.

```bash
cd /var/www/vhosts/tools.coachwoodgroup.com/httpdocs
PHP="sudo -u $(stat -c %U .) /opt/plesk/php/8.4/bin/php artisan"

# 1. Optional: save Stock Forecast's new verdict now, instead of waiting for the 11:15 UTC run.
#    It prints how many products are on the forecast and how many on the 30-day average.
$PHP stock-forecast:run

# 2. Why are there no Deal Funding demand events? Prints two counts, nothing else.
$PHP tinker --execute='echo DB::table("deal_funding_asks")->count(), " asks, ", DB::table("demand_events")->where("source", "deal_funding")->count(), " events\n";'
```

Save the output as it runs, in case the terminal closes: add `2>&1 | tee -a ~/queue-output.txt` to each command.

## Then, in the app

These are reviews, not commands.

- **Deductions Tracker > Categories:** add a rule for each large "no rule matches" description.
- **Pricing Intelligence > Retailer prices > Matches:** verify or reject the 95 suggested matches. A pair you reject isn't suggested again.
- **Pricing Intelligence > Retailer prices > Costco:** enter the Costco items, warehouse and Costco.ca. This tab is admin only.
- **Stock Forecast:** after the run above, check the line under the date names the forecast and says how many products use the 30-day average. Forecast Accuracy Lab > Stock risk lists the products where the two verdicts differ.
