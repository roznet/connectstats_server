"""The app's health endpoints over HTTP (api/connectstats/health_*.php) and the `health` field of
search, validateuser and the login. The rules in detail: setup/test_health_app_db.php.

Part of `test.py full`. Users 990306 and 990307 are offered health in the dev config, 990308 isn't.
Invented, deleted before and after.
"""

import base64
import json
import os
import time

from .client import ConnectStatsClient, Response
from .config import Config
from .runner import TestSuite
from .test_mcp_app import App

MAIN, OTHER, OFF_LIST = 990306, 990307, 990308
IDS = f"{MAIN},{OTHER},{OFF_LIST}"
TABLES = ("health_summaries", "health_daily", "health_settings", "backfills", "users_usage", "usage", "tokens", "users")
SAMPLES = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "sample-health-pushes.json")
DAY = {"date": "2026-12-18"}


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
        suite.check(bool(ok), f"health app: {name}", str(detail)[:1000])

    def said(r: Response) -> tuple:
        # The body and nothing else: the client would ignore a text after the JSON
        try:
            return r.status, json.loads(r.body)
        except ValueError:
            return r.status, r.body

    def refused(r: Response, status: int, error: str) -> bool:
        return said(r) == (status, {"error": error})

    def push(user: int, **changes) -> None:
        with open(SAMPLES) as f:
            for sample in json.load(f):
                for kind, records in sample.items():
                    client.post_json("api/garmin/health", {kind: [{**records[0], "userId": f"mcp-app-{user}", **changes.get(kind, {})}]})

    def stored(user: int) -> tuple:
        return tuple(rows(f"SELECT COUNT(*) FROM {t} WHERE cs_user_id = {user}")[0][0] for t in ("health_summaries", "health_daily"))

    def fields(app: App) -> list:
        """`health` in every answer that may have it, None when absent."""
        got = [app.get("validateuser"), app.get("search", start=0, limit=1), app.get("search", after_activity_id=0)]
        return [said(r)[1].get("health") if r.ok else r.status for r in got]

    def clean() -> None:
        execute(*(f"DELETE FROM `{t}` WHERE cs_user_id IN ({IDS})" for t in TABLES),
                "DELETE FROM garmin_oauth2 WHERE userId IN (" + ",".join(f"'mcp-app-{u}'" for u in (MAIN, OTHER, OFF_LIST)) + ")")

    clean()
    try:
        for user in (MAIN, OTHER, OFF_LIST):
            execute(f"INSERT INTO users (cs_user_id, userId) VALUES ({user}, 'mcp-app-{user}')")
        phone, tablet = App(client, config, MAIN, "h-phone"), App(client, config, MAIN, "h-tablet")
        other, off_list = App(client, config, OTHER, "h-other"), App(client, config, OFF_LIST, "h-off")
        client.clear_token_cache()

        # --- off

        check("offered: off", fields(phone) == ["off"] * 3, fields(phone))
        check("not offered: no field", fields(off_list) == [None] * 3, fields(off_list))
        old = off_list.get("search", start=0, limit=1)
        check("and the answer is as before", said(old) == (200, {"activityList": [], "paging": {"total": 0, "start": 0, "limit": 1, "max_activity_id": 0}}), said(old))
        off = [a.get(n, **f) for a in (phone, off_list) for n, f in (("health_days", {}), ("health_day", DAY))]
        check("off is an answer of its own", all(refused(r, 403, "health_off") for r in off), [said(r) for r in off])
        no = off_list.post("health_switch", enabled=1)
        check("who isn't offered it can't turn it on", refused(no, 403, "not_allowed") and rows(f"SELECT * FROM health_settings WHERE cs_user_id = {OFF_LIST}") == [], said(no))

        # --- on

        unclear = [phone.post("health_switch", **f) for f in ({}, {"enabled": "yes"}, {"enabled": ""}, {"enabled": "on"})]
        check("an unclear answer changes nothing", all(refused(r, 400, "bad_request") for r in unclear) and fields(phone)[0] == "off", [said(r) for r in unclear])
        by_get = phone.get("health_switch", enabled=1)
        check("nor does a GET", refused(by_get, 405, "method_not_allowed") and fields(phone)[0] == "off", said(by_get))
        path = f"api/connectstats/health_switch?token_id={phone.token_id}"
        signed = client.request("POST", path, client._oauth_header(f"{client.base_url}/{path}", phone.token, "s"), {"token_id": str(phone.token_id), "enabled": "1"})
        check("an OAuth 1.0 login has to log in again to change it", refused(signed, 403, "login_needed") and fields(phone)[0] == "off", said(signed))
        r = phone.post("health_switch", enabled=1)
        check("on, without Garmin's permission", said(r) == (200, {"health": "needs_permission"}) and fields(tablet) == ["needs_permission"] * 3, said(r))
        check("the consent says it came from the app", rows(f"SELECT enabled, source, enabled_ts IS NOT NULL FROM health_settings WHERE cs_user_id = {MAIN}") == [(1, "app", 1)])
        # A token of the mock: it answers what the user allows
        token = base64.urlsafe_b64encode(f"mcp-app-{MAIN}".encode()).decode().rstrip("=")
        execute(f"INSERT INTO garmin_oauth2 (userId, access_token, refresh_token, access_expires_ts, refresh_expires_ts, permissions) "
                f"VALUES ('mcp-app-{MAIN}', 'at.{token}.x', 'rt.{token}.x', 4000000000, 4000000000, '[\"HEALTH_EXPORT\"]')")
        check("with it", fields(phone) == ["on"] * 3, fields(phone))
        told = [said(phone.get(n, **f))[1].get("health_history") for n, f in (("validateuser", {}), ("search", {"start": 0, "limit": 1}), ("search", {"after_activity_id": 0}))]
        check("without historical data, every answer says so", told == ["needs_permission"] * 3, told)
        execute(f"UPDATE garmin_oauth2 SET permissions = NULL WHERE userId = 'mcp-app-{MAIN}'")
        check("permissions never read: a login is needed", fields(phone) == ["needs_permission"] * 3, fields(phone))
        r = phone.post("health_switch", enabled=1)
        check("turning it on asks Garmin what is allowed, then for the month", said(r) == (200, {"health": "on"}) and fields(phone) == ["on"] * 3
              and rows(f"SELECT COUNT(*) FROM backfills WHERE cs_user_id = {MAIN} AND kind LIKE 'h\\_%'") == [(9,)], said(r))
        empty = said(phone.get("health_days"))
        check("nothing received yet: an empty list", empty[0] == 200 and {k: empty[1][k] for k in ("days", "recent", "data_since", "more")}
              == {"days": [], "recent": [], "data_since": None, "more": False}, empty)

        # --- the data

        execute(f"INSERT INTO health_settings (cs_user_id, userId, enabled) VALUES ({OTHER}, 'mcp-app-{OTHER}', 1)")
        push(MAIN)
        push(OTHER, dailies={"steps": 777, "calendarDate": "2026-12-17"})
        status, days = said(phone.get("health_days"))
        row = days["days"][0] if status == 200 and days["days"] else {}
        check("a day", status == 200 and set(days) == {"reset", "days", "recent", "data_since", "watch_synced_until_ts", "cursor", "more"} and len(days["days"]) == 1
              and row == {"date": "2026-12-18", "night": "recorded", "day_complete": True, "sleep_start_ts": 1797546600, "sleep_end_ts": 1797573600,
                          "sleep_utc_offset_s": 3600, "sleep_s": 26400, "deep_s": 5400, "light_s": 15600, "rem_s": 5400, "awake_s": 600, "nap_s": 0,
                          "sleep_score": 84, "sleep_quality": "GOOD", "hrv_ms": 52, "respiration_brpm": 14.2, "skin_temp_deviation_c": -0.4,
                          "spo2_avg_pct": 94, "spo2_min_pct": 93, "resting_hr_bpm": 49, "steps": 9120, "stress_avg": 28,
                          "body_battery_high": 55, "body_battery_low": 55, "body_battery_at_wake": None}, days)
        check("the cursor goes back as it came", said(phone.get("health_days", since=days["cursor"], limit=5))[1]["reset"] is False)
        status, day = said(tablet.get("health_day", **DAY))
        check("its detail, on another device", status == 200 and set(day) == {"day", "day_start_ts", "day_utc_offset_s", "day_data_until_ts", "sleep_stages", "body_battery", "hrv_ms"}
              and day["day"] == row and day["body_battery"] == [[1797548400, 55]] and len(day["sleep_stages"]) == 4 and day["hrv_ms"] == [[1797546900, 48], [1797547200, 55]], day)
        path = f"api/connectstats/health_day?token_id={phone.token_id}&date=2026-12-18"
        signed = client.request("GET", path, client._oauth_header(f"{client.base_url}/{path}", phone.token, "s"))
        check("an older login reads too", said(signed) == (200, day), said(signed))
        theirs = said(other.get("health_days"))
        check("another user gets their own", {d["date"]: d["steps"] for d in theirs[1]["days"]} == {"2026-12-17": 777, "2026-12-18": None}, theirs)
        bad = [phone.get("health_day", **f) for f in ({}, {"date": ""}, {"date": "18/12/2026"}, {"date": "2026-02-30"})] + [phone.get("health_days", limit="x")]
        check("a wrong date or limit is refused", all(refused(r, 400, "bad_request") for r in bad), [said(r) for r in bad])

        # --- who gets in

        calls = {"health_days": ("GET", {}), "health_day": ("GET", DAY), "health_switch": ("POST", {"enabled": 0, "confirm": "delete"})}

        def every(app: App, bearer: str | None = None) -> list[Response]:
            return [(app.get if m == "GET" else app.post)(n, bearer, **f) for n, (m, f) in calls.items()]

        for name, bearer in (("a wrong token", "wrong"), ("another user's token", other.token)):
            got = every(phone, bearer)
            check(f"{name} is 401 and changes nothing", all((r.status, r.body) == (401, b"") for r in got) and stored(MAIN) == (9, 1), [said(r) for r in got])
        execute(f"UPDATE tokens SET server_token_hash = NULL WHERE token_id = {tablet.token_id}")
        got = every(tablet)
        check("so is a login that was ended", all((r.status, r.body) == (401, b"") for r in got) and stored(MAIN) == (9, 1), [said(r) for r in got])

        execute("RENAME TABLE health_daily TO health_daily_away")
        try:
            failed = every(phone)
        finally:
            execute("RENAME TABLE health_daily_away TO health_daily")
        check("a database failure is 503, and deletes nothing", all(refused(r, 503, "database") for r in failed) and stored(MAIN) == (9, 1) and fields(phone)[0] == "on", [said(r) for r in failed])

        # --- off, and on again

        r = phone.post("health_switch", enabled=0)
        hidden = [phone.get("health_days"), phone.get("health_day", **DAY)]
        check("off keeps the data, and nobody can read it", said(r) == (200, {"health": "off"}) and stored(MAIN) == (9, 1) and fields(phone) == ["off"] * 3
              and all(refused(h, 403, "health_off") for h in hidden), [said(x) for x in (r, *hidden)])
        push(MAIN, dailies={"steps": 1})
        time.sleep(1.1)  # a consent is told from the one before by its second
        r = phone.post("health_switch", enabled=1)
        back = said(phone.get("health_days", since=days["cursor"]))
        check("on again: it is all there, and a phone starts from the first day", said(r) == (200, {"health": "on"}) and back[1]["reset"] is True and back[1]["days"] == [row], back)
        execute(f"INSERT INTO health_settings (cs_user_id, userId, enabled) VALUES ({OFF_LIST}, 'mcp-app-{OFF_LIST}', 1)")
        push(OFF_LIST)
        got = [said(off_list.post("health_switch", **f)) for f in ({"enabled": 0}, {"enabled": 1}, {"enabled": 0, "confirm": "delete"})]
        check("who isn't offered it any more can turn it off and delete it, not turn it on", got[:2] == [(200, {"health": "off"}), (403, {"error": "not_allowed"})]
              and got[2] == (200, {"health": "off"}) and stored(OFF_LIST) == (0, 0) and fields(off_list) == [None] * 3, got)
        unsure = [phone.post("health_switch", enabled=0, **f) for f in ({"confirm": "1"}, {"confirm": "yes"})]
        check("deleting needs the exact confirmation", all(refused(r, 400, "confirmation_needed") for r in unsure) and stored(MAIN) == (9, 1) and fields(phone)[0] == "on", [said(r) for r in unsure])
        r = phone.post("health_switch", enabled=0, confirm="delete")
        check("delete turns it off and deletes all of the user's health", said(r) == (200, {"health": "off"}) and stored(MAIN) == (0, 0) and stored(OTHER) == (9, 2) and fields(phone) == ["off"] * 3, said(r))
        push(MAIN)
        check("what Garmin still sends isn't stored", stored(MAIN) == (0, 0))
        r = other.post("health_switch", enabled=1)
        r = phone.post("health_switch", enabled=1)
        push(MAIN)
        again = said(phone.get("health_days", since=days["cursor"]))
        check("on again", said(r) == (200, {"health": "on"}) and [d["date"] for d in again[1]["days"]] == ["2026-12-18"], again)

        # --- the login

        login = client.request("POST", "api/connectstats/user_register_oauth2", fields={
            "code": "code.bWNwLWFwcC05OTAzMDY", "code_verifier": "v" * 50, "redirect_uri": "connectstats://oauth2"})  # mcp-app-990306
        asked = rows(f"SELECT COUNT(*) FROM backfills WHERE cs_user_id = {MAIN} AND kind LIKE 'h\\_%'")
        check("a login that grants it says on, and Garmin is asked for the history", login.ok and said(login)[1]["cs_user_id"] == MAIN
              and said(login)[1].get("health") == "on" and asked == [(9,)], (said(login), asked))

        kept = json.dumps([rows(f"SELECT * FROM `{t}` ORDER BY 1 DESC LIMIT 200") for t, in rows(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND (table_name LIKE 'error%' OR table_name = 'usage')")], default=str)
        check("no health value in a table that keeps errors or requests", "9120" not in kept and "sleepLevelsMap" not in kept and "restingHeartRate" not in kept)
    finally:
        clean()
