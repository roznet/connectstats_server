# Backfill

## Overview

Garmin only pushes activities a user uploads after connecting to ConnectStats. A backfill asks
Garmin to push a past time window again: Garmin answers `202` and the activity summaries and
FIT files then arrive later through the ordinary webhooks (`garmin/activities`, `garmin/file`),
which store them as usual. Nothing else changes in the pipeline.

Two phases (roznet/connectstats_server#15, parent roznet/connectstats#149):

1. **Built: initial backfill.** A new user gets the last 3 months (90 days) automatically
   (decided 2026-12-08).
2. **Not built: longer history on request.** Established users ask for older history from the
   app ("Load older history"), summaries first and FIT on demand (decided 2026-12-13). See the
   issue for the open points.

Code: `api/lib/Backfill.php`, called from `GarminProcess` (`api/shared.php`).

## Initial backfill

```
 app: first search / json / file of the day
        │  record_usage → maybe_start_initial_backfill
        ▼
 Backfill::maybe_start_initial
   new user? OAuth 2.0 credentials? no backfill yet?
        │  3 rows in `backfills` (status queued), 3 queue tasks paced
        ▼
 garmin/runbackfill.php <backfill_id>          (queue worker, one per window)
   GET url_oauth2_backfill_activities?summaryStartTimeInSeconds=&summaryEndTimeInSeconds=
   Authorization: Bearer <user's OAuth 2.0 access token>
        │  202
        ▼
 Garmin pushes the window's activities and files to the webhooks, later
```

**Trigger.** `record_usage` (called by `search`, `json` and `file` after a successful,
authenticated request) already writes `users_usage` once a day per user. That branch, which
also runs on the user's very first request, calls `maybe_start_initial_backfill`. So the check
costs nothing on other requests, and no endpoint changed. It never fails the request:
exceptions are logged and swallowed.

**Who gets it.** All of these must hold:

- the `users` row was created less than `backfill_new_user_days` (7) ago. Existing users never
  start one automatically: `users` is keyed by the Garmin `userId`, so a returning user who
  logs in again keeps their old `created_ts`
- the user has OAuth 2.0 credentials (`garmin_oauth2`): Garmin only accepts the request with a
  Bearer token. Without them, nothing is stored and the next day's first request tries again
- the user has no `initial` backfill yet
- not the smoke account

**Windows.** `backfill_initial_days` (90) is split into windows of `backfill_window_days` (30,
Garmin refuses longer ranges), newest first, ending at the time of the trigger. Each window is
one row, inserted with `INSERT IGNORE` on `UNIQUE (cs_user_id, kind, seq)`, so two concurrent
triggers queue each window once and a window is never requested twice.

**Pacing.** One queue task per window: the newest now, then one every
`backfill_pace_seconds` (120). Keeps the burst of FIT downloads that follows each window
spread out, and stays well inside Garmin's rate limits.

**Garmin's answers** (`Backfill::run`):

| HTTP | Status | What happens |
|---|---|---|
| 202 (or 200) | `requested` | Done: Garmin will push the data |
| 409 | `duplicate` | Garmin already has this range requested: done, nothing to do |
| 412 | `no_permission` | The user didn't grant historical data in Garmin Connect (off by default). The user's other queued windows are marked the same, as Garmin would refuse them too. Logged in `error_backfills` |
| 401 | `failed` | After one token refresh (`GarminOAuth2::bearer_request`): the grant is gone |
| 429, 5xx, no answer | `queued` | Retried by a new task, waiting longer each time, up to `MAX_ATTEMPTS` (4), then `failed` |
| anything else (400...) | `failed` | Logged in `error_backfills` |

A task only sends a request for a row still `queued`, so running a task twice does nothing.

## Pipeline changes for history

- **No pushes.** `notification_push_for_activities` already skipped activities older than
  `notification_max_age_hours` (48). It now also skips activities that started before the end
  of the user's latest backfill window (`Backfill::backfill_end_for_users`). The initial window
  ends when the user first used the app, so a new user isn't pushed the last 2 days of their
  history either. Activities after that push as before.
- **FIT extract at any age.** `should_fit_extract` no longer checks the activity's age: the
  backfilled history gets its `fitsession` row (and the MCP reads it). It still checks the file
  is a FIT and the user is active.
- **Weather stays recent only.** `fit_extract` still queries weather only for activities newer
  than `ignore_fitextract_hours_threshold` (5 days): it's a paid call per activity.
- **FIT downloads.** `file_callback_one` skips FIT files older than
  `ignore_activities_months_threshold` (12 in the sample config); summaries are always stored.
  It must stay above 3 months for the backfill to bring FIT files: check the production value.

## Table `backfills`

Created by `Backfill::create_table` from `ensure_schema` (schema v12), with its keys, since the
`ensure_schema` loop only adds columns.

```sql
CREATE TABLE backfills (
    backfill_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cs_user_id BIGINT(20) UNSIGNED NOT NULL,
    userId VARCHAR(128),                  -- Garmin userId, for the Bearer token
    kind VARCHAR(16) NOT NULL,            -- 'initial' (phase 2 adds its own)
    seq INT UNSIGNED NOT NULL,            -- window number within the kind, 0 = newest
    start_ts BIGINT(20) UNSIGNED NOT NULL,
    end_ts BIGINT(20) UNSIGNED NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'queued',  -- queued, requested, duplicate, no_permission, failed
    http_status INT,                      -- Garmin's last answer
    attempts INT UNSIGNED DEFAULT 0,
    message VARCHAR(256),                 -- Garmin's last body, cut
    requested_ts DATETIME,                -- last attempt
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY user_kind_seq (cs_user_id, kind, seq)
);
```

**Old-format table.** Databases from before 2020 can hold a `backfills` table of the removed
OAuth 1.0 backfill code (`token_id`, `summaryStartTimeInSeconds`, ...). `create_table` used to
keep any table of that name, so on production (empty old table) every insert of v12 failed
silently until the table was replaced by hand at the 17 Dec 2026 deploy. It now checks for
the `kind` column: an old-format table is dropped when empty, renamed `backfills_legacy`
otherwise, and the new one is created.

Garmin sends no "backfill complete" signal and the pushed data carries no backfill id, so
nothing tracks what arrived per window: `requested` means Garmin accepted it.

## Manual runs

```bash
cd api/connectstats
php backfill.php <cs_user_id>                     # show the user's windows
php backfill.php <cs_user_id> --execute [--days=N] # queue an initial backfill (default 90 days)
```

For users the automatic trigger doesn't cover (existing users, see the open question in the
issue). Same rules: one `initial` backfill per user, OAuth 2.0 credentials needed.
`php ../garmin/runbackfill.php <backfill_id>` sends one queued window now.

## Configuration

| Key | Default | |
|---|---|---|
| `backfill_initial_days` | 90 | History asked for a new user. 0 turns the automatic backfill off |
| `backfill_window_days` | 30 | Days per Garmin request |
| `backfill_pace_seconds` | 120 | Between two windows of a user (dev config: 2) |
| `backfill_new_user_days` | 7 | A user is new this long after their `users` row was created |
| `url_oauth2_backfill_activities` | `https://apis.garmin.com/wellness-api/rest/backfill/activities` | Dev config: the mock. Not `url_backfill_activities`: older configs still hold that OAuth 1.0 key (a `%s` template on the OAuth 1.0 host) |

## Testing

- `setup/test_backfill_db.php` (run by `test.py full`): windows, trigger rules, pacing of the
  queued tasks, 202/409/412/503 handling and retries against the mock
  (`docker/dev/mock/garmin/backfill.php`, served by `php -S`), the `record_usage` trigger,
  FIT extract at any age, and the old-format table replaced (below).
- `setup/test_notifications_db.php`: an activity started before the backfill end doesn't push,
  one after does.
- `test_full.py`: the OAuth 2.0 test user's first Bearer search queues 3 windows and the queue
  worker gets them `requested` from the mock.

## Not verified against Garmin yet

- The endpoint host for OAuth 2.0 (`apis.garmin.com`, as the other OAuth 2.0 endpoints) and the
  30-day limit per request: both from the plan, not checked in Garmin's Activity API spec.
  Both are config, so a wrong value is a config change.
- That a backfill of `activities` also re-sends the activity files (FIT). If it doesn't, the
  history arrives as summaries only.
