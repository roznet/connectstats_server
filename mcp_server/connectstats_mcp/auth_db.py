"""The sign-in tables, `mcp_*`, through their own MySQL user (`create_db_user.sh`).

Never given to the tools: they get the read-only `Database` of `db.py`, and this one can't read
an activity. `transaction()` commits when its block ends, and rolls back on an exception. Any
database failure is an `AuthUnavailable`: the request ends with an error, never with "no".
"""

from __future__ import annotations

import logging
import re
import sqlite3
import threading
import time
from contextlib import contextmanager
from typing import Any, Iterator, Protocol, Sequence

from .audit import FAILURE
from .db import ConnectionSlots

log = logging.getLogger("connectstats_mcp.audit")


class AuthUnavailable(Exception):
    """The sign-in database failed, so nothing is known about who is asking."""


class Transaction(Protocol):
    def query(self, sql: str, params: Sequence[Any] = ()) -> list[dict[str, Any]]: ...
    def change(self, sql: str, params: Sequence[Any] = ()) -> int: ...  # affected rows
    def insert(self, sql: str, params: Sequence[Any] = ()) -> int: ...  # the new id


class AuthDatabase(Protocol):
    def transaction(self) -> Any: ...


class _Cursor:
    def __init__(self, cursor: Any, rewrite=lambda sql: sql):
        self._cur, self._rewrite = cursor, rewrite

    def query(self, sql: str, params: Sequence[Any] = ()) -> list[dict[str, Any]]:
        self._cur.execute(self._rewrite(sql), tuple(params))
        return [dict(r) for r in self._cur.fetchall()]

    def change(self, sql: str, params: Sequence[Any] = ()) -> int:
        self._cur.execute(self._rewrite(sql), tuple(params))
        return self._cur.rowcount

    def insert(self, sql: str, params: Sequence[Any] = ()) -> int:
        self._cur.execute(self._rewrite(sql), tuple(params))
        return self._cur.lastrowid


class MySQLAuthDatabase:
    # READ COMMITTED: after waiting for a row's lock, see what the other request did.
    # Short waits: a sign-in that can't get its lock fails, and is tried again.
    SESSION = ("SET SESSION transaction_isolation = 'READ-COMMITTED', SESSION innodb_lock_wait_timeout = 10, "
               "SESSION max_execution_time = 10000")

    def __init__(self, host: str, port: int, user: str, password: str, database: str):
        self._args = dict(host=host, port=port, user=user, password=password, database=database)
        self._slots = ConnectionSlots()

    @contextmanager
    def transaction(self) -> Iterator[Transaction]:
        try:
            with self._slots.one(), self._transaction() as tx:
                yield tx
        except TimeoutError:
            log.error("auth database: no connection free", extra=FAILURE)
            raise AuthUnavailable from None

    @contextmanager
    def _transaction(self) -> Iterator[Transaction]:
        import pymysql
        import pymysql.cursors

        conn = None
        try:
            conn = pymysql.connect(**self._args, cursorclass=pymysql.cursors.DictCursor, charset="utf8mb4",
                                   connect_timeout=5, read_timeout=15, write_timeout=15,
                                   init_command=self.SESSION, autocommit=False)
            with conn.cursor() as cur:
                yield _Cursor(cur)
            conn.commit()
        except pymysql.MySQLError as e:
            # The number only: the text can hold a value (duplicate key) or the account's name
            log.error("auth database error %s %s", type(e).__name__, e.args[0] if e.args else "", extra=FAILURE)
            raise AuthUnavailable from None
        finally:
            if conn is not None:
                try:
                    conn.close()  # rolls back what wasn't committed
                except pymysql.MySQLError:
                    pass


class SQLiteAuthDatabase:
    """For the unit tests: same SQL, one transaction at a time. Races are tested on MySQL
    (setup/connectstats_test/test_mcp.py), SQLite can't show them."""

    def __init__(self) -> None:
        self.conn = sqlite3.connect(":memory:", check_same_thread=False, isolation_level=None)
        self.conn.row_factory = sqlite3.Row
        self.offset = 0  # seconds added to the clock
        self.broken = False
        self._lock = threading.RLock()
        self.conn.create_function("UNIX_TIMESTAMP", 0, lambda: int(time.time()) + self.offset)
        self.conn.create_function("UNIX_TIMESTAMP", 1, lambda ts: ts)
        self.conn.executescript(
            """
            CREATE TABLE mcp_pairings (pairing_id INTEGER PRIMARY KEY, cs_user_id INTEGER, token_id INTEGER,
                code_hash TEXT UNIQUE, scopes TEXT, pairing_state TEXT DEFAULT 'waiting', login_id INTEGER,
                created_at INTEGER, typed_at INTEGER, expires_at INTEGER);
            CREATE TABLE mcp_logins (login_id INTEGER PRIMARY KEY, browser_hash TEXT UNIQUE, step TEXT DEFAULT 'open',
                client_id TEXT, client_name TEXT, browser TEXT, redirect_uri TEXT, oauth_state TEXT, code_challenge TEXT,
                scopes TEXT, wrong_codes INTEGER DEFAULT 0, created_at INTEGER, expires_at INTEGER);
            CREATE TABLE mcp_connections (connection_id INTEGER PRIMARY KEY, cs_user_id INTEGER, pairing_id INTEGER UNIQUE,
                client_id TEXT, client_name TEXT, browser TEXT, scopes TEXT, created_at INTEGER, last_used_at INTEGER,
                expires_at INTEGER, revoked_at INTEGER, revoked_why TEXT);
            CREATE TABLE mcp_tokens (token_hash TEXT PRIMARY KEY, kind TEXT, connection_id INTEGER, login_id INTEGER,
                scopes TEXT, resource TEXT, created_at INTEGER, expires_at INTEGER, used_at INTEGER);
            CREATE TABLE mcp_history (cs_user_id INTEGER PRIMARY KEY, history_state TEXT);
            CREATE TABLE users_usage (cs_user_id INTEGER PRIMARY KEY, last_ts INTEGER);
            """)

    @contextmanager
    def transaction(self) -> Iterator[Transaction]:
        with self._lock:
            if self.broken:
                raise AuthUnavailable
            self.conn.execute("BEGIN IMMEDIATE")
            try:
                yield _Cursor(self.conn.cursor(), lambda sql: re.sub(r" FOR UPDATE$", "", sql).replace("%s", "?"))
            except BaseException:
                self.conn.execute("ROLLBACK")
                raise
            self.conn.execute("COMMIT")
