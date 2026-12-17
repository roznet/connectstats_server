# ConnectStats Server

PHP/MySQL backend for the ConnectStats iOS app (separate repo, `../connectstats`): receives
Garmin Health API webhooks, stores activities and FIT files, serves them to the app, and
processes downloads in a background queue. Runs in Docker (PHP 8.5, MySQL 8.4, Caddy).

Start with `designs/INDEX.md`. It maps the modules to their design docs.

## Layout

| Path | What |
|---|---|
| `api/` | The server: `shared.php` (core library, schema), `queue.php` + `queue/` (background jobs), `garmin/` (webhooks), `connectstats/` (app API), `notifications/`, `status/` |
| `bugreport/` | In-app bug report upload and admin review |
| `docker/` | Images, Caddy/Apache/PHP/MySQL config, worker cron scripts, dev mocks; `docker/README.md` covers running and deploying |
| `setup/` | `test.py` + `connectstats_test/` (Python test suite), `query.py` (CLI client), maintenance scripts |
| `designs/` | Design docs |
| `.claude/skills/deploy/` | `/deploy`: production deploy procedure |

## Run and test

The local Docker stack is the dev environment (there is no hosted dev instance):

```bash
cp .env.sample .env && docker compose up -d --wait
docker compose run --rm tests all     # schema + smoke, non-destructive
docker compose run --rm tests full    # resets the DB: local stack only
```

- Outside Docker, Python uses the venv: `source ~/.venv/dev/bin/activate`, then
  `python3 setup/test.py ...` (see `designs/testing.md`).
- `full` and `reset_schema()` refuse to run unless the database has the `dev` marker table.
  Never point them at production.
- Config: `api/config.php` (template `config.sample.php`; the Docker dev one is
  `docker/dev/config.php`). On production `config.php` loads a sibling `config.json`, so
  anything other than PHP that reads the config must merge `config.json` too.

## Things that bite

- **This repo is public.** No account IDs, bucket names, cloud user names, keys or hostnames
  beyond the public domain go into code, docs or commit messages. Environment-specific
  details live outside the repo.
- **Old app versions stay in use for years.** API changes under `api/connectstats/` must
  stay backward compatible with the responses existing app builds parse.
- **Garmin pushes are not retried by us.** If a webhook answers 200 without storing the
  data, the activity is lost. On any failure (DB down, bad state) answer an error (503) so
  Garmin retries.
- **Garmin push URLs can't carry a query string.** The developer portal strips `?...` when
  saving, so the webhook key is the last path segment, rewritten by `.htaccess`.
- **Schema changes apply themselves.** Bump `$schema_version` in `api/shared.php` or
  `api/queue.php`; `ensure_schema()` alters tables on the next request after deploy.
  Changing a column type rewrites the table and can lock a big one. Indexes are not
  managed by `ensure_schema()`: create them by hand.
- **Large tables have few indexes.** `fitsession` (millions of rows) is keyed only by
  `file_id`: reach it via `activities` or `file_id IN (...)`, never filter by user or time.
  Its `json` column has two formats (phpFITFileAnalysis and `fitjson`), with no marker;
  `sport` being a string or an int tells them apart.
- **The `db` container must not restart on a routine deploy.** The MySQL base image is
  pinned by digest; a MySQL change is a deploy of its own. Code deploys recreate only
  `app` and `worker`.
- **Never commit real user data** (FIT files, bug-report databases, logs): they hold GPS
  tracks and health data. Fixtures in `setup/` are invented or anonymised.

## Development cycle

- Work in a branch or worktree and open a PR to `main`; update the design docs in the
  same PR (`/sync-designs <doc path>`).
- Production deploys only what is on `origin/main`, through `/deploy`, as its own step
  after the PR has landed. Never chain a deploy onto a push in one command.

## Git workflow

- Default branch is `main` (renamed from `master` on 2026-12-17; an old clone switches with `git branch -m master main && git fetch --prune && git branch -u origin/main main && git remote set-head origin -a`).
- Keep history linear: prefer **rebase** over merge commits.
  - Update a branch with `git rebase origin/main` (or `git pull --rebase`), not `git merge main`.
  - Land pull requests with **Rebase and merge** (`gh pr merge --rebase`), not "Create a merge commit".
  - Before landing, rebase the branch onto the latest `main` and resolve conflicts there.
- Never force-push `main`; force-pushing (`--force-with-lease`) your own feature branch after a rebase is fine.
- Never commit `api/config.php`, `config.json`, `.env` or other secrets.
