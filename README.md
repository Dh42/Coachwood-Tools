# Coachwood Tools

Internal tools for Coachwood Group, served at https://tools.coachwoodgroup.com. This app replaces the old tools app (`Dh42/CompanyTools`, https://tools.biosteel.com). It is being rebuilt in phases; see `docs/phase-0-plan.md` for the current phase.

## Stack

- Laravel 13 on PHP 8.4
- MariaDB 10.11 (production); SQLite in tests
- Blade and Vite, with Tailwind CSS 4 and Chart.js
- PHPUnit 12 with ParaTest

## Local setup

Requirements: PHP 8.4 with `pdo_mysql` and `pdo_sqlite`, Composer, Node 22 or later with npm. The server builds with Node 26.

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm run build        # or `npm run dev` while working on assets
php artisan serve
```

`.env.example` uses SQLite by default. To match production, point `DB_*` at a local MariaDB 10.11 database instead.

### The legacy connection

The `legacy` connection (`config/database.php`) reads the old app's database, `tools_db`. Only the `legacy:import-*`, `legacy:sync` and `compare:*` commands use it.
- **Locally,** point it at a disposable restore of an export, never at production.
- **On the server,** it uses `tools_legacy_ro`, a user with `SELECT` on `tools_db` only. That grant is what keeps the old database safe.
- **In tests,** `phpunit.xml` forces it to an empty in-memory SQLite database.

### External writes

Every write to an outside system (Shopify, Klaviyo, Amazon) is checked through `App\Support\ExternalWrites`, naming the cutover group it belongs to. It is allowed once that group has moved from the old app (`cutover:move`, see "Moving tools from the old app"). `TOOLS_EXTERNAL_WRITES=true` allows every write; it stays `false` until the final cutover. Tests force it off, and no group has moved in tests unless one says so.

## Tests

```bash
php artisan test --parallel
vendor/bin/pint --test
```

Tests run on in-memory SQLite by default. To run them on MariaDB, as CI's second leg does, set real environment variables. They win over `phpunit.xml`:

```bash
DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=coachwood_tools_test \
DB_USERNAME=... DB_PASSWORD=... php artisan test --parallel
```

Parallel runs create `coachwood_tools_test_test_N` databases, so the user needs rights on `coachwood_tools_test%`.

No test may make a live call. `Tests\TestCase` calls `Http::preventStrayRequests()`, so any request not matched by `Http::fake()` fails the test.

CI (`.github/workflows/ci.yml`) runs on every push: Pint, the Vite build, and the suite on SQLite and on MariaDB 10.11.14.

**Shipping a change.** Commit to `main` and push (decision 2026-12-02). Nothing else:
1. CI runs on the commit.
2. When it passes, `.github/workflows/release.yml` moves the `release` branch to that exact commit.
3. Plesk deploys `release` through its webhook.

A failing run releases nothing. Fix it and push again. If two pushes come close together, CI cancels the older run and only the newer commit is released. `release` only moves forward, and is never committed to by hand.

## Front end

The page shell and themes come from the Claude Design canvas "Coachwood Tools Redesign".
- **Tokens:** `resources/css/tokens.css` is the only place with literal colours, sizes and fonts. It holds four themes: Midnight (default), Graphite, Daylight and Evergreen. `tests/Unit/View/TokensOnlyTest.php` fails if a view hard-codes a colour or pixel size.
- **Styles:** `resources/css/app.css` holds the component classes (`.btn`, `.card`, `.tone-*`, `.table` and so on) and maps the tokens to Tailwind utilities (`bg-surface`, `text-muted`).
- **Layouts:** `<x-layouts.app>` (sidebar and page header) and `<x-layouts.guest>` (sign-in and errors).
- **Shared components** in `resources/views/components`:
  - page header, card, stat row and stat tile, status badge, freshness badge
  - notice, empty state, data state (loading, empty, error, partial, complete)
  - filter bar, tabs, data table with `x-th`, modal, toasts
  - chart card, incident card, tool tile, icon
- **Gallery:** run `php artisan serve` and open `/dev/components` to see every component with made-up values. The route exists only in the local and testing environments.
- **Theme and text size** are plain cookies (`theme`, `font_size`), so the first response renders the right theme. Changing the theme fires `theme-changed` on `document`.
- **Charts:** use `window.themedChart(canvas, config)`. It colours datasets from the six-colour series palette and recolours them when the theme changes. `chartTheme()`, `seriesColor(i)` and `onThemeChange(fn)` are also global.

## Deploying

Plesk pulls the `release` branch (see "Shipping a change") into `/var/www/vhosts/tools.coachwoodgroup.com/httpdocs`. The document root is `httpdocs/public`.

**One-time setup:**
1. Place `.env` in `httpdocs/`, made from `docs/server.env.example`, before the first deploy.
2. Add one cron entry, every minute:
   ```
   /opt/plesk/php/8.4/bin/php /var/www/vhosts/tools.coachwoodgroup.com/httpdocs/artisan schedule:run
   ```

**Deploy actions** (Plesk > Git > Additional deployment actions), one per line. These follow the old site's actions, with PHP 8.4 in place of 8.3:

```bash
export PATH="/opt/plesk/node/26/bin:/opt/plesk/php/8.4/bin:$PATH" && php /opt/psa/var/modules/composer/composer.phar install --no-dev --optimize-autoloader --no-interaction
export PATH="/opt/plesk/node/26/bin:/opt/plesk/php/8.4/bin:$PATH" && npm ci
export PATH="/opt/plesk/node/26/bin:/opt/plesk/php/8.4/bin:$PATH" && npm run build
export PATH="/opt/plesk/node/26/bin:/opt/plesk/php/8.4/bin:$PATH" && php artisan migrate --force
export PATH="/opt/plesk/node/26/bin:/opt/plesk/php/8.4/bin:$PATH" && php artisan storage:link
export PATH="/opt/plesk/node/26/bin:/opt/plesk/php/8.4/bin:$PATH" && php artisan optimize
```

`artisan optimize` caches config. After editing `.env` on the server, run `php artisan optimize` again, or deploy.

Migrations run on every deploy. A migration must never call an outside API or run a heavy backfill. Those go in Artisan commands that Lesley starts on the server.

## Signing in

Sign-in is **Google only** (decision 2026-11-27): no passwords, no password reset, no registration.

- **Who can get in:** the Google OAuth client is internal to the org. On top of that, the app only accepts Workspace accounts (Google's `hd` claim) on a domain in `google_workspace_domains`. With no domain in that table, nobody can sign in. `legacy:import-platform` copies the domains; Admin > Google Sign-In manages them.
- **First sign-in:** an imported account is linked to the Google account with the same email. Someone with no account gets one with the `user` role, or `admin` if their email is `INITIAL_ADMIN_EMAIL`. An email already linked to a different Google account is refused.
- **Roles:** `admin` and `user` are created by a migration. Admins pass every permission check (`Gate::before` in `AppServiceProvider`). Everyone else needs the permission itself, for example `tool.<slug>`.
- **Disabled accounts** (`users.disabled_at`) are refused at sign-in and signed out on their next request, remember-me cookie or not.
- **Profile:** the name can be changed. The email comes from Google. Users can't delete their own account.
- **Theme and text size:** saved to the user when signed in, so they follow them to other devices. The cookies are the fallback, and keep the sign-in page in the last theme used on that browser.

**Server settings:** `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` and `GOOGLE_REDIRECT_URI` (`https://tools.coachwoodgroup.com/auth/google/callback`), and `INITIAL_ADMIN_EMAIL`. The OAuth client needs two authorised redirect URIs: that one, and `https://tools.coachwoodgroup.com/admin/settings/mail/callback` for Admin > Mail.

## Activity log

[spatie/laravel-activitylog](https://spatie.be/docs/laravel-activitylog), table `activity_log`, kept 365 days (`config/activitylog.php`; the daily clean-up is scheduled in 3h). The viewer is Admin > Activity (3e).

The `auth` log records every sign-in outcome:
- `Login succeeded` (with `method: google`)
- `Google account created`
- `Login blocked - domain not allowed`, `- no domain configured`, `- account disabled` and `- linked to a different Google account`. The refused address is in the entry's properties.
- `Logged out`
- `Signed out - account disabled`

Code anywhere can log its own events under its own name:

```php
activity('tool.invoicing')->causedBy($user)->performedOn($invoice)->log('Invoice approved');
```

## Tools registry

Each tool is a row in `tools` with a `tool.<slug>` permission. The home launcher and the sidebar show the active tools a user may open, grouped by `group` (empty shows under "Tools") and in Admin > Tools order. Admins see every active tool. An inactive tool is hidden from everyone.

**Adding a tool:** register it in a migration, so the deploy that adds the tool also adds its entry and permission:

```php
public function up(): void
{
    ToolRegistry::register([
        'slug' => 'po-checker',               // permission: tool.po-checker
        'name' => 'PO Checker',
        'description' => 'Check a POItemExport against Cin7 stock.',
        'group' => 'Amazon · Purchase orders',
        'icon' => 'box',                      // an App\View\Icons name, or an emoji
        'url' => '/tools/po-checker',
    ]);
}

public function down(): void
{
    ToolRegistry::unregister('po-checker');
}
```

Registering only inserts, so it never overwrites what an admin changed. A new tool goes to the end of the order.

**Admin > Tools** (`/admin/tools`): add, edit and delete tools, and reorder them by dragging or with the Move up and Move down buttons. Deleting a tool removes its permission and every grant of it.

## Admin pages

All under `/admin`, for the `admin` role only. The sidebar's Admin group links them.

- **Users** (`/admin/users`): invite people, and set the role, tool access and teams for each person. Only addresses on a company domain can be invited; the invitation is a "Sign in with Google" email, and Resend invite sends it again while they haven't signed in. A failed send leaves the person set up and says why. Every tool is listed, inactive ones marked; saving changes only `tool.*` permissions, so access to an inactive tool comes back when it is switched on. Deactivate signs someone out and keeps them out; delete is offered only once they are deactivated. You can't deactivate yourself or remove your own admin role. Someone who signs in without an invitation appears here with the `user` role and no tools.
- **Teams** (`/admin/teams`): named groups of people. No tool uses them yet.
- **Tools** (`/admin/tools`): see Tools registry.
- **Scheduler** (`/admin/schedules`): every background task, with its schedule, last result and next run. Edit the schedule and timezone (the command is fixed by the tool), enable or disable, Run Now, and see each run's status, duration, who started it and its output. A failed run emails every active admin.
- **Activity** (`/admin/activity`): the activity log, newest first, 25 a page, filtered by category.
- **Mail** (`/admin/settings/mail`): connect the Gmail account the app sends from (send-only access), and send yourself a test email. Every email goes through it (`MAIL_MAILER=gmail_api`, `App\Mail\Transport\GmailApiTransport`). If Google rejects the cached access token, it is dropped and the send is tried once more.
- **Google Sign-In** (`/admin/settings/google-domains`): the Workspace domains allowed to sign in. With none, nobody can sign in, so removing the last one warns that it locks everyone out, admins included. Adding and removing are logged.

## Scheduler

Database-driven, as in the old app. The server has **one** cron entry (Deploying, one-time setup) running `schedule:run` every minute; `withSchedule` in `bootstrap/app.php` registers every enabled `scheduled_tasks` row onto Laravel's scheduler, with `withoutOverlapping()`. It runs only for scheduler commands, so other Artisan commands (and `composer install`) don't need the database. Each run is recorded in `scheduled_task_runs`.

**Adding a task:** register it in the tool's migration, like a tool:

```php
TaskRegistry::register([
    'command' => 'price-monitor:scan',
    'name' => 'Price Monitor Scan',
    'description' => 'Scrapes Amazon.ca prices for every tracked ASIN.',
    'cron_expression' => '0 */2 * * *',
    'timezone' => null,      // UTC
    'enabled' => true,
]);
```

Registering only inserts (`command` is unique), so it never overwrites an admin's changes. A task's command must run without questions: add `--force` to commands that ask for confirmation in production.

Tasks due in the same minute run one after another, so they are registered shortest first, by each task's last finished run; a long task (the Walmart audit) no longer holds up the rest (found issue 23).

**Run Now** starts `schedule:execute-run` as a detached background process (`App\Services\Scheduler\BackgroundProcessLauncher`), so a slow task can't time out the web request. It needs `SCHEDULER_PHP_CLI_BINARY` in `.env` (`/opt/plesk/php/8.4/bin/php`): inside PHP-FPM, `PHP_BINARY` is the FPM binary and nothing would run. A command that throws is recorded as a failed run.

**Registered now:** `scheduler:heartbeat` (every 5 minutes, proves the pipeline runs) and `activitylog:clean --force` (daily 03:15 UTC, the 365-day retention).

## Tools

### BioSteel Teams App Stats (`/tools/team-app-stats`, `tool.team-app-stats`)

Ported from the old app (plan section 5.1). Reads only: nothing is written to an outside system.

- **Data:**
  - `team-app-stats:snapshot`, hourly: user and team totals and the sport breakdown from the BioSteel Teams API.
  - `team-app-stats:collect-ads`, at 06:00, 12:00 and 18:00 UTC: yesterday's Google Ad Manager numbers. It runs three times because Ad Manager revises a day for hours afterwards.
  - `team-app-stats:snapshot-social`, at 23:55 Toronto time: the week's Social Insights leaderboards, stamped with the Toronto date. These rows hold app users' emails and phone numbers, so treat the tables as confidential.
- **Live on page load, never stored:** Google Analytics (GA4) for the app and for the sponsorship QR campaign (GA4 counts each user once per query window, so stored daily numbers can't be summed), and the live Social Insights leaderboards.
- **Page:** date range and granularity, KPIs, charts, sport breakdown, ads, GA4, the QR campaign, social leaderboards and their history, and the raw data table. Also:
  - **Tutorial:** the guided tour.
  - **Settings:** a display multiplier for screenshots, kept in a cookie. It scales counts, never ratios.
  - **PDF and CSV export** of what's on screen.
- **Settings (`.env`):** `BIOSTEEL_TEAMS_BASE_URL`, `BIOSTEEL_TEAMS_USERNAME` and `BIOSTEEL_TEAMS_PASSWORD`, plus `GOOGLE_TEAM_APP_STATS_KEY_FILE`, the path to the service-account JSON key, outside `public/`. The Ad Manager report and the GA4 property IDs are in `config/team_app_stats.php`.
- **Import and comparison:** `legacy:import-team-app-stats` (with `--dry-run`) and `compare:team-app-stats` (`--from`, `--to`; by default the 30 days to yesterday). See below.

### BioSteel Team Sponsorship (`/tools/team-sponsorship`, `tool.team-sponsorship`) and Sponsorship Stats (`/tools/team-sponsorship/stats`, `tool.team-sponsorship-stats`)

Ported from the old app (plan section 5.7). Two tools with separate permissions, in the "BioSteel Teams" group.

- **Sponsorship page:** search a coach's email. Their teams come live from the BioSteel Teams API, with each team's sport, bottle count, scheduled events and a "possible fraud" flag. Live Shopify stock for the four sponsorship products is shown too. "Create Order" opens a dialog to confirm the bottle count, then:
  - creates a free Shopify draft order: bottles and sample packs at that count, one towel per 5 bottles up to 3, and a puck per bottle for hockey teams
  - emails the coach the invoice
  - records the order and its items here
  - sends Klaviyo's "Claimed Sponsorship Package" event
- **Repeat orders:** a team that already has an order is refused on the server too, not only by the hidden button (found issue 1). The script is `resources/js/tools/team-sponsorship.js`.
- **Writes:** the draft order and invoice email (`ShopifyClient::createSponsorshipDraftOrder`) and the Klaviyo event (`KlaviyoClient::sendEvent`). Both refuse while `TOOLS_EXTERNAL_WRITES` is off. The page then says so and lists what the order would have contained.
- **Stats page:**
  - totals and sponsorships per month
  - the top 10 requesters
  - the share of sponsorships whose team has never added an event, and the emails reachable through sponsored teams, from the nightly refresh
  - units sent per product per month
  - every sponsorship with its team's activity, with a CSV export of all rows (`resources/js/tools/team-sponsorship-stats.js` draws the charts)
- **Scheduled:** `team-sponsorship:refresh-activity` at 01:00 UTC. It resolves each sponsored team's BioSteel IDs (paging the whole org-wide roster) and caches its counts in `team_sponsorship_activity`.
- **One-off:** `team-sponsorship:backfill-order-items` recovered the item breakdown of orders made before items were recorded. It reads Shopify only, and the import brings its results across.
- **Settings:**
  - `SHOPIFY_STORE` and `SHOPIFY_ACCESS_TOKEN` (`services.shopify`, the REST Admin API at version 2024-01, kept for now; found issue 4)
  - `BIOSTEEL_TEAMS_*`
  - `KLAVIYO_BS_PRIVATE_API_KEY` (`config/klaviyo.php`)
  - the product and variant IDs in `config/team_sponsorship.php`

### Walmart US Listing Auditor (`/tools/walmart-us-listing-auditor`, `tool.walmart-us-listing-auditor`)

Ported from the old app (plan section 5.2). Reads only. Requesting Walmart's LISTING_QUALITY report changes no listing.

- **Data:** `walmart-us:listing-audit`, daily at 06:00 UTC. It takes 10 to 20 minutes: it syncs the catalog, requests and polls the LISTING_QUALITY report, and falls back to the Insights endpoints when the report fails or comes back empty. It then writes one audit row and its issues per SKU, plus one catalog score. `--sku=` audits one SKU; `--dry-run` writes nothing.
- **Pages:** the catalog rollup with how fresh it is, the 30-day Listing Quality trend, top issues, every audited SKU (with each score's band in words: Good 80+, Fair 50+, Poor below), and a per-SKU page with its issues.
- **Settings (`.env`):** `WALMART_US_CLIENT_ID`, `WALMART_US_CLIENT_SECRET` and `WALMART_US_ENVIRONMENT` (`config/walmart.php`). The `WALMART_CA_*` block is for Phase 3.
- **Not used yet:** `walmart_us_audit_params` (copied by the import) and `our_rule_score` are for the later rule engine. The old app's hand-run `WalmartUsAuditParamsSeeder` is not ported.

### US Product Reviews (`/tools/us-product-reviews`, `tool.us-product-reviews`)

Ported from the old app (plan section 5.3). Reads only.

- **Data:** two weekly collectors call Amazon's Customer Feedback API for every ASIN in `products` and `sc_products`, against the US marketplace, using the seller token, one request a second:
  - `feedback:collect` on Sundays at 01:00 UTC: topics, subtopics and snippets
  - `feedback:collect-trends` on Sundays at 02:00 UTC: the 6-month trend per topic

  Raw responses are kept compressed (`raw_response_gz`).
- **Page:** a summary of every ASIN (catalog, pull status, topic counts, top topics; sortable, filterable, CSV, Copy ASINs) and a detail page per ASIN (`?asin=`). Each topic is labelled positive or negative, with occurrence and star impact against the category, the 6-month trend, snippets and subtopics. The page has a Tutorial tour.
- **Settings:** the SP-API settings from step 2 (`SP_API_SELLER_REFRESH_TOKEN` and the client ID and secret).

### ASP Tracker (`/tools/asp-tracker` and `/tools/asp-tracker-bs`, `tool.asp-tracker`, `tool.asp-tracker-bs`)

Ported from the old app (plan section 5.6): one tool per store, Canadian Protein and BioSteel. What each product and variant actually sold for after every discount, by day, week or month. Reads only, until cutover.

- **Data:** every Shopify order line in `asp_sales_lines` (keyed on Shopify's line item ID), its discounts in `asp_line_discounts`, and pre-summed daily tables (`asp_daily_sales`, `asp_daily_discounts`) the page reads.
- **Scheduled, per store:** `asp:process-pending` every minute (re-fetches queued orders), `asp:catch-up` nightly (queues orders updated in the last 48 hours; until cutover the only way orders reach this app, since no webhook points here), `asp:rebuild-rollups` nightly, and `asp:backfill`, **disabled until cutover**.
- **Writes, run by hand and only after cutover:** the backfill's `bulkOperationRunQuery` and `asp:register-webhooks`' `webhookSubscriptionCreate`. Both go through `ExternalWrites` and refuse while `TOOLS_EXTERNAL_WRITES` is off.
- **Webhooks:** `POST /webhooks/shopify/asp/cp` and `/bs`, each checked against its store's secret (`SHOPIFY_CP_WEBHOOK_SECRET`, `SHOPIFY_BS_WEBHOOK_SECRET`).
- **Page:** filters (dates, day/week/month, product with search, variant, order type, channel, free items) and date presets; six headline figures; a key; ASP, product ASP and list ASP over time with units underneath (click a point, bar or period row for the discounts behind it); by-variant, by-product and by-period tables with CSV; how each number is worked out; data status; a Tutorial tour. The script is `resources/js/tools/asp-tracker.js`.
- **Settings:** `SHOPIFY_CP_STORE`, `SHOPIFY_CP_ACCESS_TOKEN`, `SHOPIFY_STORE`, `SHOPIFY_ACCESS_TOKEN` (the brands in `config/combined_shipping.php`), and the two webhook secrets.

### VC Listings Editor (`/tools/vc-listings`, `tool.vc-listings`) and SC Listings Editor (`/tools/sc-listings`, `tool.sc-listings`)

Ported from the old app (plan section 5.8). Two tools with separate permissions, in "Amazon · Listings": Vendor Central (.ca) and Seller Central (US) are separate Amazon accounts. Both pages share one view (`resources/views/tools/listings/_page.blade.php`), one script (`resources/js/tools/listings.js`) and one set of services in `app/Services/AmazonListings/`, parameterised by `ListingChannel`.

- **Table:** every active listing with its latest audit: up to 7 configurable attribute columns, A+ Content, image count and "Our Contribution" (does Amazon's live listing still match our last accepted submission). VC adds brand and manufacturer codes, Replenishment Category, the CDQ grade and Listings Items issues (LI). Search, filter buttons and column sort; listings whose contribution drifted are also listed above the table. VC is keyed by ASIN; SC by SKU, since one ASIN can have several seller SKUs.
- **Editor:** a title or arrow opens that listing's live attributes from the SP-API. Every attribute Amazon returns is editable; enum fields are dropdowns from the product type schema, and Nutrition Facts has its own section. Submitting runs Amazon's `VALIDATION_PREVIEW`, and only a clean preview is followed by the real PATCH. Every submission is logged in the edit history with Amazon's answer, rejections included (found issue 16, decided 2026-12-06); only accepted ones count toward Our Contribution. Below the form: the last audit's Listing Issues and Restrictions.
- **Writes:** the listing PATCH (`SpApiClient::patchListing` without preview) refuses while `TOOLS_EXTERNAL_WRITES` is off. The page says so, the preview still runs, and nothing is submitted or logged.
- **Rate limits:** `SpApiClient` waits out a 429 on a read (2 s, then 5 s) before returning it (found issue 21). A listing PATCH is never sent twice by itself. `ProbeClient` doesn't wait: the probe, ingestion, the history grab and the remittance pull do their own.
- **Audit Listings:** 4 SP-API reads per listing (Listings Items, Catalog Items, A+, Restrictions), in batches of 5 with the table updating as it goes. **Export All** (VC) fetches every listing live and downloads one CSV.
- **Audit columns:** admins only (found issue 9).
- **Sync Products** (SC): requests Amazon's all-listings report and updates `sc_products`. A SKU missing from a complete report is marked `Removed` and leaves the picker; its history stays (found issue 15). The daily `legacy:import-products` puts the old app's copy back until Phase 1.
- **Scheduled:** `listings:audit-run` audits every active VC and SC listing daily at 08:30 UTC until cutover, then at 08:00 as in the old app. Both apps share one SP-API rate limit, so this app's run waits for the old app's (decision 2026-12-06; `PlatformImporter::SHIFTED_UNTIL_CUTOVER`, which the platform import keeps).
- **One-off:** `listings:repair-double-encoded-audited-attributes` repaired audit rows the old app wrote double-encoded. The import brings the repaired rows across.
- **Settings:** the SP-API vendor and seller settings from step 2 (`SP_API_*`).

### VC Image Manager (`/tools/vc-image-manager`, `tool.vc-image-manager`)

Ported from the old app (plan section 5.9), in "Amazon · Listings". Vendor Central only. Script: `resources/js/tools/image-manager.js`.

- **Table:** every active VC product with its latest image audit: slots not ours, slots not live, and when it was checked. Search and column sort. Products with slots not ours, or submitted but not live, are also listed above the table.
- **Grid:** a title or arrow loads the product's 9 image slots (Main and Other 1 to 8): what's live on Amazon beside our last accepted submission, with a Live, Not live or Not ours status. Status is worked out live, by comparing our last accepted `listing_edits` row for the slot's attribute with Amazon's listing data (`ImageAuditService::computeSlotStatuses`). FRNT, SIDE and BACK can't be reached through Amazon's API.
- **Upload, Replace, Remove:** an upload is stored on the public disk (`storage/app/public/vc-image-manager/<ASIN>/`) so Amazon can fetch it by URL. Amazon validates the change (`VALIDATION_PREVIEW`); only a clean preview is followed by the real PATCH, and every submission is logged in `listing_edits` (shown in the VC Listings Editor's history). A file Amazon won't use is deleted again: preview rejected, not accepted, or writes off (found issue 22). Remove asks for confirmation first.
- **Writes:** the PATCH refuses while `TOOLS_EXTERNAL_WRITES` is off (`SpApiClient::patchListing`). The page says so; the preview still runs, and nothing is submitted, logged or kept.
- **Audit Images:** one Listings Items read per product, in batches of 5 with the table updating as it goes. There's no scheduled run. The no-JavaScript fallback pauses between products like the batches (found issue 21).
- **Settings:** the SP-API vendor settings, and `APP_URL`, which the uploaded images' public URLs are built from. `php artisan storage:link` (a deploy action) must have run.

### CDQ Listing Quality Report (`/tools/cdq-report`, `tool.cdq-report`)

Ported from the old app (plan section 5.5). Our own content quality score (0 to 100, deduction based) for every active Vendor Central ASIN. Reads only from Amazon.

- **Scheduled, Sundays (UTC):** `cdq:sync-schemas` 04:00 (product type definitions), `cdq:snapshot` 04:15 (catalog items, A+ and listing issues, deduplicated by content hash), `cdq:score` 04:45 (no API calls), `cdq:consistency` 05:15 (Anthropic, cached per content hash, model and prompt version). `legacy:import-vc-traffic` copies `vc_traffic_current` daily at 00:40 for the glance-view weights.
- **Consistency (found issue 13):** `cdq:score` gives every listing a provisional 10 of 100 for consistency; `cdq:consistency` replaces it with a real result and sets `cdq_score.consist_checked_at`. Until then the page shows "Not checked". When Anthropic gives no usable answer (no key, a failed call, an unreadable reply) the task fails and the alert email goes out, instead of passing silently.
- **Page:** grade counts, score distribution, week-over-week movement, top defects, every scored ASIN (sortable, filterable, Copy ASINs) and a work-queue CSV (`/export.csv`, ranked by points lost times glance views). `/{asin}` shows one listing's scores and defects.
- **Settings:** the SP-API vendor settings from step 2, and `ANTHROPIC_API_KEY` (optionally `ANTHROPIC_CDQ_MODEL`).
- **Check config:** `cdq_check_config_version` and its checks, `cdq_search_critical_attribute` and `cdq_title_length_band` are data, copied from the old app. The seeders are for tests and local use only.

### BioSteel Shopify Lost Sales (`/tools/biosteel-shopify-lost-sales`, `tool.biosteel-shopify-lost-sales`)

Ported from the old app's Stockout Lost Sales Estimator and renamed (decision D7). `/tools/stockout` redirects here (301, keeping the date range). Internal names stay: `config/stockout.php`, the `stockout:*` commands and the `STOCKOUT_*` settings. Reads only.

- **Page:** the latest batch of estimates, ranked by revenue lost, for a date range (presets 7/14/30/60 days or All time). A stockout overlapping the range counts only for its days inside it. Totals, confidence counts, a "How this is calculated" card, sortable and filterable table, CSV, and a Tutorial tour.
- **Scheduled:** `stockout:snapshot-inventory` every 15 minutes (a read-only sweep of every tracked variant's stock into `inventory_snapshots`) and `stockout:prune-snapshots` hourly at :17 (keeps `STOCKOUT_SNAPSHOT_RETENTION_DAYS`, default 90). The clean-up runs wherever the sweep does.
- **By hand:** `stockout:import-shopifyql-history` and `stockout:import-shopifyql-sales-history` (backfill the daily history from ShopifyQL), then `stockout:derive-intervals` and `stockout:estimate-lost-sales`. Not run here before cutover: the import copies the old app's results.
- **Webhook:** `POST /webhooks/shopify/inventory-levels-update`, HMAC-checked with `STOCKOUT_SHOPIFY_CLIENT_SECRET`, one primary-key read and one insert. No subscription points at this app until cutover. `stockout:register-webhook` creates one only when `TOOLS_EXTERNAL_WRITES=true`.
- **Canadian Protein (`/tools/canadian-protein-shopify-lost-sales`, `tool.canadian-protein-shopify-lost-sales`, decision 2026-12-10):** the same page and method for the second store. New here; the old app never had it.
  - Every Lost Sales table has a `store` column, `BS` or `CP`. Every `stockout:*` command but the clean-up takes `--store=CP`; without it, it's BioSteel.
  - It needs its own Shopify custom app on that store, with the same access as BioSteel's: `SHOPIFY_CP_STORE`, `STOCKOUT_CP_SHOPIFY_CLIENT_ID` and `STOCKOUT_CP_SHOPIFY_CLIENT_SECRET`.
  - Nothing is excluded yet and there's no RTD-to-PET rule (`stockout.stores.CP` in `config/stockout.php`).
  - `stockout:snapshot-inventory --store=CP` is registered switched off (Admin > Scheduler). The clean-up covers both stores.
  - Its webhook is `POST /webhooks/shopify/inventory-levels-update/cp`, checked against its own app's secret.
  - `stockout:derive-intervals --store=CP` and `stockout:estimate-lost-sales --store=CP` refuse until `cutover:move lost-sales`: until then `legacy:import-lost-sales` copies those two tables whole from the old app and would remove another store's rows. The history tables are safe: the import matches only `BS` rows.
- **Settings:** `SHOPIFY_STORE`, and either `STOCKOUT_SHOPIFY_ACCESS_TOKEN` (used as it is) or `STOCKOUT_SHOPIFY_CLIENT_ID` and `STOCKOUT_SHOPIFY_CLIENT_SECRET` (the tool's own custom app; a token is then fetched and cached for 20 hours). The client secret is also what the webhook's signature is checked with, so it's needed at cutover.

### Pricing Intelligence (`/tools/pricing-intelligence`, `tool.pricing-intelligence`)

Rebuilt from the Amazon.ca Price Monitor (Phase 2, `docs/phase-2-plan.md`; decision 2026-11-29: renamed, new URL and permission). `/tools/price-monitor/*` redirects, and the platform import moves `tool.price-monitor` grants to the new permission.

- **Pages:** the dashboard by province (tally tiles that filter, flagged or all rows, CSV export, copy ASINs, past scan days), trends with a drilldown per point, and alert settings. The products page stays in the old app until Phase 1; the dashboard links to it (`PRICING_OLD_PRODUCTS_URL`).
- **Data:** `price_observations` (spec 7.4). Until the end of Phase 3 every row is the old app's scan, copied hourly by `legacy:import-price-monitor` (Imports, below). The pages judge prices exactly as the old app did: each observation keeps the old status as `evaluation`, and `Categorizer` is unchanged.
- **Scan and alert, both off until the `pricing` group moves:** `price-monitor:scan` (only one app may scan Amazon.ca, and that is the old app until then) and `price-monitor:near-cost-alert` (the old app still sends it). The platform import keeps them off whatever the old app says (`PlatformImporter::DISABLED_UNTIL_CUTOVER`). Alert settings' **Send test** shows what the email would contain.
- **Scan, once on:** writes observations with the parser's status (`ok`, `no_offer`, `unavailable`, `fetch_failed`, `parse_failed`, `blocked`) and the Phase 2 fields (Subscribe & Save price, availability, deal badge, promotion, coupon). It ignores runs copied from the old app.
- **Price events** (`/events`, `pricing:events`, hourly at :50): each sustained drop in Amazon.ca's own price, per province and for all provinces.
  - **Thresholds:** in `price_event_params`, versioned. It opens at 2% below the previous price or the 30-day median, alerts at 8% within a day or 10% below the median, and closes back within 2% of the median or after 60 days.
  - **Full replay:** `pricing:events --all` replays everything. It sends no email, and is what to run after changing a threshold.
  - **Product timeline:** `/products/{id}` shows the price per province, with the events shaded.
- **Offers** (`pricing:offers-scan --tier=A` daily, `--tier=all` Mondays and Thursdays): every offer on each listing from the offers API, stored with seller IDs only. It's read-only, loads no Amazon.ca page, and is on now.
- **Attribution** (version `a2`, stored on each event as `attribution_version`): each event lists what it is consistent with:
  - a deal badge, coupon or promotion on Amazon's page, or a promotion or coupon from Amazon's reports, or a Deal Funding ask;
  - another seller at or below Amazon's new price in the 48 hours before;
  - a retailer price within $0.50 or 2% of Amazon's new price, seen in the 72 hours before, through a verified exact match (or per unit, through an equivalent-pack match);
  - aged stock at Amazon (aged 90+ day units at least 25% of on hand).

  Each is rated strong, moderate or weak, and only candidates of different kinds compete. The thresholds are versioned columns on `price_event_params`. After deploying a change to attribution, `pricing:events --all --no-alerts` recomputes it for every event.
- **Retailer prices** (`/retailers`; Phase 2 step 6, `docs/phase-2-step-6-plan.md`):
  - **BioSteel Shopify:** `pricing:retail-prices` (daily 09:45 UTC) reads every active variant's price and compare-at price, read-only, through the BioSteel store's token (it needs `read_products`). It stores one row per price state and suggests matches from SKUs and barcodes.
  - **Canadian Protein Shopify (decision 2026-12-10):** the same command reads that store too, through the ASP Tracker's token (`SHOPIFY_CP_STORE`, `SHOPIFY_CP_ACCESS_TOKEN`; it needs `read_products`). Its listings have provider `shopify_cp`. A store whose token isn't set is skipped; a store that fails makes the command fail, and the other is still read.
  - **Retailer sites (decision 2026-12-10, replacing D1):** the same command reads the public sites listed in `pricing.crawl.retailers`: Well.ca (`wellca`) and Costco.ca (`costco_ca`). `--only=<key>` reads one source.
    - **How it behaves (`App\Pricing\Retail\Crawl\PageFetcher`):** it says it is a bot (`PRICING_CRAWL_USER_AGENT`), obeys each site's robots.txt, pauses 3 seconds between requests and stops at 150 pages a run. A site that refuses it (401, 403, 429 or a bot-check page) is reported as blocked and left alone: no retry, no disguise, no sign-in.
    - **Finding products:** Well.ca's brand page lists them all (2 requests a run). Costco.ca's are found in its sitemap, then each product page is read (about 25 requests). A product the retailer adds becomes a listing on the next run.
    - **Matching:** new listings are listed under Matches, "Found on retailer sites, not matched yet", until someone matches them. A Costco.ca listing is suggested for the product its item number already matches in the hand-kept Costco table. Well.ca gives no barcode, so its matches are made by hand.
    - **Limits:** the regular and sale price aren't told apart; the price read is what a shopper pays. A changed page layout fails the run with "layout may have changed" and retires nothing.
    - **Not read:** Walmart.ca, healthyplanetcanada.com and nationalnutrition.ca refused an automated reader on 2026-12-10. Their prices stay manual (Add prices, or CSV).
    - **Adding a retailer:** a class extending `RetailerCrawler` (most shops publish schema.org data that `JsonLdProduct` reads) and a line in `pricing.crawl.retailers`.
  - **Costco:** kept by an admin on the Costco tab or as a CSV. The warehouse and Costco.ca prices are separate listings. There's no value check (D3).
  - **Any other retailer:** anyone with access adds a price with a URL or a screenshot as evidence, or imports a CSV. Screenshots are kept privately in `storage/app/private/retailer-evidence`.
  - **Matches:** a person verifies each suggestion as exact, equivalent pack (with the pack ratio) or related, or rejects it. Only verified exact and equivalent-pack matches are used as evidence.
- **Alerts (shadow):**
  - **Change emails:** `pricing:events` emails alert-level all-provinces drops that open, deepen or close, from the last 48 hours only.
  - **Digest:** `pricing:digest` (07:30 Toronto) sends the open drops and each flagged product's days in its category.
  - **Recipients:** both go to `PRICING_ALERTS_TO`, or to every active admin if that's empty. Each email says which scan it used and whether that scan was complete.
- **Tiered scan, off until the move:** `pricing:scan --tier=A` scans the top 30 products by revenue, Ontario only, every 4 hours. `--tier=B` scans everything, daily.
  - **Ceiling:** the tiers share an 800-page daily ceiling.
  - **Ranking:** ordered revenue from this app's daily sales facts, or Amazon's weekly report before there are any. It falls back to the old app's `amazon_vendor_sales` only when both are empty.
  - **Failures:** a throttled run fails, so the scheduler emails. A run with more than 30% unreadable or offerless pages is marked suspect, and admins are emailed.
- **Settings:** `config/price_monitor.php` (the scanner's, unchanged) and `config/pricing.php` (retention, tiers, ceiling, offers, alerts, the old products page).

### Amazon data foundation (Phase 1, `docs/phase-1-plan.md`)

Every Amazon pull for later tools goes through one pipeline (`App\Amazon\Ingestion\IngestionPipeline`, spec 6.1). It only reads: requests go through `AmazonFetcher` and the read-only `ProbeClient`.

- **Ledger:** each pull is an `amazon_report_requests` row. Its raw document is kept gzipped in `storage/app/private/amazon/raw/` with its SHA-256.
- **Coverage:** each period gets an `amazon_ingestion_coverage` row: `complete`, `provisional` (the last 7 days), `partial`, `missing` or `quarantined`. A failed request is `missing`, never zero. A period whose unit total moves more than 20% from the last published pull is quarantined until someone publishes it.
- **Facts:**
  - `amazon_asin_daily_facts`: sales and inventory per ASIN and day
  - `amazon_asin_weekly_metrics`: costs, traffic and Subscribe & Save
  - `amazon_forecast_vintages`: Amazon's forecast, with revision numbers
  - `amazon_po_lines`, plus the view `amazon_po_lines_latest`
  - `amazon_sales_period_reports`: Amazon's own weekly and monthly report
- **Restatements:** every changed value appends to `amazon_fact_revisions`.
- **The gate check for later tools:** `Coverage::blocking($family, 'DAY'|'WEEK', $from, $to)` lists the periods a forecast must not use.
- **Thresholds:** in `ingestion_params`, versioned.
- **Scheduled pulls** are on and start at 10:00 UTC, after the old app's. One `amazon:ingest <source>` task per source:
  - daily: `vendor-sales-daily`, `vendor-inventory-daily`, `purchase-orders`, `amazon-forecast`
  - Mondays: `vendor-sales-weekly`, `weekly-costs`, `weekly-traffic`, `weekly-subscriptions`
  - then `catalog:refresh` at 13:30 and `compare:amazon-data --record` at 14:00

  A failed or quarantined pull fails the task, so the scheduler emails admins.

```bash
$PHP amazon:ingest vendor-sales-daily                      # the usual window
$PHP amazon:ingest vendor-sales-daily --from=2026-10-01 --to=2026-10-31
$PHP amazon:ingest-release 123                             # publish quarantined coverage #123
$PHP amazon:reprocess data-kiosk-daily                     # re-read saved documents after a parser fix (no Amazon calls)
```

### Data Reliability (`/tools/data-reliability`, `tool.data-reliability`)

A view over the ledger (spec 12.4). It shows:
- each feed's last period, freshness, missing and quarantined counts
- quarantined periods, which an admin can publish
- failed requests and restated values
- the daily match with the old app: the Phase 1 gate, 14 green days in a row
- the latest scan runs
- the probe's capability registry, in summary

### Capability registry (`/tools/data-reliability/capabilities`, `tool.data-reliability`)

What this Amazon.ca account can call, as `amazon:probe` last found it (spec section 6, layer 2). The page lists every capability in the probe's catalog, so one never probed on this server shows as "untested". For each capability it shows:
- the last result, with Amazon's HTTP status and error code;
- what in this app relies on it, and whether a feed checks it before each pull;
- the spec's fallback if it fails (section 8, "To probe").

Each capability's own page lists the fields Amazon returned (filled, empty and zero rates, ranges), the fields it rejected or never filled, and the request. None of these carry ASINs or amounts (decision 2026-11-24). The "used by" list lives in `App\Amazon\Probe\CapabilityRegistry::USES`, and a test keeps its keys in step with `ProbeCatalog`. Read-only: nothing on the page calls Amazon.

### Catalog Reconciliation (`/tools/catalog-reconciliation`, `tool.catalog-reconciliation`)

Every ASIN from every source, and what each is missing (spec 12.3). The gaps it flags:
- active, but not in Amazon's latest forecast
- in the forecast, but not an active product
- selling, but with no product or vendor SKU
- no unit spec
- no family (the old app's "Product Line" group, `CATALOG_FAMILY_DIMENSION`)
- no cost or COGS

`catalog:refresh` fills `catalog_asins` with every ASIN any source returned. Unit specs (`product_unit_specs`, by ASIN, versioned by date) are edited per ASIN or uploaded as a CSV with an `asin` column. Products themselves are still edited in the old app.

### Products (`/tools/products`, `tool.products`)

The Vendor Central (.ca) product list. Lesley decided on 2026-11-29 that product editing moves here. It ports the old Price Monitor products page with its rules unchanged:
- **Add, edit, retire:** a product without a SKU can't be reactivated, and product types become UPPER_SNAKE_CASE.
- **Case packs:** dated history, kept in `product_case_pack_history`.
- **Vendor Central import:** an unmodified bulk listing export (.xlsm or .xlsx). It updates by ASIN and never changes `active` or `cogs` (A.3). It refreshes `product_catalog_attributes` and seeds the product groups for new products.
- **`products:import-mrp-cogs`:** loads COGS from the MRP workbook.

**Read-only until `cutover:move products`** (group `products` in `config/cutover.php`). Before that, `legacy:import-products` copies the old app's list over this one every night. The move:
1. copies the tables one last time
2. runs `compare:products`, which hashes every product table on both sides
3. switches the page on

The old app's Amazon tools keep their own product list until Phase 3, so a change to cost or COGS they need must be made there too.

### PO Checker, PO Stats and PO Classification (`/tools/po-checker`, `/tools/po-stats`, `/tools/po-classification`)

Phase 3, batch 1 (`docs/phase-3-batch-1-plan.md`): the old app's PO tools, ported with their tests. They read Phase 1's PO lines (`amazon_po_lines_latest`, with the old app's rule for the latest line).
- **PO Classification:** `po:classify` runs daily at 11:00 UTC, after the PO pull. It classifies each line as bulk buy, algorithmic or review queue, with the old rules unchanged. A PO is "review" when a line is in the review queue and none is a bulk buy (B.2). Overrides are set on the page.
- **PO Stats:** volume, acceptance and lost revenue for any date range, counting only POs whose accepted quantities are known. The rest are counted and shown as unknown.
- **PO Checker:**
  - **Stock check:** upload a POItemExport, then check every SKU against Cin7 stock live: FEFO batches, 120-day minimum expiry, caddies (A.2). Needs `CIN7_API_KEY` and `CIN7_BRANCH_ID`.
  - **Exports:** the accepted file for Amazon, the Cin7 CSV and the updated forecast file. Nothing is sent anywhere.
  - **Price drops:** each SKU card shows the Amazon.ca price drop the PO follows, if any.

### Net Realized Price, Net PPM Monitor and Deal Funding (`/tools/net-realized-price`, `/tools/ppm-monitor`, `/tools/deal-funding`)

Phase 3, batch 2 (`docs/phase-3-batch-2-plan.md`): the old app's margin tools, ported with their tests. They read Phase 1's weekly costs through the `amazon_weekly_costs` view (the old `nrp_cost_current` columns), so the old app's own `nrp:snapshot` pull isn't needed here.
- **Net Realized Price:** what Amazon pays per unit after contra-COGS, against the five deduction rate boxes, with the buy-type split and the bulk-buy calculator.
- **Net PPM Monitor:** Amazon's own margin. The CRaP watchlist also lists a product with an open all-provinces Amazon.ca price drop, or one heavy for its price: ship weight per dollar of ASP at or above the threshold on the Parameters tab (100 g/$ to start). Ship weights come from the unit specs on Catalog Reconciliation.
- **Deal Funding:** unit-weighted ASP and the 15/20/25% funding guide. The 30-day low and agreement imports read Price Monitor's scans (`price_observations`).
- **Cost changes:** the watchlist's "cost increase in flight" reads the old Marketplace Forecast's log, copied daily by `legacy:import-cost-changes` until batch 4.

### Amazon Sales Trends and Geo Sales Intelligence (`/tools/amazon-sales-tracking`, `/tools/geo-sales`)

Phase 3, batch 3 (`docs/phase-3-batch-3-plan.md`): the old app's sales views, ported with their tests.
- **Sales Trends** reads `amazon_sales_rollups`: weekly (Sunday to Saturday) and monthly totals per ASIN that `amazon:rollup-sales` builds from the daily facts at 10:45 UTC. A period appears once every day in it has been pulled. Months before the daily history come from Amazon's monthly report. Product groups are edited on its Groups page.
- **Geo Sales** keeps its own tables. Until the `sales` group moves they are copied from the old app; after it, `geo:snapshot` pulls them on Mondays at 13:00 UTC, in Canadian dollars (found issue 45). Availability comes from Pricing Intelligence's latest scan, leaving out pages that couldn't be read.

### PO Forecasting, Marketplace Forecast and Stock Forecast (`/tools/po-forecasting`, `/tools/marketplace-forecast`, `/tools/stock-forecast`)

Phase 3, batch 4 (`docs/phase-3-batch-4-plan.md`): the old app's forecast tools, ported with their tests. They read this app's data through `App\Forecast\ForecastInputs` and pull nothing from Amazon. A run refuses when a sales day it needs is missing (B.1).
- **PO Forecasting:** `po:forecast-run` (Mondays 11:30 UTC) simulates the predicted algorithmic reorders from the daily sales, the daily inventory and the classified PO history. The corrected simulator (spec 9.3: open POs in the starting position, a lead time before a predicted order arrives, the overstock check at every reorder date) runs beside it in shadow; compare the two on the Shadow tab, and switch there (decision 2026-11-29).
- **Marketplace Forecast:** wraps PO Forecasting's live run. Amazon's forecast comes from Phase 1's daily `amazon_forecast_vintages`, a week split by day across months. Sales-In includes bulk-buy units, with algorithmic, bulk and total shown per month, and its run is saved by `po:forecast-run`, not when someone opens the page.
- **Stock Forecast:** `stock-forecast:run` (daily 11:15 UTC) walks each active product's on-hand inventory forward against Amazon's open POs, which `amazon:ingest open-purchase-orders` pulls daily at 10:50 (New and Acknowledged, created in the last 180 days, replaced each pull).
  - **The verdict is the forecast engine's** (decision 2026-12-10): `StockRisk::verdictRows()`, described under "Stock risk" below. A row's `basis` is `forecast`, with the run and daily rate it used.
  - **The 30-day average** is still computed. Its verdict is kept in `avg30_risk_status` and `avg30_stockout_date`, and it decides a product the model has no forecast for (`basis` `average30`). It decides every product when the live model's latest run is more than 14 days old; the command and the page then say so.
  - The Control Centre's stock-out rule and product cards read the same rows.

### Forecast Accuracy Lab and the new forecast engine (`/tools/forecast-accuracy-lab`)

Phase 3, batch 5 (`docs/phase-3-batch-5-plan.md`; decisions 2026-11-30). The new demand models (spec 9.1) run in shadow beside `flat90`, the current trailing 90-day average, and replace it only when one passes every gate (spec 9.7) and an admin switches it on the Lab. Everything reads this app's tables; nothing writes outside.
- **Code:** `App\Forecast\Engine`. `HistoryLoader` builds weekly sales, availability, families and events; `DemandEngine` cleans and fits the seven models (`flat90`, `b13`, `e13`, `damped`, `seasonal_naive`, `amazon_mean`, `blend`); `Backtester` and `PoScorer` score them (spec 9.6); `Gates`; `ForecastRunner`; `SupplyExport`; `DemandEventSync`. Every assumption is a `forecast_params` column, versioned.
- **Tasks:** `forecast:sync-demand-events` (daily 11:05 UTC), `forecast:backtest` (Mondays 11:10), `forecast:run` (Mondays 11:20). `po:forecast-run` at 11:30 then feeds the live model's weekly forecast, and case packs, to the corrected simulator (spec 9.3 changes 4 and 5); while `flat90` is live the flat velocity is the demand.
- **Demand events:** filled from Pricing Intelligence's price events and coupon or deal badges, and Deal Funding's asks. Anyone with access can add a planned event on the Lab. A large unconfirmed one is left out of the live model's runs once a model other than `flat90` is live.
- **Supply export:** CSV or XLSX from the Lab: Amazon wholesale units per ASIN per month, mean, low and high, from the latest live PO forecast run, with the model and run on the first row (spec 9.5).
- **Stock risk (spec 9.4):** `App\Forecast\Engine\StockRisk`, Stock Forecast's verdict since the decision of 2026-12-10, and a Lab tab.
  - It walks each product's Amazon on-hand units forward a day at a time on the live model's latest forecast.
  - It credits only Acknowledged open POs, on ship-window end plus `po_arrival_days` (35). POs whose expected arrival has passed are dropped, as Stock Forecast does.
  - It reports the first day the balance goes negative, up to `stock_horizon_days` (90). Both settings are `forecast_params` columns.
  - The Lab tab builds it on each view and shows the 30-day average's verdict beside it, flagged where the two differ.

### Control Centre and the exception engine (`/tools/control-centre`)

Phase 4, batch 1 (`docs/phase-4-plan.md`; decisions 2026-12-01). Eight rules (spec 11.1) turn signals from every Amazon tool into incidents, one per product (or feed), ranked by spec 11.3. Each incident keeps its three money figures apart (realized loss, weighted exposure, gross sales at risk), each the largest of its signals', never a sum. The engine reads only this app's tables.
- **Code:** `App\Incidents`: `Rules\*` (one class per rule, each versioned), `Context` (contribution per unit, expected units, the completeness check), `Engine` (grouping, clearing, auto-resolve), `Ranking`, `Digest`. Thresholds and weights are `exception_params` columns, versioned.
- **Shadow:** every rule starts in shadow: only admins see its incidents, and nobody is emailed. After 14 days an admin can switch it to notifying under Rules and digest. Only admins acknowledge, assign or resolve.
- **Tasks:** `incidents:evaluate` (daily 11:40 UTC), `incidents:digest` (07:30 Toronto, to every admin or `CONTROL_CENTRE_DIGEST_TO`; sends nothing while every rule is in shadow), `control-centre:summarize` (off until the `control-centre` group moves; the nightly AI summary on each product card).
- **Products tab:** the old VC Birdseye's cards, ported onto this app's tables (`App\Services\ControlCentre\ProductCards`).

### Deductions Tracker and promotion actuals (`/tools/deductions-tracker`)

Phase 4, batch 2 (`docs/phase-4-plan.md`; spec 12.1, 12.2, 12.5). What Amazon actually paid and deducted, by month and category, against Net Realized Price's rate boxes, and each deduction's dispute status.
- **Code:** `App\Deductions` (`RemittancePuller` for the Finance Remittance API 2026-03-17, `RemittanceUploadParser` for the Vendor Central export, `Categorizer` with the admin-editable `deduction_rules`, `RemittanceStore`, `DeductionStats`) and `App\Promotions\PromotionPuller` (the promotion and coupon performance reports).
- **Tasks:** `deductions:pull` (daily 08:40 UTC, the last 60 days; `--days=365` once for the year the API keeps) and `promotions:pull` (daily 08:00 UTC, promotions that started in the last 60 days; `--days=730` once). Both only read, and print counts, never amounts.
- **Where it feeds:** actual rates under Net Realized Price's rate boxes; promotions and coupons as demand events (`amazon_promotion`, `amazon_coupon`, seen after the fact, so they never lift a forecast); funded promotions as asks in Deal Funding's margin; the Control Centre's ninth rule, deduction anomaly, and the data reliability rule's check on both pulls.
- **Who:** anyone with access records a dispute status and note. Only admins change a line's category, the rules, or upload an export.

### Shared product lists

`products` (Vendor Central, .ca), its product groups, case packs and catalog attributes, and `sc_products` (Seller Central, US) are copies of the old app's tables. `legacy:import-products` mirrors them, IDs included, and runs daily at 00:30 UTC as the "Products Sync From Old App" task.
- **Once moved:** after `cutover:move products`, the product tables are skipped and edited on Products. After the listings group moves, `sc_products` is skipped too.
- **SC Sync Products:** it also writes `sc_products`. A SKU it added that the old app has under another ID is removed before the mirror, which then brings the old app's row in.

## Imports from the old app

### `legacy:import-platform`

Copies the platform tables from `tools_db` through the read-only `legacy` connection. It is safe to run again: each run brings this app back in line with the old one. It prints counts only.

```bash
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-platform --dry-run   # reports, then rolls back
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-platform
```

| Table | How |
| --- | --- |
| `users` | IDs preserved. Name, email, Google ID, verified and disabled dates are overwritten from the old app; the theme and text size chosen here are kept. Password hashes and remember tokens are not copied, and any here are cleared |
| `roles`, `permissions` | Matched by name and guard |
| User roles and direct permissions, role permissions | Replaced with the old app's for each imported user, re-mapped to the new IDs |
| `google_workspace_domains` | Matched by domain |
| `activity_log` | Matched on `legacy_id` (the old row's ID). This app's own entries are kept. Read 1,000 rows at a time with a short pause between |
| `tools` | Matched by slug. The old app's order and active flag are copied onto tools already registered here. Tools not ported yet are not created. A renamed tool (`stockout` is now `biosteel-shopify-lost-sales`) takes the old slug's order and flag, and the old `tool.stockout` grants become `tool.biosteel-shopify-lost-sales` |
| `teams`, `team_user` | Team IDs preserved. Each imported team's members are brought in line with the old app. A team name already used by a different ID here stops the import |
| `scheduled_tasks` | Matched by command (`DISABLED_UNTIL_CUTOVER` by the command's name, so `asp:backfill CP` and `asp:backfill BS` both count). The old app's enabled flag, schedule and timezone are copied onto tasks registered here; tasks not ported yet are not created. `asp:backfill` always stays disabled until cutover, and `stockout:prune-snapshots` always takes `stockout:snapshot-inventory`'s flag (decision 2026-12-02). Run history is not copied |

It stops before writing anything, and names the IDs, if an old user would overwrite a different person here: their email belongs to another ID, or their ID belongs to someone with a different email and Google ID (a person who signed in here first). Each ported tool adds its own tables to it.

### `legacy:import-team-app-stats` and `compare:team-app-stats`

```bash
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-team-app-stats --dry-run
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-team-app-stats
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan compare:team-app-stats
```

| Table | How |
| --- | --- |
| `team_app_snapshots` | Upserted on `captured_at`; the old app's reading wins for an hour both apps captured. IDs are this app's own |
| `team_app_category_snapshots` | Each imported snapshot's sport rows brought in line with the old app's, re-mapped to the new snapshot IDs |
| `team_app_ad_snapshots` | Upserted on `date` |
| `team_app_social_post_snapshots`, `team_app_social_follow_snapshots` | Upserted on (`captured_at`, `period`, `rank`) |
| `team_app_snapshot_teams_backup`, `team_app_category_snapshots_backup` | The old team-totals correction's backups, re-mapped to the new snapshot IDs |

The comparison runs the page's own report (`TeamAppStatsService`) against both databases for the same period. It prints row counts and a hash per section, and exits non-zero if any section differs.

### `legacy:import-walmart-us` and `compare:walmart-us`

```bash
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-walmart-us --dry-run
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-walmart-us
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan compare:walmart-us
```

| Table | How |
| --- | --- |
| `walmart_us_items` | Upserted on `sku` |
| `walmart_us_listing_snapshot` | Upserted on (`sku`, `content_hash`) |
| `walmart_us_listing_audits` | Upserted on (`sku`, `run_at`), snapshot re-mapped. This app's own runs (a different `run_at`) are left alone |
| `walmart_us_listing_audit_issues` | Each imported audit's issues brought in line with the old app's |
| `walmart_us_catalog_scores` | Matched on `run_at` |
| `walmart_us_audit_params` | Matched on `effective_from`; `changed_by` kept when that user exists here |

The comparison covers catalog scores, SKU audits and their issues for a period (by default the 60 days to yesterday), and the catalog items as they are now. It matches rows on their natural keys. Rows from this app's own nightly runs are counted as "only here", not as a difference.

### `legacy:import-products`, `legacy:import-us-product-reviews` and `compare:us-product-reviews`

```bash
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-products
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-us-product-reviews --dry-run
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-us-product-reviews
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan compare:us-product-reviews
```

Both imports mirror the old tables exactly, IDs included (`App\Legacy\TableMirror`): rows are upserted on `id`, and rows the old app doesn't have are deleted, children first. For the six `feedback_*` tables, this means rows this app's own collectors wrote during shadow running are replaced by the old app's, so the two apps' IDs never collide (plan section 6, "The old app wins").

The comparison runs the summary page's query against both databases and hashes every row of the six tables, raw responses included. Run it right after the import: once this app's collector has run again, it differs until the next import.

### `legacy:import-lost-sales` and `compare:lost-sales`

```bash
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-lost-sales --dry-run
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-lost-sales
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan compare:lost-sales
```

| Table | How |
| --- | --- |
| `inventory_history_daily`, `sales_history_daily` | Upserted on (product title, day); the old app's values win. IDs are this app's own |
| `variant_availability_intervals`, `lost_sales_estimates` | An exact copy, IDs included (`TableMirror`) |
| `inventory_snapshots` | Not copied (spec 14.1). This app's sweep fills it |

The comparison hashes every row the page reads in both databases: the history tables on (product title, day), sorted in PHP so the two databases' text sorting can't matter, and intervals and estimates whole, in ID order. Counts and hashes only.

### `legacy:import-cdq-report` and `compare:cdq-report`

```bash
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-vc-traffic
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-cdq-report --dry-run
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-cdq-report
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan compare:cdq-report
```

The eight `cdq_*` tables are mirrored with their IDs (`TableMirror`, in small batches for the large snapshot and schema rows), so the old app's rows replace this app's own Sunday runs. After the copy every score is the old app's, so `consist_checked_at` is cleared. `cdq_llm_cache` is only added to, never pruned: this app's Anthropic answers stay valid. The comparison hashes the eight tables in ID order, large documents by md5, and leaves out `consist_checked_at` and the cache.

### `legacy:import-asp-tracker` and `compare:asp-tracker`

```bash
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-asp-tracker --dry-run
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-asp-tracker
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan compare:asp-tracker
```

The largest import (about 1.4 million lines). It works 1,000 orders at a time, each batch in its own short transaction with a pause between, so the shared server never holds one long transaction:

| Table | How |
| --- | --- |
| `asp_sales_lines` | Upserted on the line item ID for every order the old app has. A line this app has for one of those orders and the old app doesn't is removed. Orders only this app has are left alone |
| `asp_line_discounts` | Brought in line with the old app's for each of those orders (only the difference is written) |
| `asp_pending_orders` | Upserted on (store, order ID) |
| `asp_ingest_log` | An exact copy, IDs included. Without the old backfill rows, the backfill would start over at cutover |
| `asp_daily_sales`, `asp_daily_discounts` | Rebuilt for both stores at the end, not copied |

`--dry-run` reads and counts only and writes nothing. The comparison covers orders placed more than three days ago (`--days`), hashing lines, discounts and the rebuilt rollups as sets (`App\Legacy\MultisetHash`), since IDs differ between the apps.

Both apps keep saving orders while they run side by side, so a small difference in lines or discounts is normal. When there is one, the comparison finds the orders that differ and sorts them by their newest line save time (the import copies `updated_at`): only in the old app, only here, saved in the old app after this copy, saved here after the old app, or different with the same save time. It prints a count of orders and lines and the newest save time on each side, never order values. Saves in the old app after the import started are the two apps both running: re-run the import and compare straight after. "Different, same save time", or orders only in the old app whose newest save there came before the import, need a look.

### `legacy:import-team-sponsorship` and `compare:team-sponsorship`

```bash
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-team-sponsorship --dry-run
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-team-sponsorship
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan compare:team-sponsorship
```

`orders`, `order_items` and `team_sponsorship_activity` are copied exactly, IDs included (order items point at their order by ID), in one transaction. The old app wins, so this app's own activity refresh is replaced on each run. Two tables have a second unique key: orders on the Shopify ID, and activity on email and team, compared case-insensitively. A row here that holds a key the old app has under a different ID is removed first, then replaced by the old app's row. The comparison hashes the three tables and the Stats page's figures: totals, orders per month, units per product per month, and the activity sums. It needs to run again at cutover (plan section 6).

### `legacy:import-listings` and `compare:listings`

```bash
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-listings --dry-run
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-listings
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan compare:listings
```

The eight VC and SC tables are copied exactly, in one transaction: edits, audits and column settings with their IDs (`App\Legacy\ListingsImporter`, through `TableMirror`), and the two attribute catalogs on their `attribute_key`. The old app wins, so audits this app's daily run added are replaced. Edits and audits point at users and products, so run `legacy:import-platform` and `legacy:import-products` first. The comparison hashes all eight tables and each page's figures from the latest audits: listings audited, failed fetches, A+ statuses, contribution matches and drifts, open issues, the last full audit, edits by status and the columns in force. Either app's daily audit (08:00 UTC in the old app, 08:30 here) changes these, so run it right after the import. It needs to run again at cutover, especially for `listing_edits` (plan section 6).

### `legacy:import-image-manager` and `compare:image-manager`

```bash
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-image-manager --dry-run
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan legacy:import-image-manager
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan compare:image-manager
```

`image_audits` is copied exactly, IDs included; the old app wins. The image submissions are in `listing_edits`, which `legacy:import-listings` copies, so run that (and `legacy:import-products`) first. The comparison hashes `image_audits` and the page's figures from the latest audits. It also checks that every image file the old app's accepted submissions point at is on this app's disk ("Image files on disk here"). On 2026-11-24 there were none: no image had ever been submitted through the old tool.

**Image files at cutover** (plan section 5.9, "Files"). Amazon was given each uploaded image as a public URL on the old hostname, and those URLs are never rewritten. So copy the files across before `tools.biosteel.com` points here, and run the comparison again. Check the old app's path first; this assumes the usual Plesk layout:

```bash
sudo rsync -a --chown="$(stat -c %U:%G .)" /var/www/vhosts/tools.biosteel.com/httpdocs/storage/app/public/vc-image-manager/ storage/app/public/vc-image-manager/
```

### `legacy:import-price-monitor` and `compare:price-monitor` (Phase 2)

The old app keeps scanning Amazon.ca until the end of Phase 3 (decision 2026-11-29). Until then, Pricing Intelligence reads a copy of its scans.

- **Hourly copy:** the scheduled task `legacy:import-price-monitor` runs at :45. It copies scan runs, new price checks and the alert settings. Price checks become `price_observations`, keeping their IDs, with `source = old_app`.
- **Statuses:** each check gets a new status from the old seller column: `ok`, `no_offer`, `unavailable`, `fetch_failed` or `blocked`. The old status is kept as `evaluation`.
- **`--full`:** by default only checks past the highest ID already copied are read, since the old app never changes a check. `--full` reads them all again.
- **`compare:price-monitor`:** turns every copied observation back into the old row and hashes both sides. It also compares scan runs and the alert tables.
- **Unreliable column:** `page_list_price` from the old app is unreliable (found issue 38).
- **Local check:** on the restored copy, 52,360 checks took 11 s and 79 MB under 256M. The hourly run takes under a second.
- **`pricing:prune`** runs daily at 03:25. It deletes observations older than three years (`pricing.observation_retention_days`) and the queue rows of scans older than 14 days.

```bash
$PHP legacy:import-price-monitor     # new checks only
$PHP legacy:import-price-monitor --full
$PHP compare:price-monitor
```

### `legacy:import-amazon-data` and `compare:amazon-data` (Phase 1)

- **Import (run once, safe to re-run):** copies the old app's Amazon data into the Phase 1 fact tables:
  - weekly and monthly sales reports
  - weekly costs, traffic and Subscribe & Save. Whole weeks only (found issue 39)
  - forecast snapshots, as revision 1
  - PO lines. An API row's unknown quantities become null (B.2)

  Each table is one ledger request, with coverage for its periods. A week this app has pulled itself is never overwritten. An old value that changes later is a revision. `--dry-run` rolls back.
- **Compare (the Phase 1 gate):** checks the rows this app pulled itself against the old app's, within 0.5%, for settled periods. These are daily sales summed to weeks, weekly costs, traffic, Subscribe & Save, forecasts and PO lines. It prints counts and percentages only. `--record` stores the day's result (scheduled at 14:00).
- **Local check:** the full import of the restored copy took 25 s and 85 MB under 256M (182,000 forecast rows, 55,000 PO lines). A re-run changes nothing.

```bash
$PHP legacy:import-amazon-data
$PHP compare:amazon-data            # --weeks=8 by default
```

### `legacy:import-purchase-orders` and `compare:purchase-orders` (Phase 3, batch 1)

- **Import:** copies the PO tools' own tables from the old app, IDs preserved:
  - uploaded PO and forecast files and their lines
  - Cin7 checks
  - classification parameters, overrides, holidays and warehouses

  It runs daily at 10:50 UTC until the `purchase-orders` group moves, then refuses. Classifications aren't copied: `po:classify` computes them here.
- **Compare:** hashes every copied table. It also runs this app's classifier on the old app's own latest PO lines and checks the result line by line against the old app's stored classification. It prints counts and hashes only.
- **Local check:** the import took 7 s and 83 MB. The comparison took 36 s and 173 MB under 256M, and all 20,289 classified lines matched.

```bash
$PHP legacy:import-purchase-orders
$PHP compare:purchase-orders
$PHP cutover:move purchase-orders   # leave the old app's po:snapshot and po:classify on (its PO Forecasting needs them)
```

### `legacy:import-margin`, `legacy:import-cost-changes` and `compare:margin` (Phase 3, batch 2)

- **Import:** `legacy:import-margin` copies the margin tools' own tables, IDs preserved: deduction rates and settings, PPM settings and cost scenarios, and Deal Funding asks. It runs daily at 10:55 UTC until the `margin` group moves, then refuses. `legacy:import-cost-changes` copies `product_cost_changes` at 10:57 until the `forecast` group moves (batch 4).
- **Compare:** hashes every copied table, then checks each ASIN's weekly cost totals over the last 13 settled weeks (units, revenue, shipped COGS, contra-COGS, sales discount) against the old app's `nrp_cost_current`, within the Phase 1 gate's 0.5%. The tools' calculations are unchanged, so equal inputs give equal figures. It prints counts, hashes and percentages only.
- **Local check:** both imports and the comparison took under a second and 68 MB under 256M; everything matched, 114 ASINs.

```bash
$PHP legacy:import-margin
$PHP legacy:import-cost-changes
$PHP compare:margin
$PHP cutover:move margin   # leave the old app's nrp:snapshot on (its VC Birdseye needs it)
```

### `legacy:import-geo-sales`, `amazon:rollup-sales` and `compare:sales-views` (Phase 3, batch 3)

- **Import:** copies Geo Sales' lookups, seasonality index and `geo_sales_current`, IDs preserved, daily at 11:05 UTC until the `sales` group moves. The current table is copied by pull time: the first run copies about half a million rows, later runs only the latest pull.
- **Rollups:** `amazon:rollup-sales` rebuilds the last 10 weeks and two months; `--all` rebuilds everything.
- **Compare:** checks the weekly and monthly rollups against the old app's `amazon_vendor_sales` per ASIN and period within 0.5%, and hashes every copied Geo table. Counts, hashes and percentages only.
- **Local check:** the first Geo import took 58 s and 88 MB under 256M; everything matched.

```bash
$PHP amazon:rollup-sales --all
$PHP legacy:import-geo-sales
$PHP compare:sales-views
$PHP cutover:move sales
$PHP geo:backfill country_province --restart   # after the move: history again in CAD
$PHP geo:backfill province_city 2025-01-01 1 --restart   # one month per request keeps each document small
```

### `legacy:import-forecast`, `amazon:ingest open-purchase-orders` and `compare:forecast` (Phase 3, batch 4)

- **Import:** copies the forecast tools' settings, overrides, scenarios, adjustments, ramps, end-of-life queue and run history, IDs preserved, daily at 11:10 UTC until the `forecast` group moves. `legacy:import-cost-changes` stops at the same move.
- **Open POs:** `amazon:ingest open-purchase-orders` (10:50) keeps Amazon's currently open POs for Stock Forecast.
- **Compare:** hashes every copied table, then reruns PO Forecasting and Stock Forecast here for the old app's latest usable run and checks the inputs per ASIN. It says which reading of the old sales window the old figures match. Counts, hashes and percentages only.
- **Local check:** the import took 7 s and 79 MB under 256M; every table matched.

```bash
$PHP amazon:ingest open-purchase-orders
$PHP legacy:import-forecast
$PHP compare:forecast
$PHP cutover:move forecast   # leave the old app's forecast runs and PO pulls on (its VC Birdseye needs them)
```

## Moving tools from the old app

Tools move one group at a time (plan section 6, decision 2026-12-07). The old app stays live at `tools.biosteel.com` for everything not rebuilt yet. Groups are defined in `config/cutover.php`.

```bash
PHP="sudo -u $(stat -c %U .) /opt/plesk/php/8.4/bin/php artisan"
$PHP cutover:status            # each group, and whether it runs in the old app or here
$PHP legacy:sync --dry-run     # every import as a dry run, timed
$PHP legacy:sync               # every import, then every comparison, skipping moved groups
$PHP cutover:move listings     # one group: final import, comparison, then it runs here
$PHP cutover:undo listings     # move it back
```

**Moving a group:** first switch its scheduled tasks and tools off in the old app (Admin > Scheduler, Admin > Tools). Then `cutover:move <group>` runs its imports one last time and its comparisons, and records the move only if they all match. From then on:
- its external writes are allowed
- its `legacy:import-*` commands refuse to run, since this app owns its data
- `legacy:import-platform` leaves its tools' and tasks' settings alone
- for the listings group, `legacy:import-products` stops copying `sc_products`

The command lists the group's tasks here and its next steps (webhooks, schedule changes, one real test change).

**Rolling back:** `cutover:undo <group>`, then switch it back on in the old app and point any webhooks back. Anything written here since the move isn't in the old app.

### Shopify webhook subscriptions

Subscriptions made through the API don't show in the Shopify admin. Each one belongs to the Shopify app whose token created it, and Shopify signs its deliveries with that app's secret. This app's clients can list and delete their own app's subscriptions, so these tinker commands do both. Run them on the server with `PHP` set as above, and run `set +H` first so bash leaves the `!` alone.

**List** (read-only). This prints the app each client acts as, then each subscription's ID, topic and URL:

```bash
# Lost Sales (Stockout app, BioSteel store). For Canadian Protein, add ->forStore('CP') after the closing bracket of app(...)
$PHP tinker --execute="print_r(app(App\Services\Stockout\ShopifyGraphQlClient::class)->query('{ currentAppInstallation { app { title } } webhookSubscriptions(first: 25) { edges { node { id topic uri createdAt } } } }')['data']);"

# ASP Tracker, both stores
$PHP tinker --execute="foreach (['CP','BS'] as \$s) { \$r = App\Services\AspTracker\OrderFetcher::client(\$s)->query('{ currentAppInstallation { app { title } } webhookSubscriptions(first: 50) { edges { node { id topic uri } } } }'); echo \$s.' as '.(\$r['data']['currentAppInstallation']['app']['title'] ?? '?').PHP_EOL; foreach (\$r['data']['webhookSubscriptions']['edges'] ?? [] as \$e) { echo '  '.\$e['node']['id'].' '.\$e['node']['topic'].' '.\$e['node']['uri'].PHP_EOL; } }"
```

**Delete one** by its ID from the list. Use the ASP client (`App\Services\AspTracker\OrderFetcher::client('CP')` or `'BS'`) in place of the Stockout one for an ASP subscription:

```bash
set +H
$PHP tinker --execute="print_r(app(App\Services\Stockout\ShopifyGraphQlClient::class)->query('mutation(\$id: ID!) { webhookSubscriptionDelete(id: \$id) { deletedWebhookSubscriptionId userErrors { message } } }', ['id' => 'gid://shopify/WebhookSubscription/<id>'])['data']);"
```

**Create:** use `stockout:register-webhook` and `asp:register-webhooks CP|BS`, not tinker. They skip a subscription that already exists, and they refuse until the group has moved.

**History (2026-11-29):** the old app's subscriptions at `tools.biosteel.com` were deleted this way: one for Lost Sales and four on each ASP store. A `cutover:undo` of either group would need them registered again from the old app.

**Checking deliveries:** look at the status codes in the access log. A 401 means the signature didn't match the secret in `.env`, so the subscription belongs to a different app.

```bash
grep "webhooks/shopify" /var/www/vhosts/system/tools.coachwoodgroup.com/logs/access_ssl_log | awk '{print $7, $9}' | sort | uniq -c
```

## One-time commands

### `amazon:probe` (Phase 0)

The probe is a read-only check of what the Amazon account can call. It tries 25 capabilities once each: reports, Data Kiosk field groups, Finance Remittance, Vendor Orders per vendor code, and seller offers on Amazon.ca. The results go into the `amazon_capabilities` table, which later code checks before relying on an endpoint or field.

```bash
php artisan amazon:probe --list                       # what it will try; calls nothing
nohup php artisan amazon:probe --asin=<one Amazon.ca ASIN> --no-interaction > storage/logs/probe.log 2>&1 &
php artisan amazon:probe --only=report.traffic        # re-run one capability
```

**Safety:**
- `App\Amazon\Probe\ProbeClient` refuses any write before a request is sent.
- The only POSTs it allows create a report or a Data Kiosk query.

**Run time:** up to about 45 minutes. Run it on a weekday between 10:00 and 22:00 UTC, when the old app's SP-API tasks are quiet. Those tasks run 03:00–08:00 UTC daily, plus Sunday from 00:00. `nohup` keeps it running if SSH drops.

**Results:**
- **Summary,** safe to share: `storage/app/private/probe/summary.json`. It holds statuses, error codes, which fields came back and how often they are empty, and the ranges of rate fields. It contains no ASINs, amounts, IDs or credentials.
- **Raw responses** are in `storage/app/private/probe/raw/`. They stay on the server and are deleted after Phase 1.

### `amazon:history-grab` (one-off, late 2024)

This saves Data Kiosk history from before the old app's weekly data starts on 2024-12-29. Amazon refuses dates more than two years back, so these days age out one by one:
- Black Friday 2024 goes after 2026-11-28
- the last whole week, 2024-12-29 to 2025-01-04, goes in early January 2027

```bash
php artisan amazon:history-grab --list     # the queries and dates; calls nothing
sudo -u "$(stat -c %U .)" /opt/plesk/php/8.4/bin/php artisan amazon:history-grab --no-interaction
```

- **What it fetches:** nine read-only Data Kiosk queries, run one at a time:
  - daily sales
  - weekly sales and costs, orders, traffic, sourcing, returns (not inventory: Amazon keeps weekly inventory for only 8 weeks)
  - weekly sales by vendor code, province and city
- **Run time:** about one to two minutes per query.
- **Output:** files go to `storage/app/private/amazon/history-2024/`. They stay on the server; Phase 1 loads them.
- **Safe to send:** `manifest.json`, which holds the queries, statuses and counts.
- **Failures:** running the command again fetches only what failed.
- **Safety:** nothing is written to the database. The client refuses any write.

### `pricing:capture-fixtures` (one-off, Phase 2)

This saves up to 15 Amazon.ca product pages, and the SP-API offers for each, as test fixtures for the price parser (Phase 2 plan, step 1). It uses the old scanner's own fetching code, as a guest in one province, in one pass with no retries. The old app scans from the same IP address, so run it once, away from its scans: they start every even hour, and each run stops itself after 25 minutes.

```bash
PHP="sudo -u $(stat -c %U .) /opt/plesk/php/8.4/bin/php artisan"
$PHP pricing:capture-fixtures --pick                  # 12 ASINs picked from the old app's latest complete scan, one set per kind of page
$PHP pricing:capture-fixtures --asin=<ASIN> --asin=<ASIN>   # or name them (up to 15 in all)
$PHP pricing:capture-fixtures --offers-only             # only the SP-API offers again, for the pages already saved
```

- **What it picks:** with `--pick`, it reads the old app's latest complete scan, Ontario rows, through the read-only `legacy` connection. It takes 2 pages sold by Amazon.ca, 2 discounted, 1 below cost, 3 with another seller in the buy box, 2 with no buy box and 2 unavailable. Deals, coupons and Subscribe & Save can't be chosen in advance, so the summary says which pages turned out to mention one. Add `--asin` for any page you know has one.
- **Calls:** the guest-location handshake, one GET per page, and one `getItemOffers` GET per ASIN with the seller token, 2 seconds apart. Nothing is written to Amazon or the database.
- **Output:** files go to `storage/app/private/pricing/fixtures/`:
  - `raw/` holds the pages as fetched. They stay on the server.
  - `clean/` holds each page with its scripts, styles and session values removed, plus the offers JSON.
  - `manifest.json` lists what each page turned out to be. Prices and seller names are left out.
- **Sending:** `tar -czf ~/pricing-fixtures.tar.gz -C storage/app/private/pricing/fixtures clean manifest.json`, then send the archive. The cleaned pages are read before any is committed.

### `amazon:load-history-grab` and `amazon:backfill-daily` (Phase 1)

- **`amazon:load-history-grab`** loads the saved December 2024 files (`amazon:history-grab`) through the ledger: daily sales, weekly costs and weekly traffic. The other six files have no Phase 1 table yet. A file already loaded is skipped.
- **`amazon:backfill-daily`** fetches daily sales from Data Kiosk for every day with no usable coverage, back to Amazon's two-year limit, 31 days per query. It reads only. `--dry-run` lists the windows. Run it after the history grab is loaded and the first `vendor-sales-daily` pull has run, so neither is fetched twice.

```bash
$PHP amazon:load-history-grab
$PHP amazon:backfill-daily --dry-run
$PHP amazon:backfill-daily
```

## Documents

| File | Purpose |
| --- | --- |
| `docs/build-spec.md` | The build specification |
| `docs/decisions.md` | Decisions as they close. Overrides the spec where they differ |
| `docs/phase-0-plan.md` | The approved Phase 0 plan |
| `docs/found-issues.md` | Bugs found in the old code, and their status |
| `docs/context.md` | Dated log of changes and anything verified live |
| `docs/server.env.example` | Template for the production `.env` |
