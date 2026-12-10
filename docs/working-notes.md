# Working notes

How the build is run day to day, and how to set up a new computer. `CLAUDE.md` has the rules. This file has the practices learned along the way, which until 2026-12-06 lived only in Claude's local memory on one computer. The repo is public, so nothing confidential goes here: no server addresses, passwords, tokens or production values.

## How Lesley and Claude work

- **Build in one pass.** Build a phase's remaining work without stopping after each step for a server run, a review or a confirmation. Where a question has a sensible default, use it and list the question at the end. Keep replies short. (Lesley, 2026-11-29: the step-by-step flow was too slow.)
- **Server steps queue in `docs/server-queue.md`.** Append each build's server commands and in-app reviews, in run order. Lesley runs the whole queue at once after a deploy and pastes the output back. Finished items move to `docs/context.md` and come off the queue.
- **Ask before workflow changes.** A spec item that changes how the team works (a step they do, a file they upload, a manual check) is a question for Lesley, not a plan item. The spec was written before Lesley's answers. Technical choices (storage, schedules, naming), bug fixes with tests, and showing more on a page don't need asking. (2026-11-29, PO Checker keeps the uploaded forecast.)
- **Git:** straight to `main`. Claude never commits; Lesley commits and pushes from PhpStorm. Before changing something already handed over, `git fetch` and start from `origin/main`: Lesley often pushes before replying.
- **Pushed means live.** CI runs on push. When it passes, `release.yml` moves `release`, and Plesk deploys it. Check that `release` actually moved: on 2026-12-02 a passing CI run got no Release run. `curl -s https://api.github.com/repos/Dh42/Coachwood-Tools/actions/runs` works without signing in.
- **The old app** (`Dh42/CompanyTools`) is reference only. Never modify it and never read its `.env`. Its deploys run `migrate --force` against the old production database.

## Server

- Commands run as the site's owner, not root, so log files stay writable by the app:
  ```bash
  cd /var/www/vhosts/tools.coachwoodgroup.com/httpdocs
  PHP="sudo -u $(stat -c %U .) /opt/plesk/php/8.4/bin/php artisan"
  ```
- The server's PHP CLI has a 256M memory limit; a local CLI usually has none. Before handing over a command that reads many rows (imports, `compare:*`, `legacy:sync`), run it locally under 256M. Put `memory_limit=256M` in an extra ini file and add it with `PHP_INI_SCAN_DIR="<default dir>:<extra dir>"`, so child processes get it too; `php -d` reaches only the parent. Run multi-step commands as one process per step, and hash tables in chunks (`RowHasher::hashTable`).
- Long commands should print progress as they go. A command that prints only at the end looks frozen (2026-12-06, `deductions:pull`).
- To see what a long command is doing from a second session: `ps -eo etime,args | grep '[a]rtisan'`, plus a `tinker --execute` that dumps the relevant run table (`finance_pulls`, `forecast_runs`, `scan_runs`, and so on). It should print statuses and counts, never amounts.

## Checks before handing work over

- **Tests:** `php artisan test --parallel` (SQLite) and `vendor/bin/pint --test`. `Http::preventStrayRequests()` is on, so no test calls anything live.
- **MariaDB, for schema changes:**
  ```bash
  docker run -d --rm --name cw-ci-mariadb -e MARIADB_ROOT_PASSWORD=ci -e MARIADB_DATABASE=coachwood_tools_test -p 127.0.0.1:33099:3306 mariadb:10.11.14
  DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=33099 DB_DATABASE=coachwood_tools_test DB_USERNAME=root DB_PASSWORD=ci php artisan test --parallel
  docker stop cw-ci-mariadb
  ```
  Without Docker (Lesley's computer since 2026-12-07 has MariaDB 10.11.14 installed but no Docker): run a private server on a scratch data folder, as your own user, and stop it by its PID afterwards.
  ```bash
  mariadb-install-db --no-defaults --datadir=$S/data --auth-root-authentication-method=normal
  mariadbd --no-defaults --datadir=$S/data --socket=$S/s.sock --port=33099 --bind-address=127.0.0.1 --pid-file=$S/pid &
  mariadb --no-defaults -uroot -S $S/s.sock -e "create database coachwood_tools_test; create user 'ci'@'127.0.0.1' identified by 'ci'; grant all on *.* to 'ci'@'127.0.0.1'"
  ```
- **Replay CI on a clean copy** when a change touches boot-time code (service providers, `bootstrap/app.php`, `routes/console.php`, config, composer scripts):
  1. Copy `git ls-files -co --exclude-standard` into a scratch folder, without `.env` or `vendor`.
  2. Run `composer install`, then `vendor/bin/pint --test`.
  3. Run `cp .env.example .env && php artisan key:generate`, then `php artisan test --parallel`.

  A local `.env` once hid a database query that ran on every Artisan command (2026-11-29).
- **Pages:** check them in headless Chrome at 1440 and 390 px with made-up data.
  - **Serving:** serve with `php -S 127.0.0.1:8765 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`, started inside `public/`. Don't use `artisan serve`, which ignores environment overrides and reads `.env`.
  - **Signing in:** make a user and a file session in a bootstrap script run with the same environment. Set the cookie, encrypted with `CookieValuePrefix::create($name, Crypt::getKey()).$sessionId`, in Chrome with `Network.setCookie`.
- **Page JavaScript:** drive Chrome over the DevTools protocol with real input. Start Chrome with `--headless=new --remote-debugging-port=9333`; Node 22 has a built-in WebSocket. Send `Input.dispatchMouseEvent`, then read the page state with `Runtime.evaluate`. Synthetic DOM events gave wrong answers for Chart.js hovers.
- **Amazon pages:** a local check of a page that calls the SP-API needs a stub and a cached token.
  - Point `SP_API_BASE_URL` at a `php -S` router stub with made-up data.
  - Set stub refresh tokens, `CACHE_STORE=file` and `TOOLS_EXTERNAL_WRITES=false`.
  - Pre-cache the token: `Cache::put('sp_api_access_token:'.md5('stub-vendor'), 'stub-token', ...)`. The token URL is hard-coded to `api.amazon.com`, so without this the check would make a live call.
  - Afterwards, run `cache:clear` with the same environment.
- **Stopping background processes:** stop each one by its saved PID, then check the port is free with `ss -ltnp | grep :<port>`. Never `pkill -f` a pattern that also appears in the same shell command: it kills that shell.
- **The legacy connection:** set `LEGACY_TOOLS_DB_*` only on the one `legacy:import-*` or `compare:*` command, never `export` them. Once they reached the test suite, and the import tests dropped the local copy's tables.

## A new computer

1. **Tools:** PHP 8.4 with the usual Laravel extensions, Composer, Node 22, Docker and Chrome.
2. **This repo:** clone it, `composer install`, `npm ci && npm run build`, `cp .env.example .env`, `php artisan key:generate`. The tests need nothing else.
3. **The old app:** clone `Dh42/CompanyTools` beside it, to read only.
4. **Optional, the local copy of the old production database:** restore it into a MariaDB 10.11.14 container from the production export. Data questions and `legacy:*` dry runs use it.
   - The export is confidential and stays off the repo and out of fixtures. Its `cache` table holds live tokens, so filter any dump of it by whole statement.
   - The last copy was restored on 2026-11-24, with the container on `127.0.0.1:33061`.
5. **Start a session** by reading `CLAUDE.md`, `docs/decisions.md`, `docs/phase-0-plan.md`, this file, the newest `docs/context.md` entry and `docs/server-queue.md`.
