# ConnectStats MCP service

Read-only MCP server so Claude can query a user's ConnectStats activities. Plan and
decisions: [designs/health-mcp.md](../designs/health-mcp.md); sign-in and security:
[designs/mcp-auth.md](../designs/mcp-auth.md). It is public only where
`docker-compose.mcp-public.yml` is used ([docker/README.md](../docker/README.md), "The public MCP service").

Python, [MCP Python SDK](https://github.com/modelcontextprotocol/python-sdk) 2.x (`MCPServer`),
PyMySQL. The tools read `activities`, `fitsession`, `activity_metrics`, `activity_efforts`, `activity_tracks` and the health tables through a MySQL user that can
read nothing else, and of these only the columns it needs, and never call Garmin. The sign-in has its own MySQL user, which can't read an activity.
Laps, splits, strength sets and streams come from the FIT file itself, through `fit-reader` (`docker/fit-reader/`): this service never gets the storage's keys.

## Tools

| Tool | What | Source |
|---|---|---|
| `get_data_overview` | Date range, activities per type, how many have FIT session detail | `activities`, `fitsession` |
| `list_activities(start_date, end_date, sport, limit, offset)` | Newest first: distance, time, pace, HR, elevation, calories, device, HR source, sensors, training effect and load | Garmin summary, `activity_metrics` |
| `get_activity(activity_id, include)` | The same, the FIT `session` message (training effect and load, power, TSS, running dynamics) and time in HR zones when available, multisport legs. `include`: `laps`, `splits`, `sets`, `raw`, `location` | `activities`, `fitsession`, `activity_metrics`, the FIT file |
| `get_streams(activity_id, metrics, resolution_s, start_s, end_s)` | HR, speed, power, cadence, altitude, distance... over time, 1000 points at most | the FIT file |
| `get_interval_stats(activity_id, intervals)` | Averages between two times or distances: speed or pace, HR and its drift, power, climb | computed from the FIT file's records |
| `get_best_efforts(metric, sport, start_date, end_date, activity_id, hr_source)` | Best power, HR or climb rate per duration, best time per distance on foot, over a period or in one activity | `activity_efforts`, computed at import |
| `find_section_efforts(points \| stretch, radius_m, sport, start_date, end_date, limit)` | Every pass over a point, two points in order, or a stretch of an activity: time, moving time, distance, HR, power, the fastest first | `activity_tracks`, computed at import |
| `get_training_summary(period, start_date, end_date, sport, by_type)` | Totals per week / month / year, by type | computed from Garmin summaries |
| `get_daily_health(start_date, end_date)` | One row per date: sleep, HRV, resting HR, Body Battery..., 7 and 28-day averages. Needs `health:read` and the user's health flag | `health_daily`, `health_summaries` |

- Dates are the activity's **local** date (Garmin's `startTimeOffsetInSeconds`). `sport` is a
  substring of Garmin's `activityType` (`RUNNING` matches `TRAIL_RUNNING`). The default
  `end_date` of a training summary is today in UTC: far east of it, give the date to include
  an activity of the local morning.
- Training summaries: speed and pace are total distance over total time (never a mean of
  paces), HR is time-weighted, multisport parents are skipped (their legs carry the numbers),
  and an average over no activity is left out rather than shown as 0. `n_with_*` says how many
  activities each value covers.
- The FIT session is served in one format, `fitjson`'s (FIT units: m, m/s). Rows written before
  6 Dec 2026 are in phpFITFileAnalysis's (km, km/h, `sport` as a number) and count as no FIT
  session. **Convert an account before giving it MCP access**, see below. `get_data_overview`
  reports the coverage.
- Only the first session of a multisport file is in `fitsession`. `activity_metrics` has one row
  per session: a leg gets the row that starts with it, `hr_zones` are the first session's.
- Time in HR zones comes as bpm ranges, without zone numbers: whether the first range is zone 1
  or below it depends on the watch.
- `end_time_utc` is computed (start + elapsed time): some watches write the start in the
  session's `timestamp`.
- Garmin sends `manual: true` and device `unknown` for many recorded activities: it pushes them
  again unasked as `manuallyUpdatedActivities` (designs/garmin-integration.md). Since #48 the
  server keeps the device of the first push, but older rows still carry `unknown`. So `manual` is
  only passed on when the activity has no file, and an unknown device is left out;
  `garmin_summary` keeps both as received.
- `fitsession` has no `cs_user_id` index (2.4 M rows on prod): look it up by `file_id` or
  through a join from `activities`, never `WHERE cs_user_id = ...` alone (72 s on prod).
- Known limit: the overview, list and summary tools read all the user's rows in the date range,
  JSON included, and filter in Python. Fine for a few users; move the sport filter and the paging
  into SQL before opening it to more. The overview also reads every FIT session of the user, to
  tell the two formats apart.
- The Garmin account's `userId` and `userAccessToken` are stripped from every answer.
- Garmin's raw summary (`include: raw`) and coordinates (`include: location`) only come when asked for.
  Coordinates are the user's own: what protects them is that nobody reads another user's rows.
- A value that isn't there is left out of an activity, and null in a day of health data. Never 0, nor FIT's
  "not set" (-500 m). `sources` says once per answer what is measured, Garmin's estimate or computed.
- Health: which nights are `not_synced` and which `no_data`, and the other choices, are in
  [designs/mcp-tools.md](../designs/mcp-tools.md), "Step 1".
- Laps, splits and sets: an empty list means the file has none, null comes with `detail_missing`, the reason they can't be
  read. The choices, and what isn't verified on real files yet, are in
  [designs/mcp-tools.md](../designs/mcp-tools.md), "Step 2".
- `moving_time_s` comes from `activity_metrics.moving_s`, by a rule per sport. Activities imported before schema v18 have
  none until `reprocess_activity_metrics.php --user=N --execute` ran.
- Exercise names: `connectstats_mcp/exercise_names.json`, generated by `make_exercise_names.py` from the FIT profile in
  FitFileParser (`python/Profile.xlsx`). Run it again when the profile has new exercises.
- Names are data written by people or other apps. They come back as one line of visible text, 200
  characters at most (joined emoji, such as families and flags, come out split), and the instructions tell the model never to follow what they say. That
  lowers the risk of prompt injection, it doesn't remove it: what bounds it is that every tool only
  reads, and only this user's data.

## Auth

- **stdio** (Claude Code, local process): one user, given by `--cs-user-id`. Whoever can run
  the command can read that user's data, so run it only where that's already true (your Mac,
  or over SSH on the droplet).
- **HTTP with OAuth** (`/mcp`, Streamable HTTP), when `CS_MCP_AUTH_DB_PASSWORD` is set: the client
  opens our page in the browser, the user types a pairing code there and allows the connection.
  Codes come from `api/connectstats/mcp_pair.php` until the app has its screen. Only users in
  `CS_MCP_ALLOWED_USERS` and in `mcp_allowed_users` (`config.php`), and only the clients written in
  `oauth.py`. Every call looks the token up again, so ending a connection works at the next call.
- **HTTP with fixed tokens**, `CS_MCP_TOKENS`: SHA-256 hashes mapped to a `cs_user_id`; the token
  itself is shown once by `python -m connectstats_mcp token <cs_user_id>`. **For this computer
  only**: they never expire, so `http` refuses to start unless `CS_MCP_PUBLIC_URL` and
  `CS_MCP_ALLOWED_HOSTS` are localhost, and never serves them along with OAuth.

The app's OAuth 1.0 tokens, its OAuth 2.0 `server_token` and Garmin's tokens are never
accepted: an MCP token is its own credential.

**A new tool** is registered with the scope it needs, `@access.tool(ACTIVITIES)` or `HEALTH`, and takes the
user as its first parameter, `user`: it comes from the token and isn't shown to the client. A tool
without a scope stops the service at start-up.

## Run it

```bash
cd mcp_server
python3 -m venv .venv && .venv/bin/pip install --require-hashes -r requirements-test.txt
.venv/bin/python -m pytest -q                                    # tests, no database needed

.venv/bin/python -m connectstats_mcp stdio --demo                 # sample data, no database
.venv/bin/python -m connectstats_mcp token 42                     # dev token for cs_user_id 42
```

In Claude Code, with the sample data (24 activities from `setup/sample-backfill-activities.json`):

```bash
claude mcp add connectstats-demo -e PYTHONPATH=$PWD -- $PWD/.venv/bin/python -m connectstats_mcp stdio --demo
```

Against a database, set `CS_MCP_DB_HOST`, `CS_MCP_DB_PORT`, `CS_MCP_DB_USER`,
`CS_MCP_DB_PASSWORD`, `CS_MCP_DB_NAME` and use `stdio --cs-user-id N` or `http`.

### In the Docker stack

`docker-compose.mcp.yml` adds the `mcp` service (and `mcp-tests`); `.env.sample` includes it with
local values. The quickest way is the test, which creates the MySQL users, starts the service and
leaves it running:

```bash
docker compose run --rm mcp-tests                                     # tests, no database needed
python3 scripts/ops/stack.py test mcp                                 # everything together, on MySQL
```

By hand, then connect Claude Code (your user must be in both lists):

```bash
docker compose exec -T -e CS_MCP_DB_PASSWORD="$CS_MCP_DB_PASSWORD" -e CS_MCP_AUTH_DB_PASSWORD="$CS_MCP_AUTH_DB_PASSWORD" \
  -e CS_FIT_READER_DB_PASSWORD="$CS_FIT_READER_DB_PASSWORD" db bash < mcp_server/create_db_user.sh
docker compose up -d fit-reader mcp                                   # http://localhost:8090/mcp
claude mcp add --transport http connectstats http://localhost:8090/mcp
docker compose exec -w /var/www/html/prod/api/connectstats app php mcp_pair.php <cs_user_id>
```

In Claude Code, `/mcp`, then *Authenticate*: the page asks for the code of the last command, which
then shows what is connecting and asks yes or no. `mcp_pair.php --list` shows the connections,
`--revoke=<id>`, `--revoke-user=<id>` and `--revoke-all` end them.

In Google Antigravity, `~/.gemini/config/mcp_config.json`, then *Authenticate*. After pairing, Google's page shows a
code to copy into Antigravity within 5 minutes:

```json
{"mcpServers": {"connectstats": {"serverUrl": "http://localhost:8090/mcp"}}}
```

With a fixed token instead: `docker compose run --rm --no-deps mcp token <cs_user_id>`, put the hash
in `CS_MCP_TOKENS`, empty `CS_MCP_AUTH_DB_PASSWORD`, and add the server with
`--header "Authorization: Bearer <token>"`.

`create_db_user.sh` must run after the server has created its tables (the first request or
`test.py full` does it), and again on a new database. It grants SELECT on the columns the tools
read in `activities`, `fitsession`, `activity_metrics`, `activity_efforts`, `activity_tracks` and the health tables only; with `CS_MCP_AUTH_DB_PASSWORD` it also creates the sign-in's
user, on the four `mcp_*` tables and two columns of `users_usage`, and with `CS_FIT_READER_DB_PASSWORD` the FIT reader's, on a few columns of `fitfiles` and `assets`. When a new version reads one more table or column, run it again
**before** building the new image: without the grant, the tools that read the table fail. The user can connect from any host (`'%'`), which relies on `db` being
reachable only from the compose network: never publish its port on a server.

### On the droplet

stdio over SSH, without opening a port. `--no-deps` matters there: without it compose may recreate
`db` to start the service's dependencies. The service never starts by itself (compose profile).

1. Append `docker-compose.mcp.yml` to `COMPOSE_FILE`, set `CS_MCP_DB_PASSWORD` (`openssl rand -hex
   24`) and `CS_MCP_DB_NAME`. No `CS_MCP_TOKENS`, and no `CS_MCP_AUTH_DB_PASSWORD` before the service is public.
2. `docker compose config --services` must list the same services as before (`mcp` has a profile),
   and `docker compose up -d --dry-run --no-build` must not recreate any.
3. `docker compose build mcp`. Later deploys build it too when it's running or stopped as a public
   service; for stdio only, build it again by hand after a change in `mcp_server/`.
4. `create_db_user.sh` as above, once. It restarts nothing.
5. From your computer:

```bash
claude mcp add connectstats -- ssh <droplet> "cd <stack dir> && docker compose run --rm --no-deps -T mcp stdio --cs-user-id <id>"
```

### What the container can do

Read-only filesystem, no capabilities, not root, limits on memory, processes and CPU. The tools' MySQL
user can only SELECT some columns of six tables, and each query is stopped by the server after 20 seconds. The
sign-in's can change some columns of the `mcp_*` tables, delete nothing and read no activity. At most
10 connections each.

As a public service it has its own networks: it reaches MySQL, Caddy and `fit-reader`, not the internet, the server
or the other containers. Without `docker-compose.mcp-public.yml` it shares the default network.

One user has at most 3 calls running, 10 waiting, 120 a minute (60 per connection), and an answer at
most 500 kB. One address has 600 requests a minute, 20 at once.

### Dependencies

`requirements.in` and `requirements-test.in` hold what we chose. The `.txt` files, generated from
them, pin every package with its hashes, and the image installs nothing else:

```bash
cd mcp_server
for n in requirements requirements-test; do
  uv pip compile --universal --python-version 3.13 --generate-hashes $n.in -o $n.txt; done
```

GitHub alerts on a known vulnerability in these packages (a setting of the repository) and Dependabot
opens a PR with the fix; `.github/dependabot.yml` also proposes newer builds of the image. Run the two
commands above again on such a PR if its `.txt` files don't match.

The Python image is pinned by digest. To update it: `docker buildx imagetools inspect
python:3.13-slim`, then change the tag and the digest in the Dockerfile.

### An account's older FIT files

The user's first connection converts them (`api/lib/McpHistory.php`), and every answer has a
`history_notice` until that ends: see `mcp_history` for its state. By hand, for an account without a
connection (stdio), or to repair one: in the worker, from `api/connectstats` (dry run without `--execute`):

```bash
php reprocess_activity_metrics.php --user=<cs_user_id> --fitsession             # counts
php reprocess_activity_metrics.php --user=<cs_user_id> --fitsession --execute
```

It parses the stored FIT files again, fills `activity_metrics` and rewrites `fitsession` in the
`fitjson` format. Give `--fitsession` on the first run: a file that already has metrics is only
parsed again if its `sport` is a single number, which an old multisport row may not have. Files
that are missing or unreadable keep their old row, so those activities have the summary only.

For users who connected a client, after a deploy that calculates something new from the files
(`designs/best-efforts.md`): `php mcp_history_again.php --all`, then with `--execute`. The queue does the work.

## Layout

| Path | What |
|---|---|
| `connectstats_mcp/server.py` | The tools and the instructions sent to Claude |
| `connectstats_mcp/data.py` | Queries (always by `cs_user_id`), shaping of summaries and FIT sessions, units |
| `connectstats_mcp/detail.py` | Laps, splits and strength sets, from the messages of a FIT file |
| `connectstats_mcp/streams.py` | Streams and interval stats, from the records |
| `connectstats_mcp/fit_reader.py` | Asks `fit-reader` for them |
| `connectstats_mcp/efforts.py` | Best efforts, from `activity_efforts` |
| `connectstats_mcp/sections.py` | Every pass over a point or a section, from `activity_tracks` |
| `connectstats_mcp/exercise_names.json` | Exercise names of the FIT profile (`make_exercise_names.py`) |
| `connectstats_mcp/health.py` | Daily health: a row per date, averages, what a gap means |
| `connectstats_mcp/stats.py` | Training totals per period |
| `connectstats_mcp/oauth.py` | OAuth routes, the clients allowed, bearer check, the guard around every request |
| `connectstats_mcp/oauth_store.py` | Sign-ins, connections and tokens: every rule and lifetime |
| `connectstats_mcp/auth_db.py` | The sign-in's own MySQL connection |
| `connectstats_mcp/pages.py`, `limits.py` | Pairing pages; rate limits and the caller's address |
| `connectstats_mcp/audit.py` | Log files kept 90 days, alerts |
| `connectstats_mcp/auth.py` | Dev token verifier |
| `connectstats_mcp/db.py` | MySQL (PyMySQL) and SQLite (tests) adapters |
| `tests/` | Tools through an in-process MCP client, stats rules, HTTP auth and the OAuth sign-in end to end |
