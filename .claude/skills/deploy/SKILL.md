---
name: deploy
description: Deploy connectstats_server to production on connectstats.app (Docker droplet)
disable-model-invocation: true
---

# Deploy connectstats_server to production

`scripts/ops/deploy.py` does the mechanics; this skill keeps the confirmation gate and the
judgement. Every check reports `ok / problem / unknown / warn / skip` with its evidence; exit 0
ok (warnings allowed), 1 a problem, 2 could not tell.

Production: `brice@connectstats.app`, checkout `~/connectstats_server` on `main`, Docker
compose with `db`, `app`, `worker`, `caddy`, `mcp` and `fit-reader` (which reads FIT files for `mcp`, from the image of `app`). The code is baked into the
images, so a deploy is `git pull` + build + recreate `app`, `worker` and, if they are running, `fit-reader` and `mcp`. Background: `docker/README.md`
("Deploying"), `designs/testing.md`.

What this skill deploys is **code from `origin/main`**. Server config (`config.json`,
`compose.env`, `crontab`) lives outside this repo and has its own procedure: if a change needs
a config change, do that separately and say so in the summary.

Each Bash call is a fresh zsh: carry `SERVER_SHA`, `TARGET_SHA`, `SINCE` as literal values.

## Pre-flight (read-only)

```bash
python3 scripts/ops/deploy.py preflight      # timeout: 600000, the rehearsal builds the image
```

It compares the server's commit with `origin/main` (never the local tree) and ends with
`SERVER_SHA=` and `TARGET_SHA=`. Then read the range yourself, other sessions' commits
included: `git log -p $SERVER_SHA..$TARGET_SHA`, and the deploy notes in the PRs it lands.

How to read it:
- `nothing to deploy` → say so and stop.
- `range` or `server checkout` **problem** (hotfix, rollback, or someone edited prod by hand) →
  stop and ask. Local commits not on `origin/main` don't deploy: say they're left out.
- **`schema rehearsal`**: production's table definitions (no rows) upgraded by the new code in a
  throwaway local MySQL, compared with a database built from scratch. `problem` → **stop**: that
  is what production would get. `warn` → read each line: "rewrites the table" on a big table
  locks it, so not a routine deploy; a missing index has to be created by hand (a difference
  that was already there before this range isn't this deploy's, but report it). `unknown` → no
  local Docker or it didn't finish: read the schema diff by eye and say so. The copies are
  empty, so code that depends on the rows (drop if empty) can act differently for real.
- **`config key`**: newly read by the code. Not set on the server → is the default right, or
  config first? Already set → an older version used that name: check that the value means what
  the new code expects (that nearly broke the first backfill deploy).
- `mysql image` → **not a routine deploy**: MySQL updates go in a deploy of their own, at a
  quiet time (`docker/README.md`).
- `docker` → read the diff, check which services would be recreated.
- `MCP service` → `running`: it is built and switched with the others. `off`: someone stopped it, so
  build it but don't start it, and say so. `not on this server`: leave `mcp` out of every command.
- `MCP database users` → `create_db_user.sh` changed (a tool reads one more table): step 3 below.
  Skipping it makes every MCP call fail.
- `FIT reader` → its settings aren't in the server's `.env`: Brice adds them before the deploy (each `openssl rand
  -hex 24`), then `create_db_user.sh` runs too (step 3), as it makes the reader's MySQL user. Without them, leave
  `fit-reader` out of step 3: the MCP tools then say that laps, splits and sets aren't available.
- `caddy` → its files changed: it keeps the old ones until recreated (a few seconds without the
  site). Say so in the report and do it after Verify, `up -d --no-deps --force-recreate caddy`.
- `privacy/` in the range → the `git pull` alone publishes the new policy: say so, and check
  `https://connectstats.app/privacy` in Verify. If it describes something this deploy turns on, pull and switch together.
- `docker-compose.mcp-public.yml` in the range → the networks of `db` or `caddy` may change: where
  it is in use, treat it like a database deploy (`docker/README.md`, "The public MCP service").
- `worker script` → cron runs the new version next time without anyone watching: run it by hand
  in Verify.
- `long-running` → the switch kills these (a cleanup, an exchange run by hand): ask. Queue
  workers stop gracefully at the switch and aren't listed.
- `cron window` → wait until it has passed. The jobs of the 1st (from 05:22Z) can run for hours.
- `disk` ≥ 80 % → offer `docker image prune -f` on the server, ask first.

Not covered by the script: code that needs **data** on prod to work (a seed row, an account) →
note the command to run in Verify, and say what fails until it has run.

## Tests

Test **the tree that deploys**. Enough: the `Tests` workflow green on exactly `TARGET_SHA`
(`gh run list --commit $TARGET_SHA`), or a docs-only range (`tests` is `skip`). Otherwise:

```bash
git worktree add --detach .claude/worktrees/deploy-test $TARGET_SHA && cd .claude/worktrees/deploy-test
python3 scripts/ops/stack.py test full; python3 scripts/ops/stack.py down
```
Any failure **stops the deploy**. Remove the worktree after. New behaviour without a test → say
so in the report.

## Confirmation gate (HARD STOP)

1. **Confirmation is its own turn.** Post the report: commits (flagging other sessions'),
   change classes, every `warn`, schema change, test results, what will be recreated. Ask for a
   yes, then **end the turn**. No deploy command in the same message, not in parallel, not after.
2. **Only an actual, readable "yes" in a later message counts.** A cancelled question, an empty
   result, a tool error or an assumption is not a yes.
3. **If tool output is unreliable, abort.** Blank, lagging or inconsistent results → stop, say
   the state can't be verified, and re-check production with one clean command. Never narrate a
   step whose result you didn't see.

## Deploy

One command per tool call, read each result before the next.

1. ```bash
   date -u +%Y-%m-%dT%H:%M:%SZ   # SINCE
   ssh brice@connectstats.app 'cd ~/connectstats_server && git checkout -q main && git pull --ff-only && git log --oneline -1'
   ```
   Must print `TARGET_SHA`. Newer (someone landed a PR meanwhile) → that was not tested or
   confirmed: `git checkout -q TARGET_SHA` there instead, and say so.
2. Write `REVISION` (baked into the image, reported by `/api/status/health`), build, then
   recreate **only app and worker** (`db` must not restart: while it's down Garmin pushes get
   a 503 and have to be retried):
   ```bash
   ssh brice@connectstats.app 'cd ~/connectstats_server && git rev-parse HEAD > REVISION && docker compose build -q --pull app worker && docker compose up -d --no-deps app worker'
   ```
   `--pull` fetches the newest `php:8.5-apache` first, so each deploy also takes the base image's Debian security
   fixes (downloads only when the base changed; that build is then slower). The security audit flags images
   whose base has a newer build (`~/scripts/bin/security_audit.py`, `images`).
   If the output mentions recreating `db` or `caddy`, stop and find out why.
3. `mcp` and `fit-reader`, only where preflight said `running` (for `off`, only the build). `fit-reader` has no build of
   its own: it takes the image of `app`, so every deploy recreates it. After `app`. A new schema is
   applied by the first Garmin push, login or script, not by a status request. If the range has one, apply it now:
   `docker compose exec -T worker sh -c "cd /var/www/html/prod/api/connectstats && php efforts_history.php --status"`
   on the server, then `schema_version` in `curl -fsS https://connectstats.app/prod/api/status/health`.
   ```bash
   ssh brice@connectstats.app 'cd ~/connectstats_server && docker compose build -q mcp'
   ```
   With `MCP database users` (MCP calls fail from here until the new service is up, so go straight on):
   ```bash
   ssh brice@connectstats.app 'cd ~/connectstats_server && for k in CS_MCP_DB_PASSWORD CS_MCP_AUTH_DB_PASSWORD CS_FIT_READER_DB_PASSWORD CS_MCP_DB_NAME; do export "$k=$(sed -n "s/^$k=//p" .env)"; done && docker compose exec -T -e CS_MCP_DB_PASSWORD -e CS_MCP_AUTH_DB_PASSWORD -e CS_FIT_READER_DB_PASSWORD -e CS_MCP_DB_NAME db bash < mcp_server/create_db_user.sh'
   ```
   Then:
   ```bash
   ssh brice@connectstats.app 'cd ~/connectstats_server && docker compose up -d --no-deps --wait fit-reader mcp'
   ```
   Connections and tokens are in the database: nobody has to connect again.

## Verify (the deploy isn't done until this passes)

```bash
python3 scripts/ops/deploy.py verify $SERVER_SHA $TARGET_SHA --since $SINCE
```

It checks that the new image is the one answering (revision, containers newer than `SINCE`), the MCP
service at its public address (it must refuse a call without a token),
`db` and `caddy` were left alone, the schema version, the queue workers, the smoke test
(synthetic account, signed requests through the public URL, never Garmin), PHP fatals, Garmin
webhook answers, new rows and new `error_*` rows.

- Run it **again after ~5 minutes**: `Garmin webhooks` and `new rows` need traffic, and a slow
  queue only shows then (`oldest_pending_s` in health). A FIT file or two not downloaded yet is
  normal. At night there may be no push for a while.
- Smoke test says the account is missing (database restored or rebuilt): `php smoke_account.php
  --execute` in `api/connectstats` in the worker, then again; mention it in the summary.
- `docker/worker/` script changed → run it now, e.g. `docker compose exec -T worker
  connectstats-check-status` → `status OK`, exit 0.
- Exercise what this range changed, once.

Queries by hand on production:
- Nested quoting through ssh → `docker compose exec` → `mysql -e` breaks. Write the SQL to a file
  in `$CLAUDE_JOB_DIR/tmp` and pipe it in:
  `ssh brice@connectstats.app 'cd ~/connectstats_server && docker compose exec -T db sh -c "timeout 60 mysql -uroot -p\"\$MYSQL_ROOT_PASSWORD\" garmin"' < FILE.sql`
  (`timeout` so a bad query can't keep running).
- `ts` is **not indexed** on `activities` / `fitfiles`: take the newest rows by primary key and
  filter those, as `deploy.py` does. `WHERE ts > …` on the whole table took over 2 minutes.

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
     else repeated (timeout, `cannot start`, `unexpected output`) → roll back. The same with the pattern
     `activity_efforts` for the best efforts, which `fitjson` calculates: `fitjson has version` or `too old`
     means that no file gets its curves → roll back.
  Roll back = the previous commit (phpFITFileAnalysis is kept one release for that).

- **activity_metrics changed** (schema v13 first, `lib/ActivityMetrics.php`, `save_activity_metrics`):
  1. The schema applied (any request runs `ensure_schema`): `SELECT MAX(version) FROM schema` is
     13 or more, and `SHOW INDEX FROM activity_metrics` lists `PRIMARY` (file_id, session_index)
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

Any `problem` → not deployed: diagnose or roll back. Never report success on a partial check.

## Track and roll back

- Record what runs, only after Verify passed (it verifies again, fast-forward only):
  ```bash
  python3 scripts/ops/deploy.py mark-prod $SERVER_SHA $TARGET_SHA --since $SINCE             # dry run
  python3 scripts/ops/deploy.py mark-prod $SERVER_SHA $TARGET_SHA --since $SINCE --execute
  ```
- Roll back: on the server `git checkout $SERVER_SHA` (detached) + the same build/up as above, `mcp` included,
  then `verify $TARGET_SHA $SERVER_SHA --since` the rollback's start (`schema version` will
  report the newer schema: expected). Schema upgrades are **not** undone by checking out old
  code: added columns/tables are harmless to old code; a changed column type isn't. The next
  deploy returns the server to `main`.

## Database image bump (its own deploy)

A normal deploy never rebuilds `db`. When `docker/mysql/Dockerfile` changes (new MySQL patch, or a
repin to the same tag's newer build for OS fixes, which the security audit flags as `repin`), do it
on its own at a quiet time, with no app change pending on `main` (deploy those first). The data stays
on the Volume; a same-version repin changes no data files. Garmin pushes get a 503 while `db` is down
(about 30 s with the long shutdown grace) and are retried.
Stop the worker **first**, while `db` is still up: its queues then record `dead:stopped`. Taking `db` down
under running queues (2026-12-21) froze their heartbeats before they could record the stop, and the
restarted worker waited for them to time out: about 5 minutes with no queue processing. Since #52 the
workers wait for the database and a restart doesn't depend on what they recorded, so this order is no
longer required. Keep it: no task runs while `db` is down.
```bash
ssh brice@connectstats.app 'cd ~/connectstats_server && git pull --ff-only && docker compose build --pull db && docker compose stop worker'
ssh brice@connectstats.app 'cd ~/connectstats_server && docker compose up -d --no-deps db && until [ "$(docker inspect -f {{.State.Health.Status}} connectstats-db-1)" = healthy ]; do sleep 2; done; docker compose up -d --no-deps worker && docker compose ps'
```
Then run Verify as for a normal deploy (`db` shows `warn` "was recreated": expected here). Health
`queue` must show 5/5 workers alive; they start within seconds of `db` being
healthy. If not, look at the worker log and at `queue_*.log` in the log directory.

## Summary

Commits deployed, tests, verify results, anything not covered (config change pending, missing
tests, long-running job deferred), and the `prod` branch position. Issues of outside reporters
(`Addresses #N`) that are now live: list them and offer to comment and close.

**Then tell the cloud side:** on each PR of the range, once `mark-prod` passed, post the short `## Deployed` comment of
`designs/cloud-handoff.md` (`gh pr comment <n> --body-file <file>`, one per PR): the sha on `prod`, manual steps done
(index, config key, script) and what is left. Public repo: no hosts, IDs or user data.

## Backlog

- Smoke test from outside the droplet (needs the smoke token's secret off the server).
- The bug report database isn't part of the schema rehearsal.
