"""Deleting one user (connectstats/delete_user.php): the gates, that nothing of theirs is left, and that
nothing of anyone else changes. Own users only (Garmin userIds "erase-*"), part of full."""

import base64
import json
import os
import re
import subprocess
import tempfile

from .client import ConnectStatsClient
from .config import Config
from .runner import TestSuite
from . import test_account_deletion

STORE = "/var/www/data/assets"  # save_to_s3_bucket of docker/dev/config.php
SCRIPT = "delete_user.php"


def run(client: ConnectStatsClient, config: Config, suite: TestSuite, api_dir: str) -> None:
    def check(name: str, ok: bool, details: object = "") -> None:
        suite.start_test(f"delete user: {name}")
        suite.check(bool(ok), f"delete user: {name}", str(details)[-1500:])

    def sql(query: str, params: tuple = ()) -> list:
        with config.db_connection() as conn:
            cursor = conn.cursor()
            cursor.execute(query, params)
            rows = cursor.fetchall() if cursor.with_rows else [(cursor.lastrowid,)]
            conn.commit()
            return rows

    def script(*args: object, php: tuple = ()) -> tuple[int, str]:
        r = subprocess.run(["php", *php, SCRIPT, *map(str, args)], cwd=os.path.join(api_dir, "connectstats"),
                           capture_output=True, text=True, timeout=120)
        return r.returncode, r.stdout + r.stderr

    def code(user: int) -> str:
        found = re.search(r"--confirm=([0-9a-f]+)", script(user)[1])
        return found.group(1) if found else "none"

    def login(garmin_id: str) -> int:
        encoded = base64.urlsafe_b64encode(garmin_id.encode()).decode().rstrip("=")
        r = client.request("POST", "api/connectstats/user_register_oauth2", fields={
            "code": f"code.{encoded}", "code_verifier": "v" * 64, "redirect_uri": "connectstats://oauth"})
        return int((r.json_data or {}).get("cs_user_id") or 0)

    def seed(user: int, garmin_id: str) -> str:
        """A row in every table with a user's data. Returns the stored file."""
        file_id = sql("INSERT INTO fitfiles (cs_user_id, userId, summaryId, fileType, startTimeInSeconds) VALUES (%s, %s, %s, 'FIT', 1700000000)",
                      (user, garmin_id, f"{garmin_id}-1"))[0][0]
        # Not linked to the user: a push that arrived without a known login
        sql("INSERT INTO fitfiles (userId, summaryId, fileType) VALUES (%s, %s, 'FIT')", (garmin_id, f"{garmin_id}-2"))
        activity = sql("INSERT INTO activities (cs_user_id, userId, file_id, summaryId, startTimeInSeconds, json) VALUES (%s, %s, %s, %s, 1700000000, '{}')",
                       (user, garmin_id, file_id, f"{garmin_id}-1"))[0][0]
        path = f"assets/users/{user}/fit/{file_id}.fit"
        os.makedirs(os.path.dirname(f"{STORE}/{path}"), exist_ok=True)
        with open(f"{STORE}/{path}", "w") as f:
            f.write("track")
        asset = sql("INSERT INTO assets (file_id, tablename, path) VALUES (%s, 'fitfiles', %s)", (file_id, f"s3:{path}"))[0][0]
        sql("UPDATE fitfiles SET asset_id = %s, activity_id = %s WHERE file_id = %s", (asset, activity, file_id))
        pairing = sql("INSERT INTO mcp_pairings (cs_user_id, code_hash, scopes, pairing_state, login_id, created_at, expires_at) "
                      "VALUES (%s, SHA2(%s, 256), 'activities:read', 'used', %s, 1, 1)", (user, garmin_id, 960000000 + user))[0][0]
        connection = sql("INSERT INTO mcp_connections (cs_user_id, pairing_id, client_id, client_name, browser, scopes, created_at, expires_at) "
                         "VALUES (%s, %s, 'c', 'Claude', 'b', 'activities:read', 1, 4000000000)", (user, pairing))[0][0]
        for query, params in (
            ("INSERT INTO fitsession (file_id, cs_user_id, json) VALUES (%s, %s, '{}')", (file_id, user)),
            ("INSERT INTO weather (file_id, cs_user_id, json) VALUES (%s, %s, '{}')", (file_id, user)),
            ("INSERT INTO activity_metrics (file_id, session_index, cs_user_id) VALUES (%s, 0, %s)", (file_id, user)),
            ("INSERT INTO activity_efforts (file_id, metric, cs_user_id, efforts_version) VALUES (%s, 'hr', %s, 1)", (file_id, user)),
            ("INSERT INTO activity_tracks (file_id, cs_user_id, tracks_version, points) VALUES (%s, %s, 1, 'x')", (file_id, user)),
            ("INSERT INTO cache_activities_map (activity_id, cache_id) VALUES (%s, 1)", (activity,)),
            ("INSERT INTO cache_fitfiles_map (file_id, cache_id) VALUES (%s, 1)", (file_id,)),
            ("INSERT INTO notifications_activities (activity_id, notification_id) VALUES (%s, 1)", (activity,)),
            ("INSERT INTO notifications (device_token, cs_user_id) VALUES (%s, %s)", (f"dev-{user}", user)),
            ("INSERT INTO notifications_devices (device_token, cs_user_id) VALUES (%s, %s)", (f"dev-{user}", user)),
            ("INSERT INTO `usage` (cs_user_id, status) VALUES (%s, 1)", (user,)),
            ("INSERT INTO mcp_history (cs_user_id, started_at, updated_at) VALUES (%s, 1, 1)", (user,)),
            ("INSERT IGNORE INTO efforts_history (cs_user_id, since_ts, efforts_version, created_at, requested_at, updated_at, used_at) VALUES (%s, 1, 1, 1, 1, 1, 1)", (user,)),
            ("INSERT INTO mcp_tokens (token_hash, kind, connection_id, scopes, resource, created_at, expires_at) "
             "VALUES (SHA2(%s, 256), 'refresh', %s, 'activities:read', 'r', 1, 4000000000)", (garmin_id, connection)),
            ("INSERT INTO mcp_logins (login_id, browser_hash, step, client_id, client_name, browser, redirect_uri, oauth_state, code_challenge, scopes, created_at, expires_at) "
             "VALUES (%s, SHA2(%s, 256), 'done', 'c', 'Claude', 'b', 'u', 's', 'h', 'activities:read', 1, 1)", (960000000 + user, garmin_id)),
            ("INSERT INTO health_settings (cs_user_id, userId, enabled, source) VALUES (%s, %s, 1, 'app')", (user, garmin_id)),
            ("INSERT INTO health_daily (cs_user_id, calendar_date) VALUES (%s, '2026-12-01')", (user,)),
            ("INSERT INTO health_summaries (cs_user_id, type, start_ts, calendar_date) VALUES (%s, 'sleeps', 1, '2026-12-01')", (user,)),
            ("INSERT INTO error_users (json, message) VALUES (%s, 'x')", (json.dumps({"userId": garmin_id}),)),
        ):
            sql(query, params)
        return f"{STORE}/{path}"

    # Tables without a user column are read whole: only this test's rows change in them
    whole = ("mcp_tokens", "mcp_logins", "assets", "cache_activities_map", "cache_fitfiles_map", "notifications_activities")

    def rows_of(user: int, garmin_id: str) -> dict:
        """Every row with the user in a column, in every table, whatever delete_user.php knows of."""
        found = {}
        for table, columns in sql("SELECT c.table_name, GROUP_CONCAT(c.column_name) FROM information_schema.columns c "
                                  "WHERE c.table_schema = DATABASE() AND c.column_name IN ('cs_user_id', 'userId') GROUP BY c.table_name"):
            where = " OR ".join(f"cs_user_id = {user}" if c == "cs_user_id" else f"userId = '{garmin_id}'" for c in columns.split(","))
            found[table] = sorted(map(str, sql(f"SELECT * FROM `{table}` WHERE {where}")))
        found["error_users"] = sql("SELECT json FROM error_users WHERE json LIKE %s", (f'%"{garmin_id}"%',))
        return {t: r for t, r in found.items() if r}

    def sizes() -> dict:
        return {t: sql(f"SELECT COUNT(*) FROM {t}")[0][0] for t in whole}

    sql("CREATE TABLE IF NOT EXISTS usage_summary (usage_summary_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, cs_user_id BIGINT UNSIGNED, `day` DATE, "
        "`count` BIGINT UNSIGNED, max_ts TIMESTAMP, min_ts TIMESTAMP)")

    gone, stays = login("erase-gone"), login("erase-stays")
    # The worker is asking for their backfills since the login: rows that nothing changes meanwhile
    sql("DELETE FROM backfills WHERE cs_user_id IN (%s, %s)", (gone, stays))
    sql("INSERT INTO backfills (cs_user_id, userId, kind, seq, start_ts, end_ts, status) VALUES (%s, 'erase-gone', 'initial', 0, 1, 2, 'requested'), "
        "(%s, 'erase-stays', 'initial', 0, 1, 2, 'requested')", (gone, stays))
    files = seed(gone, "erase-gone"), seed(stays, "erase-stays")
    sql("INSERT INTO usage_summary (cs_user_id, `count`) VALUES (%s, 1), (%s, 1)", (gone, stays))
    entry = {"summaryId": "1", "distance": 5.0, "extra": {}}
    shared = json.dumps({"activities": [{"userId": "erase-gone", **entry}, {"userId": "erase-stays", **entry}]}, separators=(",", ":"))
    alone = json.dumps({"activities": [{"userId": "erase-gone", **entry}]}, separators=(",", ":"))
    shared_id = sql("INSERT INTO cache_activities (json, ts) VALUES (%s, '2026-01-02 03:04:05')", (shared,))[0][0]
    alone_id = sql("INSERT INTO cache_fitfiles (json) VALUES (%s)", (alone,))[0][0]
    before, before_sizes = rows_of(gone, "erase-gone"), sizes()
    other = rows_of(stays, "erase-stays")
    check("the test covers every table that has a user", len(before) >= 20 and set(before) == set(other), (sorted(before), sorted(other)))

    # The gates
    rc, out = script(gone)
    confirm = code(gone)
    check("without --execute: a report, and no change", rc == 0 and "Nothing was changed" in out and "activity_metrics" in out
          and "assets " in out and "cache_activities" in out and rows_of(gone, "erase-gone") == before and os.path.exists(files[0]), out)
    refused = {"no code": script(gone, "--execute"), "wrong code": script(gone, "--execute", "--confirm=0123456789"),
               "another user's code": script(gone, "--execute", f"--confirm={code(stays)}")}
    check("--execute needs this user's code", all(r[0] == 1 and "No data was deleted" in r[1] for r in refused.values())
          and rows_of(gone, "erase-gone") == before, refused)
    usage = [script(), script(gone, stays), script(gone, "--force"), script("0"), script("all", "--execute"), script(gone, f"--confirm={confirm}")]
    check("one user only, no unknown option", all(r[0] == 2 for r in usage), usage)
    r = client.request("GET", f"api/connectstats/delete_user?cs_user_id={gone}")
    r2 = client.request("GET", f"api/connectstats/delete_user.php?{gone}+--execute+--confirm={confirm}")
    check("refused over the web", r.status == 403 and r2.status == 403 and rows_of(gone, "erase-gone") == before, (r.status, r2.status))
    check("an unknown user", script(99999999)[0] == 1)
    smoke = sql("SELECT cs_user_id FROM users WHERE userId = 'cs-smoke-test'")
    check("not the smoke account", bool(smoke) and script(smoke[0][0])[0] == 1, smoke)
    mixed = sql("INSERT INTO tokens (cs_user_id, userId, userAccessToken) VALUES (%s, 'erase-stays', 'erase-mixed')", (gone,))[0][0]
    rc, out = script(gone)
    check("not a user whose login points to another one", rc == 1 and "look at them first" in out, out)
    sql("DELETE FROM tokens WHERE token_id = %s", (mixed,))

    config_file = "/etc/connectstats/config.php"
    # It fails halfway, twice, then goes on
    # (the storage taken out of a copy of the config: file permissions don't hold on every Docker mount)
    include_path = subprocess.run(["php", "-r", "echo get_include_path();"], capture_output=True, text=True).stdout
    with tempfile.TemporaryDirectory() as folder:
        with open(f"{folder}/config.php", "w") as f:
            f.write(f"<?php include('{config_file}'); unset($api_config['save_to_s3_bucket']);")
        rc, out = script(gone, "--execute", f"--confirm={confirm}", php=("-d", f"include_path={folder}:{include_path}"))
    left = rows_of(gone, "erase-gone")
    check("a file that can't be deleted stops it, with the rows that lead to it", rc == 1 and "NOT complete" in out
          and "Garmin: disconnected (http 204)" in out and os.path.exists(files[0]) and sizes()["assets"] == before_sizes["assets"]
          and left.get("fitfiles") == before["fitfiles"] and "garmin_oauth2" not in left, (out, sorted(left)))
    sql("RENAME TABLE health_daily TO health_daily_away")
    try:
        rc, out = script(gone, "--execute", f"--confirm={confirm}", "--without-garmin")
    finally:
        sql("RENAME TABLE health_daily_away TO health_daily")
    check("a database failure is reported, and the user can be found again",
          rc == 1 and "NOT complete" in out and "users" in rows_of(gone, "erase-gone"), out)
    rc, out = script(gone, "--execute", f"--confirm={confirm}")
    check("then Garmin can't be told again: stops without the option", rc == 1 and "no Garmin credentials" in out and "users" in rows_of(gone, "erase-gone"), out)
    rc, out = script(gone, "--execute", f"--confirm={confirm}", "--without-garmin")
    check("the last run finishes", rc == 0 and "Done" in out, out)

    # Nothing left, nobody else touched
    check("no row is left in any table", rows_of(gone, "erase-gone") == {}, sorted(rows_of(gone, "erase-gone")))
    after = sizes()
    check("nor in the tables without a user column, one each", {t: before_sizes[t] - after[t] for t in whole} == dict.fromkeys(whole, 1), (before_sizes, after))
    check("the stored file is gone, the other user's isn't", not os.path.exists(files[0]) and os.path.exists(files[1]), files)
    check("the other user has every row as before", rows_of(stays, "erase-stays") == other,
          [t for t, r in other.items() if rows_of(stays, "erase-stays").get(t) != r])
    kept = sql("SELECT json, CAST(ts AS CHAR) FROM cache_activities WHERE cache_id = %s", (shared_id,))
    check("a notification with both users keeps the other's part as it was",
          len(kept) == 1 and kept[0][0] == json.dumps({"activities": [{"userId": "erase-stays", **entry}]}, separators=(",", ":"))
          and kept[0][1].startswith("2026-01-02 03:04:05") and sql("SELECT 1 FROM cache_fitfiles WHERE cache_id = %s", (alone_id,)) == [], kept)
    sql("DELETE FROM cache_activities WHERE cache_id = %s", (shared_id,))
    r = client.post_json("api/garmin/deregistration", {"deregistrations": [{"userId": "erase-gone"}]})
    check("Garmin's deregistration arriving after it is accepted", r.ok and rows_of(gone, "erase-gone") == {}, r.status)
    check("coming back is a new user", login("erase-gone") not in (0, gone))

    # OAuth 1.0, in one go; and Garmin not confirming
    def oauth1(name: str) -> int:
        user = sql("INSERT INTO users (userId) VALUES (%s)", (name,))[0][0]
        for token in (name, f"{name}-2"):
            # docker/dev/mock/garmin/user_registration.php checks the signature with this secret
            sql("INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret) VALUES (%s, %s, %s, %s)", (user, name, token, f"secret-{token}"))
        return user

    old = oauth1("erase-oauth1")
    rc, out = script(old, "--execute", f"--confirm={code(old)}")
    check("an OAuth 1.0 user: every login disconnected", rc == 0 and out.count("disconnected (http 204)") == 2 and rows_of(old, "erase-oauth1") == {}, out)
    dead = oauth1("invalid-erase")
    rc, out = script(dead, "--execute", f"--confirm={code(dead)}")
    check("logins Garmin no longer knows count as disconnected", rc == 0 and rows_of(dead, "invalid-erase") == {}, out)
    busy = oauth1("limited-erase")
    rows = rows_of(busy, "limited-erase")
    rc, out = script(busy, "--execute", f"--confirm={code(busy)}")
    check("Garmin doesn't confirm: nothing is deleted", rc == 1 and "429" in out and "No data was deleted" in out and rows_of(busy, "limited-erase") == rows, out)

    # The same, asked in the app
    test_account_deletion.run(client, config, suite, api_dir, sql, seed, rows_of)

    for name in ("erase-stays", "limited-erase", "erase-gone"):
        for (user,) in sql("SELECT cs_user_id FROM users WHERE userId = %s", (name,)):
            script(user, "--execute", f"--confirm={code(user)}", "--without-garmin")
