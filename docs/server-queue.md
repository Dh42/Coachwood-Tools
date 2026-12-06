# Server queue

Everything waiting to run on the server, in order. Claude adds to it as work is built. Lesley runs the whole queue in one go after a deploy, pastes the output back, and Claude moves the finished items to `docs/context.md` and clears them here.

The block below starts by setting `$PHP`, so paste it whole into a fresh shell. It runs artisan as the site's owner, not root, so the log files stay writable by the app.

## Before you start

The deploy must include every commit below, including the deductions paging fix. `release` moves only after CI passes on `main`. Check that `release` is at or after the newest commit listed here before running anything. The deploy runs the migrations.

## Commands, in order

Paste the whole block, or one line at a time, and paste all the output back. Each command goes on its own line. None of them writes to Amazon, Shopify or anyone else. They only read and store.

```bash
cd /var/www/vhosts/tools.coachwoodgroup.com/httpdocs
PHP="sudo -u $(stat -c %U .) /opt/plesk/php/8.4/bin/php artisan"

# 1. Deductions Tracker. Two years of promotions and coupons (deployed in 11ce174), then
#    a year of remittances. deductions:pull needs the paging fix (next commit) deployed first:
#    the 11ce174 version loops on the first payment (found 2026-12-06). It now prints a line
#    per payment; about 2 seconds a call, so a year should take well under an hour.
$PHP promotions:pull --days=730
$PHP deductions:pull --days=365
$PHP forecast:sync-demand-events

# 2. Retailer prices (commit cc13d73): read BioSteel Shopify's variant prices and suggest matches.
#    If it fails with "The token needs read_products", paste the error and carry on.
$PHP pricing:retail-prices

# 3. Re-explain every price event with attribution a2. It needs the promotions from step 1
#    and the prices from step 2, so it goes after them. No alert emails.
$PHP pricing:events --all --no-alerts

# 4. Capability registry (commit cc13d73): refill the probe's table, which was emptied by the
#    MariaDB switch. About 25 reads. Run it at a quiet hour; it can be left until last.
$PHP amazon:probe
```

## Then, in the app

These are reviews, not commands. They can wait until after the paste.

- **Deductions Tracker > Categories:** add a rule for each large "no rule matches" description.
- **Pricing Intelligence > Retailer prices > Matches:** verify or reject the suggested matches. A pair you reject isn't suggested again.
- **Pricing Intelligence > Retailer prices > Costco:** enter the Costco items, warehouse and Costco.ca. This tab is admin only.
- **Data Reliability > Capability registry:** after step 4, check that nothing that passed on 2026-11-26 now fails.
- **Forecast Accuracy Lab > Stock risk** (next commit): compare it with Stock Forecast. Rows marked "differs" are where the forecast engine and the 30-day average disagree about running out. It's in shadow, so nothing changes for the team.
