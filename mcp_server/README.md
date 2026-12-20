# ConnectStats MCP service (proof of concept)

Read-only MCP server so Claude can query a user's ConnectStats activities. Plan and
decisions: [designs/health-mcp.md](../designs/health-mcp.md). This is step 3 of that plan:
existing data only, fixed dev tokens, no OAuth yet, no health data yet.

Python, [MCP Python SDK](https://github.com/modelcontextprotocol/python-sdk) 2.x (`MCPServer`),
PyMySQL. It reads two tables, `activities` and `fitsession`, through a MySQL user that can
read nothing else, and never calls Garmin.

## Tools

| Tool | What | Source |
|---|---|---|
| `get_data_overview` | Date range, activities per type, how many have FIT session detail | `activities`, `fitsession` |
| `list_activities(start_date, end_date, sport, limit, offset)` | Newest first: distance, time, pace, HR, elevation, calories, device | Garmin summary |
| `get_activity(activity_id)` | Full Garmin summary, the FIT `session` message (training effect and load, power, TSS, HR zones, running dynamics) when available, multisport legs | `activities`, `fitsession` |
| `get_training_summary(period, start_date, end_date, sport, by_type)` | Totals per week / month / year, by type | computed from Garmin summaries |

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
  per session; the tools don't read it yet. Laps, splits and streams are a later step.
- `fitsession` has no `cs_user_id` index (2.4 M rows on prod): look it up by `file_id` or
  through a join from `activities`, never `WHERE cs_user_id = ...` alone (72 s on prod).
- Known limit: the overview, list and summary tools read all the user's rows in the date range,
  JSON included, and filter in Python. Fine for a few users; move the sport filter and the paging
  into SQL before opening it to more. The overview also reads every FIT session of the user, to
  tell the two formats apart.
- The Garmin account's `userId` and `userAccessToken` are stripped from every answer.

## Auth

- **stdio** (Claude Code, local process): one user, given by `--cs-user-id`. Whoever can run
  the command can read that user's data, so run it only where that's already true (your Mac,
  or over SSH on the droplet).
- **HTTP** (`/mcp`, Streamable HTTP): `Authorization: Bearer <token>`. Tokens are configured
  as SHA-256 hashes mapped to a `cs_user_id` in `CS_MCP_TOKENS`; the token itself is shown
  once by `python -m connectstats_mcp token <cs_user_id>`. Wrong or missing token: 401.

The app's OAuth 1.0 tokens, its OAuth 2.0 `server_token` and Garmin's tokens are never
accepted: an MCP token is its own credential. claude.ai connectors need OAuth 2.1 with our own
authorization server (plan step 5), which replaces the dev tokens.

## Run it

```bash
cd mcp_server
python3 -m venv .venv && .venv/bin/pip install -r requirements-test.txt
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

`docker-compose.mcp.yml` adds the `mcp` service (and `mcp-tests`). Append it to `COMPOSE_FILE`
in `.env` and set the `CS_MCP_*` values listed at its top, then:

```bash
docker compose run --rm mcp-tests                                     # tests
docker compose exec -T -e CS_MCP_DB_PASSWORD="$CS_MCP_DB_PASSWORD" db bash < mcp_server/create_db_user.sh
docker compose run --rm mcp token <cs_user_id>                        # -> CS_MCP_TOKENS
docker compose up -d mcp                                              # http://localhost:8090/mcp
claude mcp add --transport http connectstats http://localhost:8090/mcp --header "Authorization: Bearer <token>"
```

`create_db_user.sh` must run after the server has created its tables (the first request or
`test.py full` does it), and again on a new database. It grants SELECT on `activities` and
`fitsession` only. The user can connect from any host (`'%'`), which relies on `db` being
reachable only from the compose network: never publish its port on a server.

On the droplet, without opening a port, stdio over SSH works the same way. `--no-deps` matters
there: without it compose may recreate `db` to start the service's dependencies.

```bash
claude mcp add connectstats -- ssh <droplet> "cd <stack dir> && docker compose run --rm --no-deps -T mcp stdio --cs-user-id <id>"
```

### Convert an account first

In the worker, from `api/connectstats` (dry run without `--execute`):

```bash
php reprocess_activity_metrics.php --user=<cs_user_id> --fitsession             # counts
php reprocess_activity_metrics.php --user=<cs_user_id> --fitsession --execute
```

It parses the stored FIT files again, fills `activity_metrics` and rewrites `fitsession` in the
`fitjson` format. Give `--fitsession` on the first run: a file that already has metrics is only
parsed again if its `sport` is a single number, which an old multisport row may not have. Files
that are missing or unreadable keep their old row, so those activities have the summary only.

## Layout

| Path | What |
|---|---|
| `connectstats_mcp/server.py` | The tools and the instructions sent to Claude |
| `connectstats_mcp/data.py` | Queries (always by `cs_user_id`), shaping of summaries and FIT sessions, units |
| `connectstats_mcp/stats.py` | Training totals per period |
| `connectstats_mcp/auth.py` | Dev token verifier |
| `connectstats_mcp/db.py` | MySQL (PyMySQL) and SQLite (tests) adapters |
| `tests/` | Tools through an in-process MCP client, stats rules, HTTP auth end to end |
