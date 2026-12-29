# Database Schema

## Overview

The server uses MySQL with automatic schema management. Tables are created/altered automatically when the API is first accessed. Schema version is tracked in the `schema` table.

**Current Schema Version:** 20 (for main database tables) / 2 (for queue database tables)

## Core Tables

### schema
Tracks the current schema version for migrations.

```sql
CREATE TABLE schema (
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    version BIGINT(20) UNSIGNED
);
```

### users

Stores internal user IDs mapped to Garmin userIds.

```sql
CREATE TABLE users (
    cs_user_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    userId VARCHAR(128),           -- Garmin userId
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

### tokens

Stores OAuth tokens for Garmin API access.

```sql
CREATE TABLE tokens (
    token_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cs_user_id BIGINT(20) UNSIGNED,
    userAccessToken VARCHAR(128),
    userId VARCHAR(128),
    userAccessTokenSecret VARCHAR(128),
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    server_token_hash CHAR(64),     -- v9: SHA-256 of the Bearer server_token (OAuth 2.0 logins)
    oauth2_exchanged_ts DATETIME    -- v10: when this OAuth 1.0 token was exchanged for OAuth 2.0
);
```

One row per app login. OAuth 1.0 logins have `userAccessToken`/`userAccessTokenSecret`, which stay the app's credentials with the server even after the Garmin token exchange. OAuth 2.0 logins have no OAuth 1.0 token, only `server_token_hash`. `userId` is indexed (`idx_tokens_userId`, created by hand: `ensure_schema()` doesn't manage indexes).

### garmin_oauth2

Garmin OAuth 2.0 credentials (schema v9), one row per Garmin user, shared by all that user's `tokens` rows. Managed by `api/lib/GarminOAuth2.php`; see [oauth2-migration](oauth2-migration.md).

```sql
CREATE TABLE garmin_oauth2 (
    userId VARCHAR(128) PRIMARY KEY,   -- Garmin userId
    access_token TEXT,                 -- 24 h
    refresh_token TEXT,                -- 3 months, single use: every refresh replaces it
    access_expires_ts BIGINT(20) UNSIGNED,
    refresh_expires_ts BIGINT(20) UNSIGNED,
    scope TEXT,
    permissions TEXT,                  -- JSON list from /user/permissions, at login
    source VARCHAR(16),                -- exchange, login or refresh (last write)
    refresh_failures INT UNSIGNED DEFAULT 0,  -- transient failures since the last success
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

### activities

Stores activity summaries received from Garmin.

```sql
CREATE TABLE activities (
    activity_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cs_user_id BIGINT(20) UNSIGNED,
    file_id BIGINT(20) UNSIGNED,   -- Link to FIT file
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    json TEXT,                     -- Full Garmin JSON payload (or partial)
    startTimeInSeconds BIGINT(20) UNSIGNED,
    userId VARCHAR(128),
    userAccessToken VARCHAR(128),
    summaryId VARCHAR(128),        -- Garmin's unique ID
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    parent_activity_id BIGINT(20) UNSIGNED -- For multi-sport activities
);
```

Production has indexes on `cs_user_id`, `startTimeInSeconds` and `summaryId`, created by hand (`ensure_schema()` doesn't manage indexes, so a new database lacks them).

### fitfiles

Stores FIT file metadata.

```sql
CREATE TABLE fitfiles (
    file_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    activity_id BIGINT(20) UNSIGNED,
    asset_id BIGINT(20) UNSIGNED,
    cs_user_id BIGINT(20) UNSIGNED,
    fileType VARCHAR(16),
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    userId VARCHAR(128),
    userAccessToken VARCHAR(128),
    callbackURL TEXT,              -- Garmin download URL
    startTimeInSeconds BIGINT(20) UNSIGNED,
    summaryId VARCHAR(128),
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

Production has indexes on `startTimeInSeconds` and `summaryId`, created by hand. None on `cs_user_id`: reach a user's files through `activities`.

### assets

Stores binary file data (when not using S3/local filesystem).

```sql
CREATE TABLE assets (
    asset_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    file_id BIGINT(20) UNSIGNED,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    tablename VARCHAR(128),
    filename VARCHAR(32),
    path VARCHAR(128),
    data MEDIUMBLOB,               -- Binary FIT file data
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

### assets_s3

Stores references to files stored externally (S3 or local filesystem).
NOTE: The current code's schema definition for `assets_s3` is identical to `assets`, including a `MEDIUMBLOB` data field. This contradicts the intention of storing only references and the name `_s3`. The `path` field is used to store the S3 path or local path.

```sql
CREATE TABLE assets_s3 (
    asset_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    file_id BIGINT(20) UNSIGNED,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    tablename VARCHAR(128),
    filename VARCHAR(32),
    path VARCHAR(128),             -- S3 object path (e.g., s3:assets/users/...) or local filesystem path
    data MEDIUMBLOB,               -- (NOTE: This field's presence here contradicts the "references" purpose. It's identical to 'assets' table in code.)
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

### fitsession

Stores extracted FIT session data.

```sql
CREATE TABLE fitsession (
    file_id BIGINT(20) UNSIGNED PRIMARY KEY,
    cs_user_id BIGINT(20) UNSIGNED,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    json TEXT                      -- Extracted session JSON
);
```

### activity_metrics

One compact row per session of a FIT file, for stats over time (schema v13). Filled at import by
`runfitextract` and for stored files by `api/connectstats/reprocess_activity_metrics.php`. Column
definitions and the meaning of each value are in `api/lib/ActivityMetrics.php` (`COLUMNS`); see
designs/health-mcp.md, "Stats over time".

```sql
CREATE TABLE activity_metrics (
    file_id BIGINT(20) UNSIGNED NOT NULL,
    session_index SMALLINT UNSIGNED NOT NULL DEFAULT 0,  -- multisport: one row per leg
    cs_user_id BIGINT(20) UNSIGNED,
    metrics_version SMALLINT UNSIGNED,  -- ActivityMetrics::VERSION that wrote the row
    start_time BIGINT(20) UNSIGNED,     -- session start, UTC epoch seconds
    local_offset_s INT,
    sport VARCHAR(48), sub_sport VARCHAR(48), sport_name VARCHAR(64), device VARCHAR(64),
    hr_source VARCHAR(16),              -- strap | wrist | unknown | NULL (no HR)
    sensors TEXT,                       -- JSON, external ANT+/BLE devices
    duration_s, elapsed_s, distance_m, ascent_m, descent_m DECIMAL,
    avg_hr, max_hr, avg_power, normalized_power SMALLINT UNSIGNED,
    intensity_factor, training_stress_score, aerobic_te, anaerobic_te, training_load DECIMAL,
    climb_split_time_s, climb_split_m DECIMAL, climb_split_rate_mh SMALLINT,
    descent_split_time_s, descent_split_m DECIMAL, descent_split_rate_mh SMALLINT,
    splits TEXT, hr_zones TEXT, power_zones TEXT,   -- JSON
    active_sets SMALLINT UNSIGNED, total_reps INT UNSIGNED,
    best_efforts MEDIUMTEXT,            -- NULL, unused: see best-efforts.md
    moving_s DECIMAL(9,1),              -- schema v18, metrics version 2. NULL: older row, no rule for the sport, or no records. Running, except on trails: the timer's time
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (file_id, session_index),
    INDEX user_start (cs_user_id, start_time)
);
```

The keys (`ActivityMetrics::KEYS`) are part of the `CREATE TABLE`, through the `$keys` argument of
`create_or_alter()`; it ignores them when the table exists. Rows are written with one prepared `INSERT ... ON DUPLICATE KEY UPDATE`
(`GarminProcess::save_activity_metrics()`), because `insert_or_update()` writes NULL as `''`,
which strict mode rejects for DECIMAL columns.

### activity_efforts

Best power, foot pod power, heart rate, pace and climb rate, one row per session of a FIT file and metric (schema v19).
For every user since v21, before that only with a row in `mcp_history`. Columns and keys are in `api/lib/ActivityEfforts.php`; what the
values mean, who fills and deletes them: designs/best-efforts.md.

```sql
CREATE TABLE activity_efforts (
    file_id BIGINT(20) UNSIGNED NOT NULL,
    session_index SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    metric VARCHAR(16) NOT NULL,        -- power | developer_power | hr | pace | climb_rate
    cs_user_id BIGINT(20) UNSIGNED NOT NULL,
    start_time BIGINT(20) UNSIGNED,     -- session start, UTC epoch seconds
    efforts_version SMALLINT UNSIGNED NOT NULL,  -- ActivityEfforts::VERSION that wrote the row
    points TEXT,                        -- JSON. []: not recorded or too short. NULL: records not readable
    joined TEXT,                        -- JSON, better values across pauses, or NULL
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (file_id, session_index, metric),
    INDEX user_metric_start (cs_user_id, metric, start_time),
    INDEX user_ts (cs_user_id, ts, file_id)      -- v21. What changed since the app's last sync
);
```

`user_ts` has to be created by hand on a table from before v21 (`ensure_schema()` doesn't manage indexes); `test.py schema` fails without it:

```sql
ALTER TABLE activity_efforts ADD INDEX user_ts (cs_user_id, ts, file_id);
```

### efforts_history

Schema v21, `by_hand` v22. One row per user of the app's best efforts: whether their last 12 months are calculated, and how far. No row: never asked.
Columns and keys are in `api/lib/EffortsHistory.php`; the rules in designs/best-efforts.md, "For the app".

```sql
CREATE TABLE efforts_history (
    cs_user_id BIGINT(20) UNSIGNED NOT NULL PRIMARY KEY,
    history_state VARCHAR(16) NOT NULL DEFAULT 'processing',  -- processing | ready | failed
    since_ts BIGINT(20) UNSIGNED NOT NULL,       -- complete from this date, once ready
    efforts_version SMALLINT UNSIGNED NOT NULL,  -- ActivityEfforts::VERSION of the job
    next_file_id BIGINT(20) UNSIGNED,            -- files below this one are left. NULL: all
    files_done, files_total, attempts, unread INT UNSIGNED NOT NULL DEFAULT 0,
    retry_at BIGINT(20) UNSIGNED,                -- after a failed write
    created_at, requested_at, updated_at, used_at BIGINT(20) UNSIGNED NOT NULL,  -- used_at: to the day
    finished_at BIGINT(20) UNSIGNED,
    by_hand TINYINT UNSIGNED NOT NULL DEFAULT 0, -- v22. Started on the server: the job ignores efforts_history_allowed_users
    INDEX state_requested (history_state, requested_at)
);
```

### user_deletions

Schema v23. One row per user who deleted their account in the app, until it's done; then the row goes too. Usually empty. Rules in [user-deletion](user-deletion.md), "From the app", columns in `api/lib/AccountDeletion.php`.

```sql
CREATE TABLE user_deletions (
    cs_user_id BIGINT(20) UNSIGNED NOT NULL PRIMARY KEY,
    userId VARCHAR(128),                  -- Garmin's: what they still send about this user is dropped
    deletion_state VARCHAR(16) NOT NULL DEFAULT 'deleting',  -- deleting | garmin
    oauth1_logins TEXT,                   -- secret: [[token, secret], ...], until Garmin has confirmed
    requested_at, next_try_at BIGINT(20) UNSIGNED NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,  -- in this state
    last_error VARCHAR(255),
    UNIQUE KEY userId (userId)
);
```

### activity_tracks

A light track, one row per session of a FIT file (schema v20), only for users with a row in `mcp_history`. Columns, keys and the format of `points`
are in `api/lib/ActivityTracks.php`; the rules in designs/best-efforts.md, "Sections".

```sql
CREATE TABLE activity_tracks (
    file_id BIGINT(20) UNSIGNED NOT NULL,
    session_index SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    cs_user_id BIGINT(20) UNSIGNED NOT NULL,
    start_time BIGINT(20) UNSIGNED,     -- session start, UTC epoch seconds
    tracks_version SMALLINT UNSIGNED NOT NULL,   -- ActivityTracks::VERSION that wrote the row
    min_lat, max_lat, min_lon, max_lon DECIMAL(8,5),  -- the box around it. max_lon goes past 180 over that meridian
    points MEDIUMBLOB,                  -- zlib. '': no position recorded. NULL: records not readable
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (file_id, session_index),
    INDEX user_start (cs_user_id, start_time)
);
```

### weather

Stores weather data for activities.

```sql
CREATE TABLE weather (
    file_id BIGINT(20) UNSIGNED PRIMARY KEY,
    cs_user_id BIGINT(20) UNSIGNED,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    json TEXT                      -- {"visualCrossing": {...}} whatever the source, see weather-integration.md
);
```

## Cache Tables

Temporary storage for incoming webhooks before processing.

### cache_activities

```sql
CREATE TABLE cache_activities (
    cache_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    started_ts DATETIME,
    processed_ts DATETIME,
    json MEDIUMTEXT                -- Raw Garmin webhook JSON
);
```

### cache_activities_map

Links cache entries to processed activities.

```sql
CREATE TABLE cache_activities_map (
    activity_id BIGINT(20) UNSIGNED PRIMARY KEY,
    cache_id BIGINT(20) UNSIGNED,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
```

### cache_fitfiles

Same structure as cache_activities for FIT file webhooks.

```sql
CREATE TABLE cache_fitfiles (
    cache_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    started_ts DATETIME,
    processed_ts DATETIME,
    json MEDIUMTEXT
);
```

### cache_fitfiles_map

Links cache entries to processed FIT files.

```sql
CREATE TABLE cache_fitfiles_map (
    file_id BIGINT(20) UNSIGNED PRIMARY KEY,
    cache_id BIGINT(20) UNSIGNED,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
```

## Usage Tracking Tables

### usage

Logs all API calls.

```sql
CREATE TABLE `usage` (
    usage_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    cs_user_id BIGINT(20) UNSIGNED,
    status INT UNSIGNED,           -- HTTP status or internal status code
    REQUEST_URI VARCHAR(256),      -- Full request URI
    SCRIPT_NAME VARCHAR(256)       -- Script executed
);
```

### users_usage

Tracks user engagement metrics.

```sql
CREATE TABLE users_usage (
    cs_user_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    days BIGINT(20) UNSIGNED,      -- Number of active days
    last_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    first_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

## Notification Tables

### notifications_devices

Registered devices for push notifications (see [notifications](notifications.md)).
NOTE: This table uses `device_token` as primary key. Set `enabled = 0` when APNs answers that the token is dead.

```sql
CREATE TABLE notifications_devices (
    device_token VARCHAR(128) PRIMARY KEY,
    cs_user_id BIGINT(20) UNSIGNED,
    enabled INT,                   -- 1=active, 0=disabled
    push_type INT,                 -- 0 none, 1 alert + background fetch, 2 alert only
    environment VARCHAR(16),       -- v11: 'sandbox' (debug builds) or 'production'; NULL = production
    units VARCHAR(16),             -- v11: 'metric' or 'imperial' for the push text; NULL = metric
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    create_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (cs_user_id)
);
```

### notifications

Tracks sent notifications.

```sql
CREATE TABLE notifications (
    notification_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    device_token VARCHAR(128),
    cs_user_id BIGINT(20) UNSIGNED,
    status INT,                    -- HTTP status from APNs, 0 when the request failed
    apnid VARCHAR(128),            -- apns-id response header
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    create_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    received_ts TIMESTAMP NULL     -- never set (APNs gives no delivery receipt)
);
```

### notifications_activities

One row per pushed activity, so an activity is pushed at most once. `notification_id = 0` is a claim taken just before pushing, deleted if no device accepted the push.

```sql
CREATE TABLE notifications_activities (
    activity_id BIGINT(20) UNSIGNED PRIMARY KEY,
    notification_id BIGINT(20) UNSIGNED,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    create_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

## Backfill Tables

### backfills

One row per Garmin backfill window of a user (schema v12, created with its unique key by `Backfill::create_table`). See backfill.md for the statuses.

```sql
CREATE TABLE backfills (
    backfill_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cs_user_id BIGINT(20) UNSIGNED NOT NULL,
    userId VARCHAR(128),
    kind VARCHAR(16) NOT NULL,       -- 'initial', or a health type: 'h_dailies', 'h_sleeps'... (Backfill::HEALTH_KINDS)
    seq INT UNSIGNED NOT NULL,       -- 0 = newest window
    start_ts BIGINT(20) UNSIGNED NOT NULL,
    end_ts BIGINT(20) UNSIGNED NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'queued',
    http_status INT,
    attempts INT UNSIGNED DEFAULT 0,
    message VARCHAR(256),
    requested_ts DATETIME,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY user_kind_seq (cs_user_id, kind, seq)
);
```

## Health Tables

Garmin health data (schema v14, `lib/Health.php`, `lib/HealthSummary.php`; design in health-mcp.md, "Health ingestion"). Created with their keys by `ensure_schema()` (`$keys`), like `activity_metrics`: indexes added later must be created by hand. Small: about 365 daily rows and a few MB of compressed summaries per user and year.

### health_settings

The per-user flag. Pushes of users without `enabled = 1` are dropped before anything is stored. `enabled_ts` and `source` are the record of consent. Storing takes the row's lock in share mode, disabling for update.

```sql
CREATE TABLE health_settings (
    cs_user_id BIGINT(20) UNSIGNED NOT NULL PRIMARY KEY,
    userId VARCHAR(128) NOT NULL,    -- Garmin userId: pushes find the user by it
    enabled TINYINT NOT NULL DEFAULT 0,
    source VARCHAR(16),              -- 'admin' (health.php) or 'app' (health_switch.php)
    enabled_ts DATETIME,
    disabled_ts DATETIME,
    disconnected_ts DATETIME,        -- set by the daily cleanup while no garmin_oauth2 row
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY userId (userId)
);
```

### health_summaries

Garmin's record, latest version only. Not keyed on `summaryId` (the spec doesn't say it's stable): a re-sent summary has the same type and start time.

```sql
CREATE TABLE health_summaries (
    cs_user_id BIGINT(20) UNSIGNED NOT NULL,
    type VARCHAR(24) NOT NULL,       -- push name: dailies, sleeps, hrv, stressDetails, ...
    start_ts BIGINT(20) NOT NULL,    -- start/measurement time, midnight UTC of the date for types without
    calendar_date DATE NOT NULL,     -- Garmin's, or the local date of the measurement
    duration_s INT,
    summary_id VARCHAR(128),
    data MEDIUMBLOB,                 -- gzip of the JSON record, objects kept, without userId/userAccessToken
    received_ts BIGINT(20) UNSIGNED, -- milliseconds
    PRIMARY KEY (cs_user_id, type, start_ts),
    INDEX user_date_type (cs_user_id, calendar_date, type)
);
```

### health_daily

One row per user and day, typed columns, NULL = not measured. Every column is recomputed from `health_summaries`, so `health.php --rebuild` refills it after a definition changes. `ts` changes only when a value does: "days changed since" for the app's sync (`HealthApp::days()`).

Columns by type (`HealthSummary::TYPE_COLUMNS`): `dailies` day_duration_s, steps, distance_m, active_kcal, bmr_kcal, floors, moderate_s, vigorous_s, min_hr, max_hr, resting_hr, avg_stress, max_stress, stress_qualifier, bb_charged, bb_drained; `sleeps` sleep_start_ts, sleep_end_ts, sleep_offset_s, sleep_s, deep_s, light_s, rem_s, awake_s, nap_s, sleep_score, sleep_qualifier, sleep_validation, sleep_respiration, sleep_spo2, sleep_spo2_min; `hrv` hrv_avg, hrv_5min_high; `stressDetails` bb_high, bb_low; `sleeps` and `stressDetails` together (`DERIVED_COLUMNS`, v17) bb_wake, Body Battery at the end of the sleep; `userMetrics` vo2max, vo2max_cycling, fitness_age; `skinTemp` skin_temp_dev_c; `breathingVariations` breathing_variation; `bodyComps` weight_g, body_fat_pct, muscle_mass_g; `bloodPressures` bp_systolic, bp_diastolic, bp_pulse.

Keys: `PRIMARY KEY (cs_user_id, calendar_date)`, `INDEX user_ts (cs_user_id, ts)`.

`error_health` holds records that couldn't be keyed: type, date and message only, never a value.

## MCP Sign-in Tables

Connections of AI clients to a user's data (schema v15; design in [mcp-auth](mcp-auth.md)). Defined in `api/lib/McpPairing.php` and created with their keys by `ensure_schema()`. Written by PHP (`McpPairing`) and by the MCP service, whose MySQL user may only change the columns it needs (`mcp_server/create_db_user.sh`). All times are epoch seconds from MySQL's `UNIX_TIMESTAMP()`. Codes, tokens and the browser's cookie are only stored as SHA-256 (`sql_helper::$secret_columns` keeps these columns out of the query log).

| Table | One row per | Columns |
|---|---|---|
| `mcp_pairings` | code | `pairing_id`, `cs_user_id`, `token_id` (app login that asked, NULL for the command line), `code_hash`, `scopes`, `pairing_state` (waiting, typed, allowed, used, refused), `login_id` (sign-in whose browser typed it), `created_at`, `typed_at`, `expires_at` |
| `mcp_logins` | sign-in in a browser | `login_id`, `browser_hash` (cookie), `step` (open, typed, done, failed), `client_id`, `client_name`, `browser`, `redirect_uri`, `oauth_state`, `code_challenge`, `scopes`, `wrong_codes`, `created_at`, `expires_at` |
| `mcp_connections` | user, client and approval | `connection_id`, `cs_user_id`, `pairing_id`, `client_id`, `client_name`, `browser`, `scopes`, `created_at`, `last_used_at`, `expires_at`, `revoked_at`, `revoked_why` (user, logout, deregistered, health_off, refresh_refused, dormant, inactive, admin, code_reused, refresh_reused) |
| `mcp_tokens` | authorization code, access or refresh token | `token_hash`, `kind`, `connection_id`, `login_id` (codes), `scopes`, `resource`, `created_at`, `expires_at`, `used_at` |
| `mcp_history` (v16) | user who connected, until 30 days after their last connection ended | `cs_user_id`, `history_state` (running, done, failed), `next_file_id` (files from this one up were tried), `attempts` (of the next file), `started_at`, `updated_at`, `finished_at`, `efforts_version` (v21: the best efforts' calculation it went through with, NULL: not known). Written by PHP only (`api/lib/McpHistory.php`) |

Keys: unique `code_hash`, `browser_hash`, `pairing_id` (one connection per pairing) and `token_hash`; indexes on `cs_user_id`, `login_id`, `connection_id`, `expires_at` and (`kind`, `expires_at`). `mcp_pair.php --cleanup` (daily) deletes codes, sign-ins and access tokens a day after they expire, and connections with all their tokens 90 days after they ended.

## Queue Tables (Separate Database)

Schema for tables managed by `api/queue.php`.

### tasks

Background job queue.

```sql
CREATE TABLE tasks (
    task_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    queue_id BIGINT(20) UNSIGNED DEFAULT NULL, -- Processor ID (for locking)
    task_command VARCHAR(512),     -- Command to execute (e.g., 'php runactivities.php 123')
    task_cwd VARCHAR(128),         -- Current working directory for task execution
    exec_status INT UNSIGNED,      -- Exit status of the executed command
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    started_ts DATETIME,
    finished_ts DATETIME,
    not_before_ts DATETIME         -- Delay execution until this timestamp
);
```

### queues

Tracks active queue processors (formerly `queue_processor`).

```sql
CREATE TABLE queues (
    queue_id BIGINT(20) AUTO_INCREMENT PRIMARY KEY,
    queue_index BIGINT(20) UNSIGNED DEFAULT NULL, -- Index of the queue process (0 to N-1)
    queue_pid BIGINT(20) UNSIGNED DEFAULT NULL,   -- OS Process ID
    created_ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    heartbeat_ts DATETIME,         -- Last time processor checked in
    status VARCHAR(16),            -- 'running', 'stop' or 'dead:*' (queue-system.md)
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
```

## Error Tables

Dynamic error tables created per feature:

```sql
-- Created automatically: error_activities, error_fitfiles, etc.
CREATE TABLE error_{table} (
    error_id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cache_id BIGINT(20) UNSIGNED,
    json MEDIUMTEXT,               -- Original payload that caused error
    message TEXT,                  -- Human-readable error message
    user_agent TEXT,               -- User agent of the request (if applicable)
    remote_addr TEXT,              -- IP address of the client (if applicable)
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

## Schema Management

Schema is managed by `GarminProcess::ensure_schema()` and `Queue::ensure_schema()`:

```php
// Checks schema version and applies migrations
$this->ensure_schema();

// Creates or alters tables as needed
$this->sql->create_or_alter('table_name', array(
    'field_name' => 'FIELD_TYPE',
    // ...
));
```

## Entity Relationships

```
users (1) ─────────────── (N) tokens
  │
  └──────────────────────── (N) activities ─── (1) fitfiles
                                    │              │
                                    │              ├── (1) assets / assets_s3 (NOTE: assets_s3 schema identical to assets in code)
                                    │              ├── (1) fitsession
                                    │              ├── (N) activity_metrics (one per session)
                                    │              ├── (N) activity_efforts (one per session and metric)
                                    │              ├── (N) activity_tracks (one per session)
                                    │              └── (1) weather
                                    │
                                    └────────────── (N) cache_activities_map
```

## Useful Queries

See `setup/README.md` for administrative queries:

- User activity counts
- Daily usage statistics
- Task execution times
- Activity/weather joins
