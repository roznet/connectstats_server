"""The app's MCP endpoints over HTTP (api/connectstats/mcp_*.php) and the `mcp` field of validateuser.

What the MCP service does (typing the code, collecting the answer) is written straight to the
tables; test_mcp.py does it with the real service. Part of `test.py full`. Users 990301, 990302
and 990305 are invented, deleted before and after.
"""

import hashlib
import json
import re

from .client import ConnectStatsClient, Response
from .config import Config
from .runner import TestSuite

MAIN, OTHER, OFF_LIST = 990301, 990302, 990305
IDS = f"{MAIN},{OTHER},{OFF_LIST}"
TABLES = ("mcp_connections", "mcp_pairings", "mcp_history", "health_settings", "users_usage", "activities", "tokens", "users")
HOUR = 3600


class App:
    """One login of a user, as the app talks to the server."""

    def __init__(self, http: ConnectStatsClient, config: Config, user: int, name: str):
        self.http, self.user, self.token = http, user, f"mcp-app-{name}"
        with config.db_connection() as conn:
            cursor = conn.cursor()
            cursor.execute("INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret, server_token_hash) VALUES (%s, %s, %s, 's', %s)",
                           (user, f"mcp-app-{user}", self.token, hashlib.sha256(self.token.encode()).hexdigest()))
            conn.commit()
            self.token_id = cursor.lastrowid

    def get(self, path: str, bearer: str | None = None, **query) -> Response:
        fields = {"token_id": self.token_id, **query}
        return self.http.get_bearer(f"api/connectstats/{path}?" + "&".join(f"{k}={v}" for k, v in fields.items()), bearer or self.token)

    def post(self, path: str, bearer: str | None = None, **form) -> Response:
        return self.http.request("POST", f"api/connectstats/{path}", {"Authorization": f"Bearer {bearer or self.token}"},
                                 {k: str(v) for k, v in {"token_id": self.token_id, **form}.items()})


def run(client: ConnectStatsClient, config: Config, suite: TestSuite) -> None:
    def rows(query: str) -> list[tuple]:
        with config.db_connection() as conn:
            cursor = conn.cursor()
            cursor.execute(query)
            return cursor.fetchall()

    def execute(*statements: str) -> None:
        with config.db_connection() as conn:
            for statement in statements:
                conn.cursor().execute(statement)
            conn.commit()

    def check(name: str, ok: bool, detail: object = "") -> None:
        suite.start_test(name)
        suite.check(bool(ok), f"mcp app: {name}", str(detail)[:1000])

    def said(r: Response) -> tuple:
        return r.status, r.json_data

    def is_error(r: Response, status: int, error: str) -> bool:
        return said(r) == (status, {"error": error})

    def clean() -> None:
        execute(*(f"DELETE FROM `{t}` WHERE cs_user_id IN ({IDS})" for t in TABLES),
                "DELETE FROM mcp_logins WHERE login_id BETWEEN 970000000 AND 979999999",
                "DELETE FROM garmin_oauth2 WHERE userId LIKE 'mcp-app-%'")

    def typed(pairing_id: int) -> None:
        execute("INSERT INTO mcp_logins (login_id, browser_hash, step, client_id, client_name, browser, redirect_uri, oauth_state, code_challenge, scopes, created_at, expires_at) "
                f"VALUES ({970000000 + pairing_id}, SHA2('mcp-app-{pairing_id}', 256), 'typed', 'https://client.example', 'Claude', 'Safari on an iPhone', "
                "'https://claude.ai/api/mcp/auth_callback', 's', 'c', 'activities:read', UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 600)",
                f"UPDATE mcp_pairings SET pairing_state = 'typed', login_id = {970000000 + pairing_id}, typed_at = UNIX_TIMESTAMP(), "
                f"expires_at = UNIX_TIMESTAMP() + 120 WHERE pairing_id = {pairing_id}")

    def connection(user: int, ago: int = 0) -> int:
        execute("INSERT INTO mcp_connections (cs_user_id, pairing_id, client_id, client_name, browser, scopes, created_at, expires_at) VALUES "
                f"({user}, (SELECT IFNULL(MAX(pairing_id), 0) + 1000000 FROM mcp_connections c), 'https://client.example', 'Claude', 'Safari on an iPhone', 'activities:read', UNIX_TIMESTAMP() - {ago}, UNIX_TIMESTAMP() + 86400)")
        return rows(f"SELECT MAX(connection_id) FROM mcp_connections WHERE cs_user_id = {user}")[0][0]

    def open_connections(user: int) -> list[int]:
        return [c for c, in rows(f"SELECT connection_id FROM mcp_connections WHERE cs_user_id = {user} AND revoked_at IS NULL ORDER BY connection_id")]

    clean()
    try:
        for user in (MAIN, OTHER, OFF_LIST):
            execute(f"INSERT INTO users (cs_user_id, userId) VALUES ({user}, 'mcp-app-{user}')")
        phone, tablet = App(client, config, MAIN, "phone"), App(client, config, MAIN, "tablet")
        other, off_list = App(client, config, OTHER, "other"), App(client, config, OFF_LIST, "off")
        client.clear_token_cache()
        scopes = "activities:read"
        requests = {"mcp_start": ("POST", {"scopes": scopes}), "mcp_state": ("GET", {}), "mcp_answer": ("POST", {"pairing_id": 1, "allow": 1}),
                    "mcp_connections": ("GET", {}), "mcp_disconnect": ("POST", {"connection_id": 1}), "mcp_logout": ("POST", {})}

        def every(app: App, bearer: str | None = None) -> dict[str, Response]:
            return {n: (app.get if m == "GET" else app.post)(n, bearer, **f) for n, (m, f) in requests.items()}

        # --- who gets in

        got = every(phone, "wrong")
        check("a wrong token is 401 everywhere", all(r.status == 401 for r in got.values()), {n: said(r) for n, r in got.items()})
        got = every(phone, other.token)
        check("another user's token too", all(r.status == 401 for r in got.values()), {n: said(r) for n, r in got.items()})
        old = {}
        for n, (method, form) in requests.items():
            path = f"api/connectstats/{n}?token_id={phone.token_id}"
            signed = client._oauth_header(f"{client.base_url}/{path}", phone.token, "s")
            old[n] = client.request(method, path, signed, {k: str(v) for k, v in {"token_id": phone.token_id, **form}.items()} if method == "POST" else None)
        check("an OAuth 1.0 login is told to log in again, not signed out", all(is_error(r, 403, "login_needed") for r in old.values()), {n: said(r) for n, r in old.items()})
        renamed = {}
        for n, (method, form) in requests.items():
            path = f"api/connectstats/{n}?token_id={phone.token_id}"
            signed = {"Authorization": client._oauth_header(f"{client.base_url}/{path}", phone.token, "s")["Authorization"].replace("OAuth ", "Other ", 1)}
            renamed[n] = client.request(method, path, signed, {k: str(v) for k, v in {"token_id": phone.token_id, **form}.items()} if method == "POST" else None)
        check("nor does its signature under another name get in", all((r.status, r.body) == (401, b"") for r in renamed.values()), {n: said(r) for n, r in renamed.items()})
        wrong = {n: (phone.post if m == "GET" else phone.get)(n, None, **f) for n, (m, f) in requests.items()}
        check("a change by GET is refused", all(is_error(r, 405, "method_not_allowed") for r in wrong.values())
              and rows(f"SELECT COUNT(*) FROM mcp_pairings WHERE cs_user_id = {MAIN}") == [(0,)], {n: said(r) for n, r in wrong.items()})
        web = [client.request("GET", f"api/{p}?1") for p in ("connectstats/mcp_history.php", "notifications/mcp.php")]
        check("the two tasks are refused over the web", [(r.status, r.body) for r in web] == [(403, b"")] * 2, [r.status for r in web])

        # --- availability

        execute(f"INSERT INTO garmin_oauth2 (userId, access_token, refresh_token) VALUES ('mcp-app-{MAIN}', 'a', 'r')")
        r = phone.get("validateuser")
        check("validateuser says it's available", r.ok and r.json_data["mcp"] == {"status": "available", "scopes": [scopes], "connections": 0}
              and r.json_data["cs_user_id"] == str(MAIN), said(r))
        r2 = client.get(f"api/connectstats/validateuser?token_id={phone.token_id}", token_id=phone.token_id)
        check("or that an OAuth 1.0 login has to log in again", r2.ok and r2.json_data["mcp"] == {"status": "login_needed"}
              and {k: v for k, v in r2.json_data.items() if k != "mcp"} == {k: v for k, v in r.json_data.items() if k != "mcp"}, said(r2))
        r = off_list.get("validateuser")
        check("and nothing to a user not on the list", r.ok and "mcp" not in r.json_data and r.json_data["cs_user_id"] == str(OFF_LIST), said(r))
        check("who gets no code", is_error(off_list.post("mcp_start", scopes=scopes), 403, "not_allowed"))

        # --- the code

        check("no pairing yet", said(phone.get("mcp_state")) == (200, {"state": "none"}))
        r = phone.post("mcp_start", scopes=scopes)
        start = r.json_data or {}
        check("start", r.ok and set(start) == {"pairing_id", "code", "expires_in", "address"} and re.fullmatch(r"[A-Z2-9]{4}-[A-Z2-9]{4}", start["code"])
              and start["expires_in"] == 180 and start["address"].endswith("/mcp"), said(r))
        pid = start["pairing_id"]
        r = client.request("POST", "api/connectstats/mcp_start?verbose=1&debug=1", {"Authorization": f"Bearer {other.token}"},
                           {"token_id": str(other.token_id), "scopes": scopes})
        check("verbose prints nothing into the answer", r.ok and set(r.json_data) == set(start), r.body[:200])
        bad = [phone.post("mcp_start", scopes=s) for s in ("", "activities:write", "health:read", f"{scopes} health:read")]
        check("wrong scopes", all(is_error(r, 400, "bad_scopes") for r in bad), [said(r) for r in bad])
        r = phone.get("mcp_state", pairing_id=pid)
        check("waiting, and the state doesn't repeat the code", r.ok and r.json_data["state"] == "waiting" and r.json_data["scopes"] == [scopes]
              and 0 < r.json_data["expires_in"] <= 180 and start["code"] not in r.body.decode(), said(r))
        check("found again without its id", said(phone.get("mcp_state"))[1]["pairing_id"] == pid)
        foreign = [a.get("mcp_state", pairing_id=pid) for a in (tablet, other)]
        check("another login of the user, or another user, doesn't see it", all(is_error(r, 404, "not_found") for r in foreign)
              and said(tablet.get("mcp_state")) == (200, {"state": "none"}), [said(r) for r in foreign])
        early = phone.post("mcp_answer", pairing_id=pid, allow=1)
        check("nothing to allow before it's typed", is_error(early, 409, "too_late"), said(early))

        # --- the answer

        typed(pid)
        r = phone.get("mcp_state", pairing_id=pid)
        check("typed: what is asking", r.ok and r.json_data == {"pairing_id": pid, "state": "typed", "scopes": [scopes], "expires_in": r.json_data["expires_in"],
              "client": "Claude", "browser": "Safari on an iPhone", "returns_to": "claude.ai"} and r.json_data["expires_in"] <= 120, said(r))
        check("still nobody else's to allow", all(is_error(a.post("mcp_answer", pairing_id=i, allow=v), 409, "too_late")
              for a in (tablet, other) for i in (pid, 999999999) for v in (1, 0)) and phone.get("mcp_state").json_data["state"] == "typed")
        unclear = [phone.post("mcp_answer", pairing_id=pid, **a) for a in ({}, {"allow": "yes"}, {"allow": ""}, {"allow": "true"})]
        check("an unclear answer is no answer", all(is_error(r, 400, "bad_request") for r in unclear)
              and phone.get("mcp_state").json_data["state"] == "typed", [said(r) for r in unclear])
        check("allow", said(phone.post("mcp_answer", pairing_id=pid, allow=1)) == (200, {"state": "allowed"}))
        twice = phone.post("mcp_answer", pairing_id=pid, allow=1)
        check("twice: too late", is_error(twice, 409, "too_late"), said(twice))

        pid = phone.post("mcp_start", scopes=scopes).json_data["pairing_id"]
        typed(pid)
        check("refuse", said(phone.post("mcp_answer", pairing_id=pid, allow=0)) == (200, {"state": "refused"})
              and phone.get("mcp_state", pairing_id=pid).json_data["state"] == "refused")
        check("no allow after a refusal", is_error(phone.post("mcp_answer", pairing_id=pid, allow=1), 409, "too_late"))
        pid = phone.post("mcp_start", scopes=scopes).json_data["pairing_id"]
        typed(pid)
        execute(f"UPDATE mcp_pairings SET expires_at = UNIX_TIMESTAMP() - 1 WHERE pairing_id = {pid}")
        check("too late", is_error(phone.post("mcp_answer", pairing_id=pid, allow=1), 409, "too_late")
              and phone.get("mcp_state", pairing_id=pid).json_data["state"] == "expired")

        # --- the connections

        a, b, theirs = connection(MAIN), connection(MAIN), connection(OTHER)
        execute(f"INSERT INTO users_usage (cs_user_id, days, last_ts) VALUES ({MAIN}, 1, NOW() - INTERVAL 91 DAY)")
        r = phone.get("mcp_connections")
        listed = {c["connection_id"]: c for c in r.json_data["connections"]} if r.ok else {}
        check("the list is the user's own", set(listed) == {a, b} and set(listed[a]) == {"connection_id", "client", "browser", "scopes", "created_at", "last_used_at", "expires_at", "paused"}
              and listed[a]["scopes"] == [scopes] and listed[a]["last_used_at"] is None, said(r))
        check("paused without the app, and asking doesn't end the pause", [c["paused"] for c in listed.values()] == ["app_not_used"] * 2
              and phone.get("mcp_connections").json_data["connections"][0]["paused"] == "app_not_used")
        execute(f"UPDATE users_usage SET last_ts = NOW() WHERE cs_user_id = {MAIN}")
        r = tablet.get("mcp_connections")
        check("the same on the user's other devices", {c["connection_id"]: c["paused"] for c in r.json_data["connections"]} == {a: None, b: None}, said(r))
        check("validateuser counts them", phone.get("validateuser").json_data["mcp"]["connections"] == 2)
        check("nobody ends another user's", is_error(phone.post("mcp_disconnect", connection_id=theirs), 404, "not_found") and open_connections(OTHER) == [theirs])
        check("one is ended, from any device", said(tablet.post("mcp_disconnect", connection_id=a)) == (200, {"status": 1}) and open_connections(MAIN) == [b])
        check("without its id, none", is_error(phone.post("mcp_disconnect"), 400, "bad_request") and open_connections(MAIN) == [b])

        # --- logout

        def login_state() -> list:
            return rows(f"SELECT token_id, server_token_hash, userAccessTokenSecret FROM tokens WHERE cs_user_id = {MAIN} ORDER BY token_id") \
                + rows(f"SELECT * FROM garmin_oauth2 WHERE userId = 'mcp-app-{MAIN}'")

        before = login_state()
        execute("RENAME TABLE mcp_connections TO mcp_connections_away")
        try:
            failed, field, lists = phone.post("mcp_logout"), phone.get("validateuser"), phone.get("mcp_connections")
        finally:
            execute("RENAME TABLE mcp_connections_away TO mcp_connections")
        check("a failure is 503, and changes nothing", all(is_error(r, 503, "database") for r in (failed, lists)) and open_connections(MAIN) == [b], (said(failed), said(lists)))
        check("validateuser still answers, without the field", field.ok and field.json_data["cs_user_id"] == str(MAIN) and "mcp" not in field.json_data, said(field))
        execute("RENAME TABLE tokens TO tokens_away")
        try:
            failed = phone.post("mcp_logout")
        finally:
            execute("RENAME TABLE tokens_away TO tokens")
        check("nor is a database that can't say who asks a sign-out", is_error(failed, 503, "database"), said(failed))

        pid = tablet.post("mcp_start", scopes=scopes).json_data["pairing_id"]
        execute(f"UPDATE mcp_connections SET created_at = created_at - {2 * HOUR} WHERE connection_id = {b}")
        recent = connection(MAIN)
        r = phone.post("mcp_logout", seconds_ago=HOUR)
        check("a logout told late ends what was there then", said(r) == (200, {"status": 1, "ended": 1}) and open_connections(MAIN) == [recent]
              and tablet.get("mcp_state").json_data["pairing_id"] == pid, said(r))
        check("a wrong delay is refused", is_error(phone.post("mcp_logout", seconds_ago="-5"), 400, "bad_request") and open_connections(MAIN) == [recent])
        r = phone.post("mcp_logout")
        check("logout ends all of the user's, and codes in progress", said(r) == (200, {"status": 1, "ended": 1}) and open_connections(MAIN) == []
              and tablet.get("mcp_state", pairing_id=pid).json_data["state"] in ("refused", "expired"), said(r))
        check("again: nothing to end", said(phone.post("mcp_logout")) == (200, {"status": 1, "ended": 0}))
        check("not another user's, nor any login or Garmin access", open_connections(OTHER) == [theirs] and login_state() == before
              and tablet.get("validateuser").ok)
        gone = connection(OFF_LIST)
        r = off_list.get("mcp_connections")
        check("a user taken off the list still sees and ends theirs", [c["connection_id"] for c in r.json_data["connections"]] == [gone]
              and said(off_list.post("mcp_logout")) == (200, {"status": 1, "ended": 1}), said(r))

        kept = json.dumps([rows(f"SELECT * FROM `{t}` ORDER BY 1 DESC LIMIT 200") for t, in rows(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND (table_name LIKE 'error%' OR table_name = 'usage')")], default=str)
        check("the code is in no table that keeps requests", start["code"] not in kept and start["code"].replace("-", "") not in kept)
    finally:
        clean()
