---
name: deploy
description: Deploy connectstats_server to production on connectstats.app (Docker droplet)
disable-model-invocation: true
---

# Deploy connectstats_server to production

First version (2026-11-29), modelled on flyfun-weather's deploy skill, first run the same day
(`b4112d9` → `cac859d`, notes folded in below). The checks are manual commands for now; the
"Robustness backlog" at the end lists what to turn into a `deploy.py preflight / verify`
script as this matures.

Production: `brice@connectstats.app`, checkout `~/connectstats_server` on `master`, Docker
compose with `db`, `app`, `worker`, `caddy`. The code is baked into the `app`/`worker` image, so
a deploy is `git pull` + build + recreate those two. Background: `docker/README.md`
("Deploying"), `designs/testing.md`.

What this skill deploys is **code from `origin/master`**. Server config (`config.json`,
`compose.env`, `crontab`) lives outside this repo and has its own procedure: if a change needs
a config change, do that separately and say so in the summary.

Each Bash call is a fresh zsh: carry `SERVER_SHA`, `TARGET_SHA`, `SINCE` as literal values.

## Pre-flight (read-only)

1. **What would deploy.**
   ```bash
   git fetch -q origin
   ssh brice@connectstats.app 'cd ~/connectstats_server && git rev-parse HEAD && git status --short'
   git rev-parse origin/master
   ```
   `SERVER_SHA` = server HEAD, `TARGET_SHA` = `origin/master`.
   - Equal → nothing to deploy, say so and stop.
   - Server not an ancestor of `origin/master` (`git merge-base --is-ancestor`) → stop and ask
     (hotfix or rollback on the server).
   - Dirty server checkout → stop and ask: someone edited prod by hand.
   - Local commits not on `origin/master` don't deploy: push them first if they belong in
     this deploy (ask), otherwise say they're left out.
2. **Review the range**, including other sessions' commits:
   ```bash
   git log --oneline $SERVER_SHA..$TARGET_SHA
   git diff --stat $SERVER_SHA..$TARGET_SHA
   ```
   Classify: docs only (`designs/`, `*.md`) / PHP code (`api/`, `bugreport/`) / Docker
   (`Dockerfile`, `docker/`, `docker-compose*.yml`) / tests only.
3. **Risk flags** in the range:
   - `$schema_version` changed in `api/shared.php` or `api/queue.php` → schema upgrade: it
     applies itself on the first request after the deploy (`ensure_schema()` →
     `create_or_alter()`). Read the diff: added columns/tables are safe; changed column types
     rewrite the column (`ALTER TABLE ... CHANGE`) and can lock a big table. Indexes are
     **not** managed by `ensure_schema()`: any index has to be created by hand.
   - `docker/mysql/` or anything that would rebuild `db` → **not a routine deploy**: MySQL
     updates go in a deploy of their own, at a quiet time (`docker/README.md`).
   - `docker-compose*.yml`, `Dockerfile`, `docker/worker/` → read it, check which services
     would be recreated. Scripts in `docker/worker/` (`check_status.sh`, `cronjob.sh`) are
     copied into the image at build time, so a change only applies after the rebuild, and
     cron runs the new version next time without anyone watching: plan to run the changed
     script by hand in Verify.
   - Code that needs **data** on prod to work (e.g. the smoke account, a seed row) → note the
     setup command to run in Verify, and say in the report what fails until it has run (the
     first run: `check_status.sh` would have alerted at 19:35 without the smoke account).
   - Code that needs a config key that isn't on the server yet → config first.
4. **Nothing long-running would be killed.** Recreating `app` kills scripts started with
   `docker compose exec` (deregistration, token exchange, cleanups run by hand); recreating
   `worker` stops queue workers (graceful, see `docker/worker/entrypoint.sh`) and cron jobs.
   ```bash
   ssh brice@connectstats.app 'cd ~/connectstats_server && for s in app worker; do echo "--- $s"; docker compose exec -T $s sh -c "ps -eo pid,etime,args | grep -E \"[p]hp \" | grep -v apache2"; done'
   ```
   Normal: nothing in `app`, and in `worker` only the `queue_count` (5) `php runqueue.php N`
   processes, which will stop gracefully **at the switch** (nothing is stopped in pre-flight).
   Anything else (a cleanup, an exchange) → ask before killing it. In the `queue.queues`
   table only `running` rows with a recent heartbeat are live workers (`/api/status/health`
   counts them); `dead:stopped` rows are the workers of earlier restarts, normal history.
   Also avoid the cron windows (UTC): 02:15 refresh-oauth2, 03:33 cleanup, 04:44 Saturday
   maintenance, 05:22 / 05:55 on the 1st (S3 and inactive cleanups, can run for hours),
   07:35 / 19:35 check-status.
5. **Disk** on the droplet (builds pile up images): `ssh brice@connectstats.app 'df -h / | tail -1'`.
   ≥ 80 % → offer `docker image prune -f`, ask first.

## Tests (local)

The local stack bind-mounts the working tree, so test **the tree that deploys**: a clean
checkout at `TARGET_SHA` (no uncommitted changes, `git status` empty, `HEAD == origin/master`).

- Docs only → no tests needed, say so.
- PHP changes → `php -l` on each changed `.php` file (Homebrew PHP: `/opt/homebrew/bin/php`,
  not always on the agent's PATH; or the image the server runs:
  `docker run --rm -v "$PWD":/w -w /w php:8.5-cli php -l FILE`); `bash -n` for changed shell
  scripts; then the full suite:
  ```bash
  docker compose up -d --wait && docker compose run --rm tests full
  ```
  (destructive, local DB only, ~1 minute). Any failure **stops the deploy**.
- New behaviour without a test in `setup/connectstats_test/` → say so in the report.

## Confirmation gate (HARD STOP)

Post the report: commits (flagging other sessions' commits), change classes, risk flags,
schema change, long-running processes, test results, what will be recreated. Ask for a yes,
then **end the turn**. Only a real, readable "yes" in a later message counts. Never run a
deploy command in the same turn as the question.

## Deploy

One command per tool call, read each result before the next.

1. ```bash
   date -u +%Y-%m-%dT%H:%M:%SZ   # SINCE
   ssh brice@connectstats.app 'cd ~/connectstats_server && git pull --ff-only && git log --oneline -1'
   ```
   Must print `TARGET_SHA`.
2. Write `REVISION` (baked into the image, reported by `/api/status/health`), build, then
   recreate **only app and worker** (`db` must not restart: while it's down Garmin pushes get
   a 503 and have to be retried):
   ```bash
   ssh brice@connectstats.app 'cd ~/connectstats_server && git rev-parse HEAD > REVISION && docker compose build -q app worker && docker compose up -d --no-deps app worker'
   ```
   If the output mentions recreating `db` or `caddy`, stop and find out why.

## Verify (the deploy isn't done until all of these pass)

```bash
ssh brice@connectstats.app 'cd ~/connectstats_server && git rev-parse HEAD && docker compose ps --format "{{.Service}} {{.CreatedAt}} {{.Status}}"'
```
- HEAD = `TARGET_SHA`; `app` and `worker` created after `SINCE`; `db` and `caddy` **not**
  recreated (old CreatedAt); all up, `db` healthy.
- **Health:** `curl -s https://connectstats.app/prod/api/status/health` → `status` ok (warn:
  read which check), `revision` = `TARGET_SHA` (proves the new image is the one answering),
  `db.schema_version` as expected, `queue.workers_alive` = `workers_expected` (give the
  workers a minute after the restart), `oldest_pending_s` small.
- **Smoke test** (synthetic account, signed requests through the public URL, never Garmin):
  ```bash
  ssh brice@connectstats.app 'cd ~/connectstats_server && docker compose exec -T worker sh -c "cd /var/www/html/prod/api/connectstats && php smoke_test.php --revision=TARGET_SHA"'
  ```
  → `smoke OK`. The account was created on prod on 2026-11-29 (`cs_user_id` 32153). If it
  says the account is missing (database restored or rebuilt): `php smoke_account.php
  --execute` in the same directory, then run it again; mention it in the summary.
- `docker/worker/` script changed in the range → run it by hand now rather than finding out
  from the next cron, e.g. `docker compose exec -T worker connectstats-check-status` →
  `status OK`, exit 0.
- `curl -s https://connectstats.app/prod/api/status/api` → `{"status":1...}` (what the app
  checks first).
- Schema change → `SELECT MAX(version) FROM \`schema\`` in the `garmin` DB equals the new
  version (after the first request), and `AUTO_INCREMENT` still on the primary keys.
- After a few minutes: Garmin webhooks still answered 200, no `PHP Fatal` / `Uncaught`:
  ```bash
  ssh brice@connectstats.app 'cd ~/connectstats_server && docker compose logs --since 10m app | grep "POST /prod/api/garmin/" | grep -oE "HTTP/1.1\" [0-9]+" | sort | uniq -c; docker compose logs --since 10m app worker | grep -E "PHP Fatal|Uncaught" | head'
  ```
- New rows in `activities` / `fitfiles`, FIT files downloaded (`asset_id` set), no new
  `error_*` rows. **Gotchas from the first run:**
  - Nested quoting through ssh → `docker compose exec` → `sh -c` → `mysql -e` breaks. Write
    the SQL to a file in `$CLAUDE_JOB_DIR/tmp` and pipe it in:
    `ssh brice@connectstats.app 'cd ~/connectstats_server && docker compose exec -T db sh -c "timeout 60 mysql -uroot -p\"\$MYSQL_ROOT_PASSWORD\" garmin"' < FILE.sql`
    (`timeout` so a bad query can't keep running on prod).
  - `ts` is **not indexed** on `activities` / `fitfiles` (only the primary key,
    `startTimeInSeconds`, `summaryId`, `cs_user_id`): `WHERE ts > SINCE` scans the whole table,
    took over 2 minutes on prod. Look at the newest rows by primary key instead (~1 s):
    ```sql
    SELECT COUNT(*) new_activities FROM (SELECT ts FROM activities ORDER BY activity_id DESC LIMIT 500) a WHERE ts > 'SINCE';
    SELECT COUNT(*) new_fit, SUM(asset_id IS NOT NULL) with_asset FROM (SELECT ts, asset_id FROM fitfiles ORDER BY file_id DESC LIMIT 500) f WHERE ts > 'SINCE';
    ```
    A FIT file or two without `asset_id` yet is normal (download queued).
  - The `error_*` tables are small, `WHERE ts > 'SINCE'` is fine there:
    `error_activities`, `error_assets`, `error_cache_activities`, `error_cache_fitfiles`,
    `error_fitfiles`, `error_users` (list them with `information_schema.tables` if new ones
    appear).

- **FIT parsing changed** (`runfitextract.php`, `fit_activity_summary`, the `fitjson` version
  in `docker/Dockerfile`): Garmin files arrive all the time (2,100-2,600 extract tasks a day),
  so check real ones, not just the smoke test.
  1. The binary runs in the new worker, on a cached file (read-only):
     ```bash
     ssh brice@connectstats.app 'cd ~/connectstats_server && docker compose exec -T worker sh -c "f=\$(ls -t /var/www/tmp/s3_cache/assets/users/*/fit/*.fit | head -1); fitjson activity --no-records \$f | head -c 200"'
     ```
  2. After 15-30 minutes, new `fitsession` rows are in the fitjson format (`sport` is a name,
     `"cycling"`, where phpFITFileAnalysis stored a number) and roughly match the new FIT files
     (the weather and fitsession step only runs for activities under 24 h old and active users):
     ```sql
     SELECT COUNT(*) new_sessions, SUM(JSON_TYPE(JSON_EXTRACT(json, '$.sport')) = 'STRING') fitjson_format
       FROM (SELECT ts, json FROM fitsession ORDER BY file_id DESC LIMIT 500) s WHERE ts > 'SINCE';
     SELECT COUNT(*) new_fit FROM (SELECT ts FROM fitfiles ORDER BY file_id DESC LIMIT 500) f WHERE ts > 'SINCE';
     ```
     `fitjson_format` = `new_sessions`, and `new_sessions` > 0.
  3. Extract errors in today's task logs stay at the usual level (baseline with
     phpFITFileAnalysis, 4-6 Dec 2026: 1-3 a day, `array - float` TypeErrors):
     ```bash
     ssh brice@connectstats.app 'cd ~/connectstats_server && docker compose exec -T worker sh -c "grep -h \"can.t process fit file\" /var/www/log/\$(date +%Y%m%d)/task_*.log | sed -E \"s/.*Error: //\" | cut -c1-80 | sort | uniq -c | sort -rn | head"'
     ```
     A few `no messages decoded` / `not a FIT file` for broken uploads is fine; anything
     else repeated (timeout, `cannot start`, `unexpected output`) → roll back.
  Roll back = the previous commit (phpFITFileAnalysis is kept one release for that).

- **activity_metrics changed** (schema v11 first, `lib/ActivityMetrics.php`, `save_activity_metrics`):
  1. The schema applied (any request runs `ensure_schema`): `SELECT MAX(version) FROM schema` is
     11 or more, and `SHOW INDEX FROM activity_metrics` lists `PRIMARY` (file_id, session_index)
     and `user_start` (cs_user_id, start_time).
  2. After 15-30 minutes, new FIT files get rows, by key only (never filter by `ts` or
     `cs_user_id` alone on a large table):
     ```sql
     SELECT COUNT(DISTINCT m.file_id) with_metrics, COUNT(DISTINCT s.file_id) new_sessions
       FROM (SELECT file_id FROM fitsession ORDER BY file_id DESC LIMIT 500) l
       JOIN fitsession s ON s.file_id = l.file_id AND s.ts > 'SINCE'
       LEFT JOIN activity_metrics m ON m.file_id = l.file_id;
     ```
     `with_metrics` = `new_sessions` (both come from the same parse).
  3. No `activity_metrics not saved` in today's task logs (same grep as above, other pattern).
  The reprocessing of stored files (`reprocess_activity_metrics.php`) is a separate, manual
  step: dry run first, see designs/health-mcp.md "Stats over time".

Any failure → not deployed: diagnose or roll back. Never report success on a partial check.

## Track and roll back

- Record what runs: `git push origin $TARGET_SHA:refs/heads/prod` only after Verify passed,
  fast-forward only (check `git merge-base --is-ancestor origin/prod $TARGET_SHA` first).
  `prod` = `cac859d` after the first run.
- Roll back: on the server `git checkout $SERVER_SHA` (detached) + the same build/up as above,
  then Verify. Schema upgrades are **not** undone by checking out old code: added
  columns/tables are harmless to old code; a changed column type isn't. Return to `master`
  with `git checkout master && git pull --ff-only` on the next deploy.

## Summary

Commits deployed, tests, verify results, anything not covered (config change pending, missing
tests, long-running job deferred), and the `prod` branch position.

## Robustness backlog

Turn these into a `scripts/ops/deploy.py` (preflight / verify / mark-prod) as in flyfun-weather:
- Preflight and verify as one command each, with `ok / problem / unknown / warn` lines.
- Schema rehearsal: apply the new `ensure_schema()` to a copy of the prod schema (from the
  nightly dump) before deploying, as flyfun-weather rehearses migrations.
- Done 2026-11-29: `/api/status/health` (db, queue, webhooks, revision), `smoke_test.php`
  with the synthetic account `cs-smoke-test` (also what the twice-daily check-status runs).
- Verify DB checks as one script on the server (new rows by primary key, error rows since a
  time), so nobody hand-writes a query on the big tables again.
- Smoke test from outside the droplet (needs the smoke token's secret off the server).
- Config drift check: keys the code reads (`api_config[...]`) vs keys on the server.
- Notify / close GitHub issues linked to deployed commits.
