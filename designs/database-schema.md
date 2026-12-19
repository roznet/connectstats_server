# Database Schema

## Overview

The server uses MySQL with automatic schema management. Tables are created/altered automatically when the API is first accessed. Schema version is tracked in the `schema` table.

**Current Schema Version:** 13 (for main database tables) / 2 (for queue database tables)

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
    best_efforts MEDIUMTEXT,            -- NULL in version 1
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (file_id, session_index),
    INDEX user_start (cs_user_id, start_time)
);
```

The keys (`ActivityMetrics::KEYS`) are part of the `CREATE TABLE`, through the `$keys` argument of
`create_or_alter()`; it ignores them when the table exists. Rows are written with one prepared `INSERT ... ON DUPLICATE KEY UPDATE`
(`GarminProcess::save_activity_metrics()`), because `insert_or_update()` writes NULL as `''`,
which strict mode rejects for DECIMAL columns.

### weather

Stores weather data for activities.

```sql
CREATE TABLE weather (
    file_id BIGINT(20) UNSIGNED PRIMARY KEY,
    cs_user_id BIGINT(20) UNSIGNED,
    ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    json TEXT                      -- Weather API response (JSON string)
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
    kind VARCHAR(16) NOT NULL,       -- 'initial'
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
    status VARCHAR(16),            -- e.g., 'running', 'stop', 'dead:timeout'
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
