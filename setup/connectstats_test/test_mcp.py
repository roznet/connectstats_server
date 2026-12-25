"""The MCP sign-in with both real sides: mcp_pair.php and the app's sign-outs (PHP), and the MCP
service over HTTP, on MySQL. What the unit tests can't show: requests really in parallel, access
ending at the next call, and what each MySQL user may do.

Run it with `python3 scripts/ops/stack.py test mcp`, which starts the service with its MySQL users.
Users 990301-990304 are invented, deleted before and after. It runs the scripts that clean up
inactive users and deregister dormant ones on the whole database: local stack only.
"""

import base64
import hashlib
import json
import os
import re
import secrets
import subprocess
import threading
import time
from concurrent.futures import ThreadPoolExecutor
from typing import Callable
from urllib.parse import parse_qs, urlencode, urlsplit

import mysql.connector
import urllib3

from .client import ConnectStatsClient
from .config import Config
from .runner import TestSuite
from .test_mcp_app import App

PROJECT_ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
API = os.path.join(PROJECT_ROOT, "api", "connectstats")
FIT_SAMPLE = os.path.join(PROJECT_ROOT, "docker", "dev", "mock", "garmin", "samples", "gearstest.fit")
STORAGE = "/var/www/data/assets"  # 'save_to_s3_bucket' of docker/dev/config.php
FIT_FILES = range(990301001, 990301007)  # file_id and asset_id of the FIT files made here

CLAUDE_CODE = "https://claude.ai/oauth/claude-code-client-metadata"
CALLBACK = "http://localhost:51234/callback"
CHROME = "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0 Safari/537.36"
MAIN, OTHER, NOT_IN_CONFIG, NOT_IN_SERVICE = 990301, 990302, 990303, 990304
USERS = (MAIN, OTHER, NOT_IN_CONFIG, NOT_IN_SERVICE)
IDS = ",".join(str(u) for u in USERS)
DAY = 86400
PARALLEL = 8


class Stack:
    def __init__(self, client: ConnectStatsClient, config: Config, suite: TestSuite):
        self.app, self.config, self.suite = client, config, suite
        self.public_url = os.environ.get("CS_MCP_PUBLIC_URL", "http://localhost:8090")
        self.address = os.environ.get("CS_MCP_TEST_ADDRESS", "http://mcp:8090")
        self.pool = urllib3.PoolManager(maxsize=PARALLEL, retries=False, timeout=30)
        self.secrets: dict[str, str] = {}  # everything that must be in no log
        self._addresses = 0

    # --- checks and database

    def check(self, name: str, ok: bool, detail: object = "") -> bool:
        self.suite.start_test(name)
        return self.suite.check(bool(ok), name, str(detail)[:1500])

    def rows(self, query: str, params: tuple = ()) -> list[tuple]:
        with self.config.db_connection() as conn:
            cursor = conn.cursor()
            cursor.execute(query, params)
            return cursor.fetchall()

    def execute(self, query: str, params: tuple = ()) -> None:
        with self.config.db_connection() as conn:
            conn.cursor().execute(query, params)
            conn.commit()

    def keep(self, name: str, secret: str) -> str:
        self.secrets[f"{name} {len(self.secrets)}"] = secret
        return secret

    # --- HTTP

    def new_address(self) -> str:
        """Every browser its own address, through the proxy header the local stack trusts: the
        limits per address must not get in the way."""
        self._addresses += 1
        return f"198.51.100.{self._addresses % 250 + 1}"

    def http(self, method: str, path: str, address: str, headers: dict | None = None, form: dict | None = None,
             body: dict | None = None) -> urllib3.BaseHTTPResponse:
        headers = {"Host": urlsplit(self.public_url).netloc, "User-Agent": CHROME, "X-Forwarded-For": address, **(headers or {})}
        data = None
        if form is not None:
            data, headers["Content-Type"] = urlencode(form), "application/x-www-form-urlencoded"
        elif body is not None:
            data, headers["Content-Type"] = json.dumps(body), "application/json"
        return self.pool.request(method, self.address + path, body=data, headers=headers, redirect=False)

    def call(self, token: str, tool: str = "get_data_overview", **arguments) -> tuple[int, dict | None, str]:
        """(HTTP status, answer, refusal)"""
        r = self.http("POST", "/mcp", "198.51.100.254", {"Authorization": f"Bearer {token}", "Accept": "application/json, text/event-stream"},
                      body={"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": tool, "arguments": arguments}})
        if r.status != 200:
            return r.status, None, r.data.decode()
        result = r.json()["result"]
        text = result["content"][0]["text"]
        return (200, None, text) if result.get("isError") else (200, json.loads(text), "")

    # --- PHP

    def php(self, script: str, *args: str) -> subprocess.CompletedProcess:
        return subprocess.run(["php", script, *args], cwd=API, capture_output=True, text=True, timeout=60)


class Pairing:
    """`mcp_pair.php <user>`, left waiting for its answer."""

    def __init__(self, stack: Stack, user: int = MAIN):
        self.process = subprocess.Popen(["php", "mcp_pair.php", str(user)], cwd=API, stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                        stderr=subprocess.PIPE, text=True, bufsize=0)
        self.output = self._until(r"Code for user \d+: ([A-Z2-9]{4}-[A-Z2-9]{4})\n")
        m = re.search(r": ([A-Z2-9]{4}-[A-Z2-9]{4})\n", self.output)
        self.code = m[1] if m else ""
        if self.code:
            stack.keep("pairing code", self.code)
            stack.keep("pairing code", self.code.replace("-", ""))

    def _until(self, pattern: str) -> str:
        out = ""
        while not re.search(pattern, out):
            c = self.process.stdout.read(1)
            if not c:
                break
            out += c
        return out

    def question(self) -> str:
        """What the user reads before allowing."""
        return self._until(r"Type yes to allow: ")

    def answer(self, text: str) -> None:
        self.process.stdin.write(text + "\n")
        self.process.stdin.flush()

    def end(self) -> tuple[int, str]:
        out, err = self.process.communicate(timeout=30)
        return self.process.returncode, out + err

    def stop(self) -> None:
        self.process.kill()
        self.process.communicate()


class Browser:
    """A sign-in started by Claude Code in one browser."""

    def __init__(self, stack: Stack, scope: str = "activities:read"):
        self.stack, self.address = stack, stack.new_address()
        self.verifier, self.state = stack.keep("verifier", secrets.token_urlsafe(48)), stack.keep("state", secrets.token_urlsafe(24))
        challenge = base64.urlsafe_b64encode(hashlib.sha256(self.verifier.encode()).digest()).decode().rstrip("=")
        r = stack.http("GET", "/authorize?" + urlencode({
            "response_type": "code", "client_id": CLAUDE_CODE, "redirect_uri": CALLBACK, "state": self.state,
            "code_challenge": stack.keep("challenge", challenge), "code_challenge_method": "S256",
            "resource": f"{stack.public_url}/mcp", "scope": scope}), self.address)
        self.started = r.status
        self.cookie = r.headers.get("set-cookie", "").split(";")[0]
        if self.cookie:
            stack.keep("cookie", self.cookie.split("=", 1)[1])

    def page(self) -> urllib3.BaseHTTPResponse:
        return self.stack.http("GET", "/pair", self.address, {"Cookie": self.cookie})

    def csrf(self) -> str:
        return re.search(r'name="csrf" value="([0-9a-f]{64})"', self.page().data.decode())[1]

    def type(self, code: str, csrf: str | None = None) -> int:
        return self.stack.http("POST", "/pair", self.address, {"Cookie": self.cookie},
                               form={"csrf": csrf or self.csrf(), "code": code}).status

    def back(self, r: urllib3.BaseHTTPResponse | None = None) -> dict:
        r = r or self.page()
        query = {k: v[0] for k, v in parse_qs(urlsplit(r.headers.get("location", "")).query).items()}
        if "code" in query:
            self.stack.keep("authorization code", query["code"])
        return query

    def token(self, **form: str) -> urllib3.BaseHTTPResponse:
        r = self.stack.http("POST", "/token", self.address, form={"client_id": CLAUDE_CODE, "resource": f"{self.stack.public_url}/mcp", **form})
        if r.status == 200:
            for kind in ("access_token", "refresh_token"):
                self.stack.keep(kind, r.json()[kind])
        return r

    def exchange(self, code: str) -> urllib3.BaseHTTPResponse:
        return self.token(grant_type="authorization_code", code=code, redirect_uri=CALLBACK, code_verifier=self.verifier)

    def refresh(self, token: str) -> urllib3.BaseHTTPResponse:
        return self.token(grant_type="refresh_token", refresh_token=token)


def at_once(actions: list[Callable]) -> list:
    """Really together: every thread waits for the others."""
    barrier = threading.Barrier(len(actions))

    def one(action: Callable):
        barrier.wait()
        return action()

    with ThreadPoolExecutor(len(actions)) as pool:
        return [f.result() for f in [pool.submit(one, a) for a in actions]]


def allowed(stack: Stack, user: int = MAIN, scope: str = "activities:read") -> tuple[Browser, Pairing]:
    """A browser whose code was typed and allowed, not come back yet."""
    pairing, browser = Pairing(stack, user), Browser(stack, scope)
    browser.type(pairing.code)
    pairing.question()
    pairing.answer("yes")
    for _ in range(100):
        if stack.rows("SELECT 1 FROM mcp_pairings WHERE cs_user_id = %s AND pairing_state = 'allowed'", (user,)):
            break
        time.sleep(0.05)
    return browser, pairing


def connect(stack: Stack, user: int = MAIN, scope: str = "activities:read") -> tuple[Browser, dict]:
    browser, pairing = allowed(stack, user, scope)
    code = browser.back().get("code", "")
    pairing.end()
    return browser, browser.exchange(code).json()


def live(stack: Stack, user: int) -> int:
    return stack.rows("SELECT COUNT(*) FROM mcp_connections WHERE cs_user_id = %s AND revoked_at IS NULL AND expires_at > UNIX_TIMESTAMP()", (user,))[0][0]


def _delete(stack: Stack) -> None:
    stack.execute(f"DELETE FROM mcp_tokens WHERE connection_id IN (SELECT connection_id FROM mcp_connections WHERE cs_user_id IN ({IDS}))")
    for table in ("mcp_connections", "mcp_pairings", "mcp_history", "activity_metrics", "activity_efforts", "activity_tracks", "activities", "health_settings",
                  "health_summaries", "health_daily", "tokens", "users_usage", "users"):
        stack.execute(f"DELETE FROM `{table}` WHERE cs_user_id IN ({IDS})")
    stack.execute("DELETE FROM garmin_oauth2 WHERE userId LIKE 'mcp-stack-%'")
    for table, key in (("fitfiles", "file_id"), ("assets", "asset_id")):
        stack.execute(f"DELETE FROM {table} WHERE {key} BETWEEN %s AND %s", (FIT_FILES[0], FIT_FILES[-1]))


def _users(stack: Stack) -> dict[int, int]:
    """Signed-in users who use the app. @return their token_id"""
    _delete(stack)
    for user in USERS:
        stack.execute("INSERT INTO users (cs_user_id, userId, created_ts) VALUES (%s, %s, '2020-01-01')", (user, f"mcp-stack-{user}"))
        stack.execute("INSERT INTO users_usage (cs_user_id, days, last_ts) VALUES (%s, 1, NOW())", (user,))
        stack.execute("INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret, server_token_hash, created_ts) "
                      "VALUES (%s, %s, %s, %s, %s, '2020-01-01')",
                      (user, f"mcp-stack-{user}", f"mcp-stack-{user}", f"secret-mcp-stack-{user}", hashlib.sha256(str(user).encode()).hexdigest()))
    for i, user in enumerate((MAIN, MAIN, OTHER)):
        activity = {"summaryId": f"mcp-stack-{i}", "startTimeInSeconds": 1790000000 + i * DAY, "startTimeOffsetInSeconds": 3600,
                    "activityType": "RUNNING", "durationInSeconds": 1800, "distanceInMeters": 5000.0}
        stack.execute("INSERT INTO activities (cs_user_id, json, startTimeInSeconds, summaryId, userId) VALUES (%s, %s, %s, %s, %s)",
                      (user, json.dumps(activity), activity["startTimeInSeconds"], activity["summaryId"], f"mcp-stack-{user}"))
    stack.app.clear_token_cache()
    return {u: t for u, t in stack.rows(f"SELECT cs_user_id, token_id FROM tokens WHERE cs_user_id IN ({IDS})")}


def _test_whole_path(stack: Stack) -> None:
    pairing, browser = Pairing(stack), Browser(stack)
    stack.check("sign-in starts", browser.started == 303 and b'name="code"' in browser.page().data, browser.started)
    typed = browser.type(pairing.code.lower())
    question = pairing.question()
    stack.check("the command line shows what is connecting",
                typed == 200 and "Claude Code wants to connect, from Chrome on a Mac, and returns to localhost" in question
                and "activities:read" in question, question)
    stack.check("nothing before the answer", browser.page().status == 200 and live(stack, MAIN) == 0)
    pairing.answer("yes")
    back = {}
    for _ in range(100):
        r = browser.page()
        if r.status == 302:
            back = browser.back(r)
            break
        time.sleep(0.1)
    rc, out = pairing.end()
    stack.check("allowed: back to the client with a code", back.get("state") == browser.state and back.get("iss") == stack.public_url
                and "code" in back and rc == 0 and "Connected" in out, (back.keys(), rc, out))
    r = browser.exchange(back["code"])
    tokens = r.json()
    stack.check("the code gives tokens", r.status == 200 and tokens["scope"] == "activities:read", r.status)
    status, answer, _ = stack.call(tokens["access_token"])
    stack.check("a tool answers with the user's activities", status == 200 and answer["activities"] == 2, (status, answer))
    status, answer, _ = stack.call(tokens["access_token"], "list_activities")
    stack.check("and lists only theirs", status == 200 and answer["total"] == 2, answer)
    status, answer, _ = stack.call(tokens["access_token"], "get_training_summary", period="year")
    stack.check("the summary too", status == 200 and answer is not None, status)
    ids = dict(stack.rows("SELECT summaryId, activity_id FROM activities WHERE summaryId LIKE 'mcp-stack-%'"))
    own, others = (stack.call(tokens["access_token"], "get_activity", activity_id=ids[f"mcp-stack-{i}"]) for i in (0, 2))
    none = stack.call(tokens["access_token"], "get_activity", activity_id=999999999)
    stack.check("own activity by its id", own[1] is not None, own)
    stack.check("another user's activity is one that doesn't exist", others[1] is None
                and others[2].replace(str(ids["mcp-stack-2"]), "N") == none[2].replace("999999999", "N"), (others, none))
    listed = stack.php("mcp_pair.php", "--list", str(MAIN))
    m = re.search(r"#(\d+) user 990301  Claude Code, from Chrome on a Mac  activities:read", listed.stdout)
    stack.check("the command line lists the connection", listed.returncode == 0 and m, listed.stdout)
    ended = stack.php("mcp_pair.php", f"--revoke={m[1] if m else 0}")
    stack.check("and ends it: refused at the next call", ended.returncode == 0 and stack.call(tokens["access_token"])[0] == 401
                and browser.refresh(tokens["refresh_token"]).status == 400, ended.stderr)


def _test_from_the_app(stack: Stack, token_ids: dict[int, int]) -> None:
    """The same with the app's own endpoints, and the queue's worker behind them."""
    def app(method: str, path: str, **fields) -> tuple[int, dict]:
        fields = {"token_id": str(token_ids[MAIN]), **{k: str(v) for k, v in fields.items()}}
        path = f"api/connectstats/{path}" + ("?" + urlencode(fields) if method == "GET" else "")
        r = stack.app.request(method, path, {"Authorization": f"Bearer {MAIN}"}, fields if method == "POST" else None)
        return r.status, r.json_data or {}

    def history() -> str | None:
        return next((s for s, in stack.rows("SELECT history_state FROM mcp_history WHERE cs_user_id = %s", (MAIN,))), None)

    stack.execute("DELETE FROM mcp_history WHERE cs_user_id = %s", (MAIN,))
    _, start = app("POST", "mcp_start", scopes="activities:read")
    stack.keep("pairing code", start["code"])
    browser = Browser(stack)
    browser.type(start["code"])
    status, state = app("GET", "mcp_state")
    stack.check("the app sees what the browser typed", status == 200 and (state["state"], state["client"], state["browser"], state["returns_to"])
                == ("typed", "Claude Code", "Chrome on a Mac", "localhost"), (status, state))
    allow = app("POST", "mcp_answer", pairing_id=start["pairing_id"], allow=1)
    tokens = browser.exchange(browser.back().get("code", "")).json()
    first = stack.call(tokens["access_token"])
    stack.check("allowed in the app: the tools answer, and say the history is being prepared", allow == (200, {"state": "allowed"})
                and first[1] is not None and "still preparing" in first[1].get("history_notice", ""), (allow, first))
    for _ in range(60):
        if history() == "done":
            break
        time.sleep(1)
    last = stack.call(tokens["access_token"])
    stack.check("the queue prepares it, and the notice goes", history() == "done" and last[1] is not None and "history_notice" not in last[1], (history(), last))
    status, listed = app("GET", "mcp_connections")
    mine = [c for c in listed.get("connections", []) if c["client"] == "Claude Code"]
    stack.check("the app lists it as used", status == 200 and len(mine) == 1 and mine[0]["last_used_at"], (status, listed))
    ended = app("POST", "mcp_logout")
    stack.check("logout in the app ends it at the next call", ended == (200, {"status": 1, "ended": 1}) and stack.call(tokens["access_token"])[0] == 401
                and browser.refresh(tokens["refresh_token"]).status == 400, ended)


def _test_health(stack: Stack) -> None:
    """Health from Garmin's push to the tool's answer, and who doesn't get it."""
    both, day = "activities:read health:read", {"start_date": "2026-12-18", "end_date": "2026-12-18"}
    _, tokens = connect(stack, scope=both)
    stack.check("without the user's flag a connection asking for health gets activities only", tokens["scope"] == "activities:read", tokens["scope"])
    stack.execute("INSERT INTO health_settings (cs_user_id, userId, enabled) VALUES (%s, %s, 1), (%s, %s, 1)",
                  (MAIN, f"mcp-stack-{MAIN}", OTHER, f"mcp-stack-{OTHER}"))
    with open(os.path.join(PROJECT_ROOT, "setup", "sample-health-pushes.json")) as f:
        pushes = json.load(f)
    for push in pushes:
        for kind, records in push.items():
            record = {**records[0], "userId": f"mcp-stack-{MAIN}"}
            if kind == "stressDetails":
                record |= {"durationInSeconds": 86400, "timeOffsetBodyBatteryValues": {"0": 20, "25200": 81, "80000": 30}}
            r = stack.app.post_json("api/garmin/health", {kind: [record]})
            if not r.ok:
                stack.check(f"push {kind}", False, r.status)
    old = stack.call(tokens["access_token"], "get_daily_health", **day)
    stack.check("a connection made before the flag still works, and gets no health", old[1] is None and "permission health:read" in old[2]
                and stack.call(tokens["access_token"])[1] is not None, old)
    _, tokens = connect(stack, scope=both)
    status, answer, why = stack.call(tokens["access_token"], "get_daily_health", **day)
    row = answer["days"][0] if answer and answer["days"] else {}
    got = {k: row.get(k) for k in ("date", "night", "day_complete", "sleep_start", "sleep_end", "sleep_min", "sleep_score", "hrv_ms", "respiration_brpm",
                                   "skin_temp_deviation_c", "resting_hr_bpm", "body_battery_high", "body_battery_at_wake", "hrv_7d_avg_ms", "hrv_7d_nights")}
    stack.check("the pushed night, through MySQL", tokens["scope"] == both and got == {
        "date": "2026-12-18", "night": "recorded", "day_complete": True, "sleep_start": "2026-12-17T23:30:00+01:00", "sleep_end": "2026-12-18T07:00:00+01:00",
        "sleep_min": 440, "sleep_score": 84, "hrv_ms": 52, "respiration_brpm": 14.2, "skin_temp_deviation_c": -0.4, "resting_hr_bpm": 49,
        "body_battery_high": 81, "body_battery_at_wake": 81, "hrv_7d_avg_ms": 52.0, "hrv_7d_nights": 1}, (status, got, why))
    _, others = connect(stack, OTHER, both)
    theirs = stack.call(others["access_token"], "get_daily_health", **day)
    stack.check("another user sees none of it", theirs[1] is not None and theirs[1]["days"] == [], theirs)
    stack.execute("UPDATE activities SET file_id = 990301000 WHERE summaryId = 'mcp-stack-0'")
    stack.execute("INSERT INTO activity_metrics (file_id, session_index, cs_user_id, start_time, device, hr_source, sensors, aerobic_te, training_load) "
                  "VALUES (990301000, 0, %s, 1790000000, 'fr965', 'strap', '[{\"type\":\"heart_rate\"}]', 3.1, 120.5)", (MAIN,))
    listed = stack.call(tokens["access_token"], "list_activities")
    first = next((a for a in (listed[1] or {}).get("activities", []) if "hr_source" in a), {})
    stack.check("the list has what the FIT file says", {k: first.get(k) for k in ("device", "hr_source", "sensors", "aerobic_training_effect", "training_load")}
                == {"device": "fr965", "hr_source": "strap", "sensors": ["heart_rate"], "aerobic_training_effect": 3.1, "training_load": 120.5}, listed)
    phone = App(stack.app, stack.config, MAIN, "health-switch")
    r = phone.post("health_switch", enabled=0, confirm="delete")
    stack.check("the user turns health off in the app", (r.status, r.json_data) == (200, {"health": "off"}), r.body)
    off = stack.call(tokens["access_token"], "get_daily_health", **day)
    stack.check("the flag turned off ends it at the next call, activities stay", off[1] is None and "turned off" in off[2]
                and stack.call(tokens["access_token"])[1] is not None, off)
    r = phone.post("health_switch", enabled=1)
    again = stack.call(tokens["access_token"], "get_daily_health", **day)
    stack.check("on again: the old connection has to be allowed health again, activities stay", r.status == 200 and again[1] is None
                and "permission health:read" in again[2] and stack.call(tokens["access_token"])[1] is not None, (r.body, again))
    _, tokens = connect(stack, scope=both)
    stack.check("and has it once the user allowed it", tokens["scope"] == both
                and stack.call(tokens["access_token"], "get_daily_health", **day)[1] is not None, tokens["scope"])
    for user in (MAIN, OTHER):
        stack.php("mcp_pair.php", f"--revoke-user={user}")


def _test_fit_detail(stack: Stack) -> None:
    """Laps from a stored FIT file, through the fit-reader service, and what it refuses."""
    with open(FIT_SAMPLE, "rb") as f:
        fit = f.read()
    stored, others, damaged, garbage, gone, no_asset = FIT_FILES
    path = f"assets/users/{MAIN}/fit/{stored}.fit"
    os.makedirs(os.path.dirname(os.path.join(STORAGE, path)), exist_ok=True)
    with open(os.path.join(STORAGE, path), "wb") as f:
        f.write(fit)
    for file_id, user, where, data in (
            (stored, MAIN, f"s3:{path}", None), (others, OTHER, None, fit), (damaged, MAIN, None, fit[:-500]),
            (garbage, MAIN, None, b"\x0e\x10\x00\x00\x28\x00\x00\x00NOPE" + b"x" * 60), (gone, MAIN, f"s3:assets/users/{MAIN}/fit/gone.fit", None)):
        stack.execute("INSERT INTO assets (asset_id, file_id, tablename, path, data) VALUES (%s, %s, 'fitfiles', %s, %s)", (file_id, file_id, where, data))
        stack.execute("INSERT INTO fitfiles (file_id, asset_id, cs_user_id, fileType) VALUES (%s, %s, %s, 'FIT')", (file_id, file_id, user))
    stack.execute("INSERT INTO fitfiles (file_id, cs_user_id, fileType) VALUES (%s, %s, 'FIT')", (no_asset, MAIN))
    ids = dict(stack.rows("SELECT summaryId, activity_id FROM activities WHERE summaryId LIKE 'mcp-stack-%'"))
    _, tokens = connect(stack)

    def detail(file_id: int | None) -> dict:
        stack.execute("UPDATE activities SET file_id = %s WHERE summaryId = 'mcp-stack-0'", (file_id,))
        _, answer, why = stack.call(tokens["access_token"], "get_activity", activity_id=ids["mcp-stack-0"], include=["laps", "splits", "sets"])
        return answer or {"error": why}

    try:
        got = detail(stored)
        lap = (got.get("laps") or [{}])[0]
        want = {"index": 1, "start_offset_s": 0, "timer_s": 3665.2, "elapsed_s": 3665.2, "distance_km": 16.867, "avg_speed_kmh": 16.57, "max_speed_kmh": 38.8,
                "avg_hr_bpm": 143, "max_hr_bpm": 171, "elevation_gain_m": 238, "elevation_loss_m": 232, "avg_pace": "3:37 /km", "trigger": "session_end"}
        stack.check("the lap of a stored FIT file", len(got.get("laps") or []) == 1 and lap == want, got)
        ride = {"activity_id": ids["mcp-stack-0"]}
        _, streams, why = stack.call(tokens["access_token"], "get_streams", **ride, metrics=["hr", "distance", "altitude"], resolution_s=60)
        s = (streams or {}).get("streams") or {}
        stack.check("streams of the same file", len(s.get("time_s", [])) == 63 and s["time_s"][-1] == 3665 and s["distance_km"][-1] == 16.867
                    and "latitude" not in s and not streams["truncated"], streams or why)
        _, located, why = stack.call(tokens["access_token"], "get_streams", **ride, metrics=["location"], resolution_s=600)
        stack.check("the position only when asked for", ((located or {}).get("streams") or {}).get("latitude", [None])[0] is not None, located or why)
        _, stats, why = stack.call(tokens["access_token"], "get_interval_stats", **ride, intervals=[{"start_s": 0, "end_s": 3665}, {"start_km": 0, "end_km": 5}])
        row, by_distance = ((stats or {}).get("intervals") or [{}, {}])[:2]
        stack.check("an interval as long as the lap has the lap's numbers", (row.get("distance_km"), row.get("avg_hr_bpm"), row.get("max_hr_bpm")) == (16.867, 143, 171)
                    and by_distance.get("distance_km") == 5, stats or why)
        stack.execute("INSERT IGNORE INTO mcp_history (cs_user_id, history_state, started_at, updated_at) VALUES (%s, 'done', 1, UNIX_TIMESTAMP())", (MAIN,))
        stack.php("reprocess_activity_metrics.php", f"--user={MAIN}", "--execute")
        stack.execute("INSERT INTO activity_efforts (file_id, metric, cs_user_id, start_time, efforts_version, points) VALUES (%s, 'hr', %s, 1790172800, 1, '[[60,220,0,0]]')", (others, OTHER))
        _, bests, why = stack.call(tokens["access_token"], "get_best_efforts", metric="hr", activity_id=ids["mcp-stack-0"])
        efforts = (bests or {}).get("best_efforts") or []
        windows = [{"start_s": e["start_s"], "end_s": e["end_s"]} for e in efforts]
        _, stats, _ = stack.call(tokens["access_token"], "get_interval_stats", **ride, intervals=windows or [{"start_s": 0, "end_s": 1}])
        averages = [i.get("avg_hr_bpm") for i in (stats or {}).get("intervals", [])]
        stack.check("best efforts of a real file, and the same averages from the file itself", len(efforts) == 11
                    and all(abs(e["avg_hr_bpm"] - i) <= 1 for e, i in zip(efforts, averages)) and efforts[0]["hr_source"] == "strap", (bests or why, averages))
        _, period, why = stack.call(tokens["access_token"], "get_best_efforts", metric="hr")
        stack.check("over all their activities: never another user's", period is not None and 220 not in [e["avg_hr_bpm"] for e in period["best_efforts"]]
                    and period["activities"]["in_range"] == 2, period or why)
        # The same track for the other user: only a missing filter could find it
        stack.execute("INSERT INTO activity_tracks (file_id, session_index, cs_user_id, start_time, tracks_version, min_lat, max_lat, min_lon, max_lon, points) "
                      "SELECT %s, 0, %s, start_time, tracks_version, min_lat, max_lat, min_lon, max_lon, points FROM activity_tracks WHERE file_id = %s", (others, OTHER, stored))
        _, section, why = stack.call(tokens["access_token"], "find_section_efforts", stretch={**ride, "start_km": 2, "end_km": 5})
        best = ((section or {}).get("passes") or [{}])[0]
        _, stats, _ = stack.call(tokens["access_token"], "get_interval_stats", **ride, intervals=[{"start_s": best.get("start_s", 0), "end_s": best.get("end_s", 1)}])
        same = ((stats or {}).get("intervals") or [{}])[0]
        stack.check("a section of a real file, and the same numbers from the file itself", best.get("rank") == 1 and abs(best["distance_km"] - 3) < 0.02
                    and abs(best["distance_km"] - same["distance_km"]) < 0.02 and abs(best["avg_hr_bpm"] - same["avg_hr_bpm"]) <= 1 and best["has_power"] is False, (section or why, stats))
        stack.check("once each: never another user's", section is not None and {p["activity_id"] for p in section["passes"]} == {ids["mcp-stack-0"]}
                    and len({p["start_s"] for p in section["passes"]}) == len(section["passes"]) and section["activities"]["with_track"] == 1, section or why)
        got = detail(stored)
        stack.check("no split or set in it: empty lists", got.get("splits") == [] and got.get("sets") == [] and "detail_missing" not in got, got)
        for name, file_id, says in (("another user's file", others, "no FIT file"), ("a damaged file", damaged, "is damaged"), ("a file that isn't FIT", garbage, "can't be read"),
                                    ("a file missing from the storage", gone, "right now"), ("a file never downloaded", no_asset, "no FIT file"), ("no file", None, "no FIT file")):
            got = detail(file_id)
            stack.check(f"{name}: says why, and never that there are none", "laps" in got and got["laps"] is None and says in got.get("detail_missing", ""), got)
    finally:
        os.remove(os.path.join(STORAGE, path))
        stack.execute("UPDATE activities SET file_id = NULL WHERE summaryId = 'mcp-stack-0'")
        stack.php("mcp_pair.php", f"--revoke-user={MAIN}")

    reader = os.environ.get("CS_FIT_READER_TEST_ADDRESS", "http://fit-reader:8091")
    secret = {"X-Fit-Reader-Secret": stack.keep("fit reader secret", os.environ["CS_FIT_READER_SECRET"])}
    query = f"/fit?file_id={others}&cs_user_id={OTHER}"

    def ask(method: str, path: str, headers: dict) -> tuple[int, dict]:
        r = stack.pool.request(method, reader + path, headers=headers)
        return r.status, r.json() if r.data and r.headers.get("content-type") == "application/json" else {}

    status, answer = ask("GET", query, secret)
    stack.check("the reader passes on the activity's messages, not the user's profile", status == 200 and set(answer["messages"]) == {"session", "lap"}, (status, list(answer)))
    status, answer = ask("GET", query + "&records=1", secret)
    stack.check("its records without positions, and the timer's events only", status == 200 and "heart_rate" in answer["records"] and "position_lat" not in answer["records"]
                and {e["event"] for e in answer["messages"]["event"]} == {"timer"}, (status, list(answer)))
    asked = {"no secret": ask("GET", query, {})[0], "a wrong one": ask("GET", query, {"X-Fit-Reader-Secret": "x" * 32})[0],
             "no user": ask("GET", f"/fit?file_id={others}", secret)[0], "POST": ask("POST", query, secret)[0], "HEAD": ask("HEAD", query, secret)[0]}
    stack.check("the reader refuses anything else", asked == {"no secret": 403, "a wrong one": 403, "no user": 400, "POST": 400, "HEAD": 400}, asked)
    served = {p: s for p in ("/", "/index.php", "/fit/x", "/prod/api/status/api.php", "/api/status/api.php") if (s := ask("GET", p, secret)[0]) not in (403, 404)}
    stack.check("and serves nothing of the app", not served, served)
    r = stack.pool.request("GET", f"{stack.app.base_url}/docker/fit-reader/index.php{query[4:]}", headers=secret)
    stack.check("the app doesn't serve the reader", r.status in (403, 404), r.status)


def _test_refusals(stack: Stack) -> None:
    pairing, browser = Pairing(stack), Browser(stack)
    browser.type(pairing.code)
    pairing.question()
    pairing.answer("no")
    rc, out = pairing.end()
    stack.check("refused on the command line: access_denied", rc == 1 and browser.back().get("error") == "access_denied" and live(stack, MAIN) == 0, out)

    pairing = Pairing(stack, NOT_IN_CONFIG)
    rc, out = pairing.end()
    stack.check("user not in config.php: no code", rc == 1 and not pairing.code and "not_allowed" in out, out)

    pairing, browser = Pairing(stack, NOT_IN_SERVICE), Browser(stack)
    browser.type(pairing.code)
    rc, out = pairing.end()
    stack.check("user not on the service's list: refused, without asking", rc == 1 and "Type yes" not in out
                and browser.back().get("error") == "access_denied" and live(stack, NOT_IN_SERVICE) == 0, out)

    pairing, browser = Pairing(stack), Browser(stack)
    second = Pairing(stack)
    stack.check("an older code of the user is dead", browser.type(pairing.code) == 400)
    stack.execute("UPDATE mcp_pairings SET expires_at = UNIX_TIMESTAMP() WHERE cs_user_id = %s AND pairing_state = 'waiting'", (MAIN,))
    stack.check("an expired one too", browser.type(second.code) == 400 and second.end()[0] == 1)
    pairing.stop()

    pairing, browser = Pairing(stack), Browser(stack)
    browser.type(pairing.code)
    pairing.question()
    stack.execute("UPDATE mcp_pairings SET expires_at = UNIX_TIMESTAMP() WHERE cs_user_id = %s AND pairing_state = 'typed'", (MAIN,))
    pairing.answer("yes")
    rc, out = pairing.end()
    stack.check("allowed too late", rc == 1 and "too_late" in out and browser.back().get("error") == "access_denied" and live(stack, MAIN) == 0, out)

    r = stack.app._pool.request("GET", f"{stack.app.base_url}/api/connectstats/mcp_pair.php?{MAIN}")
    stack.check("the command line tool is refused over the web", r.status == 403 and not r.data, (r.status, r.data[:100]))
    bad = [stack.php("mcp_pair.php", *a).returncode for a in ([], ["x"], ["--revoke"], ["--revoke=1", "--revoke-all"], ["--revoke-al"], ["--dry-run", "--revoke-all"])]
    stack.check("mistyped options do nothing", bad == [2] * 6, bad)
    stack.check("a fixed token is refused", stack.call("csmcp_" + "x" * 43)[0] == 401)


def _test_parallel(stack: Stack) -> None:
    ok = {"typed": True, "answer": True, "code": True, "refresh": True}
    detail: dict[str, list] = {k: [] for k in ok}
    for _ in range(3):
        # One pairing code, typed in several browsers
        pairing, browsers = Pairing(stack), [Browser(stack) for _ in range(PARALLEL)]
        forms = [b.csrf() for b in browsers]
        got = at_once([lambda b=b, f=f: b.type(pairing.code, f) for b, f in zip(browsers, forms)])
        detail["typed"].append(got)
        ok["typed"] &= sorted(got) == [200] + [400] * (PARALLEL - 1)
        pairing.stop()

        # One allowed pairing, its page loaded several times
        browser, pairing = allowed(stack)
        before = live(stack, MAIN)
        pages = at_once([browser.page] * PARALLEL)
        codes = [c for r in pages if (c := browser.back(r).get("code"))]
        pairing.end()
        detail["answer"].append([r.status for r in pages])
        ok["answer"] &= len(codes) == 1 and live(stack, MAIN) == before + 1

        # One authorization code: one answer at most, and the connection ends
        got = at_once([lambda: browser.exchange(codes[0])] * PARALLEL)
        won = [r.json() for r in got if r.status == 200]
        detail["code"].append([r.status for r in got])
        ok["code"] &= len(won) == 1 and live(stack, MAIN) == before and stack.call(won[0]["access_token"])[0] == 401

        # One refresh token: one answer, and the connection stays (taken for a retry)
        browser, tokens = connect(stack)
        got = at_once([lambda: browser.refresh(tokens["refresh_token"])] * PARALLEL)
        won = [r.json() for r in got if r.status == 200]
        detail["refresh"].append([r.status for r in got])
        ok["refresh"] &= len(won) == 1 and stack.call(won[0]["access_token"])[0] == 200
    stack.check("a pairing code typed in 8 browsers at once: one wins", ok["typed"], detail["typed"])
    stack.check("an answer collected 8 times at once: one connection, one code", ok["answer"], detail["answer"])
    stack.check("an authorization code used 8 times at once: one answer, connection ended", ok["code"], detail["code"])
    stack.check("a refresh token used 8 times at once: one answer, connection kept", ok["refresh"], detail["refresh"])

    # A sign-out while the browser comes back. Both are held at the pairing's row, so they do overlap;
    # whoever gets it first, nothing stays open
    left = []
    for first in ("browser", "sign-out") * 2:
        browser, pairing = allowed(stack, OTHER)
        actions = {"browser": browser.page, "sign-out": lambda: stack.php("mcp_pair.php", f"--revoke-user={OTHER}")}
        with stack.config.db_connection() as holder, ThreadPoolExecutor(2) as pool:
            holder.cursor(buffered=True).execute("SELECT pairing_id FROM mcp_pairings WHERE cs_user_id = %s FOR UPDATE", (OTHER,))
            running = {first: pool.submit(actions.pop(first))}
            time.sleep(0.5)
            (second, action), = actions.items()
            running[second] = pool.submit(action)
            time.sleep(0.5)
            waited = not any(f.done() for f in running.values())
            holder.rollback()
            page, out = running["browser"].result(), running["sign-out"].result()
        pairing.end()
        left.append((first, waited, page.status, out.returncode, live(stack, OTHER)))
    stack.check("ending access while the browser comes back leaves nothing open",
                all(waited and rc == 0 and n == 0 for _, waited, _, rc, n in left), left)


def _test_reuse_and_expiry(stack: Stack) -> None:
    browser, tokens = connect(stack)
    second = browser.refresh(tokens["refresh_token"]).json()
    stack.execute("UPDATE mcp_tokens SET used_at = used_at - 61 WHERE token_hash = %s", (hashlib.sha256(tokens["refresh_token"].encode()).hexdigest(),))
    r = browser.refresh(tokens["refresh_token"])
    stack.check("an old refresh token used later ends the connection", r.status == 400 and stack.call(second["access_token"])[0] == 401
                and browser.refresh(second["refresh_token"]).status == 400, r.status)
    browser, tokens = connect(stack)
    digest = hashlib.sha256(tokens["access_token"].encode()).hexdigest()
    stack.execute("UPDATE mcp_tokens SET expires_at = UNIX_TIMESTAMP() WHERE token_hash = %s", (digest,))
    stack.check("an expired access token", stack.call(tokens["access_token"])[0] == 401)
    tokens = browser.refresh(tokens["refresh_token"]).json()
    stack.check("is renewed", stack.call(tokens["access_token"])[0] == 200)
    stack.execute("UPDATE mcp_connections SET expires_at = UNIX_TIMESTAMP() WHERE cs_user_id = %s", (MAIN,))
    stack.check("an expired connection", stack.call(tokens["access_token"])[0] == 401 and browser.refresh(tokens["refresh_token"]).status == 400)


def _test_pause(stack: Stack, token_ids: dict[int, int]) -> None:
    _, tokens = connect(stack)
    stack.execute("UPDATE users_usage SET last_ts = NOW() - INTERVAL 89 DAY WHERE cs_user_id = %s", (MAIN,))
    stack.check("app used 89 days ago: answers", stack.call(tokens["access_token"])[1] is not None)
    stack.execute("UPDATE users_usage SET last_ts = NOW() - INTERVAL 91 DAY WHERE cs_user_id = %s", (MAIN,))
    first, second = stack.call(tokens["access_token"]), stack.call(tokens["access_token"])
    stack.check("app not used for 90 days: paused, and a call doesn't end it",
                all(r[1] is None and "open ConnectStats" in r[2] for r in (first, second)), (first, second))
    r = stack.app.get(f"api/connectstats/search?token_id={token_ids[MAIN]}&start=0&limit=1", token_id=token_ids[MAIN])
    after = stack.call(tokens["access_token"])
    stack.check("the app's next search ends the pause", r.ok and after[1] is not None, (r.status, after))


def _test_sign_outs(stack: Stack) -> None:
    """Every way out of the app ends the access of that user, and of nobody else."""
    def logout(tokens: dict[int, int]):
        r = stack.app.get(f"api/connectstats/user_disconnect?token_id={tokens[MAIN]}", token_id=tokens[MAIN])
        return r.ok, r.status

    def deregistration(_):
        r = stack.app.post_json("api/garmin/deregistration", {"deregistrations": [{"userId": f"mcp-stack-{MAIN}"}]})
        return r.ok, r.status

    def idle(days: int) -> None:
        stack.execute("UPDATE users_usage SET last_ts = NOW() - INTERVAL %s DAY WHERE cs_user_id = %s", (days, MAIN))

    def dormant(_):
        idle(400)
        r = stack.php("deregister_dormant_users.php", "--execute", "--rate=6000")
        return r.returncode == 0, r.stdout[-500:]

    def inactive(_):
        idle(200)
        r = stack.php("cleanup_inactive_users.php", "--days=180", "--skip-s3", "--skip-optimize")
        return r.returncode == 0, r.stdout[-500:]

    def inactive_without_data(tokens):
        stack.execute("DELETE FROM activities WHERE cs_user_id = %s", (MAIN,))
        return inactive(tokens)

    for name, action, why in (("logout (user_disconnect)", logout, "logout"), ("deregistration by Garmin", deregistration, "deregistered"),
                              ("deregister_dormant_users.php", dormant, "dormant"), ("cleanup_inactive_users.php", inactive, "inactive"),
                              ("cleanup of a user with no data left", inactive_without_data, "inactive")):
        token_ids = _users(stack)
        browser, tokens = connect(stack)
        _, others = connect(stack, OTHER)
        before = stack.call(tokens["access_token"])[0]
        done, detail = action(token_ids)
        got = stack.rows("SELECT revoked_why FROM mcp_connections WHERE cs_user_id = %s", (MAIN,))
        stack.check(f"{name} ends access at the next call", done and before == 200 and stack.call(tokens["access_token"])[0] == 401
                    and browser.refresh(tokens["refresh_token"]).status == 400 and got == [(why,)], (detail, before, got))
        stack.check(f"{name}: the other user's stays", stack.call(others["access_token"])[1] is not None)

    # Naming one OAuth 1.0 token is about that login only
    _users(stack)
    _, tokens = connect(stack)
    stack.execute("INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret) VALUES (%s, %s, 'mcp-stack-old', 's')", (MAIN, f"mcp-stack-{MAIN}"))
    r = stack.app.post_json("api/garmin/deregistration", {"deregistrations": [{"userId": f"mcp-stack-{MAIN}", "userAccessToken": "mcp-stack-old"}]})
    stack.check("a deregistration naming one OAuth 1.0 token keeps the connection", r.ok and stack.call(tokens["access_token"])[1] is not None, r.status)

    r = stack.app.post_json("api/garmin/deregistration", {"deregistrations": [{"userId": f"mcp-stack-{MAIN}", "userAccessToken": "mcp-stack-unknown"}]})
    stack.check("naming a token we don't know ends it", r.ok and stack.call(tokens["access_token"])[0] == 401, r.status)
    _users(stack)
    _, tokens = connect(stack)
    stack.execute("UPDATE tokens SET server_token_hash = NULL WHERE cs_user_id = %s", (MAIN,))
    r = stack.app.post_json("api/garmin/deregistration", {"deregistrations": [{"userAccessToken": f"mcp-stack-{MAIN}"}]})
    stack.check("naming the user's last login ends it", r.ok and stack.call(tokens["access_token"])[0] == 401, r.status)

    # The last two logins at the same time: neither may take the other for a login that stays.
    # Both are held at the user's tokens, so they do overlap
    _users(stack)
    _, tokens = connect(stack)
    stack.execute("UPDATE tokens SET server_token_hash = NULL WHERE cs_user_id = %s", (MAIN,))
    stack.execute("INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret) VALUES (%s, %s, 'mcp-stack-old', 's')", (MAIN, f"mcp-stack-{MAIN}"))
    with stack.config.db_connection() as holder, ThreadPoolExecutor(2) as pool:
        holder.cursor(buffered=True).execute("SELECT token_id FROM tokens WHERE cs_user_id = %s FOR UPDATE", (MAIN,))
        running = [pool.submit(stack.app.post_json, "api/garmin/deregistration", {"deregistrations": [{"userAccessToken": token}]})
                   for token in (f"mcp-stack-{MAIN}", "mcp-stack-old")]
        time.sleep(1)
        waited = not any(f.done() for f in running)
        holder.rollback()
        got = [f.result().status for f in running]
    stack.check("deregistering the user's last two logins at once ends it", waited and got == [200, 200] and stack.call(tokens["access_token"])[0] == 401, (waited, got))

    # If access can't be ended, Garmin must send it again
    _users(stack)
    _, tokens = connect(stack)
    stack.execute("RENAME TABLE mcp_connections TO mcp_connections_away")
    try:
        r = stack.app.post_json("api/garmin/deregistration", {"deregistrations": [{"userId": f"mcp-stack-{MAIN}"}]})
        out = stack.app.get(f"api/connectstats/user_disconnect?token_id={_token_id(stack)}", token_id=_token_id(stack))
        calls = [stack.call(tokens["access_token"])[0], stack.http("GET", "/pair", "198.51.100.253", {"Cookie": "csmcp_login_dev=" + "x" * 43}).status]
    finally:
        stack.execute("RENAME TABLE mcp_connections_away TO mcp_connections")
    kept = stack.rows("SELECT COUNT(*) FROM tokens WHERE cs_user_id = %s AND userAccessTokenSecret IS NOT NULL", (MAIN,))[0][0]
    stack.check("deregistration and logout answer 503 when ending access fails, and change nothing", (r.status, out.status, kept) == (503, 503, 1), (r.status, out.status, kept))
    stack.check("a database failure is an error, not a refusal", calls[0] == 503, calls)
    r = stack.app.post_json("api/garmin/deregistration", {"deregistrations": [{"userId": f"mcp-stack-{MAIN}"}]})
    stack.check("the same deregistration sent again ends it", r.ok and stack.call(tokens["access_token"])[0] == 401, r.status)

    _users(stack)
    a, b = connect(stack)[1], connect(stack, OTHER)[1]
    done = stack.php("mcp_pair.php", "--revoke-all")
    stack.check("--revoke-all ends everyone's", done.returncode == 0 and [stack.call(t["access_token"])[0] for t in (a, b)] == [401, 401], done.stderr)


def _token_id(stack: Stack) -> int:
    return stack.rows("SELECT MIN(token_id) FROM tokens WHERE cs_user_id = %s", (MAIN,))[0][0]


def _test_mysql_users(stack: Stack) -> None:
    """Each of the service's MySQL users is refused everything else."""
    def refused(user: str, password: str, statements: list[str]) -> list[str]:
        """The statements that were NOT refused for lack of a privilege."""
        through = []
        conn = mysql.connector.connect(host=stack.config.db_host, user=user, password=password, database=stack.config.database)
        try:
            for statement in statements:
                cursor = conn.cursor(buffered=True)
                try:
                    cursor.execute(statement)
                    through.append(statement)
                except mysql.connector.Error as e:
                    if e.errno not in (1142, 1143, 1044, 1227, 1370):
                        through.append(f"{statement}: {e.errno}")
                finally:
                    conn.rollback()
        finally:
            conn.close()
        return through

    tools = refused(os.environ.get("CS_MCP_DB_USER") or "connectstats_mcp", os.environ["CS_MCP_DB_PASSWORD"], [
        *(f"SELECT 1 FROM {t} LIMIT 1" for t in ("mcp_tokens", "mcp_connections", "mcp_logins", "mcp_pairings", "mcp_history", "tokens", "garmin_oauth2", "users", "users_usage", "backfills")),
        "SELECT data FROM health_summaries LIMIT 1", "SELECT summary_id FROM health_summaries LIMIT 1", "SELECT userId FROM health_settings LIMIT 1",
        "SELECT weight_g FROM health_daily LIMIT 1", "UPDATE health_settings SET enabled = 1 WHERE cs_user_id = 0",
        "SELECT userAccessToken FROM activities LIMIT 1", "SELECT userId FROM activities LIMIT 1",
        "UPDATE activities SET json = '' WHERE activity_id = 0", "DELETE FROM activities WHERE activity_id = 0", "CREATE TABLE mcp_x (a INT)"])
    stack.check("the tools' MySQL user can read neither sign-ins nor credentials, and write nothing", not tools, tools)
    auth = refused(os.environ.get("CS_MCP_AUTH_DB_USER") or "connectstats_mcp_auth", os.environ["CS_MCP_AUTH_DB_PASSWORD"], [
        *(f"SELECT 1 FROM {t} LIMIT 1" for t in ("activities", "fitsession", "activity_metrics", "tokens", "garmin_oauth2", "users", "health_daily", "health_summaries", "health_settings")),
        "SELECT attempts FROM mcp_history LIMIT 1", "UPDATE mcp_history SET history_state = 'done' WHERE cs_user_id = 0",
        "SELECT status FROM users_usage LIMIT 1", "UPDATE users_usage SET last_ts = NOW() WHERE cs_user_id = 0",
        "INSERT INTO mcp_pairings (cs_user_id, code_hash, scopes, created_at, expires_at) VALUES (1, 'x', 'x', 1, 1)",
        "UPDATE mcp_pairings SET cs_user_id = 1 WHERE pairing_id = 0", "UPDATE mcp_pairings SET scopes = 'x' WHERE pairing_id = 0",
        "UPDATE mcp_connections SET cs_user_id = 1 WHERE connection_id = 0", "UPDATE mcp_connections SET expires_at = 1 WHERE connection_id = 0",
        "UPDATE mcp_connections SET scopes = 'x' WHERE connection_id = 0", "UPDATE mcp_tokens SET expires_at = 1 WHERE token_hash = ''",
        "UPDATE mcp_tokens SET connection_id = 1 WHERE token_hash = ''",
        *(f"DELETE FROM {t} WHERE 1 = 0" for t in ("mcp_pairings", "mcp_logins", "mcp_connections", "mcp_tokens"))])
    fit = refused(os.environ.get("CS_FIT_READER_DB_USER") or "connectstats_fit_reader", os.environ["CS_FIT_READER_DB_PASSWORD"], [
        *(f"SELECT 1 FROM {t} LIMIT 1" for t in ("activities", "fitsession", "tokens", "garmin_oauth2", "users", "health_daily", "mcp_tokens", "assets_s3")),
        "SELECT callbackURL FROM fitfiles LIMIT 1", "SELECT userAccessToken FROM fitfiles LIMIT 1", "UPDATE fitfiles SET cs_user_id = 1 WHERE file_id = 0",
        "UPDATE assets SET data = NULL WHERE asset_id = 0", "DELETE FROM assets WHERE asset_id = 0", "CREATE TABLE fit_x (a INT)"])
    stack.check("the FIT reader's MySQL user can only look up a file", not fit, fit)
    # `status` may not exist: unknown column and forbidden column are then the same answer
    stack.check("the sign-in's MySQL user can't read an activity, nor change whose a connection is", not auth, auth)


def _test_nothing_written(stack: Stack, since: float) -> None:
    """No code, token, cookie or sign-in URL in a log or in the tables that keep requests and errors."""
    texts: dict[str, str] = {}
    for folder, _, files in os.walk("/var/www/log"):
        for name in files:
            path = os.path.join(folder, name)
            if os.path.getmtime(path) >= since:
                with open(path, errors="replace") as f:
                    texts[path] = f.read()
    for (table,) in stack.rows("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() "
                               "AND (table_name LIKE 'error%' OR table_name = 'usage')"):
        texts[table] = repr(stack.rows(f"SELECT * FROM `{table}` ORDER BY 1 DESC LIMIT 2000"))
    everything = {**stack.secrets, **{f"hash of {k}": hashlib.sha256(v.encode()).hexdigest() for k, v in stack.secrets.items()}}
    found = {(name, where) for name, secret in everything.items() for where, text in texts.items() if secret in text}
    stack.check("no code, token or cookie in a log or an error table", len(stack.secrets) > 50 and "usage" in texts and not found,
                (len(stack.secrets), sorted(texts), sorted(found)[:10]))
    stored = "".join(repr(stack.rows(f"SELECT * FROM {t}")) for t in ("mcp_pairings", "mcp_logins", "mcp_connections", "mcp_tokens"))
    # `state` goes back to the client, and the PKCE challenge is public: these two are stored as they are
    clear = [k for k, v in stack.secrets.items() if v in stored and not k.startswith(("state", "challenge"))]
    stack.check("only hashes in the tables", not clear, clear[:10])


def run(client: ConnectStatsClient, config: Config, suite: TestSuite) -> None:
    stack, since = Stack(client, config, suite), time.time()
    if not stack.rows("SHOW TABLES LIKE 'dev'"):
        stack.check("local database (`dev` table)", False, "never run this on a real database")
        return
    try:
        health = stack.pool.request("GET", f"{stack.address}/health").status
    except urllib3.exceptions.HTTPError as e:
        health = type(e).__name__
    if not stack.check("the MCP service answers", health == 200, f"{health}: start it with scripts/ops/stack.py test mcp"):
        return
    try:
        token_ids = _users(stack)
        _test_mysql_users(stack)
        _test_whole_path(stack)
        _test_from_the_app(stack, token_ids)
        _test_health(stack)
        _test_fit_detail(stack)
        _test_refusals(stack)
        _test_parallel(stack)
        _test_reuse_and_expiry(stack)
        _test_pause(stack, token_ids)
        _test_sign_outs(stack)
        _test_nothing_written(stack, since)
    finally:
        _delete(stack)
        stack.execute("DELETE FROM mcp_logins WHERE created_at >= %s", (int(since) - 5,))
