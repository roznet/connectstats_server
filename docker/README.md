# Docker stack

Three containers, defined in `docker-compose.yml` at the repo root:

| Service | Image | Role |
|---|---|---|
| `app` | `docker/Dockerfile` (`php:8.5-apache`, mod_php) | Serves the API at `/prod/...`. Never starts queue workers (`queue_autostart => false`) |
| `worker` | same image | Owns the queue: runs `queuectl.php start` every `QUEUE_CHECK_INTERVAL` seconds and scheduled jobs via `supercronic` (`CRONTAB`). Graceful stop on `docker compose stop worker` |
| `db` | `docker/mysql/Dockerfile` (MySQL 8.4) | Settings in `docker/mysql/connectstats.cnf`; first-run init creates the databases and the app user from `.env` |

The image also carries `fitjson` (`/usr/local/bin/fitjson`, static binary from a [FitFileParser](https://github.com/roznet/FitFileParser) release, version and checksums pinned in the Dockerfile): FIT file to JSON, see `designs/health-mcp.md`.

Code lives at `/var/www/html/prod` and runtime dirs at `/var/www/{log,tmp,bugs,state,data}`, the same paths as the old droplet, so `task_cwd` values in replicated `queue.tasks` rows keep working.

## Configuration

Nothing secret is in the image. Compose takes three host paths from `.env`:

- `CONFIG_DIR`: `config.php`, `config_bugreport.php` and the APNs key, mounted read-only at `/etc/connectstats`. PHP finds them through `include_path` (`docker/php/connectstats.ini`), which lists `/etc/connectstats` first.
- `DATA_DIR`: persistent data (`mysql/`, `bugs/`, `state/`, plus `assets/` in dev only). On the droplet, the DigitalOcean Volume.
- `LOG_DIR`: per-task logs and cron logs (about 35k files a day in prod, 15-day cleanup in `docker/worker/crontab`).

In prod, `config.php` holds no values: it only decodes `config.json` from the same directory. Anything that reads config outside PHP must handle both forms. `setup/query.py` and `setup/connectstats_test/config.py` read the literal `'key' => 'value'` lines, then merge `config.json` when it sits next to the file.

tmp, including the S3 read cache (`s3_cache_local` → `/var/www/tmp/s3_cache`), is a named volume and safe to lose.

### Users and permissions

Every process that writes data runs as UID/GID 2000 (`APP_UID`/`APP_GID`): the image remaps `www-data`, and MySQL runs with `user: 2000:2000`. Only Apache's master process is root, so it can bind port 80. On the droplets, 2000 is the host user/group `dockerapp`, and brice is in that group. Apache and the worker use `umask 0002`, so files land group-writable and brice can manage them without sudo. The droplet layout is in `designs/droplet-migration.md` (Phase 3).

Config options added for this setup (see `api/config.sample.php`): `queue_autostart`, `queue_count`, `sandbox`.

### Scheduled jobs

Crontab lines call `cronjob <slug> '<command>'` (`docker/worker/cronjob.sh`): output goes to `/var/www/log/cron/<slug>_<time>.log`, and with `HEALTHCHECKSIO_PING_KEY` set each run pings the healthchecks.io check `connectstats-<slug>` (start, then success or the exit code with the log tail). Output containing a PHP fatal or uncaught exception counts as a failure even with exit 0. There is no local mail. `connectstats-check-status` checks the public status endpoint and a signed search; the deployment crontab runs it twice a day.

## Local development

```bash
cp .env.sample .env          # also enables docker-compose.dev.yml
docker compose up -d --wait  # http://127.0.0.1:8080/prod/api/status/api
docker compose run --rm tests full   # destructive, local DB only
docker compose run --rm tests all    # schema + smoke
```

The dev overlay:
- bind-mounts the repo, so PHP edits are live (edits to `docker/worker/entrypoint.sh` need `docker compose build`)
- uses `docker/dev/config.php`: dummy secrets, local disk instead of S3, `sandbox` on
- serves a mock of Garmin's user-id endpoint (`docker/dev/mock`)
- exposes MySQL on `127.0.0.1:3307` (`connectstats` / `devpassword`)
- adds the `tests` service (image target `test`, with Python and the test dependencies)

In a git worktree, use `python3 scripts/ops/stack.py up` instead: it gives the worktree its own project name, images and ports. A plain `docker compose up` there would take over the main checkout's containers.

Reset the local database: `docker compose down && rm -rf data/mysql`.

## Deploying

On the droplet, from main: `git pull --ff-only && git rev-parse HEAD > REVISION && docker compose build --pull && docker compose up -d` (`REVISION` is baked into the image and reported by `/api/status/health`). The full procedure, with checks, is the `deploy` skill (`.claude/skills/deploy`). Compose only recreates containers whose image or settings changed:

- `app` and `worker` restart on every deploy, because the code is baked into the image (a few seconds).
- `db` keeps running, because its base image is pinned by digest (`docker/mysql/Dockerfile`). With a floating `mysql:8.4` tag, every build looked the tag up again on Docker Hub, so a new patch release rebuilt the image and the deploy restarted (and upgraded) the database.
- Garmin pushes that arrive while the database is unreachable get a 503 and are retried by Garmin.
- A change to `docker/caddy/Caddyfile` needs `docker compose up -d --no-deps --force-recreate caddy` as well (a few seconds without TLS). It's a single-file mount, so `git pull` replaces the file and the running container keeps the old one: a `caddy reload` isn't enough.
- In production `app`, `worker` and `caddy` log to the host's journal (`docker-compose.prod.yml`), so their logs survive a deploy: `journalctl -t connectstats-caddy --since today` (also `connectstats-app`, `connectstats-worker`; needs the `systemd-journal` group). `docker compose logs` shows the current container only. How long they're kept is a journald setting on the host. Task and cron logs stay files in `LOG_DIR`, and `db` keeps Docker's own log until its next update.

If `up -d` reports that it is recreating `db` when you didn't mean to change it, stop and find out why. To update MySQL, bump the pin in a deploy of its own, at a quiet time.

## Gotchas

- The `php:apache` base image sets `STOPSIGNAL SIGWINCH`; the worker overrides it with `stop_signal: SIGTERM` so its shutdown handler runs.
- Queue workers survive a `db` restart: they wait for it and reconnect (up to 270 s). A recreated `worker` container starts all its queues at once, whatever the previous one left in the database. See `designs/queue-system.md`.
- Queue workers are tracked by PID (`ps ax`), so `queuectl.php` must run in the same container as the workers. Never run it with `docker compose exec app`.
- On Docker Desktop, a bind-mounted MySQL init script is reported as executable and fails to run, which is why init files are baked into the `db` image.
- Bind-mounting a single file into a bind-mounted checkout leaves an empty placeholder file on the host. That's why config comes in as a directory at `/etc/connectstats`.
