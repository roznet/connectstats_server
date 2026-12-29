# Testing

> Python test suite for validating the ConnectStats server: schema integrity, API behavior, and full integration.

## Intent

Provide confidence when making code changes. Two modes address different scenarios:
- **Non-destructive** (`schema`, `smoke`, `all`): safe to run against a production-like DB — verifies the existing database and API still work after code changes
- **Destructive** (`full`): resets everything and rebuilds from scratch — CI-like validation that the entire pipeline works end-to-end

## Running Tests

The simplest setup is the local Docker stack (PHP 8.5 + MySQL 8.4, see `docker/README.md`). It has a dedicated database with the `dev` marker, Garmin mocks (`docker/dev/mock/garmin`: OAuth 1.0 user id and deregistration, activity file download, and the OAuth 2.0 token, exchange and Bearer endpoints in `oauth2.php`) and the queue worker:

```bash
cp .env.sample .env && docker compose up -d --wait
docker compose run --rm tests full     # destructive, local DB only
docker compose run --rm tests all
```

**In a git worktree**, use `python3 scripts/ops/stack.py test full` (`up`, `test [mode]`, `down`)
instead. `docker-compose.yml` fixes the project name, so a plain `docker compose up` there would
take over the main checkout's containers; the script writes a `.env` with the worktree's own
project name, image tag and free ports, so several stacks run side by side.

**CI**: `.github/workflows/tests.yml` runs the PHP and shell syntax checks, `scripts/ops/test_ops.py`
and the MCP service's own tests, then three jobs side by side, each with a Docker stack of its own:
`full` (`test.py full` + `all`), `stack-mcp` and `stack-mcp-public`. On PRs and on pushes to `main`
(not for changes limited to docs and skills). A new suite gets its own entry in the matrix, and must
pass on a fresh database.

Without Docker:

```bash
# Activate the venv
source ~/.venv/dev/bin/activate

# From the setup/ directory:
python3 test.py schema          # DB schema validation (non-destructive)
python3 test.py smoke           # API endpoint checks (non-destructive)
python3 test.py all             # schema + smoke (non-destructive)
python3 test.py full            # Reset DB, rebuild, validate (DESTRUCTIVE)

# Options
python3 test.py full -v                        # Verbose: see each test + PHP output
python3 test.py smoke --base-url http://host   # Custom server URL
python3 test.py schema --config /path/config   # Custom config.php path
```

Exit codes: `0` = all pass, `1` = failures, `2` = config/setup error.

### In a cloud container (Claude Code on the web)

The suite runs there, `full` included, with a few detours (last done December 2026):

- **Docker** is installed but not started: `nohup dockerd &` as root.
- **Docker Hub answers 429** to the shared address: `{"registry-mirrors": ["https://mirror.gcr.io"]}` in `/etc/docker/daemon.json`.
- **The `app` image doesn't build**, as apt can't reach Debian's mirrors. Build a stand-in from `php:8.5-apache`, tagged
  `connectstats-app:latest` and `connectstats-test:latest`:
  - `docker-php-ext-install mysqli` works offline; `zip` needs the libzip and zlib development files, copied from Ubuntu packages
    (`apt-get download`, `dpkg-deb -x`). Without `zip`, `full` stops in the bug report tests
  - `ps`, `pgrep`, `pkill` and Python with their libraries, copied from `python:3.12-trixie`; `mysql-connector-python` installed
    on the host with `pip --target`
  - `supercronic` and `fitjson` from their GitHub releases
- **The MCP image**: pip fails on the proxy's certificate. Make a local base, the pinned Python image plus the container's CA
  bundle, and pass it with `--network host --build-context <pinned image>=docker-image://<local base>`.
- **Start without building**: `docker compose up -d --no-build`, with `data/` owned by 2000:2000. `stack.py` always passes
  `--build`: replace it with `--no-build` in a small wrapper of your own, not in the repo.

Say in the PR that a stand-in image was used: CI runs the real one.

## Configuration

### The config.php Requirement

Both the **test runner** (Python) and the **server** (PHP) parse the same `config.php`. The test runner defaults to `<project_root>/api/config.php`. The server uses whichever `config.php` is in its deployed directory.

**Critical**: the `config.php` used by the test runner and the one used by the server **must point to the same database**. If they diverge, tests will validate the wrong data.

Typical setup for local development:
- Server code deployed at `~/Developer/web/dev/` (via `git pull`)
- Test runner runs from source at `<repo>/setup/`
- Both need an `api/config.php` with matching DB credentials

Required config keys: `consumerKey`, `consumerSecret`, `serviceKey`, `serviceKeySecret`, `db_host`, `db_username`, `db_password`, `database`, `db_queue`.

### Server Code vs Local Code

If the web server serves directly from the source repo (same directory), there's no sync issue — code changes take effect immediately and `config.php` is shared.

The complexity only arises when the server runs from a **separate deployed directory** (e.g., `~/Developer/web/dev/` synced via `git pull`). In that case, after changing PHP files:

1. Commit changes in the source repo
2. `git pull` in the deployed directory
3. Then run tests

If you skip step 2, the server still runs old code and tests may fail for the wrong reasons. The `full` test is especially sensitive — it calls `reset` and `user_register` via HTTP (server code) but runs `runactivities.php` and `runfitfiles.php` via subprocess (local code). Both must be in sync. Similarly, `config.php` must exist in both locations and point to the same database.

### The `full` Test and PHP Subprocesses

The `full` test runs `runactivities.php` and `runfitfiles.php` directly via `php` subprocess from `<project_root>/api/garmin/`. These scripts do `include('config.php')` with a relative path, so `config.php` must exist at `<project_root>/api/config.php` for the subprocess to find it. (This is only relevant when running tests from a different directory than the server.)

## Architecture

```
setup/
  test.py                  # Entry point (argparse, mode dispatch)
  connectstats_test/
    config.py              # Config dataclass, PHP config parser, DB context managers
    client.py              # ConnectStatsClient: OAuth-signed HTTP, JSON parsing
    runner.py              # TestSuite: result tracking, colored ANSI output
    test_schema.py         # Non-destructive DB checks
    test_smoke.py          # Non-destructive API checks
    test_full.py           # Destructive integration test
    test_mcp.py            # MCP sign-in, with the MCP service running
    test_mcp_app.py        # The app's MCP endpoints, part of full
    test_delete_user.py    # Deleting one user, part of full
    test_account_deletion.py # The same from the app, called by test_delete_user.py
    test_bugreport.py      # Bug report uploads and their limits, part of full
```

No external test framework — lightweight custom runner matching project simplicity. `query.py` remains the standalone CLI tool (unchanged).

## What Each Mode Tests

### `schema` — DB Structure (181 tests)

Read-only checks against the database, no HTTP requests:
- `dev` marker table exists (safety check for `reset_schema`)
- All `ensure_schema` tables exist
- Schema version >= 15
- `activity_metrics` keys: primary key (`file_id`, `session_index`) and index `user_start`; `activity_efforts`: primary key, `user_metric_start` and `user_ts` (by hand on an older table); `efforts_history`: primary key and `state_requested`; `activity_tracks`: primary key and `user_start`
- Health tables' keys: `health_settings` (primary, unique `userId`), `health_summaries`, `health_daily`
- Key columns on critical tables (`activities.parent_activity_id`, `tokens.userAccessTokenSecret`, `fitfiles.callbackURL`, etc.)
- AUTO_INCREMENT on primary keys that need it (9 tables)
- Queue DB: `tasks`, `queues`, `schema` tables exist, version >= 2

### `smoke` — API Endpoints (7 tests)

Requires at least one user with token_id 1 and 2 in the DB:
- Unauthenticated request → 401
- Wrong token (token 2 for token 1's data) → 401
- Authenticated search → valid JSON with `activityList`
- JSON endpoint (`table=fitsession`) → valid JSON
- `validateuser` → JSON with `token_id`
- File with invalid `activity_id` → graceful error (not 500)

### `full` — End-to-End Integration (506 tests)

Destructive — resets the database, then:
0. **Push notifications (unit)**: `php setup/test_notifications.php`, see [notifications](notifications.md#testing). It also runs on its own, with no database
1. **Reset**: `GET /api/connectstats/reset` with system auth (requires `serviceKey`)
1b. **Push notifications (integration)**: `php setup/test_notifications_db.php`, run from `api/garmin`: database rules against a mock APNs, see [notifications](notifications.md#testing)
1c. **Backfill (integration)**: `php setup/test_backfill_db.php`, run from `api/garmin`: trigger rules, pacing, Garmin's answers against the backfill mock, see [backfill](backfill.md#testing). The OAuth 2.0 part (12) also checks that the new user's first Bearer search gets their backfill requested
1d. **Health data**: `php setup/test_health.php` (unit tests of `HealthSummary` on the invented `sample-health-pushes.json`: keys, local dates, replace rules, columns, ranges; also runs alone), then `php setup/test_health_db.php` from `api/garmin` (own rows only): flag, mixed pushes, duplicates, `dailies` growth, tentative then final sleep, objects kept, skipped records without values in `error_health`, 503 on a database failure (by renaming `health_daily`), a forced deadlock retried, rebuild, disable, daily cleanup, health backfill kinds against the mock. Section 13b then goes over HTTP: 400, the keyed URL, `health.php`, logout, deregistration and login keeping the data, the inactive-users cleanup deleting it
1d2. **Health for the app**: `php setup/test_health_app_db.php`, run from `api/garmin`, own rows only: the cases shared with the MCP service and the app (`setup/health_cases/`), the cursor (many rows of the same second, a push that commits between two pages or while the app reads, a corrected old day, off and on again), one day's detail, the switch and the history it starts
1e. **Weather**: `php setup/test_weather_db.php`, run from `api/garmin`, own rows only: both weather services mocked, see [weather-integration](weather-integration.md#testing)
2. **Register**: 2 test users via `/api/connectstats/user_register`
3. **Upload**: POST `sample-backfill-activities.json` (24 activities) and `sample-file-local.json` to Garmin webhook endpoints
4. **Process**: Wait for queue worker (polls `processed_ts`), fall back to running `runactivities.php` / `runfitfiles.php` directly
5. **Validate**: Fetch via `/api/connectstats/search`, verify activity count (24), all summaryIds present, parent/child multi-sport links
6. **Auth**: Wrong token still rejected after rebuild
7. **Migration formats**: notifications without `userAccessToken`, deregistration by token and by `userId`, OAuth 1.0 logins signed out or registered again without Garmin's confirmation, hostile values, schema upgrade (from v12: `activity_metrics` is created with its keys; from v14: the `mcp_*` tables, by the deregistration that then uses them; from v18: `activity_efforts` with its keys; from v19: `activity_tracks`; from v20: `efforts_history` and `mcp_history.efforts_version`; from v21: `efforts_history.by_hand`)
7b. **FIT extract**: a file notification whose callback serves a real activity (`docker/dev/mock/garmin/samples/gearstest.fit`, a public FitFileParser sample, via `?sample=gearstest`) is downloaded, `runfitextract` parses it with `fitjson` and `fitsession` holds its first session with known values (sport, times, distance in m, start position in degrees). The 14-byte FIT header the mock serves otherwise gives no row and a logged error
7c. **activity_metrics**: `setup/test_activity_metrics.php` (unit tests of `ActivityMetrics` on synthetic documents: multisport, BLE strap, out-of-range values, climb splits, zones, sets, moving time; also runs alone with `php`), then the row `runfitextract` saved for gearstest.fit (Edge 530 with an ANT+ chest strap: `hr_source` strap, training effect and load, zones in seconds), then `reprocess_activity_metrics.php`: a dry run writes nothing, `--execute` refills a deleted row identically, and a row of an older `metrics_version` is refilled; `--fitsession` rewrites an old-format `fitsession` row though the metrics are current; a damaged file is skipped and keeps its rows, even with `--force`, and importing it again keeps them too
7d. **Best efforts and tracks**: `setup/test_activity_efforts.php` and `setup/test_activity_tracks.php` (also run alone with `php`, the first with the path of a `fitjson`; the shared cases, a brute-force calculation for the first, see [best-efforts](best-efforts.md), "How it is proved"), then the import with and without a row in `mcp_history` (no track without), and with a table that is gone: the rest of the file is still saved
8. **OAuth 2.0**: login, Bearer auth, token exchange, Bearer downloads, refresh (on expiry, on a 401, scheduled, rejected, failing), deregistration and disconnect, `userId` from a header (see [oauth2-migration](oauth2-migration.md), Testing)
9. **Queue**: a task that runs too long is stopped and finished; a delayed task (`not_before_ts`) still runs once due after the workers ran newer tasks
9b. **Queue outage** (`test_queue.py`): real `queuectl.php` / `runqueue.php` processes in the tests container, apart from the stack's own workers: copies of the queue tables in the main dev database, a temporary config, and a local TCP proxy to MySQL. Closing the proxy is the outage, since the tests container can't restart `db`. Covers workers surviving it, a task that ends during it, queues whose process is gone (`running` / `stop`), and `start` / `kill` leaving alive an unrelated process that has the recorded PID
9c. **MCP pairing (integration)**: `php setup/test_mcp_db.php`, run from `api/garmin`, own rows only: who gets a code, one live code per user, Allow only from the login that started it, in time and after a typed code, a user's own connections only, `remove_user` and `disconnect_user` ending access or changing nothing, cleanup, no code in the server log; permissions a user can choose, the pause, a logout told late
9d. **MCP notices and history (integration)**: `php setup/test_mcp_notices_db.php` ([notifications](notifications.md), Testing); also the conversion of a user's FIT files: newest first, resumed, a failing file tried again then skipped, never `done` when the list can't be read; a history that is done started again by `mcp_history_again.php`
9e. **The app's MCP endpoints** (`test_mcp_app.py`, over HTTP): every endpoint refuses a wrong token, another user's, an OAuth 1.0 login (403, not 401) and the wrong method; pairing from another login or user, too late, twice, refused, an unclear answer; off the allow-list; the list and disconnect are the user's own; logout ends all of it and leaves logins, Garmin access and other users alone; 503 when the database fails
9e2. **The app's health endpoints** (`test_health_app.py`, over HTTP): the `health` field in `search`, `validateuser` and the login, answers unchanged without it, who gets in, off as an answer of its own, the confirmation, off deleting only the user's rows, 503 when the database fails, no health value in `usage` or `error_*`
9e2b. **File storage**: `php setup/test_storage_db.php` (own rows, no Garmin nor S3; runs last): a refused S3 write kept in the database, files of an inactive user downloaded but not extracted, the reason of a skipped file recorded once, nothing for a user being deleted, and `fitfiles_report.php`
9e3. **Best efforts for the app**: `php setup/test_efforts_app_db.php` (own rows, tasks recorded): new user, asked once and twice, two users in order, the lock, a file that arrives meanwhile, failed writes, a storage that gives nothing, a lost task, the cursor's pages and overlap, a file linked later, a new version of the calculation, a user with an AI client, the cleanup and its dry run. Then `test_efforts_app.py` over HTTP, with the stack's worker: who gets in, 503 when the database fails, from asking to `ready`, a sign-up
9f. **Bug report uploads** (`test_bugreport.py`): what is kept, the form's token, one notification per report, the limit per address (`X-Forwarded-For`, believed from the Docker network), the day's and total space (sizes written in the table). Not covered: the free disk floor, the email itself
9g. **Deleting a user** (`test_delete_user.py`): the gates of `delete_user.php` (confirmation code, one user, not over the web, not the smoke account), a stored file or a table that fails, then nothing left in any table with a user column while another user keeps every row, a notification shared by both, OAuth 1.0, Garmin not confirming ([user-deletion](user-deletion.md)). **From the app** (`test_account_deletion.py`): who may ask, 503 with nothing changed, every login ended, sign-in refused then allowed, Garmin's pushes dropped, a run stopped halfway, Garmin failing then confirming, a new login meanwhile, two devices at once
10. **Schema**: Runs all schema checks to confirm tables are correct after rebuild

### `mcp`: MCP Sign-in, Both Real Sides (91 tests)

`python3 scripts/ops/stack.py test mcp` creates the MySQL users of the service and of the FIT reader, starts both, runs `test.py mcp` and then checks that the service's log holds no token, code or sign-in address. CI runs it as the job `stack-mcp`, on a fresh database. `setup/connectstats_test/test_mcp.py` drives `mcp_pair.php` and a browser's requests against the service, on MySQL:
- the whole path, from the code to a tool's answer, and another user's activity answered like one that doesn't exist;
- the same from the app's own endpoints, with the queue converting the history behind them: `history_notice` in the tools' answers, then gone; `mcp_logout` ends it;
- **requests really in parallel** (8 at once, three rounds): a pairing code, the browser's answer, an authorization code and a refresh token are each won once; ending access while the browser comes back, both held at the same row, leaves nothing open;
- every sign-out ends access at the next call and leaves the other user's: logout, deregistration, dormant users, inactive users, also with no data left; 503 and nothing changed when ending it fails;
- expiry, reuse, and the pause after 90 days, which the app's next `search` ends and an MCP call doesn't;
- laps, splits, sets, streams and an interval through the real `fit-reader`, from the sample FIT file on disk: another user's file, a damaged one, a missing one, a wrong secret;
- what each MySQL user is refused; no secret in `/var/www/log`, the `error_*` tables or `usage`.

It writes only its own users (990301-990304), but runs `cleanup_inactive_users.php` and `deregister_dormant_users.php` on the whole database, so it refuses to run without the `dev` table. Each of its browsers has its own address through `X-Forwarded-For`, which the local stack trusts (`CS_MCP_TRUSTED_PROXIES` in `.env.sample`).

### `mcp-public`: the MCP Service as on a Server

`python3 scripts/ops/stack.py test mcp-public` (`scripts/ops/test_mcp_public.py`) adds `docker-compose.mcp-public.yml` and Caddy to this worktree's running stack, as going live does, then puts it back. It checks what the service's container can open a connection to, that the FIT reader answers it and nobody without the secret, the paths and sizes Caddy lets through, that a claimed `X-Forwarded-For` isn't believed, that no sign-in query is in any log (Caddy's errors included), the status check with and without an alert, the off switch, and a whole sign-in over HTTPS up to a tool's answer. Not covered: Let's Encrypt, the server's firewall. CI runs it as the job `stack-mcp-public`.

## MCP service tests

`mcp_server/tests` (pytest) need no database: SQLite fixtures built from `sample-backfill-activities.json`, the tools called through an in-process MCP client, the HTTP transport with dev tokens end to end, and the OAuth service over HTTP (`test_oauth.py`: every refusal of the design, pages, limits, start-up, logs) on a SQLite copy of the `mcp_*` tables with a clock it can move. `docker compose run --rm mcp-tests` with `docker-compose.mcp.yml`, or `pytest` in a venv; CI runs them (`mcp` job); see `mcp_server/README.md`.

## Smoke test against a running server

`api/connectstats/smoke_test.php` checks a live server with the synthetic account `cs-smoke-test`
(created once per database by `smoke_account.php --execute`: a token and secret generated locally,
3 activities with small FIT files stored in the database, no Garmin behind it). Read-only, never
calls Garmin: health endpoint (and `--revision`), signed `validateuser`, `search`, `file`, `json`,
and unsigned / wrong-token requests rejected. It reads the token from the database it runs
against, so it runs on the server (worker container); the twice-daily `check-status` job runs it.
The deregistration, exchange and cleanup scripts skip that account
(`GarminProcess::smoke_exclusion_sql()`).

## What the suite can't see

It runs on a small, fresh database with mocks. Production has millions of rows, tables and config
keys left by removed features, and old app builds that parse strictly. Most bugs that reached
production passed `full`: an unindexed lookup, an old-format `backfills` table, an old config key
with another meaning, log text after the JSON. What covers them:
- `scripts/ops/deploy.py preflight`: **schema rehearsal** (production's table definitions, no
  rows, upgraded by the new code in a throwaway MySQL and compared with a database built from
  scratch) and the config keys the code newly reads against those set on the server.
- `EXPLAIN` on new queries (`/implement-issue`, Step 4) and the criteria in
  `.claude/commands/code-review.md`.
- `scripts/ops/deploy.py verify` after the switch.

## Key Design Choices

### Queue-Aware Processing

The webhook POST triggers queue tasks that may be processed by a running queue worker before the test gets to subprocess execution. The test polls `cache_activities.processed_ts` / `cache_fitfiles.processed_ts` (up to 10s) and only runs PHP scripts for unprocessed caches. This avoids duplicate-entry errors.

### Tolerant JSON Parsing

PHP can append HTML error output after valid JSON (e.g., deprecation warnings). The client uses `json.JSONDecoder.raw_decode()` as a fallback to extract the JSON prefix, preventing false test failures from non-fatal PHP warnings.

### OAuth Signing

`ConnectStatsClient` replicates the OAuth 1.0 HMAC-SHA1 signing from `query.py`. It reads tokens from the DB (cached per session) and signs requests identically to the iOS app. System calls use `serviceKey`/`serviceKeySecret` instead.

### Sample Data

- `sample-backfill-activities.json`: 24 activities including a multi-sport (parent `4018666911` with 3 children). Timestamp `1557209607` is patched to current time.
- `sample-file-local.json`: FIT file notification pointing to a local callback URL.
- `docker/dev/mock/garmin/samples/*.fit`: real FIT files the activity file mock serves with `?sample=<name>` (dev stack only, mounted read-only, not in the image).

## Gotchas

- **Deploy before testing**: server code and local code must match, especially for `full` mode
- **`config.php` in source repo**: needed for PHP subprocess calls in `full` mode — not committed to git, must be created manually (copy from `config.sample.php`)
- **Queue worker interaction**: if a queue worker is running, it may process caches before the test does — this is handled but can affect timing
- **`dev` table required**: `reset_schema()` refuses to drop tables without the `dev` marker table — create it manually on first setup (`CREATE TABLE dev (id INT)`)
- **Venv required**: always use `~/.venv/dev/bin/activate` — needs `mysql-connector-python` and `urllib3`

## References

- Entry point: `setup/test.py`
- Test package: `setup/connectstats_test/`
- Ops scripts: `scripts/ops/stack.py`, `scripts/ops/deploy.py`, their tests `scripts/ops/test_ops.py`
- Sample data: `setup/sample-backfill-activities.json`, `setup/sample-file-local.json`
- Schema definitions: `api/shared.php` (`ensure_schema`, `reset_schema`)
- Queue schema: `api/queue.php` (`ensure_schema`)
- Related: [database-schema](./database-schema.md), [api-endpoints](./api-endpoints.md), [authentication](./authentication.md)
