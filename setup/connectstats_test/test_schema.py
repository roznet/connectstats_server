"""Non-destructive schema validation tests."""

from .config import Config
from .runner import TestSuite


# Tables created by ensure_schema() in shared.php
MAIN_TABLES = [
    "usage", "users", "users_usage", "tokens",
    "cache_activities", "cache_activities_map",
    "cache_fitfiles", "cache_fitfiles_map",
    "activities", "weather", "fitsession", "fitfiles",
    "assets", "assets_s3", "garmin_oauth2", "schema", "backfills",
    "activity_metrics", "activity_efforts", "activity_tracks", "health_settings", "health_summaries", "health_daily",
    "mcp_pairings", "mcp_logins", "mcp_connections", "mcp_tokens", "mcp_history", "efforts_history", "user_deletions",
]

# Tables in the queue database
QUEUE_TABLES = ["tasks", "queues", "schema"]

# Key columns that must exist on critical tables
KEY_COLUMNS = {
    "activities": ["activity_id", "parent_activity_id", "summaryId", "cs_user_id"],
    "tokens": ["token_id", "userAccessToken", "userAccessTokenSecret", "cs_user_id", "server_token_hash", "oauth2_exchanged_ts"],
    "garmin_oauth2": ["userId", "access_token", "refresh_token", "access_expires_ts", "refresh_expires_ts"],
    "fitfiles": ["file_id", "callbackURL", "summaryId", "activity_id"],
    "users": ["cs_user_id", "userId"],
    "backfills": ["backfill_id", "cs_user_id", "kind", "seq", "start_ts", "end_ts", "status"],
    "activity_metrics": ["file_id", "session_index", "cs_user_id", "metrics_version", "start_time", "sport",
                         "hr_source", "training_load", "hr_zones", "moving_s"],
    "activity_efforts": ["file_id", "session_index", "metric", "cs_user_id", "start_time", "efforts_version", "points", "joined"],
    "activity_tracks": ["file_id", "session_index", "cs_user_id", "start_time", "tracks_version", "min_lat", "max_lat", "min_lon", "max_lon", "points"],
    "health_settings": ["cs_user_id", "userId", "enabled", "source", "enabled_ts", "disabled_ts", "disconnected_ts"],
    "health_summaries": ["cs_user_id", "type", "start_ts", "calendar_date", "duration_s", "summary_id", "data", "received_ts"],
    "health_daily": ["cs_user_id", "calendar_date", "ts", "steps", "resting_hr", "sleep_score", "hrv_avg", "bb_high", "bb_wake", "vo2max",
                     "skin_temp_dev_c", "breathing_variation", "weight_g", "bp_systolic"],
    "mcp_pairings": ["pairing_id", "cs_user_id", "token_id", "code_hash", "pairing_state", "login_id", "expires_at"],
    "mcp_connections": ["connection_id", "cs_user_id", "client_id", "scopes", "expires_at", "revoked_at", "revoked_why"],
    "mcp_tokens": ["token_hash", "kind", "connection_id", "resource", "expires_at", "used_at"],
    "mcp_history": ["cs_user_id", "history_state", "next_file_id", "attempts", "updated_at", "efforts_version"],
    "efforts_history": ["cs_user_id", "history_state", "since_ts", "efforts_version", "next_file_id", "files_done", "files_total", "requested_at", "finished_at", "used_at", "by_hand"],
    "user_deletions": ["cs_user_id", "userId", "deletion_state", "oauth1_logins", "requested_at", "next_try_at", "attempts", "last_error"],
}

# Composite keys, created with the table: table -> {index name: columns}
INDEXES = {
    "activity_metrics": {"PRIMARY": ["file_id", "session_index"], "user_start": ["cs_user_id", "start_time"]},
    "activity_efforts": {"PRIMARY": ["file_id", "session_index", "metric"], "user_metric_start": ["cs_user_id", "metric", "start_time"],
                         "user_ts": ["cs_user_id", "ts", "file_id"]},
    "user_deletions": {"PRIMARY": ["cs_user_id"], "userId": ["userId"]},
    "efforts_history": {"PRIMARY": ["cs_user_id"], "state_requested": ["history_state", "requested_at"]},
    "activity_tracks": {"PRIMARY": ["file_id", "session_index"], "user_start": ["cs_user_id", "start_time"]},
    "health_settings": {"PRIMARY": ["cs_user_id"], "userId": ["userId"]},
    "health_summaries": {"PRIMARY": ["cs_user_id", "type", "start_ts"], "user_date_type": ["cs_user_id", "calendar_date", "type"]},
    "health_daily": {"PRIMARY": ["cs_user_id", "calendar_date"], "user_ts": ["cs_user_id", "ts"]},
    "mcp_pairings": {"PRIMARY": ["pairing_id"], "code_hash": ["code_hash"], "cs_user_id": ["cs_user_id"], "login_id": ["login_id"]},
    "mcp_logins": {"PRIMARY": ["login_id"], "browser_hash": ["browser_hash"]},
    "mcp_connections": {"PRIMARY": ["connection_id"], "pairing_id": ["pairing_id"], "cs_user_id": ["cs_user_id"]},
    "mcp_tokens": {"PRIMARY": ["token_hash"], "connection_id": ["connection_id"], "kind_expires": ["kind", "expires_at"]},
}

# Tables that need AUTO_INCREMENT on their primary key
AUTO_INCREMENT_TABLES = {
    "users": "cs_user_id",
    "tokens": "token_id",
    "activities": "activity_id",
    "fitfiles": "file_id",
    "cache_activities": "cache_id",
    "cache_fitfiles": "cache_id",
    "assets": "asset_id",
    "assets_s3": "asset_id",
    "usage": "usage_id",
    "backfills": "backfill_id",
    "mcp_pairings": "pairing_id",
    "mcp_logins": "login_id",
    "mcp_connections": "connection_id",
}


def _table_exists(cursor, table: str) -> bool:
    cursor.execute("SHOW TABLES LIKE %s", (table,))
    return cursor.fetchone() is not None


def _column_exists(cursor, table: str, column: str) -> bool:
    cursor.execute("SHOW COLUMNS FROM `%s` LIKE %%s" % table, (column,))
    return cursor.fetchone() is not None


def _has_auto_increment(cursor, table: str, column: str) -> bool:
    cursor.execute("SHOW COLUMNS FROM `%s` WHERE Field = %%s" % table, (column,))
    row = cursor.fetchone()
    if row is None:
        return False
    # Extra field (index 5) contains 'auto_increment'
    return "auto_increment" in (row[5] if len(row) > 5 else "").lower()


def run(config: Config, suite: TestSuite) -> None:
    """Run schema validation tests."""

    # --- Main database ---
    with config.db_connection() as conn:
        cursor = conn.cursor()

        # Check dev marker
        suite.start_test("dev marker table exists")
        suite.check(_table_exists(cursor, "dev"), "dev marker table exists",
                     "Required for reset_schema safety check")

        # Check all main tables
        for table in MAIN_TABLES:
            suite.start_test(f"table {table} exists")
            suite.check(_table_exists(cursor, table), f"table '{table}' exists")

        # Schema version
        suite.start_test("schema version >= 15")
        cursor.execute("SELECT MAX(version) AS v FROM `schema`")
        row = cursor.fetchone()
        version = int(row[0]) if row and row[0] else 0
        suite.check(version >= 15, "schema version >= 15", f"got {version}")

        # Key columns
        for table, columns in KEY_COLUMNS.items():
            if not _table_exists(cursor, table):
                continue
            for col in columns:
                suite.start_test(f"{table}.{col} exists")
                suite.check(
                    _column_exists(cursor, table, col),
                    f"{table}.{col} exists",
                )

        # Composite keys
        for table, indexes in INDEXES.items():
            if not _table_exists(cursor, table):
                continue
            for name, columns in indexes.items():
                suite.start_test(f"{table} index {name}")
                cursor.execute(
                    "SELECT column_name FROM information_schema.statistics "
                    "WHERE table_schema = DATABASE() AND table_name = %s AND index_name = %s ORDER BY seq_in_index",
                    (table, name))
                got = [r[0] for r in cursor.fetchall()]
                suite.check(got == columns, f"{table} index {name} on {columns}", f"got {got}")

        # AUTO_INCREMENT
        for table, col in AUTO_INCREMENT_TABLES.items():
            if not _table_exists(cursor, table):
                continue
            suite.start_test(f"{table}.{col} AUTO_INCREMENT")
            suite.check(
                _has_auto_increment(cursor, table, col),
                f"{table}.{col} has AUTO_INCREMENT",
            )

    # --- Queue database ---
    if not config.db_queue:
        suite.start_test("queue database configured")
        suite.check(False, "queue database configured", "db_queue not set in config")
        return

    with config.queue_connection() as conn:
        cursor = conn.cursor()

        for table in QUEUE_TABLES:
            suite.start_test(f"queue table {table} exists")
            suite.check(_table_exists(cursor, table), f"queue table '{table}' exists")

        # Queue schema version
        if _table_exists(cursor, "schema"):
            suite.start_test("queue schema version >= 2")
            cursor.execute("SELECT MAX(version) AS v FROM `schema`")
            row = cursor.fetchone()
            version = int(row[0]) if row and row[0] else 0
            suite.check(version >= 2, "queue schema version >= 2", f"got {version}")
