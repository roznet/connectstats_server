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

Health data uses the same windows and tasks (see "Health backfill" below).

## Initial backfill

```
 app: OAuth 2.0 login, or first search / json / file of the day
        │  register_user_oauth2, record_usage → maybe_start_initial_backfill
        ▼
 Backfill::maybe_start_initial
   new user? OAuth 2.0 credentials? no backfill yet? historical data allowed?
        │  3 rows in `backfills` (status queued), 3 queue tasks paced
        ▼
 garmin/runbackfill.php <backfill_id>          (queue worker, one per window)
   GET url_oauth2_backfill_activities?summaryStartTimeInSeconds=&summaryEndTimeInSeconds=
   Authorization: Bearer <user's OAuth 2.0 access token>
        │  202
        ▼
 Garmin pushes the window's activities and files to the webhooks, later
```

**Trigger.** `register_user_oauth2` calls `maybe_start_initial_backfill` at each login, so the
login answer can already say that a permission is missing. The login is first recorded as use of
the app (`record_daily_use`, `users_usage`): files of inactive users aren't extracted, and the
backfill's can arrive before the first search. Also, `record_usage` (called by `search`, `json` and `file` after a successful,
authenticated request) already writes `users_usage` once a day per user. That branch, which
also runs on the user's very first request, calls `maybe_start_initial_backfill`. So the check
costs nothing on other requests, and no endpoint changed. It never fails the request:
exceptions are logged and swallowed, and what `log()` prints goes to the error log (printed, it
would follow the JSON and the app couldn't parse the answer: every new user's first search until
18 Dec 2026). The queue connection is opened before any row is changed and throws if it fails
(`open_queue`), where the usual one ends the request with a 503: nothing is left half started, and
the next day's first request tries again.

**Who gets it.** All of these must hold:

- the `users` row was created less than `backfill_new_user_days` (7) ago. Existing users never
  start one automatically: `users` is keyed by the Garmin `userId`, so a returning user who
  logs in again keeps their old `created_ts`
- the user has OAuth 2.0 credentials (`garmin_oauth2`): Garmin only accepts the request with a
  Bearer token. Without them, nothing is stored and the next day's first request tries again
- the user has no `initial` backfill yet (`no_permission` rows don't count)
- historical data isn't known to be refused (below)
- not the smoke account

**Historical data permission.** A backfill needs the user's `HISTORICAL_DATA_EXPORT` consent at
Garmin, separate from `ACTIVITY_EXPORT`. The server reads the permissions at each login
(`garmin_oauth2.permissions`):

- Not granted: nothing is sent. One `no_permission` row keeps the dates owed, and the app is told.
- Unknown (NULL, the user was exchanged from OAuth 1.0 or the read failed): sent, and a 412
  says no. The 412 also removes the permission from the stored list, so it isn't asked again
  every day. A login that can't read the permissions stores them as unknown, and tries a backfill
  refused earlier once.
- A login while the request was in flight (seen by its new token): the 412 may be out of date, so
  the stored list is left alone and the window is sent again a few minutes later.
- Granted at a later login: the `no_permission` rows are replaced by real windows over the
  **same dates**, even if the user isn't new any more. Later activities were pushed normally.

The app is told with `"backfill": "needs_permission"` in the login and `search` answers, only
while `no_permission` rows are all the user has. Established users nobody tried a backfill for
don't get it. The stored permissions are only read at login: allowing historical data in Garmin
Connect without logging in again changes nothing here (Garmin's `userPermissionsChange` webhook
isn't handled).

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
| 412 | `no_permission` | The user didn't grant historical data. The user's other queued windows are marked the same, as Garmin would refuse them too. Logged in `error_backfills`. Tried again after a login that grants it, or a few minutes later if the user logged in meanwhile (above) |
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
  `ignore_activities_months_threshold` (12 in the sample config), except in the user's initial backfill
  (`Backfill::in_initial_backfill`), whose dates can be old by the time the permission is given.
  A manual run with a long `--days` therefore brings all its FIT files too. Summaries are always
  stored.

## Table `backfills`

Created by `Backfill::create_table` from `ensure_schema` (schema v12), with its keys, since the
`ensure_schema` loop only adds columns.

```sql
CREATE TABLE backfills (
    backfill_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cs_user_id BIGINT(20) UNSIGNED NOT NULL,
    userId VARCHAR(128),                  -- Garmin userId, for the Bearer token
    kind VARCHAR(16) NOT NULL,            -- 'initial', or a health kind 'h_dailies'... (phase 2 adds its own)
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
php backfill.php <cs_user_id> --execute [--days=N] # queue an initial backfill (default: the dates refused earlier, else 90 days)
```

For users the automatic trigger doesn't cover (existing users, see the open question in the
issue). Same rules: one `initial` backfill per user (a refused one can be run again, for the same dates unless `--days` is given), OAuth 2.0
credentials needed. It shows the historical data permission as of the last login.
`php ../garmin/runbackfill.php <backfill_id>` sends one queued window now.

## Health backfill

One `kind` per health type (`Backfill::HEALTH_KINDS`, short names for the `VARCHAR(16)`):
`h_dailies`, `h_sleeps`, `h_hrv`, `h_stress`, `h_metrics`, `h_skintemp`, `h_breathing`,
`h_bodycomp`, `h_bloodpress`. Each is sent to `url_oauth2_backfill_health` + Garmin's name
(the push name for every type we store), the data comes back through `api/garmin/health`, and
is only stored while the user's health flag is on.

It starts by itself, a month back, for a user whose flag is on (`maybe_start_health`): at a login that
grants both health and historical data, or when they turn health on with both granted (Garmin is asked again then, unless both are known to be). Every later login
asks again only what failed or was refused. The time between a logout and the next login isn't asked for.
By hand:

```bash
php health.php <cs_user_id> --backfill=30 --execute   # 30 more days of every type
```

- **Extends further back.** Each run asks for N days before the oldest window already
  requested for that kind (before now the first time), with `seq` continuing.
- **A month back, no more.** Garmin answers 400, "before min start time", to a health window that
  *starts* more than 31 days ago, even if part of it is recent (seen on 2026-12-22; activities
  go further back). A run stops 30 days ago (`HEALTH_MAX_DAYS`), whatever N is: the day of margin
  covers the pacing and the retries. Older health data can't be had: history builds up from the
  day the user turns health on.
- **Paced as one sequence**: the nine types' windows are `backfill_pace_seconds` apart, not
  nine requests at once (`start()`'s `$first_slot`).
- **Activity notifications are not silenced**: `backfill_end_for_users()` counts activity
  kinds only, so a health backfill of today's window doesn't hold back today's activity pushes.
- **A health 412** stops that kind's other windows but doesn't remove
  `HISTORICAL_DATA_EXPORT` from the stored permissions, unless Garmin's message names it: a
  412 there usually means that one type isn't shared.
- **A window that failed or was refused doesn't count as requested.** The next run removes it and
  asks for the dates still within reach, also when an older window went through.
- **Turning the flag off deletes the user's health windows**: those not sent yet never are, and a
  backfill after turning it on again starts from that day. Garmin may answer 409 for days already
  requested; not tested yet.

## Configuration

| Key | Default | |
|---|---|---|
| `backfill_initial_days` | 90 | History asked for a new user. 0 turns the automatic backfill off |
| `backfill_window_days` | 30 | Days per Garmin request |
| `backfill_pace_seconds` | 120 | Between two windows of a user (dev config: 2) |
| `backfill_new_user_days` | 7 | A user is new this long after their `users` row was created |
| `url_oauth2_backfill_health` | `https://apis.garmin.com/wellness-api/rest/backfill/` | Health types: the type's name is appended. Dev config: the mock with `?type=` |
| `url_oauth2_backfill_activities` | `https://apis.garmin.com/wellness-api/rest/backfill/activities` | Dev config: the mock. Not `url_backfill_activities`: older configs still hold that OAuth 1.0 key (a `%s` template on the OAuth 1.0 host) |

## Testing

- `setup/test_backfill_db.php` (run by `test.py full`): windows, trigger rules, pacing of the
  queued tasks, 202/409/412/503 handling and retries against the mock
  (`docker/dev/mock/garmin/backfill.php`, served by `php -S`), the `record_usage` trigger,
  FIT extract at any age, and the old-format table replaced (below).
- `setup/test_health_db.php`: one window per health type, paced, a second run extends back to
  the limit, a refused window is asked again, a
  health 412 leaves the historical data permission alone, health backfills don't silence
  activity notifications (the mock answers 412 to health types for `nohealth...` users).
- `setup/test_notifications_db.php`: an activity started before the backfill end doesn't push,
  one after does.
- `test_full.py`: the OAuth 2.0 test user's login queues 3 windows and the queue
  worker gets them `requested` from the mock. A login without historical data gets
  `needs_permission` at login and in `search`, and nothing is sent.

## Verified against Garmin (17-18 Dec 2026)

- The endpoint, the 30-day windows and the 202 answer. The data follows within seconds, with the
  FIT files: 13 activities over 90 days for a new user, no duplicates, no pushes.
- Without the permission: 412 `required HISTORICAL_DATA_EXPORT`. After logging out and in again
  with historical data allowed, the same dates are accepted (202, not 409).

Not verified: whether a new login shows Garmin's consent screen without logging out first.
