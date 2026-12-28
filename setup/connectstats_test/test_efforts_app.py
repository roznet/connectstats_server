"""The app's best efforts over HTTP (api/connectstats/efforts*.php), with the stack's own worker.
The rules in detail: setup/test_efforts_app_db.php.

Part of `test.py full`. Users 990227 and 990228 are invented, deleted before and after.
"""

import json
import os
import time

from .client import ConnectStatsClient, Response
from .config import Config
from .runner import TestSuite
from .test_mcp_app import App

MAIN, OTHER = 990227, 990228
IDS = f"{MAIN},{OTHER}"
TABLES = ("efforts_history", "activity_efforts", "activity_metrics", "activity_tracks", "fitsession", "fitfiles", "activities", "backfills",
          "users_usage", "usage", "tokens", "users")
FILE = 990227001
FIT = os.path.join(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))), "docker/dev/mock/garmin/samples/gearstest.fit")


def run(client: ConnectStatsClient, config: Config, suite: TestSuite) -> None:
    def rows(query: str) -> list[tuple]:
        with config.db_connection() as conn:
            cursor = conn.cursor()
            cursor.execute(query)
            return cursor.fetchall()

    def execute(*statements: str | tuple) -> None:
        with config.db_connection() as conn:
            for statement in statements:
                conn.cursor().execute(*(statement if isinstance(statement, tuple) else (statement,)))
            conn.commit()

    def check(name: str, ok: bool, detail: object = "") -> None:
        suite.start_test(name)
        suite.check(bool(ok), f"efforts app: {name}", str(detail)[:1000])

    def said(r: Response) -> tuple:
        # The body and nothing else: the client would ignore a text after the JSON
        try:
            return r.status, json.loads(r.body)
        except ValueError:
            return r.status, r.body

    def refused(r: Response, status: int, error: str) -> bool:
        return said(r) == (status, {"error": error})

    def clean() -> None:
        execute(*(f"DELETE FROM `{t}` WHERE cs_user_id IN ({IDS})" for t in TABLES), f"DELETE FROM assets WHERE asset_id = {FILE}",
                f"DELETE FROM garmin_oauth2 WHERE userId IN ('mcp-app-{MAIN}', 'mcp-app-{OTHER}')")

    clean()
    try:
        execute(*(f"INSERT INTO users (cs_user_id, userId) VALUES ({u}, 'mcp-app-{u}')" for u in (MAIN, OTHER)))
        phone, other = App(client, config, MAIN, "e-phone"), App(client, config, OTHER, "e-other")
        client.clear_token_cache()
        # A file of last month, from before every import had its best efforts
        with open(FIT, "rb") as f:
            execute((f"INSERT INTO assets (asset_id, file_id, tablename, data) VALUES ({FILE}, {FILE}, 'fitfiles', %s)", (f.read(),)))
        execute(f"INSERT INTO activities (cs_user_id, file_id, startTimeInSeconds, summaryId, json) VALUES ({MAIN}, {FILE}, UNIX_TIMESTAMP() - 86400 * 30, 'efforts-app-http', JSON_OBJECT('summaryId', 'efforts-app-http'))",
                f"INSERT INTO fitfiles (file_id, cs_user_id, fileType, asset_id, activity_id) SELECT {FILE}, {MAIN}, 'FIT', {FILE}, activity_id FROM activities WHERE file_id = {FILE}")

        status, none = said(phone.get("efforts"))
        check("never asked", status == 200 and list(none) == ["state", "files_done", "files_total", "data_since", "efforts_version", "reset", "curves", "cursor", "more"]
              and none["state"] == "none" and none["curves"] == [] and none["more"] is False, none)

        # --- who gets in

        by_get = phone.get("efforts_start")
        by_post = phone.post("efforts")
        check("each by its own method", refused(by_get, 405, "method_not_allowed") and refused(by_post, 405, "method_not_allowed"), (said(by_get), said(by_post)))
        wrong = [f(n, b) for b in ("wrong", other.token) for f, n in ((phone.get, "efforts"), (phone.post, "efforts_start"))]
        check("a wrong token, or that of another user, is 401 and starts nothing", all((r.status, r.body) == (401, b"") for r in wrong) and rows(f"SELECT 1 FROM efforts_history WHERE cs_user_id IN ({IDS})") == [],
              [said(r) for r in wrong])
        bad = phone.get("efforts", limit="x")
        check("a wrong limit is refused", refused(bad, 400, "bad_request"), said(bad))
        script = client.request("GET", "api/connectstats/efforts_history.php")
        check("the job can't be run over the web", script.status == 403 and script.body == b"", said(script))
        execute("RENAME TABLE efforts_history TO efforts_history_away")
        try:
            failed = [phone.get("efforts"), phone.post("efforts_start")]
        finally:
            execute("RENAME TABLE efforts_history_away TO efforts_history")
        check("a database failure is 503, never none", all(refused(r, 503, "database") for r in failed), [said(r) for r in failed])

        # --- asked, and calculated by the worker

        path = f"api/connectstats/efforts_start?token_id={phone.token_id}"
        r = said(client.request("POST", path, client._oauth_header(f"{client.base_url}/{path}", phone.token, "s"), {"token_id": str(phone.token_id)}))
        check("asked, also from an older login", r == (200, {"state": "processing", "files_done": 0, "files_total": 1, "data_since": None}), r)
        got = {}
        for _ in range(60):
            got = said(phone.get("efforts", since=none["cursor"], limit=50))[1]
            if got["state"] != "processing":
                break
            time.sleep(0.5)
        curve = (got["curves"] or [{}])[0]
        check("the worker calculates them", got["state"] == "ready" and got["reset"] is True and len(got["curves"]) == 1 and curve["file_id"] == FILE
              and curve["sessions"][0]["power"] == {"points": [], "joined": []} and curve["sessions"][0]["hr"]["points"][0][0] == 60, got)
        found = said(phone.get("search", start=0, limit=5))[1]["activityList"]
        check("with the activity's id in search", [int(a["cs_activity_id"]) for a in found] == [curve["activity_id"]], (curve.get("activity_id"), found))
        again = said(phone.post("efforts_start"))
        check("asked again: ready", again == (200, {"state": "ready", "files_done": None, "files_total": None, "data_since": got["data_since"]}), again)
        check("the cursor goes back as it came", said(phone.get("efforts", since=got["cursor"]))[1]["reset"] is False)
        theirs = said(other.get("efforts"))
        check("another user gets nothing of it", theirs[0] == 200 and theirs[1]["state"] == "not_offered" and theirs[1]["curves"] == [], theirs)
        # Only MAIN is in the stack's efforts_history_allowed_users (docker/dev/config.php)
        r = said(other.post("efforts_start"))
        check("who isn't allowed starts nothing", r == (200, {"state": "not_offered", "files_done": None, "files_total": None, "data_since": None})
              and rows(f"SELECT 1 FROM efforts_history WHERE cs_user_id = {OTHER}") == [], r)
        check("no track, and no session", rows(f"SELECT 1 FROM activity_tracks WHERE cs_user_id = {MAIN}") == [] and rows(f"SELECT 1 FROM fitsession WHERE file_id = {FILE}") == [])

        # --- a new user

        execute(*(f"DELETE FROM `{t}` WHERE cs_user_id = {OTHER}" for t in ("tokens", "users_usage", "usage", "users")))
        login = client.request("POST", "api/connectstats/user_register_oauth2", fields={
            "code": "code.bWNwLWFwcC05OTAyMjg", "code_verifier": "v" * 50, "redirect_uri": "connectstats://oauth2"})  # mcp-app-990228
        new_id = (said(login)[1] or {}).get("cs_user_id") if login.ok else None
        state = rows(f"SELECT history_state, since_ts < UNIX_TIMESTAMP() - 86400 * 80 FROM efforts_history WHERE cs_user_id = {int(new_id or 0)}")
        check("who signs up is ready from the start", state == [("ready", 1)], (said(login), state))
        if new_id:
            execute(*(f"DELETE FROM `{t}` WHERE cs_user_id = {int(new_id)}" for t in TABLES))
    finally:
        clean()
