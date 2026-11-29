---
name: deploy
description: Deploy connectstats_server to production on connectstats.app (Docker droplet)
disable-model-invocation: true
---

# Deploy connectstats_server to production

First version (2026-11-29), modelled on flyfun-weather's deploy skill. The checks are manual
commands for now; the "Robustness backlog" at the end lists what to turn into a
`deploy.py preflight / verify` script as this matures.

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
     would be recreated.
   - Code that needs a config key that isn't on the server yet → config first.
4. **Nothing long-running would be killed.** Recreating `app` kills scripts started with
   `docker compose exec` (deregistration, token exchange, cleanups run by hand); recreating
   `worker` stops queue workers (graceful, see `docker/worker/entrypoint.sh`) and cron jobs.
   ```bash
   ssh brice@connectstats.app 'cd ~/connectstats_server && docker compose exec -T app sh -c "ps -eo pid,etime,args | grep -E \"[p]hp .*(\.php)\" | grep -v apache2"'
   ```
   Also avoid the cron windows (UTC): 02:15 refresh-oauth2, 03:33 cleanup, 04:44 Saturday
   maintenance, 05:22 / 05:55 on the 1st (S3 and inactive cleanups, can run for hours),
   07:35 / 19:35 check-status.
5. **Disk** on the droplet (builds pile up images): `ssh brice@connectstats.app 'df -h / | tail -1'`.
   ≥ 80 % → offer `docker image prune -f`, ask first.

## Tests (local)

The local stack bind-mounts the working tree, so test **the tree that deploys**: a clean
checkout at `TARGET_SHA` (no uncommitted changes, `git status` empty, `HEAD == origin/master`).

- Docs only → no tests needed, say so.
- PHP changes → `php -l` on each changed `.php` file, then the full suite:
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
2. Build, then recreate **only app and worker** (`db` must not restart: while it's down Garmin
   pushes get a 503 and have to be retried):
   ```bash
   ssh brice@connectstats.app 'cd ~/connectstats_server && docker compose build -q app worker && docker compose up -d --no-deps app worker'
   ```
   If the output mentions recreating `db` or `caddy`, stop and find out why.

## Verify (the deploy isn't done until all of these pass)

```bash
ssh brice@connectstats.app 'cd ~/connectstats_server && git rev-parse HEAD && docker compose ps --format "{{.Service}} {{.CreatedAt}} {{.Status}}"'
```
- HEAD = `TARGET_SHA`; `app` and `worker` created after `SINCE`; `db` and `caddy` **not**
  recreated (old CreatedAt); all up, `db` healthy.
- New code is in the container: for a changed file, compare
  `docker compose exec -T app sha256sum /var/www/html/prod/<file>` with
  `git show $TARGET_SHA:<file> | shasum -a 256`.
- `curl -s https://connectstats.app/prod/api/status/api` → `{"status":1...}`.
- Signed end to end (DNS, TLS, Caddy, app, DB, OAuth signature):
  `ssh brice@connectstats.app 'cd ~/connectstats_server && docker compose exec -T worker connectstats-check-status'` → `status OK`.
- Schema change → `SELECT MAX(version) FROM \`schema\`` in the `garmin` DB equals the new
  version (after the first request), and `AUTO_INCREMENT` still on the primary keys.
- After a few minutes: Garmin webhooks still answered 200
  (`docker compose logs --since 10m app | grep "POST /prod/api/garmin/"`), new rows in
  `activities` / `fitfiles`, FIT files of active users downloaded (`asset_id` set), no new
  `error_*` rows beyond the usual, no `PHP Fatal` / `Uncaught` in
  `docker compose logs --since 10m app worker`.

Any failure → not deployed: diagnose or roll back. Never report success on a partial check.

## Track and roll back

- Record what runs: `git push origin $TARGET_SHA:refs/heads/prod` only after Verify passed
  (fast-forward only; `prod` was last used on the old box and is far behind master until
  the first run of this skill moves it).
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
- A `/api/status/health` endpoint that reads the DB and the queue (today `status/api` doesn't
  touch the DB) and reports the code SHA, so verify doesn't need ssh.
- Webhook/queue health in verify: tasks finishing, `cache_*` rows processed.
- Smoke tests against prod with a dedicated test account (`test.py smoke` needs tokens 1 and 2).
- Config drift check: keys the code reads (`api_config[...]`) vs keys on the server.
- Notify / close GitHub issues linked to deployed commits.
