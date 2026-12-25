"""Database access for the MCP service.

The service only reads. Queries use the `%s` placeholder style of PyMySQL; the SQLite
adapter (tests) rewrites them to `?`. Keep the SQL portable between the two: plain
SELECTs with WHERE and ORDER BY, no MySQL-only functions.
"""

from __future__ import annotations

import sqlite3
import threading
from contextlib import contextmanager
from typing import Any, Iterator, Protocol, Sequence


class ConnectionSlots:
    """At most 8 connections at once, under the 10 MySQL gives each user: the next ones wait their
    turn instead of failing, up to 10 seconds."""

    def __init__(self, slots: int = 8, wait: float = 10):
        self._free, self._wait = threading.BoundedSemaphore(slots), wait

    @contextmanager
    def one(self) -> Iterator[None]:
        if not self._free.acquire(timeout=self._wait):
            raise TimeoutError("no database connection free")
        try:
            yield
        finally:
            self._free.release()


class Database(Protocol):
    def query(self, sql: str, params: Sequence[Any] = ()) -> list[dict[str, Any]]: ...


class MySQLDatabase:
    """A new connection per query: simple, and immune to MySQL's idle timeouts.

    Fine for one or a few users; pool it when the service opens to more.
    """

    # The user can only SELECT anyway. The time limit is the server's: read_timeout alone would
    # leave a slow query running in MySQL after we gave up on it.
    SESSION = "SET SESSION transaction_read_only = 1, SESSION max_execution_time = 20000"

    def __init__(self, host: str, port: int, user: str, password: str, database: str):
        self._args = dict(host=host, port=port, user=user, password=password, database=database)
        self._slots = ConnectionSlots()

    def query(self, sql: str, params: Sequence[Any] = ()) -> list[dict[str, Any]]:
        with self._slots.one():
            return self._query(sql, params)

    def _query(self, sql: str, params: Sequence[Any]) -> list[dict[str, Any]]:
        import pymysql
        import pymysql.cursors

        conn = pymysql.connect(**self._args, cursorclass=pymysql.cursors.DictCursor, charset="utf8mb4",
                               connect_timeout=10, read_timeout=30, init_command=self.SESSION)
        try:
            with conn.cursor() as cur:
                cur.execute(sql, tuple(params))
                return list(cur.fetchall())
        finally:
            conn.close()


class SQLiteDatabase:
    """For tests: the same tables as MySQL, created by `create_schema`."""

    def __init__(self, path: str = ":memory:"):
        self.conn = sqlite3.connect(path, check_same_thread=False)
        self.conn.row_factory = sqlite3.Row

    def query(self, sql: str, params: Sequence[Any] = ()) -> list[dict[str, Any]]:
        cur = self.conn.execute(sql.replace("%s", "?"), tuple(params))
        return [dict(r) for r in cur.fetchall()]

    def execute(self, sql: str, params: Sequence[Any] = ()) -> int:
        cur = self.conn.execute(sql.replace("%s", "?"), tuple(params))
        self.conn.commit()
        return cur.lastrowid

    def create_schema(self) -> None:
        # The columns the MCP service reads, as in api/shared.php ensure_schema()
        self.conn.executescript(
            """
            CREATE TABLE activities (
                activity_id INTEGER PRIMARY KEY AUTOINCREMENT,
                cs_user_id INTEGER, file_id INTEGER, json TEXT,
                startTimeInSeconds INTEGER, userId TEXT, userAccessToken TEXT,
                summaryId TEXT, parent_activity_id INTEGER
            );
            CREATE TABLE fitsession (file_id INTEGER PRIMARY KEY, cs_user_id INTEGER, json TEXT);
            CREATE TABLE activity_metrics (
                file_id INTEGER, session_index INTEGER, cs_user_id INTEGER, start_time INTEGER, device TEXT,
                hr_source TEXT, sensors TEXT, aerobic_te REAL, anaerobic_te REAL, training_load REAL, hr_zones TEXT, moving_s REAL,
                PRIMARY KEY (file_id, session_index)
            );
            CREATE TABLE activity_efforts (
                file_id INTEGER, session_index INTEGER, metric TEXT, cs_user_id INTEGER, start_time INTEGER, points TEXT, joined TEXT,
                PRIMARY KEY (file_id, session_index, metric)
            );
            CREATE TABLE activity_tracks (
                file_id INTEGER, session_index INTEGER, cs_user_id INTEGER, start_time INTEGER, track_version INTEGER, point_count INTEGER,
                min_lat REAL, max_lat REAL, min_lon REAL, max_lon REAL, points BLOB,
                PRIMARY KEY (file_id, session_index)
            );
            CREATE TABLE health_settings (cs_user_id INTEGER PRIMARY KEY, enabled INTEGER);
            CREATE TABLE health_summaries (
                cs_user_id INTEGER, type TEXT, start_ts INTEGER, calendar_date TEXT, duration_s INTEGER, received_ts INTEGER,
                PRIMARY KEY (cs_user_id, type, start_ts)
            );
            CREATE TABLE health_daily (
                cs_user_id INTEGER, calendar_date TEXT, sleep_start_ts INTEGER, sleep_end_ts INTEGER, sleep_offset_s INTEGER,
                sleep_s INTEGER, deep_s INTEGER, light_s INTEGER, rem_s INTEGER, awake_s INTEGER, nap_s INTEGER,
                sleep_score INTEGER, sleep_qualifier TEXT, hrv_avg INTEGER, sleep_respiration REAL, skin_temp_dev_c REAL,
                sleep_spo2 REAL, sleep_spo2_min INTEGER, resting_hr INTEGER, steps INTEGER, avg_stress INTEGER,
                bb_high INTEGER, bb_low INTEGER, bb_wake INTEGER, PRIMARY KEY (cs_user_id, calendar_date)
            );
            """
        )
