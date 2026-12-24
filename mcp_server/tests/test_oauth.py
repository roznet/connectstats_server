"""The sign-in and the tokens, over HTTP: above all what must be refused (designs/mcp-auth.md).

The PHP side (pairing, Allow, ending access) is played by `Phone`, straight in the tables. The real
one, and requests really in parallel, are in setup/connectstats_test/test_mcp.py, on MySQL."""

import base64
import hashlib
import json
import logging
import re
import secrets
import socket
import threading
import time
from urllib.parse import parse_qs, urlencode, urlsplit

import httpx2
import pytest
import uvicorn

from connectstats_mcp.__main__ import main, oauth_app
from connectstats_mcp.auth import SCOPES, hash_token
from connectstats_mcp.auth_db import SQLiteAuthDatabase
from connectstats_mcp.db import ConnectionSlots
from connectstats_mcp.limits import RateLimiter, client_address, parse_networks
from connectstats_mcp.oauth import CLIENTS, OAuthService, browser_name, check_public_url
from connectstats_mcp.oauth_store import AuthStore
from connectstats_mcp.server import Caller, ToolAccess, build_server

CLAUDE = "https://claude.ai/oauth/mcp-oauth-client-metadata"
CLAUDE_BACK = "https://claude.ai/api/mcp/auth_callback"
CODE = "https://claude.ai/oauth/claude-code-client-metadata"
CODE_BACK = "http://localhost:51234/callback"
ANTIGRAVITY = "https://antigravity.google/oauth/client-metadata.json"
ANTIGRAVITY_BACK = "https://antigravity.google/oauth-callback"
DAY = 86400
CHROME = "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0 Safari/537.36"


class Phone:
    """What the PHP side does, for one user."""

    def __init__(self, db: SQLiteAuthDatabase, user: int):
        self.db, self.user = db, user

    def pair(self, scopes="activities:read", lifetime=180) -> str:
        code = "".join(secrets.choice("ABCDEFGHJKLMNPQRSTUVWXYZ23456789") for _ in range(8))
        with self.db.transaction() as tx:
            self.pairing = tx.insert(
                "INSERT INTO mcp_pairings (cs_user_id, code_hash, scopes, created_at, expires_at) "
                "VALUES (%s, %s, %s, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + %s)", [self.user, hash_token(code), scopes, lifetime])
        return code

    def allow(self) -> bool:
        with self.db.transaction() as tx:
            return tx.change("UPDATE mcp_pairings SET pairing_state = 'allowed', expires_at = UNIX_TIMESTAMP() + 120 "
                             "WHERE pairing_id = %s AND pairing_state = 'typed' AND expires_at > UNIX_TIMESTAMP()", [self.pairing]) == 1

    def refuse(self) -> None:
        with self.db.transaction() as tx:
            tx.change("UPDATE mcp_pairings SET pairing_state = 'refused' WHERE pairing_id = %s", [self.pairing])

    def end_access(self) -> None:
        with self.db.transaction() as tx:
            tx.change("UPDATE mcp_connections SET revoked_at = UNIX_TIMESTAMP(), revoked_why = 'logout' WHERE cs_user_id = %s", [self.user])

    def use_app(self) -> None:
        with self.db.transaction() as tx:
            tx.change("INSERT OR REPLACE INTO users_usage (cs_user_id, last_ts) VALUES (%s, UNIX_TIMESTAMP())", [self.user])

    @property
    def state(self) -> str:
        with self.db.transaction() as tx:
            return tx.query("SELECT pairing_state FROM mcp_pairings WHERE pairing_id = %s", [self.pairing])[0]["pairing_state"]


class Service:
    def __init__(self, store, public_url=None, proxies=None):
        with socket.socket() as s:
            s.bind(("127.0.0.1", 0))
            self.port = s.getsockname()[1]
        self.address = f"http://127.0.0.1:{self.port}"
        self.url = public_url or self.address
        self.db = SQLiteAuthDatabase()
        self.limits = RateLimiter()
        self.resource = f"{self.url}/mcp"
        self.auth = AuthStore(self.db, [1, 2], self.resource)
        self.phone, self.other_phone, self.stranger = Phone(self.db, 1), Phone(self.db, 2), Phone(self.db, 3)
        for phone in (self.phone, self.other_phone, self.stranger):
            phone.use_app()
        self.uv = uvicorn.Server(uvicorn.Config(oauth_app(store, self.auth, self.url, proxies, self.limits), host="127.0.0.1",
                                                port=self.port, access_log=False, proxy_headers=False, log_config=None))
        self.thread = threading.Thread(target=self.uv.run, daemon=True)
        self.thread.start()
        while not self.uv.started:
            time.sleep(0.01)
        self._clients = []

    def stop(self):
        for c in self._clients:
            c.close()
        self.uv.should_exit = True
        self.thread.join(timeout=5)

    def browser(self, **headers):
        client = httpx2.Client(base_url=self.address, trust_env=False,
                               headers={"Host": urlsplit(self.url).netloc, "User-Agent": CHROME, **headers})
        self._clients.append(client)
        return client

    def rows(self, sql, *params):
        with self.db.transaction() as tx:
            return tx.query(sql, params)


@pytest.fixture
def service(store):
    s = Service(store)
    yield s
    s.stop()


class SignIn:
    """One client's sign-in, in one browser."""

    def __init__(self, service: Service, client_id=CODE, redirect_uri=CODE_BACK, browser=None, **changes):
        self.service, self.client_id, self.redirect_uri = service, client_id, redirect_uri
        self.browser = browser or service.browser()
        self.verifier, self.state = secrets.token_urlsafe(48), secrets.token_urlsafe(16)
        challenge = base64.urlsafe_b64encode(hashlib.sha256(self.verifier.encode()).digest()).decode().rstrip("=")
        self.params = {"response_type": "code", "client_id": client_id, "redirect_uri": redirect_uri, "state": self.state,
                       "code_challenge": challenge, "code_challenge_method": "S256", "resource": service.resource,
                       "scope": "activities:read"} | changes
        self.params = {k: v for k, v in self.params.items() if v is not None}

    def start(self):
        self.answer = self.browser.get("/authorize?" + urlencode(self.params))
        return self.answer

    def form(self) -> dict:
        html = self.browser.get("/pair").text
        return {"csrf": re.search(r'name="csrf" value="([0-9a-f]{64})"', html)[1]}

    def type(self, code, **headers):
        return self.browser.post("/pair", data=self.form() | {"code": code}, headers=headers)

    def back(self) -> dict:
        """The answer the client gets, as one value per parameter."""
        r = self.browser.get("/pair")
        assert r.status_code == 302, r.text
        assert r.headers["location"].startswith(self.redirect_uri + "?")
        return {k: v[0] for k, v in parse_qs(urlsplit(r.headers["location"]).query).items()}

    def code(self, phone: Phone | None = None) -> str:
        phone = phone or self.service.phone
        assert self.start().status_code == 303
        assert self.type(phone.pair()).status_code == 200
        assert phone.allow()
        back = self.back()
        assert (back["state"], back["iss"]) == (self.state, self.service.url)
        return back["code"]

    def token(self, **changes):
        data = {"client_id": self.client_id, "resource": self.service.resource} | changes
        return self.service.browser().post("/token", data={k: v for k, v in data.items() if v is not None})

    def exchange(self, auth_code, **changes):
        return self.token(**{"grant_type": "authorization_code", "code": auth_code, "redirect_uri": self.redirect_uri,
                             "code_verifier": self.verifier} | changes)

    def refresh(self, token, **changes):
        return self.token(**{"grant_type": "refresh_token", "refresh_token": token} | changes)

    def connect(self, phone: Phone | None = None) -> dict:
        r = self.exchange(self.code(phone))
        assert r.status_code == 200, r.text
        return r.json()


def call(service, token, tool="get_data_overview", **arguments):
    headers = {"Accept": "application/json, text/event-stream", "MCP-Protocol-Version": "2025-06-18"}
    if token:
        headers["Authorization"] = f"Bearer {token}"
    return service.browser().post("/mcp", headers=headers, json={
        "jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": tool, "arguments": arguments}})


def data(response) -> dict:
    assert response.status_code == 200, response.text
    result = response.json()["result"]
    assert not result.get("isError"), result
    return json.loads(result["content"][0]["text"])


def refusal(response) -> str:
    """The text of a tool that refused."""
    assert response.status_code == 200, response.text
    result = response.json()["result"]
    assert result["isError"], result
    return result["content"][0]["text"]


def invalid(response, error="invalid_grant", status=400):
    assert (response.status_code, response.json()["error"]) == (status, error)
    assert "access_token" not in response.text


# --- what works

@pytest.mark.parametrize("client_id,redirect_uri", [(CLAUDE, CLAUDE_BACK), (CODE, CODE_BACK), (CODE, "http://127.0.0.1:1/callback"),
                                                    (CODE, "http://localhost/callback"), (ANTIGRAVITY, ANTIGRAVITY_BACK)])
def test_the_whole_way(service, client_id, redirect_uri):
    s = SignIn(service, client_id, redirect_uri)
    tokens = s.connect()
    assert (tokens["token_type"], tokens["expires_in"], tokens["scope"]) == ("Bearer", 3600, "activities:read")
    assert data(call(service, tokens["access_token"]))["activities"] == 24
    again = s.refresh(tokens["refresh_token"]).json()
    assert data(call(service, again["access_token"]))["activities"] == 24
    assert again["refresh_token"] != tokens["refresh_token"]
    connection = service.rows("SELECT * FROM mcp_connections")[0]
    assert (connection["cs_user_id"], connection["client_name"], connection["browser"]) == (1, CLIENTS[client_id].name, "Chrome on a Mac")


def test_only_hashes_are_stored(service):
    s = SignIn(service)
    code = s.code()
    tokens = s.exchange(code).json()
    dump = "\n".join(service.db.conn.iterdump())
    for secret in (code, tokens["access_token"], tokens["refresh_token"]):
        assert secret not in dump and hash_token(secret) in dump


def test_metadata(service):
    b = service.browser()
    m = b.get("/.well-known/oauth-authorization-server").json()
    assert m["issuer"] == service.url
    assert m["code_challenge_methods_supported"] == ["S256"]
    assert m["token_endpoint_auth_methods_supported"] == ["none"]
    assert m["client_id_metadata_document_supported"] and m["authorization_response_iss_parameter_supported"]
    assert "registration_endpoint" not in m
    r = b.get("/.well-known/oauth-protected-resource/mcp").json()
    assert (r["resource"], [a.rstrip("/") for a in r["authorization_servers"]]) == (service.resource, [service.url])
    assert r["scopes_supported"] == ["activities:read", "health:read"]
    r = call(service, None)
    assert r.status_code == 401
    assert f'{service.url}/.well-known/oauth-protected-resource/mcp' in r.headers["www-authenticate"]


def test_nothing_else_is_served(service):
    b = service.browser()
    for path in ("/", "/register", "/revoke", "/docs", "/introspect", "/.well-known/openid-configuration"):
        assert b.get(path).status_code == 404, path
        assert b.post(path).status_code == 404, path
    assert b.get("/token").status_code == 405
    assert b.post("/authorize").status_code == 405


# --- /authorize

@pytest.mark.parametrize("changes", [
    {"client_id": None}, {"client_id": "https://evil.example/client.json"}, {"client_id": CODE + "/"}, {"client_id": CLAUDE},
    {"redirect_uri": None}, {"redirect_uri": "https://evil.example/callback"}, {"redirect_uri": CLAUDE_BACK},
    {"redirect_uri": "http://localhost:51234/other"}, {"redirect_uri": "http://localhost:51234/callback/"},
    {"redirect_uri": "http://localhost:51234/callback?x=1"}, {"redirect_uri": "http://localhost:51234/callback#x"},
    {"redirect_uri": "http://localhost:0/callback"}, {"redirect_uri": "http://localhost:65536/callback"},
    {"redirect_uri": "http://localhost:51234/callback\n"}, {"redirect_uri": "http://localhost:51234@evil.example/callback"},
    {"redirect_uri": "http://localhost.evil.example:51234/callback"}, {"redirect_uri": "https://localhost:51234/callback"},
    {"redirect_uri": "http://LOCALHOST:51234/callback"}, {"redirect_uri": "http://localhost:٥١/callback"},
    {"redirect_uri": "http://[::1]:51234/callback"}, {"redirect_uri": "http://192.168.1.2:51234/callback"},
])
def test_wrong_client_or_redirect_is_never_redirected(service, changes):
    s = SignIn(service)
    s.params = {k: v for k, v in (s.params | changes).items() if v is not None}
    r = s.start()
    assert r.status_code == 400
    assert "location" not in r.headers and "set-cookie" not in r.headers
    assert "evil" not in r.text
    assert service.rows("SELECT * FROM mcp_logins") == []


def test_claude_ai_has_no_free_port(service):
    s = SignIn(service, CLAUDE, "https://claude.ai:444/api/mcp/auth_callback")
    assert s.start().status_code == 400


@pytest.mark.parametrize("redirect_uri", [
    CODE_BACK, CLAUDE_BACK, "http://localhost/oauth-callback", "https://antigravity.google:444/oauth-callback",
    ANTIGRAVITY_BACK + "/", ANTIGRAVITY_BACK + "?x=1", "http://antigravity.google/oauth-callback",
    "https://antigravity.google.evil.example/oauth-callback", "https://antigravity.google.com/oauth/callback",
])
def test_antigravity_only_returns_to_its_page(service, redirect_uri):
    r = SignIn(service, ANTIGRAVITY, redirect_uri).start()
    assert r.status_code == 400 and "location" not in r.headers


def test_warning_when_the_code_is_copied_by_hand(service):
    """On every page before the code: someone else may have started the sign-in."""
    for client_id, back, warns in ((ANTIGRAVITY, ANTIGRAVITY_BACK, True), (CLAUDE, CLAUDE_BACK, False), (CODE, CODE_BACK, False)):
        s = SignIn(service, client_id, back)
        s.start()
        seen = [s.browser.get("/pair"), s.type("AAAA-AAAA"), s.type(service.phone.pair()), s.browser.get("/pair")]
        assert [r.status_code for r in seen] == [200, 400, 200, 200]
        assert ["Did someone send you here?" in r.text for r in seen] == [warns] * 4


def test_a_repeated_parameter_is_refused(service):
    s = SignIn(service)
    r = s.browser.get("/authorize?" + urlencode(s.params) + "&" + urlencode({"redirect_uri": "https://evil.example/"}))
    assert r.status_code == 400 and "location" not in r.headers


@pytest.mark.parametrize("changes,error", [
    ({"resource": None}, "invalid_target"), ({"resource": "https://elsewhere.example/mcp"}, "invalid_target"),
    ({"code_challenge": None}, "invalid_request"), ({"code_challenge": "short"}, "invalid_request"),
    ({"code_challenge_method": None}, "invalid_request"), ({"code_challenge_method": "plain"}, "invalid_request"),
    ({"state": None}, "invalid_request"), ({"state": "x" * 2049}, "invalid_request"),
    ({"response_type": "token"}, "unsupported_response_type"), ({"response_type": None}, "unsupported_response_type"),
    ({"scope": "health:write"}, "invalid_scope"), ({"scope": "admin"}, "invalid_scope"),
])
def test_wrong_request_goes_back_as_an_error(service, changes, error):
    s = SignIn(service, **changes)
    r = s.start()
    assert r.status_code == 302 and "set-cookie" not in r.headers
    back = urlsplit(r.headers["location"])
    assert r.headers["location"].startswith(CODE_BACK + "?")
    query = parse_qs(back.query)
    assert query["error"] == [error] and query["iss"] == [service.url] and "code" not in query
    if len(s.params.get("state", "")) in range(1, 2049):
        assert query["state"] == [s.state]
    assert service.rows("SELECT * FROM mcp_logins") == []


def test_more_than_we_have_gives_what_we_have(service):
    s = SignIn(service, scope="activities:read health:write openid")
    assert s.connect()["scope"] == "activities:read"


def connect_with(service, scopes, asked=" ".join(SCOPES)):
    """A sign-in of a client that asks for `asked`, allowed for `scopes` in the app."""
    s = SignIn(service, scope=asked)
    s.start()
    assert s.type(service.phone.pair(scopes=scopes)).status_code == 200
    assert service.phone.allow()
    return s, s.exchange(s.back()["code"]).json()


def test_the_connection_gets_what_was_asked_and_allowed(service):
    both = " ".join(SCOPES)
    assert connect_with(service, both)[1]["scope"] == both
    assert connect_with(service, both, asked=None)[1]["scope"] == both  # no scope asked: what the app allows
    assert connect_with(service, "activities:read")[1]["scope"] == "activities:read"
    assert connect_with(service, both, asked="activities:read")[1]["scope"] == "activities:read"
    assert connect_with(service, "health:read")[1]["scope"] == "health:read"


def test_the_code_page_says_when_health_is_asked_for(service):
    for scope, says in ((" ".join(SCOPES), True), ("activities:read", False)):
        s = SignIn(service, scope=scope)
        s.start()
        assert ("your health data" in s.browser.get("/pair").text) is says


def test_the_resource_announces_every_scope(service):
    r = service.browser().get("/.well-known/oauth-protected-resource/mcp").json()
    assert (r["resource"], r["scopes_supported"]) == (service.resource, list(SCOPES))


def health_call(service, token):
    return call(service, token, "get_daily_health")


def test_activity_only_connections_work_and_get_no_health(service, db):
    db.execute("INSERT INTO health_settings (cs_user_id, enabled) VALUES (1, 1)")
    db.execute("INSERT INTO health_daily (cs_user_id, calendar_date, sleep_s, resting_hr) VALUES (1, '2026-12-18', 26400, 49)")
    s, tokens = connect_with(service, "activities:read")
    for token in (tokens["access_token"], s.refresh(tokens["refresh_token"]).json()["access_token"]):
        assert data(call(service, token))["activities"] == 24
        assert "permission health:read" in refusal(health_call(service, token))
    assert "2026-12-18" not in call(service, token).text


def test_health_needs_the_scope_and_the_users_switch(service, db):
    tokens = connect_with(service, " ".join(SCOPES))[1]
    assert "turned off" in refusal(health_call(service, tokens["access_token"]))
    db.execute("INSERT INTO health_settings (cs_user_id, enabled) VALUES (1, 1), (2, 1)")
    answer = data(health_call(service, tokens["access_token"]))
    assert answer["days"] == [] and "history_notice" not in answer  # that one is about FIT files
    db.execute("UPDATE health_settings SET enabled = 0 WHERE cs_user_id = 1")
    assert "turned off" in refusal(health_call(service, tokens["access_token"]))
    assert data(call(service, tokens["access_token"]))["activities"] == 24


# --- the browser

def test_another_browser_cant_continue(service):
    s = SignIn(service)
    s.start()
    code = service.phone.pair()
    other = service.browser()
    assert other.get("/pair").status_code == 400
    # Not even with the form of the first one
    assert other.post("/pair", data=s.form() | {"code": code}).status_code == 400
    assert service.phone.state == "waiting"
    # Nor with its own sign-in and the other's form
    mine = SignIn(service, browser=other)
    mine.start()
    assert other.post("/pair", data=s.form() | {"code": code}).status_code == 400
    assert service.phone.state == "waiting"


def test_another_browser_cant_collect_the_answer(service):
    s = SignIn(service)
    s.start()
    s.type(service.phone.pair())
    assert service.phone.allow()
    attacker = SignIn(service)
    attacker.start()
    assert 'name="code"' in attacker.browser.get("/pair").text
    assert service.browser().get("/pair").status_code == 400
    assert "code" in s.back()


@pytest.mark.parametrize("headers", [{"Origin": "https://evil.example"}, {"Sec-Fetch-Site": "cross-site"}, {"Sec-Fetch-Site": "same-site"}])
def test_a_code_sent_by_another_site_is_refused(service, headers):
    s = SignIn(service)
    s.start()
    assert s.type(service.phone.pair(), **headers).status_code == 400
    assert service.phone.state == "waiting"


def test_csrf_token_is_needed(service):
    s = SignIn(service)
    s.start()
    code = service.phone.pair()
    for fields in ({}, {"csrf": ""}, {"csrf": "0" * 64}, {"csrf": "é"}):
        assert s.browser.post("/pair", data=fields | {"code": code}).status_code == 400
    assert service.phone.state == "waiting"


def test_cookie_and_page_headers(store):
    https = Service(store, "https://mcp.example.org")
    try:
        r = SignIn(https).start()
        cookie = r.headers["set-cookie"]
        assert cookie.startswith("__Host-csmcp_login=")
        assert {"Secure", "HttpOnly", "Path=/", "SameSite=lax"} <= {p.strip() for p in cookie.split(";")}
        assert "Domain" not in cookie
        assert r.headers["location"] == "/pair" and "max-age" in r.headers["strict-transport-security"]
        page = https.browser(Cookie=cookie.split(";")[0]).get("/pair")
        csp = page.headers["content-security-policy"]
        assert "default-src 'none'" in csp and "frame-ancestors 'none'" in csp and "script-src" not in csp
        assert page.headers["referrer-policy"] == "no-referrer" and page.headers["cache-control"] == "no-store"
        assert "<script" not in page.text and "access-control-allow-origin" not in page.headers
        assert "Claude Code" in page.text and "<strong>localhost</strong>" in page.text
    finally:
        https.stop()


def test_wrong_host_is_refused(service):
    for path in ("/authorize", "/pair", "/.well-known/oauth-authorization-server", "/mcp"):
        assert service.browser(Host="evil.example").get(path).status_code == 421
    assert httpx2.get(f"http://127.0.0.1:{service.port}/health", headers={"Host": "anything"}, trust_env=False).json() == {"status": "ok"}


def test_no_cors(service):
    s = SignIn(service)
    s.browser.headers["Origin"] = "https://evil.example"
    for r in (s.start(), s.browser.get("/pair"), s.token(grant_type="refresh_token"), s.browser.options("/token")):
        assert not [h for h in r.headers if h.startswith("access-control")]


# --- the pairing code

def test_code_is_typed_as_people_type(service):
    s = SignIn(service)
    s.start()
    code = service.phone.pair()
    assert s.type(f" {code[:4].lower()}-{code[4:].lower()} ").status_code == 200
    assert service.phone.state == "typed"


def test_wrong_expired_and_used_codes_get_the_same_answer(service):
    used = service.phone.pair()
    first = SignIn(service)
    first.start()
    first.type(used)
    expired = service.other_phone.pair(lifetime=-1)
    answers = []
    s = SignIn(service)
    s.start()
    for code in ("ABCDEFGH", used, expired, "' OR 1=1 --"):
        r = s.type(code)
        assert r.status_code == 400
        answers.append(re.sub(r'value="[0-9a-f]{64}"', "", r.text))
    assert len(set(answers)) == 1 and "That code doesn" in answers[0]
    assert service.other_phone.state == "waiting"


def test_five_wrong_codes_end_the_sign_in(service):
    s = SignIn(service)
    s.start()
    for _ in range(4):
        assert "That code doesn" in s.type("ABCDEFGH").text
    form = s.form()
    cookie = dict(s.browser.cookies)
    assert "This sign-in is over" in s.type("ABCDEFGH").text
    good = service.phone.pair()
    b = service.browser()
    b.cookies.update(cookie)
    assert "This sign-in is over" in b.post("/pair", data=form | {"code": good}).text
    assert service.phone.state == "waiting"


def test_a_second_code_in_the_same_sign_in_is_refused(service):
    s = SignIn(service)
    s.start()
    form = s.form()
    s.browser.post("/pair", data=form | {"code": service.phone.pair()})
    assert s.browser.post("/pair", data=form | {"code": service.other_phone.pair()}).status_code == 400
    assert service.other_phone.state == "waiting"


def test_the_sign_in_expires(service):
    s = SignIn(service)
    s.start()
    form = s.form()
    code = service.phone.pair(lifetime=3600)
    service.db.offset = 601
    assert s.browser.post("/pair", data=form | {"code": code}).status_code == 400
    assert service.phone.state == "waiting"


def test_waits_until_allowed(service):
    s = SignIn(service)
    s.start()
    assert s.type(service.phone.pair()).headers["refresh"] == "2; url=/pair"
    r = s.browser.get("/pair")
    assert (r.status_code, r.headers["refresh"]) == (200, "3; url=/pair")
    assert service.rows("SELECT * FROM mcp_connections") == []


def test_refused_goes_back_as_access_denied(service):
    s = SignIn(service)
    s.start()
    s.type(service.phone.pair())
    service.phone.refuse()
    back = s.back()
    assert back == {"error": "access_denied", "state": s.state, "iss": service.url}
    assert s.browser.get("/pair").status_code == 400
    assert service.rows("SELECT * FROM mcp_connections") == []


@pytest.mark.parametrize("allowed", [False, True])
def test_too_late(service, allowed):
    """Allow after 2 minutes, or allowed in time but the browser came back too late."""
    s = SignIn(service)
    s.start()
    s.type(service.phone.pair())
    if allowed:
        assert service.phone.allow()
    service.db.offset = 121
    if not allowed:
        assert not service.phone.allow()
    assert s.back()["error"] == "access_denied"


def test_the_answer_is_given_once(service):
    s = SignIn(service)
    s.start()
    cookie = dict(s.browser.cookies)
    s.type(service.phone.pair())
    service.phone.allow()
    s.back()
    b = service.browser()
    b.cookies.update(cookie)
    assert b.get("/pair").status_code == 400
    assert len(service.rows("SELECT * FROM mcp_connections")) == 1


def test_user_not_on_the_list(service):
    s = SignIn(service)
    s.start()
    assert s.type(service.stranger.pair()).status_code == 200  # nothing that tells an attacker which codes exist
    assert service.stranger.state == "refused"
    assert s.back()["error"] == "access_denied"


def test_nothing_in_common_is_refused(service):
    s = SignIn(service)
    s.start()
    s.type(service.phone.pair(scopes="health:read"))  # the client only asked for activities
    assert s.back()["error"] == "access_denied"


# --- /token

@pytest.mark.parametrize("changes,error,status", [
    ({"client_id": None}, "invalid_client", 401), ({"client_id": "https://evil.example/c"}, "invalid_client", 401),
    ({"client_id": CLAUDE}, "invalid_grant", 400),
    ({"redirect_uri": "http://localhost:51235/callback"}, "invalid_grant", 400), ({"redirect_uri": None}, "invalid_grant", 400),
    ({"resource": None}, "invalid_target", 400), ({"resource": "https://elsewhere.example/mcp"}, "invalid_target", 400),
    ({"code_verifier": None}, "invalid_request", 400), ({"code_verifier": "x" * 43}, "invalid_grant", 400),
    ({"code": None}, "invalid_grant", 400), ({"code": "csmcp_" + "x" * 43}, "invalid_grant", 400),
    ({"grant_type": "password"}, "unsupported_grant_type", 400), ({"grant_type": "client_credentials"}, "unsupported_grant_type", 400),
])
def test_code_refused(service, changes, error, status):
    s = SignIn(service)
    code = s.code()
    invalid(s.exchange(code, **changes), error, status)
    assert service.rows("SELECT * FROM mcp_tokens WHERE kind <> 'code'") == []


def test_code_used_twice_ends_the_connection(service):
    s = SignIn(service)
    code = s.code()
    tokens = s.exchange(code).json()
    assert data(call(service, tokens["access_token"]))
    invalid(s.exchange(code))
    assert call(service, tokens["access_token"]).status_code == 401
    invalid(s.refresh(tokens["refresh_token"]))
    assert service.rows("SELECT revoked_why FROM mcp_connections")[0]["revoked_why"] == "code_reused"


def test_code_expires(service):
    s = SignIn(service)
    code = s.code()
    service.db.offset = 61
    invalid(s.exchange(code))


def test_a_code_copied_by_hand_has_five_minutes(service):
    s, late = (SignIn(service, ANTIGRAVITY, ANTIGRAVITY_BACK) for _ in range(2))
    code, late_code = s.code(), late.code()
    service.db.offset = 290
    assert s.exchange(code).status_code == 200
    service.db.offset = 301
    invalid(late.exchange(late_code))


def test_a_token_only_does_its_own_job(service):
    s = SignIn(service)
    code = s.code()
    invalid(s.refresh(code))
    assert call(service, code).status_code == 401
    tokens = s.exchange(code).json()
    assert call(service, tokens["refresh_token"]).status_code == 401
    invalid(s.refresh(tokens["access_token"]))
    invalid(s.exchange(tokens["refresh_token"]))
    assert data(call(service, tokens["access_token"]))


def test_old_refresh_token(service):
    s = SignIn(service)
    first = s.connect()
    second = s.refresh(first["refresh_token"]).json()
    # Within a minute: a retry. Refused, the connection stays
    invalid(s.refresh(first["refresh_token"]))
    assert data(call(service, second["access_token"]))
    # Later: someone else may have it
    service.db.offset = 61
    invalid(s.refresh(first["refresh_token"]))
    assert call(service, second["access_token"]).status_code == 401
    invalid(s.refresh(second["refresh_token"]))
    assert service.rows("SELECT revoked_why FROM mcp_connections")[0]["revoked_why"] == "refresh_reused"


def test_refresh_of_another_client_or_scope(service):
    s = SignIn(service)
    tokens = s.connect()
    invalid(s.refresh(tokens["refresh_token"], client_id=CLAUDE))
    invalid(s.refresh(tokens["refresh_token"], resource=None), "invalid_target")
    invalid(s.refresh(tokens["refresh_token"], scope="activities:read health:read"), "invalid_scope")
    # None of these used it
    assert s.refresh(tokens["refresh_token"], scope="activities:read").status_code == 200


def test_everything_expires(service):
    s = SignIn(service)
    tokens = s.connect()
    service.db.offset = 3601
    service.phone.use_app()
    assert call(service, tokens["access_token"]).status_code == 401
    tokens = s.refresh(tokens["refresh_token"]).json()
    service.db.offset += 30 * DAY + 1
    invalid(s.refresh(tokens["refresh_token"]))


def test_nothing_outlives_the_connection(service):
    s = SignIn(service)
    tokens = s.connect()
    for _ in range(8):
        service.db.offset += 25 * DAY
        service.phone.use_app()
        r = s.refresh(tokens["refresh_token"])
        if r.status_code != 200:
            break
        tokens = r.json()
    invalid(r)
    assert service.db.offset == 200 * DAY
    ends = service.rows("SELECT expires_at FROM mcp_connections")[0]["expires_at"]
    assert all(t["expires_at"] <= ends for t in service.rows("SELECT expires_at FROM mcp_tokens"))


@pytest.mark.parametrize("body,content_type", [
    ("{}", "application/json"), ("x=" + "y" * 9000, "application/x-www-form-urlencoded"),
    ("grant_type=refresh_token&grant_type=authorization_code", "application/x-www-form-urlencoded"),
    ("a=%ff", "application/x-www-form-urlencoded"), ("&".join(f"a{i}=1" for i in range(50)), "application/x-www-form-urlencoded"),
])
def test_malformed_body(service, body, content_type):
    invalid(service.browser().post("/token", content=body, headers={"Content-Type": content_type}), "invalid_request")


# --- every call

def test_no_token_or_a_wrong_one(service):
    for token in (None, "csmcp_wrong", "csmcp_" + "x" * 43, "x"):
        assert call(service, token).status_code == 401


def test_each_user_sees_their_own(service, db):
    mine, theirs = SignIn(service).connect(), SignIn(service).connect(service.other_phone)
    assert data(call(service, mine["access_token"]))["activities"] == 24
    assert data(call(service, theirs["access_token"]))["activities"] == 1
    assert data(call(service, theirs["access_token"], "get_activity", activity_id=db.other_activity_id))
    absent = refusal(call(service, mine["access_token"], "get_activity", activity_id=99999999))
    others = refusal(call(service, mine["access_token"], "get_activity", activity_id=db.other_activity_id))
    assert others.replace(str(db.other_activity_id), "N") == absent.replace("99999999", "N")


def test_the_user_is_not_a_parameter(service):
    token = SignIn(service).connect()["access_token"]
    r = service.browser().post("/mcp", headers={"Authorization": f"Bearer {token}", "Accept": "application/json, text/event-stream"},
                               json={"jsonrpc": "2.0", "id": 1, "method": "tools/list", "params": {}})
    for tool in r.json()["result"]["tools"]:
        assert not [p for p in tool["inputSchema"].get("properties", {}) if "user" in p]
    r = call(service, token, "get_data_overview", user=2, cs_user_id=2)
    assert r.json()["result"].get("isError") or data(r)["activities"] == 24


def test_ended_access_is_refused_at_the_next_call(service):
    s = SignIn(service)
    tokens = s.connect()
    assert data(call(service, tokens["access_token"]))
    service.phone.end_access()
    r = call(service, tokens["access_token"])
    assert r.status_code == 401 and "resource_metadata" in r.headers["www-authenticate"]
    invalid(s.refresh(tokens["refresh_token"]))


def test_taken_off_the_list(service):
    s = SignIn(service)
    tokens = s.connect()
    service.auth._allowed = frozenset({2})
    assert call(service, tokens["access_token"]).status_code == 401
    invalid(s.refresh(tokens["refresh_token"]))


def test_paused_without_the_app(service):
    s = SignIn(service)
    tokens = s.connect()
    for _ in range(4):
        service.db.offset += 25 * DAY
        tokens = s.refresh(tokens["refresh_token"]).json()  # a pause doesn't stop the refresh
    assert "open ConnectStats" in refusal(call(service, tokens["access_token"]))
    assert "open ConnectStats" in refusal(call(service, tokens["access_token"]))  # a call isn't a use of the app
    service.phone.use_app()
    assert data(call(service, tokens["access_token"]))


def test_app_never_used_is_a_pause(service):
    with service.db.transaction() as tx:
        tx.change("DELETE FROM users_usage")
    tokens = SignIn(service).connect()
    assert "open ConnectStats" in refusal(call(service, tokens["access_token"]))


@pytest.mark.parametrize("state,says", [(None, "still preparing"), ("running", "still preparing"), ("failed", "couldn't prepare"), ("done", None)])
def test_answers_say_when_the_history_isnt_ready(service, state, says):
    with service.db.transaction() as tx:
        tx.change("INSERT INTO mcp_history (cs_user_id, history_state) VALUES (2, 'running')")
        if state:
            tx.change("INSERT INTO mcp_history (cs_user_id, history_state) VALUES (1, %s)", [state])
    answer = data(call(service, SignIn(service).connect()["access_token"]))
    assert "activities" in answer
    assert says in answer["history_notice"] if says else "history_notice" not in answer


def test_missing_scope(service):
    tokens = SignIn(service, scope=" ".join(SCOPES)).connect()
    for scopes in ("health:read", ""):
        with service.db.transaction() as tx:
            tx.change("UPDATE mcp_connections SET scopes = %s", [scopes])
        assert "permission activities:read" in refusal(call(service, tokens["access_token"]))


def test_a_tool_checks_its_own_scope(store):
    server = build_server(store)
    access = ToolAccess(server, lambda: Caller(1, frozenset()), lambda user: False)

    @access.tool("activities:read")
    def another(user: int) -> dict:
        """x"""
        raise AssertionError("must not run")

    with pytest.raises(Exception, match="permission activities:read"):
        another()


def test_a_tool_without_a_scope_stops_the_start(store):
    server = build_server(store)
    access = ToolAccess(server, lambda: Caller(1, frozenset()), lambda user: False)
    with pytest.raises(ValueError):
        access.tool("everything")
    with pytest.raises(RuntimeError, match="forgotten"):
        access.check_complete(["forgotten"])


def test_database_failure_is_an_error_and_not_an_answer(service, db):
    s = SignIn(service)
    tokens = s.connect()
    s2 = SignIn(service)
    s2.start()
    service.db.broken = True
    for r in (call(service, tokens["access_token"]), s.refresh(tokens["refresh_token"]), s2.browser.get("/pair"), SignIn(service).start()):
        assert (r.status_code, r.json()["error"]) == (503, "temporarily_unavailable")
    service.db.broken = False
    assert s.refresh(tokens["refresh_token"]).status_code == 200
    # The other database: an error too, without its message
    db.conn.execute("ALTER TABLE activities RENAME TO gone")
    text = refusal(call(service, tokens["access_token"]))
    assert "says nothing about what the account has" in text and "activities" not in text.lower().replace("connectstats", "")


# --- limits

def test_limits_per_address(service):
    for _ in range(OAuthService.SIGN_INS[0]):
        assert SignIn(service).start().status_code == 303
    assert SignIn(service).start().status_code == 429


def test_limit_on_wrong_codes_for_everyone(service):
    s = SignIn(service)
    s.start()
    form = s.form()
    for _ in range(OAuthService.ALL_WRONG_CODES[0]):
        service.limits.hit("wrong codes", "all", *OAuthService.ALL_WRONG_CODES)
    code = service.phone.pair()
    assert s.browser.post("/pair", data=form | {"code": code}).status_code == 429
    assert service.phone.state == "waiting"


def test_wrong_tokens_dont_block_good_ones_of_the_same_address(service, caplog):
    token = SignIn(service).connect()["access_token"]
    for _ in range(OAuthService.BAD_TOKENS[0] + 1):
        assert call(service, "x").status_code == 401
    assert "many wrong tokens" in caplog.text
    assert data(call(service, token))


def test_refused_requests_dont_use_up_everyones_sign_ins(service):
    for _ in range(OAuthService.SIGN_INS[0] - 1):
        SignIn(service, resource="x").start()
    assert not service.limits.over("all sign-ins", "all", 1)
    SignIn(service).start()
    assert service.limits.over("all sign-ins", "all", 1)


@pytest.mark.parametrize("path", ["/pair", "/token"])
def test_a_body_that_never_ends(service, monkeypatch, path):
    monkeypatch.setattr("connectstats_mcp.oauth.BODY_TIME", 0.3)
    s = SignIn(service)
    s.start()
    cookie = "; ".join(f"{k}={v}" for k, v in s.browser.cookies.items())
    with socket.create_connection(("127.0.0.1", service.port), timeout=5) as c:
        c.sendall(f"POST {path} HTTP/1.1\r\nHost: {urlsplit(service.url).netloc}\r\nCookie: {cookie}\r\n"
                  "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: 100\r\n\r\nx".encode())
        assert c.recv(100).startswith(b"HTTP/1.1 400")


def test_a_cookie_that_cant_be_ours_never_reaches_the_database(service):
    service.db.broken = True
    assert service.browser(Cookie="csmcp_login_dev=x").get("/pair").status_code == 400


def test_connections_wait_their_turn():
    slots = ConnectionSlots(1, 0.05)
    with slots.one():
        with pytest.raises(TimeoutError):
            with slots.one():
                pass
    with slots.one():
        pass


def test_limit_on_token_requests(service):
    s = SignIn(service)
    for _ in range(OAuthService.TOKENS[0]):
        s.refresh("x")
    assert s.refresh("x").status_code == 429


def test_limiter_forgets_and_stays_closed_when_full():
    now = [0.0]
    limiter = RateLimiter(lambda: now[0])
    assert [limiter.hit("a", "k", 2, 10) for _ in range(3)] == [True, True, False]
    assert limiter.over("a", "k", 2)
    now[0] = 10.0
    assert not limiter.over("a", "k", 2) and limiter.hit("a", "k", 2, 10)
    limiter.MAX_KEYS = 2
    assert limiter.hit("a", "second", 2, 10) and not limiter.hit("a", "third", 2, 10)
    assert limiter.hit("b", "third", 2, 10)  # another limit has its own room
    now[0] = 30.0
    assert limiter.hit("a", "third", 2, 10)


@pytest.mark.parametrize("peer,forwarded,expected", [
    ("203.0.113.5", ["198.51.100.1"], "203.0.113.5"),  # not our proxy: not believed
    ("172.30.0.2", ["198.51.100.1"], "198.51.100.1"),
    ("172.30.0.2", ["1.1.1.1, 198.51.100.1"], "198.51.100.1"),  # what the caller added is on the left
    ("172.30.0.2", ["1.1.1.1", "198.51.100.1"], "198.51.100.1"),
    ("172.30.0.2", ["198.51.100.1, 172.30.0.3"], "198.51.100.1"),
    ("172.30.0.2", ["nonsense"], "172.30.0.2"), ("172.30.0.2", [], "172.30.0.2"), (None, [], "unknown"),
    ("::ffff:172.30.0.2", ["2001:db8:1:2:3:4:5:6"], "2001:db8:1:2::/64"),
])
def test_client_address(peer, forwarded, expected):
    assert client_address(peer, forwarded, parse_networks("172.30.0.0/24")) == expected


def test_no_proxy_is_trusted_by_default():
    assert client_address("127.0.0.1", ["1.1.1.1"], parse_networks("")) == "127.0.0.1"
    with pytest.raises(ValueError):
        parse_networks("172.30.0.1/24")


@pytest.mark.parametrize("agent,name", [
    (CHROME, "Chrome on a Mac"), ("", "unknown browser"), ("<script>alert(1)</script>", "unknown browser"),
    ("Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X) Version/26.0 Mobile/15E148 Safari/604.1", "Safari on an iPhone"),
    ("Mozilla/5.0 (Windows NT 10.0) Chrome/143.0 Safari/537.36 Edg/143.0", "Edge on Windows"), ("Your bank, Chrome/1", "unknown browser"),
])
def test_browser_name_never_holds_text_of_the_request(agent, name):
    assert browser_name(agent) == name


# --- starting

@pytest.mark.parametrize("url", ["http://mcp.example.org", "https://mcp.example.org/", "https://mcp.example.org/x", "https://a@mcp.example.org",
                                 "mcp.example.org", "http://localhost.example.org", "ftp://localhost"])
def test_public_url_is_strict(url):
    with pytest.raises(ValueError):
        check_public_url(url)


def test_public_url():
    assert check_public_url("https://mcp.example.org") == "mcp.example.org"
    assert check_public_url("http://localhost:8090") == "localhost:8090"


@pytest.mark.parametrize("env,message", [
    ({"CS_MCP_AUTH_DB_PASSWORD": "x", "CS_MCP_TOKENS": "a" * 64 + ":1"}, "Refusing to start"),
    ({"CS_MCP_AUTH_DB_PASSWORD": "x", "CS_MCP_PUBLIC_URL": "http://mcp.example.org"}, "Refusing to start"),
    ({"CS_MCP_AUTH_DB_PASSWORD": "x", "CS_MCP_ALLOWED_USERS": "1,x"}, "Refusing to start"),
    ({"CS_MCP_AUTH_DB_PASSWORD": "x", "CS_MCP_TRUSTED_PROXIES": "everyone"}, "Refusing to start"),
    ({}, "No way to sign in"),
])
def test_refuses_to_start(monkeypatch, env, message):
    for key in ("CS_MCP_AUTH_DB_PASSWORD", "CS_MCP_TOKENS", "CS_MCP_PUBLIC_URL", "CS_MCP_ALLOWED_USERS", "CS_MCP_TRUSTED_PROXIES"):
        monkeypatch.delenv(key, raising=False)
    for key, value in ({"CS_MCP_DB_USER": "u", "CS_MCP_DB_PASSWORD": "p", "CS_MCP_DB_NAME": "d"} | env).items():
        monkeypatch.setenv(key, value)
    monkeypatch.setattr(uvicorn, "run", lambda *a, **k: pytest.fail("started"))
    with pytest.raises(SystemExit, match=message):
        main(["http"])


# --- logs

def test_no_secret_in_the_logs(service, caplog):
    caplog.set_level(logging.DEBUG)
    s = SignIn(service)
    typed = service.phone.pair()
    s.start()
    cookie = next(iter(s.browser.cookies.values()))
    s.type("ABCDEFGH")
    s.type(typed)
    service.phone.allow()
    code = s.back()["code"]
    tokens = s.exchange(code).json()
    call(service, tokens["access_token"], "list_activities", sport="RUNNING")
    service.db.offset = 61
    second = s.refresh(tokens["refresh_token"]).json()
    service.db.offset = 122
    s.refresh(tokens["refresh_token"])
    s.exchange(code)
    call(service, second["access_token"])
    # Not the test's own client, nor uvicorn's access log: off, but pytest listens to it all the same
    # (stack.py test mcp reads what the real service wrote)
    log = "\n".join(r.getMessage() for r in caplog.records if not r.name.startswith(("httpx", "httpcore", "uvicorn.access")))
    assert "connection 1 created" in log and "ALERT" in log
    for name, secret in {"typed": typed, "cookie": cookie, "state": s.state, "code": code, "verifier": s.verifier,
                         "challenge": s.params["code_challenge"], **tokens, **{"new " + k: v for k, v in second.items()}}.items():
        if isinstance(secret, str) and len(secret) >= 8 and secret != "activities:read":
            assert secret not in log, name
            assert hash_token(secret) not in log, name


def test_requests_per_address(service, monkeypatch):
    """Everything counts, before any work, and other addresses aren't concerned."""
    monkeypatch.setattr(OAuthService, "REQUESTS", (3, 60))
    path = f"{service.address}/.well-known/oauth-authorization-server"
    assert [httpx2.get(path).status_code for _ in range(3)] == [200] * 3
    refused = httpx2.get(path)
    assert refused.status_code == 429 and refused.headers["retry-after"] == "30"
