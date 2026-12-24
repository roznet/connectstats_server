"""Sign-ins, connections and tokens (designs/mcp-auth.md). The rules, without HTTP.

The PHP side (api/lib/McpPairing.php) creates the pairing, allows or refuses it, and ends
connections. This side ties a typed code to a browser, turns an allowed pairing into a
connection, and issues, rotates and checks its tokens.

- Whatever works once is one conditional UPDATE whose affected rows decide, after locking the
  row: of two parallel requests, one wins and the other sees it was used.
- Locks: mcp_logins, then mcp_pairings, then mcp_tokens, then mcp_connections. PHP takes
  pairings before connections too, so a sign-out and a new connection can't miss each other.
- Times are MySQL's. Only SHA-256 hashes are stored. Nothing secret is logged.
"""

from __future__ import annotations

import base64
import hashlib
import hmac
import logging
import re
import secrets
from dataclasses import dataclass
from typing import Any, Collection, Iterable

from .audit import REFUSED, WRONG_CODE
from .auth import SCOPES, hash_token
from .auth_db import AuthDatabase, Transaction

log = logging.getLogger("connectstats_mcp.audit")

LOGIN_LIFETIME = 600
WRONG_CODES = 5
TYPED_LIFETIME = 120  # to press Allow once the code is typed
AUTH_CODE_LIFETIME = 60
BY_HAND_CODE_LIFETIME = 300  # when the user copies the code into the client
ACCESS_LIFETIME = 3600
REFRESH_LIFETIME = 30 * 86400  # unused
RETRY_WINDOW = 60  # a refresh token used again this soon after its replacement is taken for a retry
CONNECTION_LIFETIME = 180 * 86400
PAUSE_AFTER = 90 * 86400  # without a call from the app. Also McpPairing::PAUSE_AFTER, for the app's list
LAST_USED_EVERY = 60

PAIRING_CODE = re.compile(r"[A-HJ-NP-Z2-9]{8}")
TOKEN = re.compile(r"csmcp_[A-Za-z0-9_-]{43}")


@dataclass(frozen=True)
class Grant:
    access_token: str
    refresh_token: str
    expires_in: int
    scopes: tuple[str, ...]


@dataclass(frozen=True)
class Access:
    """Who an access token stands for, checked just now."""

    cs_user_id: int
    connection_id: int
    client_id: str
    scopes: tuple[str, ...]
    resource: str
    expires_at: int
    paused: bool
    history: str | None = None  # mcp_history: running, done or failed; None before it starts


def new_secret() -> str:
    return "csmcp_" + secrets.token_urlsafe(32)


def new_browser_secret() -> str:
    return secrets.token_urlsafe(32)


def common(first: str, second: str) -> tuple[str, ...]:
    """Scopes in both space-separated lists, among those we know."""
    a, b = first.split(), second.split()
    return tuple(s for s in SCOPES if s in a and s in b)


def pkce_matches(verifier: str, challenge: str) -> bool:
    digest = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
    return hmac.compare_digest(digest, challenge)


def one(rows: list[dict[str, Any]]) -> dict[str, Any] | None:
    return rows[0] if rows else None


class AuthStore:
    def __init__(self, db: AuthDatabase, allowed_users: Iterable[int], resource: str):
        self._db = db
        self._allowed = frozenset(allowed_users)
        self._resource = resource

    # --- the sign-in, in the browser

    def create_login(self, *, client_id: str, client_name: str, redirect_uri: str, state: str, challenge: str,
                     scopes: Iterable[str], browser: str) -> str:
        """@return the secret that ties the sign-in to this browser (its cookie)."""
        secret = new_browser_secret()
        with self._db.transaction() as tx:
            login_id = tx.insert(
                "INSERT INTO mcp_logins (browser_hash, client_id, client_name, browser, redirect_uri, oauth_state, "
                "code_challenge, scopes, created_at, expires_at) "
                "VALUES (%s, %s, %s, %s, %s, %s, %s, %s, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + %s)",
                [hash_token(secret), client_id, client_name, browser, redirect_uri, state, challenge,
                 " ".join(scopes), LOGIN_LIFETIME])
        log.info("sign-in %s started: %s, %s", login_id, client_name, browser)
        return secret

    @staticmethod
    def _login(tx: Transaction, secret: str, lock: bool) -> dict[str, Any] | None:
        """The browser's sign-in, None when there is none or its time is over."""
        return one(tx.query("SELECT * FROM mcp_logins WHERE browser_hash = %s AND expires_at > UNIX_TIMESTAMP()"
                            + (" FOR UPDATE" if lock else ""), [hash_token(secret)]))

    def login(self, secret: str) -> dict[str, Any] | None:
        with self._db.transaction() as tx:
            return self._login(tx, secret, lock=False)

    def type_code(self, secret: str, typed: str) -> str:
        """The user typed a pairing code in this browser. @return typed, wrong or ended.

        Wrong, expired and used codes are the same answer."""
        code = re.sub(r"[\s-]", "", typed).upper()
        with self._db.transaction() as tx:
            login = self._login(tx, secret, lock=True)
            if login is None or login["step"] != "open":
                return "ended"
            taken = 0
            if PAIRING_CODE.fullmatch(code):
                taken = tx.change(
                    "UPDATE mcp_pairings SET pairing_state = 'typed', login_id = %s, typed_at = UNIX_TIMESTAMP(), "
                    "expires_at = UNIX_TIMESTAMP() + %s "
                    "WHERE code_hash = %s AND pairing_state = 'waiting' AND expires_at > UNIX_TIMESTAMP()",
                    [login["login_id"], TYPED_LIFETIME, hash_token(code)])
            if taken != 1:
                wrong = int(login["wrong_codes"]) + 1
                ended = wrong >= WRONG_CODES
                tx.change("UPDATE mcp_logins SET wrong_codes = %s, step = %s WHERE login_id = %s",
                          [wrong, "failed" if ended else "open", login["login_id"]])
                log.warning("sign-in %s: wrong pairing code, %s of %s", login["login_id"], wrong, WRONG_CODES, extra=WRONG_CODE)
                return "ended" if ended else "wrong"
            pairing = tx.query("SELECT pairing_id, cs_user_id, scopes FROM mcp_pairings WHERE login_id = %s "
                               "AND pairing_state = 'typed'", [login["login_id"]])[0]
            # Time for Allow and for the page to come back, whenever the code was typed
            tx.change("UPDATE mcp_logins SET step = 'typed', expires_at = UNIX_TIMESTAMP() + %s WHERE login_id = %s",
                      [LOGIN_LIFETIME, login["login_id"]])
            if int(pairing["cs_user_id"]) not in self._allowed or not common(pairing["scopes"], login["scopes"]):
                # Don't ask the user about something that can't work; the browser gets a plain refusal
                tx.change("UPDATE mcp_pairings SET pairing_state = 'refused' WHERE pairing_id = %s", [pairing["pairing_id"]])
                log.warning("sign-in %s: pairing %s refused, user or permissions", login["login_id"], pairing["pairing_id"],
                            extra=REFUSED)
            else:
                log.info("sign-in %s: code of pairing %s typed", login["login_id"], pairing["pairing_id"])
            return "typed"

    def answer(self, secret: str, by_hand: Collection[str] = ()) -> tuple[str, dict[str, Any] | None, str | None]:
        """What the browser should do next: (step, sign-in, authorization code).

        step: open (ask for the code), wait, code (go back to the client with it), denied (go back
        without), or ended (nothing to go back to). `by_hand`: the clients whose code the user copies."""
        with self._db.transaction() as tx:
            login = self._login(tx, secret, lock=True)
            if login is None or login["step"] not in ("open", "typed"):
                return "ended", None, None
            if login["step"] == "open":
                return "open", login, None
            login_id = login["login_id"]
            won = tx.change("UPDATE mcp_pairings SET pairing_state = 'used' WHERE login_id = %s "
                            "AND pairing_state = 'allowed' AND expires_at > UNIX_TIMESTAMP()", [login_id])
            if won != 1:
                waiting = tx.query("SELECT pairing_id FROM mcp_pairings WHERE login_id = %s AND pairing_state = 'typed' "
                                   "AND expires_at > UNIX_TIMESTAMP()", [login_id])
                if waiting:
                    return "wait", login, None
                tx.change("UPDATE mcp_logins SET step = 'done' WHERE login_id = %s", [login_id])
                log.info("sign-in %s: refused, or not allowed in time", login_id)
                return "denied", login, None
            pairing = tx.query("SELECT pairing_id, cs_user_id, scopes FROM mcp_pairings WHERE login_id = %s "
                               "AND pairing_state = 'used'", [login_id])[0]
            tx.change("UPDATE mcp_logins SET step = 'done' WHERE login_id = %s", [login_id])
            scopes = common(pairing["scopes"], login["scopes"])
            if int(pairing["cs_user_id"]) not in self._allowed or not scopes:
                return "denied", login, None
            connection_id = tx.insert(
                "INSERT INTO mcp_connections (cs_user_id, pairing_id, client_id, client_name, browser, scopes, created_at, expires_at) "
                "VALUES (%s, %s, %s, %s, %s, %s, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + %s)",
                [pairing["cs_user_id"], pairing["pairing_id"], login["client_id"], login["client_name"], login["browser"],
                 " ".join(scopes), CONNECTION_LIFETIME])
            lifetime = BY_HAND_CODE_LIFETIME if login["client_id"] in by_hand else AUTH_CODE_LIFETIME
            code = self._new_token(tx, "code", connection_id, scopes, lifetime, login_id)
        log.info("sign-in %s: connection %s created for user %s, %s", login_id, connection_id, pairing["cs_user_id"],
                 login["client_name"])
        return "code", login, code

    # --- tokens, for the client

    def _new_token(self, tx: Transaction, kind: str, connection_id: int, scopes: Iterable[str], lifetime: int,
                   login_id: int | None = None) -> str:
        """No token outlives its connection."""
        token = new_secret()
        made = tx.change(
            "INSERT INTO mcp_tokens (token_hash, kind, connection_id, login_id, scopes, resource, created_at, expires_at) "
            "SELECT %s, %s, connection_id, %s, %s, %s, UNIX_TIMESTAMP(), "
            "CASE WHEN expires_at < UNIX_TIMESTAMP() + %s THEN expires_at ELSE UNIX_TIMESTAMP() + %s END "
            "FROM mcp_connections WHERE connection_id = %s",
            [hash_token(token), kind, login_id, " ".join(scopes), self._resource, lifetime, lifetime, connection_id])
        if made != 1:
            raise RuntimeError("no such connection")
        return token

    def _grant(self, tx: Transaction, connection_id: int, scopes: tuple[str, ...], refresh_scopes: tuple[str, ...]) -> Grant:
        return Grant(self._new_token(tx, "access", connection_id, scopes, ACCESS_LIFETIME),
                     self._new_token(tx, "refresh", connection_id, refresh_scopes, REFRESH_LIFETIME), ACCESS_LIFETIME, scopes)

    def _once(self, tx: Transaction, kind: str, token: str, client_id: str) -> tuple[dict[str, Any], dict[str, Any]] | None:
        """The row of a code or refresh token and its connection, when this client may use it now.

        Used before: someone else may have it, so the connection ends."""
        if not TOKEN.fullmatch(token):
            return None
        row = one(tx.query("SELECT token_hash, connection_id, login_id, scopes, resource, used_at, "
                           "UNIX_TIMESTAMP() AS now, expires_at > UNIX_TIMESTAMP() AS in_time "
                           "FROM mcp_tokens WHERE token_hash = %s AND kind = %s FOR UPDATE", [hash_token(token), kind]))
        if row is None:
            return None
        connection = one(tx.query("SELECT connection_id, cs_user_id, client_id, scopes, revoked_at, "
                                  "expires_at > UNIX_TIMESTAMP() AS in_time FROM mcp_connections WHERE connection_id = %s",
                                  [row["connection_id"]]))
        if connection is None or connection["client_id"] != client_id:
            log.warning("connection %s: %s presented by another client", row["connection_id"], kind, extra=REFUSED)
            return None
        if row["used_at"] is not None:
            if kind == "refresh" and int(row["now"]) - int(row["used_at"]) <= RETRY_WINDOW:
                log.warning("connection %s: refresh token used again within %s s, taken for a retry",
                            row["connection_id"], RETRY_WINDOW)
                return None
            ended = tx.change("UPDATE mcp_connections SET revoked_at = UNIX_TIMESTAMP(), revoked_why = %s "
                              "WHERE connection_id = %s AND revoked_at IS NULL", [f"{kind}_reused", row["connection_id"]])
            log.error("ALERT connection %s: %s used twice, %s", row["connection_id"], kind,
                      "connection ended" if ended else "connection already ended")
            return None
        if (not row["in_time"] or connection["revoked_at"] is not None or not connection["in_time"]
                or row["resource"] != self._resource or int(connection["cs_user_id"]) not in self._allowed):
            log.info("connection %s: %s refused, ended or expired", row["connection_id"], kind)
            return None
        return row, connection

    @staticmethod
    def _use(tx: Transaction, row: dict[str, Any]) -> bool:
        return tx.change("UPDATE mcp_tokens SET used_at = UNIX_TIMESTAMP() WHERE token_hash = %s AND used_at IS NULL "
                         "AND expires_at > UNIX_TIMESTAMP()", [row["token_hash"]]) == 1

    def exchange_code(self, *, client_id: str, code: str, redirect_uri: str, verifier: str) -> Grant | None:
        """None: `invalid_grant`, whatever the reason."""
        with self._db.transaction() as tx:
            found = self._once(tx, "code", code, client_id)
            if found is None:
                return None
            row, connection = found
            login = one(tx.query("SELECT redirect_uri, code_challenge FROM mcp_logins WHERE login_id = %s", [row["login_id"]]))
            if login is None or login["redirect_uri"] != redirect_uri or not pkce_matches(verifier, login["code_challenge"]):
                log.warning("connection %s: code with the wrong redirect or PKCE verifier", row["connection_id"])
                return None
            scopes = common(row["scopes"], connection["scopes"])
            if not scopes or not self._use(tx, row):
                return None
            grant = self._grant(tx, row["connection_id"], scopes, scopes)
        log.info("connection %s: tokens issued", row["connection_id"])
        return grant

    def refresh(self, *, client_id: str, token: str, scopes: list[str] | None) -> Grant | str:
        """The new tokens, or the OAuth error."""
        with self._db.transaction() as tx:
            found = self._once(tx, "refresh", token, client_id)
            if found is None:
                return "invalid_grant"
            row, connection = found
            held = common(row["scopes"], connection["scopes"])
            if scopes is not None and (not scopes or not set(scopes) <= set(held)):
                return "invalid_scope"
            if not held or not self._use(tx, row):
                return "invalid_grant"
            grant = self._grant(tx, row["connection_id"], tuple(s for s in held if scopes is None or s in scopes), held)
        log.info("connection %s: tokens refreshed", row["connection_id"])
        return grant

    def check(self, token: str) -> Access | None:
        """Who is behind an access token, looked up at every call, so ending access is immediate."""
        if not TOKEN.fullmatch(token):
            return None
        with self._db.transaction() as tx:
            row = one(tx.query(
                "SELECT t.scopes AS token_scopes, t.resource, t.expires_at, c.connection_id, c.cs_user_id, c.client_id, "
                "c.scopes, c.last_used_at, UNIX_TIMESTAMP(u.last_ts) AS app_used_at, h.history_state, UNIX_TIMESTAMP() AS now "
                "FROM mcp_tokens t JOIN mcp_connections c ON c.connection_id = t.connection_id "
                "LEFT JOIN users_usage u ON u.cs_user_id = c.cs_user_id "
                "LEFT JOIN mcp_history h ON h.cs_user_id = c.cs_user_id "
                "WHERE t.token_hash = %s AND t.kind = 'access' AND t.expires_at > UNIX_TIMESTAMP() "
                "AND c.revoked_at IS NULL AND c.expires_at > UNIX_TIMESTAMP()", [hash_token(token)]))
            if row is None or int(row["cs_user_id"]) not in self._allowed:
                return None
            now = int(row["now"])
            if row["last_used_at"] is None or now - int(row["last_used_at"]) >= LAST_USED_EVERY:
                tx.change("UPDATE mcp_connections SET last_used_at = UNIX_TIMESTAMP() WHERE connection_id = %s",
                          [row["connection_id"]])
        return Access(
            cs_user_id=int(row["cs_user_id"]), connection_id=int(row["connection_id"]), client_id=row["client_id"],
            scopes=common(row["token_scopes"], row["scopes"]), resource=row["resource"], expires_at=int(row["expires_at"]),
            # No use of the app on record is not a use
            paused=row["app_used_at"] is None or now - int(row["app_used_at"]) >= PAUSE_AFTER,
            history=row["history_state"])
