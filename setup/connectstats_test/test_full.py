"""Full integration test — destructive (resets the database)."""

import base64
import copy
import hashlib
import json
import os
import subprocess
import time

from .client import ConnectStatsClient, Response
from .config import Config
from .runner import TestSuite
from . import test_bugreport, test_delete_user, test_efforts_app, test_health_app, test_mcp_app, test_queue, test_schema


# __file__ is setup/connectstats_test/test_full.py → up 2 = setup/, up 3 = project root
SETUP_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PROJECT_ROOT = os.path.dirname(SETUP_DIR)


def _load_sample(filename: str) -> dict:
    path = os.path.join(SETUP_DIR, filename)
    with open(path) as f:
        return json.load(f)


def _patch_timestamp(data: dict) -> dict:
    """Replace the sample timestamp with current time."""
    now = int(time.time())
    raw = json.dumps(data)
    raw = raw.replace("1557209607", str(now))
    return json.loads(raw)


def _run_php(script: str, args: list[str], cwd: str, verbose: bool = False) -> bool:
    """Run a PHP script via subprocess. Returns True on success."""
    cmd = ["php", script] + args
    if verbose:
        print(f"    $ {' '.join(cmd)}")
    result = subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, timeout=60)
    if verbose and result.stdout:
        for line in result.stdout.strip().split("\n"):
            print(f"      {line}")
    if result.returncode != 0:
        if verbose and result.stderr:
            for line in result.stderr.strip().split("\n"):
                print(f"      [stderr] {line}")
        return False
    return True


def _db_query(config: Config, query: str, params: tuple = ()) -> list:
    with config.db_connection() as conn:
        cursor = conn.cursor()
        cursor.execute(query, params)
        return cursor.fetchall()


def _db_execute(config: Config, query: str, params: tuple = ()) -> None:
    with config.db_connection() as conn:
        cursor = conn.cursor()
        cursor.execute(query, params)
        conn.commit()


def _wait_for_caches(config: Config, garmin_dir: str, suite: TestSuite, max_wait: int = 15) -> None:
    """Wait for the queue worker to process webhooks, then process what's left by hand."""
    tables = (("cache_activities", "runactivities.php"), ("cache_fitfiles", "runfitfiles.php"))
    for _ in range(max_wait):
        pending = sum(_db_query(config, f"SELECT COUNT(*) FROM {t} WHERE processed_ts IS NULL")[0][0] for t, _s in tables)
        if pending == 0:
            return
        time.sleep(1)
    for table, script in tables:
        for row in _db_query(config, f"SELECT cache_id FROM {table} WHERE processed_ts IS NULL ORDER BY cache_id"):
            _run_php(script, [str(row[0])], garmin_dir, verbose=suite.verbose)


def _test_notifications_without_token(client: ConnectStatsClient, config: Config, suite: TestSuite, garmin_dir: str) -> None:
    now = int(time.time())

    # A newer, deregistered token of the same Garmin user: downloads must not use it
    _db_execute(config,
                "INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret) "
                "SELECT cs_user_id, userId, 'testtoken-dead', NULL FROM tokens WHERE userAccessToken = 'testtoken'")
    cs_user_id, user_id = _db_query(config, "SELECT cs_user_id, userId FROM tokens WHERE userAccessToken = 'testtoken'")[0]

    # Old and new format in one notification, as during the transition
    template = copy.deepcopy(_load_sample("sample-backfill-activities.json")["activities"][0])
    template["startTimeInSeconds"] = now
    new_format = dict(template, summaryId="9000000001", userId=user_id)
    new_format.pop("userAccessToken", None)
    old_format = dict(template, summaryId="9000000002", userId=user_id, userAccessToken="testtoken",
                      startTimeInSeconds=now + 1000)
    unknown_user = dict(new_format, summaryId="9000000003", userId="unknown-garmin-user", startTimeInSeconds=now + 2000)

    suite.start_test("activities without token accepted")
    resp = client.post_json("api/garmin/activities", {"activities": [new_format, old_format, unknown_user]})
    suite.check(resp.ok, "activities without token accepted", f"status={resp.status}")

    # Multi sport: the parent links its children by userId
    # (new summaryIds: the step above already stored these activities, with their token)
    multi = copy.deepcopy(_load_sample("sample-backfill-activities-multi.json"))
    for activity in multi["activities"]:
        activity["userId"] = user_id
        activity.pop("userAccessToken", None)
        activity["summaryId"] = activity["summaryId"].replace("401866", "901866")
        if "parentSummaryId" in activity:
            activity["parentSummaryId"] = activity["parentSummaryId"].replace("401866", "901866")
    # Through the push URL form with the webhook key as last path segment (.htaccess); the dev
    # config sets no garmin_webhook_secret, so any key is accepted: this checks the routing
    suite.start_test("multi sport without token accepted")
    resp = client.post_json("api/garmin/activities/0123456789abcdef", multi)
    suite.check(resp.ok, "multi sport without token accepted", f"status={resp.status}")

    # File with the token parameter Garmin adds to the callback URL
    callback = "http://app/mock/garmin/activity_file.php?id=9000000011&token=callback-token"
    suite.start_test("file without token accepted")
    resp = client.post_json("api/garmin/file", {"file": [{
        "userId": user_id, "summaryId": "9000000011", "fileType": "FIT",
        "callbackURL": callback, "startTimeInSeconds": now,
    }]})
    suite.check(resp.ok, "file without token accepted", f"status={resp.status}")

    _wait_for_caches(config, garmin_dir, suite)

    rows = dict((r[0], r[1]) for r in _db_query(
        config, "SELECT summaryId, cs_user_id FROM activities WHERE summaryId IN ('9000000001','9000000002','9000000003')"))
    suite.start_test("activity without token linked to user")
    suite.check(rows.get("9000000001") == cs_user_id, "activity without token linked to user", f"got {rows}")
    suite.start_test("activity with token linked to user")
    suite.check(rows.get("9000000002") == cs_user_id, "activity with token linked to user", f"got {rows}")
    suite.start_test("activity of unknown user saved, not linked")
    suite.check("9000000003" in rows and rows["9000000003"] is None, "activity of unknown user saved, not linked", f"got {rows}")

    suite.start_test("multi sport child linked to parent without token")
    linked = _db_query(config,
                       "SELECT c.parent_activity_id, p.activity_id FROM activities c, activities p "
                       "WHERE c.summaryId = '9018666913' AND p.summaryId = '9018666911'")
    suite.check(bool(linked) and linked[0][0] == linked[0][1], "multi sport child linked to parent without token", f"got {linked}")

    # The download needs the live token: the mock refuses any other
    suite.start_test("file without token downloaded with live token")
    found = []
    for _ in range(15):
        found = _db_query(config, "SELECT file_id, cs_user_id, asset_id FROM fitfiles WHERE summaryId = '9000000011'")
        if found and found[0][2]:
            break
        time.sleep(1)
    if found and not found[0][2]:
        _run_php("runcallback.php", ["fitfiles", str(found[0][0])], garmin_dir, verbose=suite.verbose)
        found = _db_query(config, "SELECT file_id, cs_user_id, asset_id FROM fitfiles WHERE summaryId = '9000000011'")
    suite.check(bool(found) and bool(found[0][2]) and found[0][1] == cs_user_id,
                "file without token downloaded with live token", f"got {found}")


def _test_fit_extract(client: ConnectStatsClient, config: Config, suite: TestSuite, garmin_dir: str) -> int | None:
    """runfitextract with fitjson: a real FIT file (gearstest.fit, served by the mock) gives a
    fitsession row with its session; the 14-byte header of the step above gives none.
    Returns the file_id of gearstest.fit, or None if it wasn't downloaded."""
    cs_user_id, user_id = _db_query(config, "SELECT cs_user_id, userId FROM tokens WHERE userAccessToken = 'testtoken'")[0]
    summary_id = "9000000021"
    suite.start_test("real fit file notification accepted")
    resp = client.post_json("api/garmin/file", {"file": [{
        "userId": user_id, "summaryId": summary_id, "fileType": "FIT",
        "callbackURL": f"http://app/mock/garmin/activity_file.php?id={summary_id}&sample=gearstest&token=callback-token",
        "startTimeInSeconds": int(time.time()),
    }]})
    suite.check(resp.ok, "real fit file notification accepted", f"status={resp.status}")

    _wait_for_caches(config, garmin_dir, suite)
    found = _wait_for_file(config, suite, garmin_dir, summary_id)
    suite.start_test("real fit file downloaded")
    suite.check(bool(found) and bool(found[0][2]) and found[0][1] == cs_user_id, "real fit file downloaded", f"got {found}")
    if not (found and found[0][2]):
        return None
    file_id = found[0][0]

    # runcallback runs runfitextract once the file is saved: wait for it, else run it here
    rows = []
    for _ in range(10):
        rows = _db_query(config, "SELECT cs_user_id, json FROM fitsession WHERE file_id = %s", (file_id,))
        if rows:
            break
        time.sleep(1)
    if not rows:
        _run_php("runfitextract.php", [str(file_id)], garmin_dir, verbose=suite.verbose)
        rows = _db_query(config, "SELECT cs_user_id, json FROM fitsession WHERE file_id = %s", (file_id,))

    suite.start_test("fitsession saved for real fit file")
    suite.check(bool(rows) and rows[0][0] == cs_user_id, "fitsession saved for real fit file", f"got {len(rows)} rows")
    if not rows:
        return file_id
    session = json.loads(rows[0][1])

    # Known values of gearstest.fit (fitjson: FIT names and units, enums as names)
    expected = {"sport": "cycling", "sub_sport": "gravel_cycling", "start_time": 1646136217, "timestamp": 1646139936}
    suite.start_test("fitsession: sport and times")
    got = {k: session.get(k) for k in expected}
    suite.check(got == expected, "fitsession: sport and times", f"got {got}")

    suite.start_test("fitsession: distance in m, start position in degrees")
    ok = (abs(session.get("total_distance", 0) - 16866.95) < 0.01
          and abs(session.get("start_position_lat", 0) - 57.44959) < 1e-4
          and abs(session.get("start_position_long", 0) + 2.36461) < 1e-4)
    suite.check(ok, "fitsession: distance in m, start position in degrees",
                f"distance={session.get('total_distance')}, start=({session.get('start_position_lat')}, {session.get('start_position_long')})")

    suite.start_test("fitsession: fields phpFITFileAnalysis didn't have")
    suite.check("training_load_peak" in session or "enhanced_avg_speed" in session,
                "fitsession: fields phpFITFileAnalysis didn't have", f"keys={sorted(session)[:12]}...")

    # The header-only file of the step above has no session: no row, and the run didn't stop
    header_only = _db_query(config, "SELECT file_id FROM fitfiles WHERE summaryId = '9000000011'")
    suite.start_test("no fitsession for a file without a session")
    empty = header_only and not _db_query(config, "SELECT file_id FROM fitsession WHERE file_id = %s", (header_only[0][0],))
    suite.check(bool(empty), "no fitsession for a file without a session", f"file={header_only}")
    return file_id


METRICS_COLUMNS = ("cs_user_id", "metrics_version", "start_time", "sport", "sub_sport", "sport_name", "device",
                   "hr_source", "sensors", "duration_s", "distance_m", "ascent_m", "avg_hr", "aerobic_te",
                   "anaerobic_te", "training_load", "hr_zones", "power_zones", "climb_split_m", "best_efforts", "moving_s")


def _metrics_rows(config: Config, file_id: int) -> list[dict]:
    rows = _db_query(config, f"SELECT session_index, {', '.join(METRICS_COLUMNS)} FROM activity_metrics "
                             "WHERE file_id = %s ORDER BY session_index", (file_id,))
    return [dict(zip(("session_index",) + METRICS_COLUMNS, r)) for r in rows]


def _test_activity_metrics(config: Config, suite: TestSuite, api_dir: str, file_id: int | None) -> None:
    """activity_metrics: filled by runfitextract for gearstest.fit (Edge 530 with an ANT+ chest
    strap), then refilled by reprocess_activity_metrics.php once deleted."""
    suite.start_test("ActivityMetrics unit tests (setup/test_activity_metrics.php)")
    suite.check(_run_php("test_activity_metrics.php", [], SETUP_DIR, verbose=suite.verbose),
                "ActivityMetrics unit tests (setup/test_activity_metrics.php)")

    suite.start_test("ActivityEfforts unit tests (setup/test_activity_efforts.php)")
    suite.check(_run_php("test_activity_efforts.php", [], SETUP_DIR, verbose=suite.verbose),
                "ActivityEfforts unit tests (setup/test_activity_efforts.php)")

    suite.start_test("ActivityTracks unit tests (setup/test_activity_tracks.php)")
    suite.check(_run_php("test_activity_tracks.php", [], SETUP_DIR, verbose=suite.verbose),
                "ActivityTracks unit tests (setup/test_activity_tracks.php)")

    suite.start_test("activity_metrics: file to check")
    suite.check(file_id is not None, "activity_metrics: file to check", "gearstest.fit not downloaded")
    if file_id is None:
        return
    cs_user_id = _db_query(config, "SELECT cs_user_id FROM fitfiles WHERE file_id = %s", (file_id,))[0][0]

    rows = []
    for _ in range(10):
        rows = _metrics_rows(config, file_id)
        if rows:
            break
        time.sleep(1)
    suite.start_test("activity_metrics saved at import")
    suite.check(len(rows) == 1 and rows[0]["session_index"] == 0 and rows[0]["cs_user_id"] == cs_user_id,
                "activity_metrics saved at import", f"got {rows}")
    if not rows:
        return
    row = rows[0]

    # Known values of gearstest.fit
    expected = {"metrics_version": 4, "start_time": 1646136217, "sport": "cycling", "sub_sport": "gravel_cycling",
                "sport_name": "GRAVEL", "device": "edge_530", "hr_source": "strap", "avg_hr": 143, "ascent_m": 238,
                "aerobic_te": 2.8, "anaerobic_te": 0.3, "training_load": 58.7, "moving_s": 3272.0}
    got = {k: (float(row[k]) if k in ("ascent_m", "aerobic_te", "anaerobic_te", "training_load", "moving_s") and row[k] is not None else row[k])
           for k in expected}
    suite.start_test("activity_metrics: sport, device, strap, training effect and load")
    suite.check(got == expected, "activity_metrics: sport, device, strap, training effect and load", f"got {got}")

    suite.start_test("activity_metrics: duration, distance and HR zones in seconds")
    zones = json.loads(row["hr_zones"] or "{}")
    ok = (abs(float(row["duration_s"]) - 3665.2) < 0.1 and abs(float(row["distance_m"]) - 16867.0) < 0.1
          and zones.get("bounds") == [104, 124, 145, 166, 186, 207]
          and abs(sum(zones.get("seconds", [])) - 3665.2) < 1)
    suite.check(ok, "activity_metrics: duration, distance and HR zones in seconds",
                f"duration={row['duration_s']}, distance={row['distance_m']}, zones={zones}")

    suite.start_test("activity_metrics: external sensors, nothing that isn't there")
    sensors = json.loads(row["sensors"] or "[]")
    ok = ({"type": "heart_rate", "manufacturer": "garmin", "product": "hrm_dual"} in sensors and len(sensors) == 4
          and row["power_zones"] is None and row["climb_split_m"] is None and row["best_efforts"] is None)
    suite.check(ok, "activity_metrics: external sensors, nothing that isn't there", f"sensors={sensors}")

    # Best efforts for everyone, tracks only for users who connected an AI client
    def efforts() -> dict:
        return dict(_db_query(config, "SELECT metric, points FROM activity_efforts WHERE file_id = %s", (file_id,)))

    def tracks() -> list:
        return _db_query(config, "SELECT cs_user_id, start_time, min_lat, max_lat, min_lon, max_lon, points FROM activity_tracks WHERE file_id = %s", (file_id,))

    def extract() -> bool:
        return _run_php("runfitextract.php", [str(file_id)], os.path.join(api_dir, "garmin"), verbose=suite.verbose)

    def complete(got: dict) -> bool:
        hr = {p[0]: p for p in json.loads(got.get("hr") or "[]")}
        return got.get("power") == "[]" and got.get("pace") == "[]" and hr.get(3600, [])[1:2] == [144.1] and len(hr) == 11

    ran, got = extract(), efforts()
    suite.start_test("import: best efforts for a user without an AI client")
    suite.check(ran and complete(got), "import: best efforts for a user without an AI client", f"ran={ran}, got {got}")
    suite.start_test("import: but no track")
    suite.check(tracks() == [], "import: but no track", f"got {tracks()}")
    _db_execute(config, "DELETE FROM activity_efforts WHERE file_id = %s", (file_id,))
    _db_execute(config, "INSERT INTO mcp_history (cs_user_id, history_state, started_at, updated_at) VALUES (%s, 'done', 1, UNIX_TIMESTAMP())", (cs_user_id,))
    try:
        ran, got = extract(), efforts()
        suite.start_test("import: best efforts for a user with one, also with no live connection")
        suite.check(ran and complete(got), "import: best efforts for a user with one, also with no live connection", f"ran={ran}, got {got}")
        track = (tracks() or [(None,) * 7])[0]
        suite.start_test("import: and the track, around where the ride started")
        suite.check(track[:2] == (cs_user_id, 1646136217) and track[2] <= 57.44959 <= track[3] and track[4] <= -2.36461 <= track[5] and 500 < len(track[6]) < 10000,
                    "import: and the track, around where the ride started", f"got {track[:6]}, {len(track[6] or '')} bytes")
        _db_execute(config, "RENAME TABLE activity_efforts TO activity_efforts_gone, activity_tracks TO activity_tracks_gone")
        try:
            _db_execute(config, "DELETE FROM fitsession WHERE file_id = %s", (file_id,))
            _db_execute(config, "DELETE FROM activity_metrics WHERE file_id = %s", (file_id,))
            extract()
        finally:
            _db_execute(config, "RENAME TABLE activity_efforts_gone TO activity_efforts, activity_tracks_gone TO activity_tracks")
        kept = _db_query(config, "SELECT 1 FROM fitsession WHERE file_id = %s", (file_id,))
        suite.start_test("import: when saving the best efforts and the track fails, the rest is saved")
        suite.check(bool(kept) and _metrics_rows(config, file_id) == rows, "import: when saving the best efforts and the track fails, the rest is saved",
                    f"fitsession={kept}, metrics={_metrics_rows(config, file_id)}")
    finally:
        _db_execute(config, "DELETE FROM mcp_history WHERE cs_user_id = %s", (cs_user_id,))
        for table in ("activity_efforts", "activity_tracks"):
            _db_execute(config, f"DELETE FROM {table} WHERE file_id = %s", (file_id,))

    # Reprocessing reaches files through activities: link one to this file for the test
    _db_execute(config, "INSERT INTO activities (cs_user_id, file_id, startTimeInSeconds, summaryId) "
                        "VALUES (%s, %s, 1646136217, 'metrics-test')", (cs_user_id, file_id))
    connectstats_dir = os.path.join(api_dir, "connectstats")
    script = "reprocess_activity_metrics.php"
    try:
        _db_execute(config, "DELETE FROM activity_metrics WHERE file_id = %s", (file_id,))
        _run_php(script, [f"--user={cs_user_id}"], connectstats_dir, verbose=suite.verbose)
        suite.start_test("reprocess without --execute writes nothing")
        suite.check(not _metrics_rows(config, file_id), "reprocess without --execute writes nothing")

        ran = _run_php(script, ["--execute", f"--user={cs_user_id}"], connectstats_dir, verbose=suite.verbose)
        again = _metrics_rows(config, file_id)
        suite.start_test("reprocess refills activity_metrics")
        suite.check(ran and again == rows, "reprocess refills activity_metrics",
                    f"ran={ran}, got {again[0] if again else None}")

        # A row from an older version is refilled; a current one is left alone
        _db_execute(config, "UPDATE activity_metrics SET metrics_version = 0, training_load = NULL WHERE file_id = %s", (file_id,))
        _run_php(script, ["--execute", f"--user={cs_user_id}"], connectstats_dir, verbose=suite.verbose)
        again = _metrics_rows(config, file_id)
        suite.start_test("reprocess refills rows of an older version")
        suite.check(again == rows, "reprocess refills rows of an older version", f"got {again[0] if again else None}")

        # --fitsession rewrites an old-format row even when the metrics are current; without it, no
        _db_execute(config, "UPDATE fitsession SET json = %s WHERE file_id = %s", ('{"sport":2,"total_distance":16.87}', file_id))
        _run_php(script, ["--execute", f"--user={cs_user_id}"], connectstats_dir, verbose=suite.verbose)
        kept = json.loads(_db_query(config, "SELECT json FROM fitsession WHERE file_id = %s", (file_id,))[0][0])
        _run_php(script, ["--execute", "--fitsession", f"--user={cs_user_id}"], connectstats_dir, verbose=suite.verbose)
        session = json.loads(_db_query(config, "SELECT json FROM fitsession WHERE file_id = %s", (file_id,))[0][0])
        suite.start_test("reprocess --fitsession rewrites the old format with current metrics")
        suite.check(kept.get("sport") == 2 and session.get("sport") == "cycling" and _metrics_rows(config, file_id) == rows,
                    "reprocess --fitsession rewrites the old format with current metrics",
                    f"kept={kept.get('sport')}, sport={session.get('sport')}")

        # A file that lost its backslash bytes, as some stored in 2018-2019: nothing of it is
        # parsed, and what was extracted before stays, even with --force
        sample = os.path.join(SETUP_DIR, "..", "docker", "dev", "mock", "garmin", "samples", "gearstest.fit")
        with open(sample, "rb") as f:
            intact = f.read()
        damaged = intact.replace(b"\\", b"")
        asset_id, path, data = _db_query(config, "SELECT a.asset_id, a.path, a.data FROM fitfiles f "
                                                 "JOIN assets a ON a.asset_id = f.asset_id WHERE f.file_id = %s", (file_id,))[0]
        try:
            _db_execute(config, "UPDATE assets SET path = NULL, data = %s WHERE asset_id = %s", (damaged, asset_id))
            ran = _run_php(script, ["--execute", "--force", "--fitsession", "--verbose", f"--user={cs_user_id}"],
                           connectstats_dir, verbose=suite.verbose)
            reprocessed = _metrics_rows(config, file_id)
            # The import does read it, and finds no session
            extracted = _run_php("runfitextract.php", [str(file_id)], os.path.join(api_dir, "garmin"), verbose=suite.verbose)
        finally:
            _db_execute(config, "UPDATE assets SET path = %s, data = %s WHERE asset_id = %s", (path, data, asset_id))
        after = json.loads(_db_query(config, "SELECT json FROM fitsession WHERE file_id = %s", (file_id,))[0][0])
        again = _metrics_rows(config, file_id)
        suite.start_test("reprocess leaves a damaged file alone")
        suite.check(ran and reprocessed == rows and after == session, "reprocess leaves a damaged file alone",
                    f"ran={ran}, {len(reprocessed)} rows, fitsession unchanged={after == session}")
        suite.start_test("import of a file without a session keeps the rows saved before")
        suite.check(extracted and again == rows and after == session, "import of a file without a session keeps the rows saved before",
                    f"ran={extracted}, {len(again)} rows, fitsession unchanged={after == session}")

        # Right length but a wrong CRC: fitjson says "incomplete", the import warns and saves all the same
        got = {}
        try:
            for name, content in (("wrong CRC", intact[:-1] + bytes([intact[-1] ^ 0xFF])), ("intact", intact)):
                _db_execute(config, "UPDATE assets SET path = NULL, data = %s WHERE asset_id = %s", (content, asset_id))
                _db_execute(config, "DELETE FROM fitsession WHERE file_id = %s", (file_id,))
                _db_execute(config, "DELETE FROM activity_metrics WHERE file_id = %s", (file_id,))
                output = subprocess.run(["php", "runfitextract.php", str(file_id)], cwd=os.path.join(api_dir, "garmin"),
                                        capture_output=True, text=True, timeout=60).stdout
                saved = _db_query(config, "SELECT json FROM fitsession WHERE file_id = %s", (file_id,))
                got[name] = ("not fully decoded (decode_error)" in output,
                             bool(saved) and json.loads(saved[0][0]) == session, _metrics_rows(config, file_id) == rows)
        finally:
            _db_execute(config, "UPDATE assets SET path = %s, data = %s WHERE asset_id = %s", (path, data, asset_id))
        suite.start_test("import warns about a file not fully decoded, and saves it")
        suite.check(got == {"wrong CRC": (True, True, True), "intact": (False, True, True)},
                    "import warns about a file not fully decoded, and saves it", f"(warned, session, metrics) = {got}")
    finally:
        _db_execute(config, "DELETE FROM activities WHERE summaryId = 'metrics-test'")


def _test_file_access(client: ConnectStatsClient, config: Config, suite: TestSuite) -> None:
    """file_id and summary_id name any user's file: another user must get nothing for them.
    Uses user 1's real FIT file from _test_fit_extract."""
    owner = _db_query(config, "SELECT token_id FROM tokens WHERE userAccessToken = 'testtoken'")
    other = _db_query(config, "SELECT token_id FROM tokens WHERE userAccessToken = 'testtoken2'")
    found = _db_query(config, "SELECT file_id, summaryId FROM fitfiles WHERE summaryId = '9000000021' AND asset_id IS NOT NULL")
    suite.start_test("access control setup")
    suite.check(bool(owner and other and found), "access control setup", f"owner={owner} other={other} file={found}")
    if not (owner and other and found):
        return
    owner_id, other_id = owner[0][0], other[0][0]
    file_id, summary_id = found[0]

    for name, query in (("file_id", f"file_id={file_id}"), ("summary_id", f"summary_id={summary_id}")):
        suite.start_test(f"owner downloads own file by {name}")
        resp = client.get(f"api/connectstats/file?token_id={owner_id}&{query}", token_id=owner_id)
        suite.check(resp.ok and len(resp.body) > 100, f"owner downloads own file by {name}", f"status={resp.status} bytes={len(resp.body)}")
        suite.start_test(f"other user gets nothing for a file_id that is not theirs ({name})")
        resp = client.get(f"api/connectstats/file?token_id={other_id}&{query}", token_id=other_id)
        suite.check(len(resp.body) == 0, f"other user gets nothing for a file_id that is not theirs ({name})",
                    f"status={resp.status} bytes={len(resp.body)}")

    suite.start_test("owner reads own fitsession by file_id")
    resp = client.get(f"api/connectstats/json?token_id={owner_id}&table=fitsession&file_id={file_id}", token_id=owner_id)
    suite.check(resp.ok and len((resp.json_data or {}).get("fitsession", [])) == 1, "owner reads own fitsession by file_id",
                f"status={resp.status} body={resp.body[:100]!r}")
    suite.start_test("other user reads no fitsession or weather by file_id")
    resp = client.get(f"api/connectstats/json?token_id={other_id}&table=all&file_id={file_id}", token_id=other_id)
    data = resp.json_data or {}
    suite.check(resp.ok and data.get("fitsession") == [] and data.get("weather") == [],
                "other user reads no fitsession or weather by file_id", f"status={resp.status} body={resp.body[:100]!r}")

    # Several files: a zip, made in its own temporary file
    suite.start_test("several files come as a zip")
    resp = client.get(f"api/connectstats/file?token_id={owner_id}&start=0&limit=50", token_id=owner_id)
    suite.check(resp.ok and (resp.body[:4] == b"PK\x03\x04" or resp.body[8:12] == b".FIT"), "several files come as a zip",
                f"status={resp.status} bytes={len(resp.body)} {resp.body[:12]!r}")

    suite.start_test("verbose and debug in a request do nothing")
    plain = client.get(f"api/connectstats/validateuser?token_id={owner_id}", token_id=owner_id)
    loud = client.get(f"api/connectstats/validateuser?token_id={owner_id}&verbose=1&debug=1", token_id=owner_id)
    refused = client.request("GET", f"api/connectstats/validateuser?token_id={owner_id}&verbose=1&debug=1")
    suite.check(loud.ok and loud.body == plain.body and (refused.status, refused.body) == (401, b""),
                "verbose and debug in a request do nothing", f"{loud.status} {loud.body[:100]!r}, {refused.status} {refused.body[:100]!r}")

    # callbackURL from the webhook body is only fetched from allowed origins
    suite.start_test("callbackURL allowlist and webhook key (php)")
    ok = _run_php("test_security.php", [], SETUP_DIR, verbose=suite.verbose)
    suite.check(ok, "callbackURL allowlist and webhook key (php)")


def _test_deregistration(client: ConnectStatsClient, config: Config, suite: TestSuite) -> None:
    def live_tokens() -> set:
        return set(r[0] for r in _db_query(
            config, "SELECT userAccessToken FROM tokens WHERE userAccessTokenSecret IS NOT NULL AND userAccessToken LIKE 'dereg-%'"))

    for token, user in (("dereg-a1", "dereg-user-a"), ("dereg-a2", "dereg-user-a"), ("dereg-b1", "dereg-user-b"),
                        ("dereg-b2", "dereg-user-b"), ("dereg-c1", "dereg-user-c")):
        _db_execute(config, "INSERT INTO tokens (userId, userAccessToken, userAccessTokenSecret) VALUES (%s, %s, 'secret')", (user, token))

    suite.start_test("deregistration by userId clears that user only")
    resp = client.post_json("api/garmin/deregistration", {"deregistrations": [{"userId": "dereg-user-a"}]})
    live = live_tokens()
    suite.check(resp.ok and live == {"dereg-b1", "dereg-b2", "dereg-c1"},
                "deregistration by userId clears that user only", f"status={resp.status}, live={live}")

    suite.start_test("deregistration by token clears that token only")
    resp = client.post_json("api/garmin/deregistration", {"deregistrations": [{"userId": "dereg-user-b", "userAccessToken": "dereg-b1"}]})
    live = live_tokens()
    suite.check(resp.ok and live == {"dereg-b2", "dereg-c1"},
                "deregistration by token clears that token only", f"status={resp.status}, live={live}")

    suite.start_test("deregistration without identifier is an error")
    resp = client.post_json("api/garmin/deregistration", {"deregistrations": [{"other": "value"}]})
    live = live_tokens()
    suite.check(resp.status == 503 and live == {"dereg-b2", "dereg-c1"},
                "deregistration without identifier is an error", f"status={resp.status}, live={live}")

    suite.start_test("deregistration ignores SQL in userId")
    resp = client.post_json("api/garmin/deregistration", {"deregistrations": [{"userId": "x' OR '1'='1"}]})
    live = live_tokens()
    suite.check(live == {"dereg-b2", "dereg-c1"}, "deregistration ignores SQL in userId", f"status={resp.status}, live={live}")


def _test_login_secrets(client: ConnectStatsClient, config: Config, suite: TestSuite, api_dir: str) -> None:
    """An OAuth 1.0 login works with its own secret only: not without one after it's signed out, and
    a new one is stored only once Garmin confirmed it."""
    ids = {}
    for name in ("refused-login", "unreachable-login"):
        _db_execute(config, "INSERT INTO users (userId) VALUES (%s)", (name,))
        cs_user_id = _db_query(config, "SELECT cs_user_id FROM users WHERE userId = %s", (name,))[0][0]
        _db_execute(config, "INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret) VALUES (%s, %s, %s, 'real')",
                    (cs_user_id, name, name))
        ids[name] = _db_query(config, "SELECT token_id FROM tokens WHERE userAccessToken = %s", (name,))[0][0]

    def signed(name: str, secret: str) -> int:
        url = f"{client.base_url}/api/connectstats/search?token_id={ids[name]}&start=0&limit=1"
        return client._pool.request("GET", url, headers=client._oauth_header(url, name, secret)).status

    def register(token: str, secret: str) -> Response:
        return client.get(f"api/connectstats/user_register?userAccessToken={token}&userAccessTokenSecret={secret}")

    for name in ids:
        suite.start_test(f"{name}: a secret Garmin didn't confirm changes nothing")
        resp = register(name, "not-its-secret")
        got = (resp.status, signed(name, "real"), signed(name, "not-its-secret"))
        suite.check(got == (401, 200, 401), f"{name}: a secret Garmin didn't confirm changes nothing", f"got {got}")

    suite.start_test("Garmin unreachable: the login's own secret still gets its answer")
    resp = register("unreachable-login", "real")
    suite.check(resp.ok and str((resp.json_data or {}).get("token_id")) == str(ids["unreachable-login"]),
                "Garmin unreachable: the login's own secret still gets its answer", f"status={resp.status} {resp.body[:200]}")

    suite.start_test("a new token Garmin didn't confirm is not stored")
    resp = register("refused-new", "first")
    row = _db_query(config, "SELECT userAccessTokenSecret, cs_user_id FROM tokens WHERE userAccessToken = 'refused-new'")
    suite.check(resp.status == 401 and [tuple(r) for r in row] == [], "a new token Garmin didn't confirm is not stored", f"{resp.status} {row}")

    suite.start_test("a login without a user is refused")
    _db_execute(config, "INSERT INTO tokens (userAccessToken, userAccessTokenSecret) VALUES ('no-user', 'real')")
    ids["no-user"] = _db_query(config, "SELECT token_id FROM tokens WHERE userAccessToken = 'no-user'")[0][0]
    got = signed("no-user", "real")
    suite.check(got == 401, "a login without a user is refused", f"got {got}")
    del ids["no-user"]

    suite.start_test("an activity links a login without a user to the existing user")
    _db_execute(config, "INSERT INTO users (userId) VALUES ('returning')")
    owner = _db_query(config, "SELECT cs_user_id FROM users WHERE userId = 'returning'")[0][0]
    _db_execute(config, "INSERT INTO tokens (userId, userAccessToken, userAccessTokenSecret) VALUES ('returning', 'returning', 'real')")
    _db_execute(config, "INSERT INTO activities (userId, userAccessToken, summaryId) VALUES ('returning', 'returning', '990001')")
    php = ("include_once('../shared.php'); $p = new GarminProcess(); $p->maintenance_after_process('activities',"
           " ['summaryId' => '990001', 'userId' => 'returning', 'userAccessToken' => 'returning'], []);")
    run = subprocess.run(["php", "-r", php], cwd=os.path.join(api_dir, "connectstats"), capture_output=True, text=True)
    got = [_db_query(config, q)[0][0] for q in ("SELECT cs_user_id FROM activities WHERE summaryId = '990001'",
                                                "SELECT cs_user_id FROM tokens WHERE userAccessToken = 'returning'")]
    _db_execute(config, "DELETE FROM activities WHERE summaryId = '990001'")
    suite.check(got == [owner, owner], "an activity links a login without a user to the existing user", f"got {got}, want {owner} {run.stdout[-200:]} {run.stderr[-200:]}")

    suite.start_test("no secret in error_users")
    rows = _db_query(config, "SELECT json, message FROM error_users")
    suite.check(rows and not [r for r in rows if "Secret" in (r[0] or "") or "not-its-secret" in repr(r)], "no secret in error_users", f"{len(rows)} rows")

    _db_execute(config, "UPDATE tokens SET userAccessTokenSecret = NULL WHERE userAccessToken = 'refused-login'")
    _db_execute(config, "UPDATE tokens SET userAccessTokenSecret = '' WHERE userAccessToken = 'unreachable-login'")
    suite.start_test("a signed-out login is refused, with an empty secret too")
    got = [signed(name, secret) for name in ids for secret in ("", "real")]
    suite.check(got == [401] * 4, "a signed-out login is refused, with an empty secret too", f"got {got}")
    suite.start_test("and can't be registered again without Garmin")
    got = [register(name, "").status for name in ids] + [register(name, "not-its-secret").status for name in ids]
    suite.check(got == [401] * 4 and [signed(n, "not-its-secret") for n in ids] == [401, 401], "and can't be registered again without Garmin", f"got {got}")


def _test_dormant_deregistration(config: Config, suite: TestSuite, api_dir: str) -> None:
    """deregister_dormant_users.php against the mock (secret = "secret-" + token)."""
    cs_dir = os.path.join(api_dir, "connectstats")

    def add(token: str, user_id: str, created: str = "2020-01-01") -> None:
        _db_execute(config, "INSERT INTO users (userId, created_ts) VALUES (%s, %s)", (user_id, created))
        cs_user_id = _db_query(config, "SELECT MAX(cs_user_id) FROM users")[0][0]
        _db_execute(config, "INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret, created_ts) "
                            "VALUES (%s, %s, %s, %s, %s)", (cs_user_id, user_id, token, f"secret-{token}", created))

    def live(prefix: str) -> set:
        return set(r[0] for r in _db_query(config, "SELECT userAccessToken FROM tokens WHERE userAccessToken LIKE %s "
                                                   "AND userAccessTokenSecret IS NOT NULL", (prefix + "%",)))

    # Dormant-first order is by token_id for users who never used the app: more than
    # --max-failures dead tokens at the head of the list, as left by earlier runs
    for i in range(12):
        add(f"invalid-{i:02d}", f"dormant-invalid-{i}")
    add("dormant-ok1", "dormant-user-1")
    add("dead-forbidden", "dormant-user-2")
    add("dormant-ok2", "dormant-user-3")
    # Same Garmin user as a recent login: kept
    add("dormant-kept", "dormant-returning-user")
    add("recent-login", "dormant-returning-user", created=time.strftime("%Y-%m-%d %H:%M:%S"))

    suite.start_test("dormant deregistration stops after --max-dead")
    ok = _run_php("deregister_dormant_users.php", ["--execute", "--rate=6000", "--max-dead=3"], cs_dir, verbose=suite.verbose)
    suite.check(not ok and len(live("invalid-")) == 9 and live("dormant-ok") == {"dormant-ok1", "dormant-ok2"},
                "dormant deregistration stops after --max-dead", f"ok={ok} invalid left={len(live('invalid-'))}")

    suite.start_test("dormant deregistration clears dead tokens and continues")
    _run_php("deregister_dormant_users.php", ["--execute", "--rate=6000"], cs_dir, verbose=suite.verbose)
    suite.check(not live("invalid-") and not live("dormant-ok") and live("dead-") == {"dead-forbidden"},
                "dormant deregistration clears dead tokens and continues",
                f"invalid={live('invalid-')} ok={live('dormant-ok')} dead={live('dead-')}")

    suite.start_test("dormant deregistration keeps recent Garmin users")
    suite.check(live("dormant-kept") == {"dormant-kept"} and live("recent-login") == {"recent-login"},
                "dormant deregistration keeps recent Garmin users", f"kept={live('dormant-kept')}")


def _test_sql_injection(client: ConnectStatsClient, config: Config, suite: TestSuite, garmin_dir: str) -> None:
    now = int(time.time())
    template = copy.deepcopy(_load_sample("sample-backfill-activities.json")["activities"][0])
    template["startTimeInSeconds"] = now + 3000
    template.pop("userAccessToken", None)

    # Without escaping, this token matches the first row of tokens and links the activity to that user
    by_token = dict(template, summaryId="9200000001", userId="sql-user", userAccessToken="x' OR '1'='1")
    by_user = dict(template, summaryId="9200000002", userId="x' OR '1'='1", startTimeInSeconds=now + 3001)
    by_summary = dict(template, summaryId="sql'summary", userId="sql-user2", startTimeInSeconds=now + 3002)

    suite.start_test("hostile notification accepted")
    resp = client.post_json("api/garmin/activities", {"activities": [by_token, by_user, by_summary]})
    suite.check(resp.ok, "hostile notification accepted", f"status={resp.status}")

    _wait_for_caches(config, garmin_dir, suite)

    rows = dict((r[0], (r[1], r[2])) for r in _db_query(
        config, "SELECT summaryId, cs_user_id, userId FROM activities WHERE summaryId IN ('9200000001','9200000002','sql''summary')"))
    suite.start_test("hostile token doesn't link to another user")
    suite.check("9200000001" in rows and rows["9200000001"][0] is None, "hostile token doesn't link to another user", f"got {rows}")
    suite.start_test("hostile userId stored as is, not linked")
    suite.check(rows.get("9200000002") == (None, "x' OR '1'='1"), "hostile userId stored as is, not linked", f"got {rows}")
    suite.start_test("quote in summaryId stored as is")
    suite.check("sql'summary" in rows, "quote in summaryId stored as is", f"got {rows}")


def _test_schema_upgrade(client: ConnectStatsClient, config: Config, suite: TestSuite, api_dir: str) -> None:
    def auto_increment_count() -> int:
        return _db_query(config, "SELECT COUNT(*) FROM information_schema.columns "
                                 "WHERE table_schema = DATABASE() AND extra LIKE '%%auto_increment%%'")[0][0]

    before = auto_increment_count()

    # A version older than the code makes the next request apply the schema again
    _db_execute(config, "DELETE FROM `schema`")
    _db_execute(config, "INSERT INTO `schema` (version) VALUES (1)")
    resp = client.post_json("api/garmin/deregistration", {"deregistrations": []})

    suite.start_test("schema upgrade keeps AUTO_INCREMENT")
    after = auto_increment_count()
    suite.check(resp.ok and before > 0 and after == before, "schema upgrade keeps AUTO_INCREMENT",
                f"status={resp.status}, before={before}, after={after}")

    suite.start_test("insert works after schema upgrade")
    _db_execute(config, "INSERT INTO users (userId) VALUES ('after-schema-upgrade')")
    suite.check(True, "insert works after schema upgrade")

    # From the version before activity_metrics (production's at that point): table and keys are added
    _db_execute(config, "DROP TABLE activity_metrics")
    _db_execute(config, "DELETE FROM `schema`")
    _db_execute(config, "INSERT INTO `schema` (version) VALUES (12)")
    client.post_json("api/garmin/deregistration", {"deregistrations": []})
    keys = _db_query(config, "SELECT index_name, column_name FROM information_schema.statistics WHERE table_schema = DATABASE() "
                             "AND table_name = 'activity_metrics' ORDER BY index_name, seq_in_index")
    suite.start_test("upgrade from v12 creates activity_metrics with its keys")
    suite.check([tuple(k) for k in keys] == [("PRIMARY", "file_id"), ("PRIMARY", "session_index"),
                                             ("user_start", "cs_user_id"), ("user_start", "start_time")],
                "upgrade from v12 creates activity_metrics with its keys", f"got {keys}")

    # From the version before the best efforts (v18)
    _db_execute(config, "DROP TABLE activity_efforts")
    _db_execute(config, "DELETE FROM `schema`")
    _db_execute(config, "INSERT INTO `schema` (version) VALUES (18)")
    client.post_json("api/garmin/deregistration", {"deregistrations": []})
    keys = _db_query(config, "SELECT index_name, column_name FROM information_schema.statistics WHERE table_schema = DATABASE() "
                             "AND table_name = 'activity_efforts' ORDER BY index_name, seq_in_index")
    suite.start_test("upgrade from v18 creates activity_efforts with its keys")
    suite.check([tuple(k) for k in keys] == [("PRIMARY", "file_id"), ("PRIMARY", "session_index"), ("PRIMARY", "metric"),
                                             ("user_metric_start", "cs_user_id"), ("user_metric_start", "metric"), ("user_metric_start", "start_time"),
                                             ("user_ts", "cs_user_id"), ("user_ts", "ts"), ("user_ts", "file_id")],
                "upgrade from v18 creates activity_efforts with its keys", f"got {keys}")

    # From the version before the tracks (v19, production's now)
    _db_execute(config, "DROP TABLE activity_tracks")
    _db_execute(config, "DELETE FROM `schema`")
    _db_execute(config, "INSERT INTO `schema` (version) VALUES (19)")
    client.post_json("api/garmin/deregistration", {"deregistrations": []})
    keys = _db_query(config, "SELECT index_name, column_name FROM information_schema.statistics WHERE table_schema = DATABASE() "
                             "AND table_name = 'activity_tracks' ORDER BY index_name, seq_in_index")
    suite.start_test("upgrade from v19 creates activity_tracks with its keys")
    suite.check([tuple(k) for k in keys] == [("PRIMARY", "file_id"), ("PRIMARY", "session_index"), ("user_start", "cs_user_id"), ("user_start", "start_time")],
                "upgrade from v19 creates activity_tracks with its keys", f"got {keys}")

    # From the version before the best efforts for the app (v20): a table and a column
    _db_execute(config, "DROP TABLE efforts_history")
    _db_execute(config, "ALTER TABLE mcp_history DROP COLUMN efforts_version")
    _db_execute(config, "DELETE FROM `schema`")
    _db_execute(config, "INSERT INTO `schema` (version) VALUES (20)")
    client.post_json("api/garmin/deregistration", {"deregistrations": []})
    keys = _db_query(config, "SELECT index_name, column_name FROM information_schema.statistics WHERE table_schema = DATABASE() "
                             "AND table_name = 'efforts_history' ORDER BY index_name, seq_in_index")
    added = _db_query(config, "SELECT is_nullable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'mcp_history' AND column_name = 'efforts_version'")
    suite.start_test("upgrade from v20 creates efforts_history and extends mcp_history")
    suite.check([tuple(k) for k in keys] == [("PRIMARY", "cs_user_id"), ("state_requested", "history_state"), ("state_requested", "requested_at")] and [tuple(a) for a in added] == [("YES",)],
                "upgrade from v20 creates efforts_history and extends mcp_history", f"keys={keys}, column={added}")

    # From the version before the setting for who may ask (v21, production's now): a column, and rows that are there
    _db_execute(config, "ALTER TABLE efforts_history DROP COLUMN by_hand")
    _db_execute(config, "INSERT INTO efforts_history (cs_user_id, history_state, since_ts, efforts_version, created_at, requested_at, updated_at, used_at) VALUES (990229, 'ready', 1, 1, 1, 1, 1, 1)")
    _db_execute(config, "DELETE FROM `schema`")
    _db_execute(config, "INSERT INTO `schema` (version) VALUES (21)")
    client.post_json("api/garmin/deregistration", {"deregistrations": []})
    kept = _db_query(config, "SELECT history_state, by_hand FROM efforts_history WHERE cs_user_id = 990229")
    _db_execute(config, "DELETE FROM efforts_history WHERE cs_user_id = 990229")
    suite.start_test("upgrade from v21 adds efforts_history.by_hand")
    suite.check([tuple(k) for k in kept] == [("ready", 0)], "upgrade from v21 adds efforts_history.by_hand", f"got {kept}")

    # From the version before the MCP sign-in (v14): the request that upgrades is a deregistration,
    # which also ends MCP access, on tables that didn't exist when it started
    mcp_tables = ("mcp_pairings", "mcp_logins", "mcp_connections", "mcp_tokens", "mcp_history")
    for table in mcp_tables:
        _db_execute(config, f"DROP TABLE {table}")
    _db_execute(config, "DELETE FROM `schema`")
    _db_execute(config, "INSERT INTO `schema` (version) VALUES (14)")
    resp = client.post_json("api/garmin/deregistration", {"deregistrations": [{"userId": "after-schema-upgrade"}]})
    keys = _db_query(config, "SELECT table_name, COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema = DATABASE() "
                             "AND table_name LIKE 'mcp%' GROUP BY table_name")
    suite.start_test("upgrade from v14 creates the mcp tables with their keys")
    suite.check(resp.ok and dict(keys) == {"mcp_pairings": 5, "mcp_logins": 3, "mcp_connections": 4, "mcp_tokens": 3, "mcp_history": 1},
                "upgrade from v14 creates the mcp tables with their keys", f"status={resp.status}, keys={keys}")

    # Real changes: a new column and a larger column, on a table of its own
    script = (
        "include_once('../shared.php');"
        "$p = new GarminProcess();"
        "$p->sql->create_or_alter('test_alter', ["
        "'id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY', 'name' => 'VARCHAR(8)',"
        "'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP']);"
        "$p->sql->execute_query(\"INSERT INTO test_alter (name) VALUES ('first')\");"
        "$p->sql->create_or_alter('test_alter', ["
        "'id' => 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY', 'name' => 'VARCHAR(16)',"
        "'ts' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP', 'added' => 'BIGINT(20) UNSIGNED']);"
        "$p->sql->execute_query(\"INSERT INTO test_alter (name) VALUES ('second')\");"
    )
    result = subprocess.run(["php", "-r", script], cwd=os.path.join(api_dir, "garmin"), capture_output=True, text=True, timeout=60)
    columns = dict((r[0], (r[1], r[2])) for r in _db_query(
        config, "SELECT column_name, column_type, extra FROM information_schema.columns "
                "WHERE table_schema = DATABASE() AND table_name = 'test_alter'"))
    count = _db_query(config, "SELECT COUNT(*) FROM test_alter")[0][0] if columns else 0
    _db_execute(config, "DROP TABLE IF EXISTS test_alter")

    suite.start_test("column change applied, rest kept")
    ok = (columns.get("name", ("",))[0] == "varchar(16)" and "added" in columns
          and "auto_increment" in columns.get("id", ("", ""))[1]
          and "on update" in columns.get("ts", ("", ""))[1].lower() and count == 2)
    suite.check(ok, "column change applied, rest kept", f"columns={columns}, rows={count}, stderr={result.stderr[:200]}")


def _b64u(s: str) -> str:
    return base64.urlsafe_b64encode(s.encode()).decode().rstrip("=")


VERIFIER = "v" * 50
REDIRECT = "connectstats://oauth2"


def _oauth2_login(client: ConnectStatsClient, user_id: str) -> Response:
    return client.request("POST", "api/connectstats/user_register_oauth2", fields={
        "code": f"code.{_b64u(user_id)}", "code_verifier": VERIFIER, "redirect_uri": REDIRECT})


def _wait_for_file(config: Config, suite: TestSuite, garmin_dir: str, summary_id: str) -> list:
    found = []
    for _ in range(15):
        found = _db_query(config, "SELECT file_id, cs_user_id, asset_id FROM fitfiles WHERE summaryId = %s", (summary_id,))
        if found and found[0][2]:
            return found
        time.sleep(1)
    if found and not found[0][2]:
        _run_php("runcallback.php", ["fitfiles", str(found[0][0])], garmin_dir, verbose=suite.verbose)
        found = _db_query(config, "SELECT file_id, cs_user_id, asset_id FROM fitfiles WHERE summaryId = %s", (summary_id,))
    return found


def _post_file(client: ConnectStatsClient, user_id: str, summary_id: str) -> Response:
    return client.post_json("api/garmin/file", {"file": [{
        "userId": user_id, "summaryId": summary_id, "fileType": "FIT",
        "callbackURL": f"http://app/mock/garmin/activity_file.php?id={summary_id}&token=callback-token",
        "startTimeInSeconds": int(time.time()),
    }]})


def _test_oauth2(client: ConnectStatsClient, config: Config, suite: TestSuite, api_dir: str, garmin_dir: str) -> None:
    cs_dir = os.path.join(api_dir, "connectstats")

    # Status endpoint tells the app which login to use (dev config has garmin_login = oauth2)
    suite.start_test("status returns garmin_login and client id")
    resp = client.request("GET", "api/status/api")
    data = resp.json_data or {}
    suite.check(data.get("garmin_login") == "oauth2" and data.get("garmin_client_id") == "local-oauth2-client-id",
                "status returns garmin_login and client id", f"got {data}")

    # Login
    suite.start_test("oauth2 login")
    resp = _oauth2_login(client, "oauth2-user")
    login = resp.json_data or {}
    ok = resp.ok and login.get("token_id") and login.get("server_token") and login.get("userId") == "oauth2-user"
    suite.check(bool(ok), "oauth2 login", f"status={resp.status} body={resp.body[:200]!r}")
    if not ok:
        return
    token_id, server_token = login["token_id"], login["server_token"]

    suite.start_test("oauth2 login counts as use of the app")
    rows = _db_query(config, "SELECT days FROM users_usage WHERE cs_user_id = %s", (login["cs_user_id"],))
    suite.check([tuple(r) for r in rows] == [(1,)], "oauth2 login counts as use of the app", f"got {rows}")

    suite.start_test("oauth2 login stores a hash, not the server token")
    rows = _db_query(config, "SELECT server_token_hash, userAccessToken, userAccessTokenSecret FROM tokens WHERE token_id = %s", (token_id,))
    suite.check(bool(rows) and rows[0][0] == hashlib.sha256(server_token.encode()).hexdigest() and rows[0][1] is None and rows[0][2] is None,
                "oauth2 login stores a hash, not the server token", f"got {rows}")
    suite.start_test("oauth2 login reports activity export")
    suite.check(login.get("activity_export") is True, "oauth2 login reports activity export", f"got {login}")
    resp = _oauth2_login(client, "noexport-user")
    suite.start_test("oauth2 login without activity export flagged")
    suite.check(resp.ok and (resp.json_data or {}).get("activity_export") is False,
                "oauth2 login without activity export flagged", f"status={resp.status} body={resp.body[:200]!r}")

    _test_backfill_permission(client, config, suite, login)

    for name, method, fields, expected in (
            ("oauth2 login with bad code", "POST", {"code": "bad", "code_verifier": VERIFIER, "redirect_uri": REDIRECT}, 401),
            ("oauth2 login with GET refused", "GET", None, 405),
            ("oauth2 login without verifier refused", "POST", {"code": "code.x", "redirect_uri": REDIRECT}, 400)):
        suite.start_test(name)
        resp = client.request(method, "api/connectstats/user_register_oauth2", fields=fields)
        suite.check(resp.status == expected, name, f"status={resp.status}")

    # Bearer auth app -> server
    suite.start_test("bearer search")
    resp = client.get_bearer(f"api/connectstats/search?token_id={token_id}&start=0&limit=5", server_token)
    suite.check(resp.ok and resp.json_data is not None and "activityList" in resp.json_data, "bearer search", f"status={resp.status}")
    # The new user's 3-month backfill, started at login (before the disconnect below)
    _test_initial_backfill(config, suite, garmin_dir)
    suite.start_test("bearer with another token_id rejected")
    resp = client.get_bearer("api/connectstats/search?token_id=1&start=0&limit=5", server_token)
    suite.check(resp.status == 401, "bearer with another token_id rejected", f"status={resp.status}")
    suite.start_test("invalid bearer rejected")
    resp = client.get_bearer(f"api/connectstats/search?token_id={token_id}&start=0&limit=5", "not-the-token")
    suite.check(resp.status == 401, "invalid bearer rejected", f"status={resp.status}")
    suite.start_test("bearer validateuser hides hash")
    resp = client.get_bearer(f"api/connectstats/validateuser?token_id={token_id}", server_token)
    suite.check(resp.ok and resp.json_data and resp.json_data.get("token_id") is not None and "server_token_hash" not in resp.json_data,
                "bearer validateuser hides hash", f"status={resp.status} body={resp.body[:200]!r}")

    # Exchange: own account first, as on prod. A second live token of the same Garmin user:
    # Garmin wants every token exchanged
    _db_execute(config, "INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret) "
                        "SELECT cs_user_id, userId, 'testtoken-b', 'secret-testtoken-b' FROM tokens WHERE userAccessToken = 'testtoken'")
    suite.start_test("exchange dry run changes nothing")
    _run_php("exchange_oauth2_tokens.php", ["--user-id=testuser"], cs_dir, verbose=suite.verbose)
    suite.check(not _db_query(config, "SELECT userId FROM garmin_oauth2 WHERE userId = 'testuser'"),
                "exchange dry run changes nothing")
    suite.start_test("exchange for one user")
    ok = _run_php("exchange_oauth2_tokens.php", ["--execute", "--user-id=testuser"], cs_dir, verbose=suite.verbose)
    rows = _db_query(config, "SELECT source, access_token LIKE 'at.%%', refresh_expires_ts > UNIX_TIMESTAMP() + 80*86400 FROM garmin_oauth2 WHERE userId = 'testuser'")
    suite.check(ok and rows == [("exchange", 1, 1)], "exchange for one user", f"ok={ok} rows={rows}")
    suite.start_test("exchange is one user only")
    others = _db_query(config, "SELECT COUNT(*) FROM garmin_oauth2 WHERE source = 'exchange'")[0][0]
    suite.check(others == 1, "exchange is one user only", f"exchanged={others}")
    suite.start_test("exchange covers every token of the user")
    marked = _db_query(config, "SELECT userAccessToken FROM tokens WHERE userId = 'testuser' AND oauth2_exchanged_ts IS NOT NULL ORDER BY token_id")
    suite.check([r[0] for r in marked] == ["testtoken", "testtoken-b"], "exchange covers every token of the user", f"got {marked}")
    suite.start_test("exchange run again does nothing")
    before = _db_query(config, "SELECT refresh_token FROM garmin_oauth2 WHERE userId = 'testuser'")
    _run_php("exchange_oauth2_tokens.php", ["--execute", "--user-id=testuser"], cs_dir, verbose=suite.verbose)
    after = _db_query(config, "SELECT refresh_token FROM garmin_oauth2 WHERE userId = 'testuser'")
    suite.check(before == after, "exchange run again does nothing")
    _db_execute(config, "DELETE FROM tokens WHERE userAccessToken = 'testtoken-b'")

    # Dead tokens (Garmin: "OAuthToken is invalid"): left unchanged, not counted as failures,
    # so 12 in a row don't stop the run; --max-dead does
    for i in range(12):
        _db_execute(config, "INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret) "
                            "VALUES (998, 'exchange-dead-user', %s, %s)", (f"invalid-x{i:02d}", f"secret-invalid-x{i:02d}"))
    suite.start_test("exchange: dead tokens left unchanged, run continues")
    ok = _run_php("exchange_oauth2_tokens.php", ["--execute", "--rate=200", "--user-id=exchange-dead-user"], cs_dir, verbose=suite.verbose)
    unchanged = _db_query(config, "SELECT COUNT(*) FROM tokens WHERE userId = 'exchange-dead-user' "
                                  "AND userAccessTokenSecret IS NOT NULL AND oauth2_exchanged_ts IS NULL")[0][0]
    suite.check(ok and unchanged == 12, "exchange: dead tokens left unchanged, run continues", f"ok={ok} unchanged={unchanged}")
    suite.start_test("exchange stops after --max-dead")
    ok = _run_php("exchange_oauth2_tokens.php", ["--execute", "--rate=200", "--max-dead=5", "--user-id=exchange-dead-user"], cs_dir, verbose=suite.verbose)
    suite.check(not ok, "exchange stops after --max-dead", f"ok={ok}")
    _db_execute(config, "DELETE FROM tokens WHERE userId = 'exchange-dead-user'")
    suite.start_test("oauth1 app auth works after exchange")
    resp = client.get("api/connectstats/search?token_id=1&start=0&limit=5", token_id=1)
    suite.check(resp.ok, "oauth1 app auth works after exchange", f"status={resp.status}")

    # Downloads use Bearer once the user has OAuth 2.0 credentials: without the OAuth 1.0
    # secret (as 30 days after the exchange), only Bearer can work
    secret = _db_query(config, "SELECT userAccessTokenSecret FROM tokens WHERE userAccessToken = 'testtoken'")[0][0]
    _db_execute(config, "UPDATE tokens SET userAccessTokenSecret = NULL WHERE userAccessToken = 'testtoken'")
    try:
        _post_file(client, "testuser", "9300000001")
        _wait_for_caches(config, garmin_dir, suite)
        suite.start_test("file downloaded with bearer")
        found = _wait_for_file(config, suite, garmin_dir, "9300000001")
        suite.check(bool(found) and bool(found[0][2]), "file downloaded with bearer", f"got {found}")

        # Expired access token: refreshed before the call, refresh token rotated
        old_refresh = _db_query(config, "SELECT refresh_token FROM garmin_oauth2 WHERE userId = 'testuser'")[0][0]
        _db_execute(config, "UPDATE garmin_oauth2 SET access_expires_ts = UNIX_TIMESTAMP() WHERE userId = 'testuser'")
        _post_file(client, "testuser", "9300000002")
        _wait_for_caches(config, garmin_dir, suite)
        found = _wait_for_file(config, suite, garmin_dir, "9300000002")
        rows = _db_query(config, "SELECT refresh_token, access_expires_ts > UNIX_TIMESTAMP() + 3600, source FROM garmin_oauth2 WHERE userId = 'testuser'")
        suite.start_test("expired access token refreshed")
        suite.check(bool(found) and bool(found[0][2]) and rows and rows[0][0] != old_refresh and rows[0][1] == 1 and rows[0][2] == "refresh",
                    "expired access token refreshed", f"found={found} rows={[(r[1], r[2]) for r in rows]}")

        # Token Garmin rejects before its expiry: refresh once and retry
        _db_execute(config, "UPDATE garmin_oauth2 SET access_token = CONCAT('at.', %s, '.stale') WHERE userId = 'testuser'", (_b64u("testuser"),))
        _post_file(client, "testuser", "9300000003")
        _wait_for_caches(config, garmin_dir, suite)
        found = _wait_for_file(config, suite, garmin_dir, "9300000003")
        suite.start_test("rejected access token refreshed and retried")
        suite.check(bool(found) and bool(found[0][2]), "rejected access token refreshed and retried", f"got {found}")
    finally:
        _db_execute(config, "UPDATE tokens SET userAccessTokenSecret = %s WHERE userAccessToken = 'testtoken'", (secret,))

    # Scheduled refresh: refreshes what expires soon; a rejected refresh removes the credentials
    _oauth2_login(client, "revoked-user")
    _oauth2_login(client, "flaky-user")
    _db_execute(config, "UPDATE garmin_oauth2 SET refresh_expires_ts = UNIX_TIMESTAMP() + 86400 "
                        "WHERE userId IN ('testuser', 'revoked-user', 'flaky-user')")
    before = dict(_db_query(config, "SELECT userId, refresh_token FROM garmin_oauth2"))
    _run_php("refresh_oauth2_tokens.php", [], cs_dir, verbose=suite.verbose)
    after = dict(_db_query(config, "SELECT userId, refresh_token FROM garmin_oauth2"))
    suite.start_test("scheduled refresh renews expiring tokens")
    suite.check(after.get("testuser") not in (None, before.get("testuser")) and after.get("oauth2-user") == before.get("oauth2-user"),
                "scheduled refresh renews expiring tokens", "")
    suite.start_test("rejected refresh removes credentials")
    revoked = _db_query(config, "SELECT COUNT(*) FROM tokens WHERE userId = 'revoked-user' AND server_token_hash IS NOT NULL")[0][0]
    suite.check("revoked-user" not in after and revoked == 0, "rejected refresh removes credentials", f"live={revoked}")
    suite.start_test("failed refresh keeps credentials")
    flaky = _db_query(config, "SELECT refresh_failures FROM garmin_oauth2 WHERE userId = 'flaky-user'")
    suite.check(after.get("flaky-user") == before.get("flaky-user") and flaky and flaky[0][0] >= 1,
                "failed refresh keeps credentials", f"got {flaky}")

    # Deregistration webhook by userId removes OAuth 2.0 credentials and server tokens
    resp = _oauth2_login(client, "dereg-oauth2")
    dereg = resp.json_data or {}
    client.post_json("api/garmin/deregistration", {"deregistrations": [{"userId": "dereg-oauth2"}]})
    suite.start_test("deregistration removes oauth2 credentials")
    resp = client.get_bearer(f"api/connectstats/search?token_id={dereg.get('token_id')}&start=0&limit=5", dereg.get("server_token", ""))
    gone = not _db_query(config, "SELECT userId FROM garmin_oauth2 WHERE userId = 'dereg-oauth2'")
    suite.check(resp.status == 401 and gone, "deregistration removes oauth2 credentials", f"status={resp.status} gone={gone}")

    # Logout: DELETE at Garmin, then the token stops working
    suite.start_test("disconnect oauth2 user")
    resp = client.get_bearer(f"api/connectstats/user_disconnect?token_id={token_id}", server_token)
    data = resp.json_data or {}
    suite.check(resp.ok and data.get("status") == 1 and data.get("garmin") == "oauth2" and data.get("garmin_http") == 204,
                "disconnect oauth2 user", f"status={resp.status} body={resp.body[:200]!r}")
    suite.start_test("token unusable after disconnect")
    resp = client.get_bearer(f"api/connectstats/search?token_id={token_id}&start=0&limit=5", server_token)
    gone = not _db_query(config, "SELECT userId FROM garmin_oauth2 WHERE userId = 'oauth2-user'")
    suite.check(resp.status == 401 and gone, "token unusable after disconnect", f"status={resp.status} gone={gone}")

    # OAuth 1.0 user disconnect: signed DELETE (mock needs secret = "secret-" + token)
    _db_execute(config, "INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret) VALUES (999, 'disc-user', 'disc1', 'secret-disc1')")
    disc_id = _db_query(config, "SELECT token_id FROM tokens WHERE userAccessToken = 'disc1'")[0][0]
    client.clear_token_cache()
    suite.start_test("disconnect oauth1 user")
    resp = client.get(f"api/connectstats/user_disconnect?token_id={disc_id}", token_id=disc_id)
    data = resp.json_data or {}
    live = _db_query(config, "SELECT userAccessTokenSecret FROM tokens WHERE token_id = %s", (disc_id,))[0][0]
    suite.check(resp.ok and data.get("garmin") == "oauth1" and data.get("garmin_http") == 204 and live is None,
                "disconnect oauth1 user", f"status={resp.status} body={resp.body[:200]!r}")


def _test_backfill_permission(client: ConnectStatsClient, config: Config, suite: TestSuite, granted_login: dict) -> None:
    """Logins with and without HISTORICAL_DATA_EXPORT: the app is told when the history needs it."""
    name = "login and search with historical data: no backfill field"
    suite.start_test(name)
    resp = client.get_bearer(f"api/connectstats/search?token_id={granted_login['token_id']}&start=0&limit=5", granted_login["server_token"])
    suite.check("backfill" not in granted_login and resp.ok and b'"backfill"' not in resp.body, name, f"{granted_login} {resp.body[:200]!r}")

    resp = _oauth2_login(client, "nohistory-user")
    login = resp.json_data or {}
    name = "login without historical data: needs_permission"
    suite.start_test(name)
    suite.check(resp.ok and login.get("backfill") == "needs_permission" and login.get("activity_export") is True, name, f"got {login}")
    for mode in ("start=0&limit=20", "after_activity_id=0"):
        name = f"search ({mode}): strict JSON, needs_permission"
        suite.start_test(name)
        resp = client.get_bearer(f"api/connectstats/search?token_id={login.get('token_id')}&{mode}", login.get("server_token", ""))
        try:
            data = json.loads(resp.body)  # like the app: nothing allowed after the JSON
        except ValueError:
            data = {}
        suite.check(data.get("backfill") == "needs_permission" and data.get("activityList") == [] and "paging" in data,
                    name, f"got {resp.body[:200]!r}")
    name = "nothing sent to Garmin without the permission"
    suite.start_test(name)
    rows = _db_query(config, "SELECT status, http_status, attempts FROM backfills WHERE userId = 'nohistory-user'")
    suite.check([tuple(r) for r in rows] == [("no_permission", None, 0)], name, f"got {rows}")


def _test_initial_backfill(config: Config, suite: TestSuite, garmin_dir: str, max_wait: int = 30) -> None:
    """_test_oauth2's new user logged in: their 3-month backfill is queued, and the
    queue worker sends it to the Garmin mock, paced (backfill_pace_seconds 2 in the dev config)."""
    query = ("SELECT b.backfill_id, b.status FROM backfills b, users u "
             "WHERE b.cs_user_id = u.cs_user_id AND u.userId = 'oauth2-user' AND b.kind = 'initial' ORDER BY b.seq")
    rows = _db_query(config, query)
    suite.start_test("login of a new user queues the backfill")
    suite.check(len(rows) == 3, "login of a new user queues the backfill", f"got {rows}")
    for _ in range(max_wait):
        if rows and all(r[1] != "queued" for r in rows):
            break
        time.sleep(1)
        rows = _db_query(config, query)
    for backfill_id, status in rows:
        if status == "queued":
            _run_php("runbackfill.php", [str(backfill_id)], garmin_dir, verbose=suite.verbose)
    rows = _db_query(config, query)
    suite.start_test("backfill requested from Garmin")
    suite.check(len(rows) == 3 and all(r[1] == "requested" for r in rows), "backfill requested from Garmin", f"got {rows}")


def _test_user_id_header(client: ConnectStatsClient, config: Config, suite: TestSuite, garmin_dir: str) -> None:
    template = copy.deepcopy(_load_sample("sample-backfill-activities.json")["activities"][0])
    template.pop("userAccessToken", None)
    template.pop("userId", None)
    template.update(summaryId="9400000001", startTimeInSeconds=int(time.time()) + 4000)
    cs_user_id = _db_query(config, "SELECT cs_user_id FROM tokens WHERE userAccessToken = 'testtoken'")[0][0]

    suite.start_test("notification with userId in a header")
    resp = client.post_json("api/garmin/activities", {"activities": [template]}, headers={"Garmin-User-Id": "testuser"})
    _wait_for_caches(config, garmin_dir, suite)
    rows = _db_query(config, "SELECT cs_user_id, userId FROM activities WHERE summaryId = '9400000001'")
    logged = _db_query(config, "SELECT COUNT(*) FROM error_cache_activities WHERE message LIKE '%%taken from a header%%'")[0][0]
    suite.check(resp.ok and rows == [(cs_user_id, "testuser")] and logged >= 1,
                "notification with userId in a header", f"status={resp.status} rows={rows} logged={logged}")


def _test_quotes_and_replay(client: ConnectStatsClient, config: Config, suite: TestSuite, garmin_dir: str) -> None:
    """Text with quotes, backslashes and accents goes through the cache, activities and search
    unchanged, and replay_failed_pushes.php processes a push left unprocessed in the cache."""
    now = int(time.time())
    name = 'Run "easy" l\'été C:\\new'
    template = copy.deepcopy(_load_sample("sample-backfill-activities.json")["activities"][0])
    template.pop("userAccessToken", None)
    template.update(userId="testuser", activityName=name)
    cs_user_id = _db_query(config, "SELECT cs_user_id FROM tokens WHERE userAccessToken = 'testtoken'")[0][0]

    def stored(summary_id: str) -> list:
        return [(r[0], json.loads(r[1])["activityName"]) for r in _db_query(
            config, "SELECT cs_user_id, json FROM activities WHERE summaryId = %s", (summary_id,))]

    suite.start_test("activity name with quotes stored as is")
    resp = client.post_json("api/garmin/activities", {"activities": [
        dict(template, summaryId="9500000001", startTimeInSeconds=now + 5000)]})
    _wait_for_caches(config, garmin_dir, suite)
    suite.check(resp.ok and stored("9500000001") == [(cs_user_id, name)],
                "activity name with quotes stored as is", f"status={resp.status} got {stored('9500000001')}")

    suite.start_test("activity name with quotes in search")
    resp = client.get("api/connectstats/search?token_id=1&start=0&limit=50", token_id=1)
    names = [a.get("activityName") for a in (resp.json_data or {}).get("activityList", [])]
    suite.check(name in names, "activity name with quotes in search", f"status={resp.status} got {names[:5]}")

    # Two failed pushes from 2 hours ago: a lost activity, and an older version of the one above
    for summary_id, old_name, start in (("9500000002", name, now + 6000), ("9500000001", "old name", now + 5000)):
        push = {"activities": [dict(template, summaryId=summary_id, activityName=old_name, startTimeInSeconds=start)]}
        _db_execute(config, "INSERT INTO cache_activities (ts, started_ts, json) "
                            "VALUES (NOW() - INTERVAL 2 HOUR, NOW() - INTERVAL 2 HOUR, %s)", (json.dumps(push),))

    suite.start_test("replay of failed pushes: dry run writes nothing")
    ok = _run_php("replay_failed_pushes.php", [], garmin_dir, verbose=suite.verbose)
    suite.check(ok and stored("9500000002") == [], "replay of failed pushes: dry run writes nothing", f"ok={ok}")

    suite.start_test("replay of failed pushes: lost activity stored")
    ok = _run_php("replay_failed_pushes.php", ["--execute"], garmin_dir, verbose=suite.verbose)
    suite.check(ok and stored("9500000002") == [(cs_user_id, name)],
                "replay of failed pushes: lost activity stored", f"ok={ok} got {stored('9500000002')}")
    suite.start_test("replay of failed pushes: newer data kept")
    suite.check(stored("9500000001") == [(cs_user_id, name)],
                "replay of failed pushes: newer data kept", f"got {stored('9500000001')}")


def _test_manual_update(client: ConnectStatsClient, config: Config, suite: TestSuite, garmin_dir: str) -> None:
    """manuallyUpdatedActivities updates the summary, without losing the device and the steps."""
    user_id = _db_query(config, "SELECT userId FROM tokens WHERE userAccessToken = 'testtoken'")[0][0]
    recorded = {
        "userId": user_id, "summaryId": "9000000031", "activityId": 9000000031, "activityName": "Town Running",
        "activityType": "RUNNING", "startTimeInSeconds": int(time.time()), "startTimeOffsetInSeconds": 0,
        "durationInSeconds": 1800, "distanceInMeters": 5000.0, "averageRunCadenceInStepsPerMinute": 155.5,
        "deviceName": "Garmin fenix 9", "steps": 4650, "isWebUpload": False,
    }
    # As Garmin sends it: the whole summary, less what recorded it
    update = {k: v for k, v in recorded.items() if k not in ("steps", "isWebUpload")}
    update.update(deviceName="unknown", manual=True)
    ride = dict(update, activityName="Joe's \"easy\" ride", activityType="CYCLING", distanceInMeters=5100.0)
    del ride["averageRunCadenceInStepsPerMinute"]
    typed_in = dict(update, summaryId="9000000032", activityId=9000000032)

    def push(kind: str, activity: dict) -> dict:
        client.post_json("api/garmin/activities", {kind: [activity]})
        _wait_for_caches(config, garmin_dir, suite)
        rows = _db_query(config, "SELECT json FROM activities WHERE summaryId = %s", (activity["summaryId"],))
        return json.loads(rows[0][0]) if len(rows) == 1 else {"rows": len(rows)}

    kept = {k: recorded[k] for k in ("deviceName", "steps", "isWebUpload")}
    push("activities", recorded)

    name = "manual update keeps device and steps"
    suite.start_test(name)
    got = push("manuallyUpdatedActivities", update)
    suite.check({k: got.get(k) for k in kept} == kept and got.get("manual") is True, name, f"got {got}")

    name = "second manual update: edits applied, dropped fields gone, device kept"
    suite.start_test(name)
    got = push("manuallyUpdatedActivities", ride)
    suite.check({k: got.get(k) for k in kept} == kept
                and all(got.get(k) == ride[k] for k in ("activityName", "activityType", "distanceInMeters"))
                and "averageRunCadenceInStepsPerMinute" not in got, name, f"got {got}")

    name = "manual activity without a recorded one stored as sent"
    suite.start_test(name)
    got = push("manuallyUpdatedActivities", typed_in)
    suite.check(got.get("deviceName") == "unknown" and "steps" not in got, name, f"got {got}")


def _test_task_timeout(config: Config, suite: TestSuite, max_wait: int = 40) -> None:
    """A task that runs too long is stopped and marked finished (dev config: queue_task_timeout 10)."""
    suite.start_test("stuck queue task stopped")
    with config.queue_connection() as conn:
        cursor = conn.cursor()
        cursor.execute("INSERT INTO tasks (task_command, task_cwd) VALUES ('php -r \"sleep(120);\"; true', '/tmp')")
        task_id = cursor.lastrowid
        conn.commit()
    row = None
    for _ in range(max_wait):
        with config.queue_connection() as conn:
            cursor = conn.cursor()
            cursor.execute("SELECT exec_status, TIMESTAMPDIFF(SECOND, started_ts, finished_ts) FROM tasks "
                           "WHERE task_id = %s AND finished_ts IS NOT NULL", (task_id,))
            row = cursor.fetchone()
        if row:
            break
        time.sleep(1)
    suite.check(row is not None and row[0] in (124, 137) and row[1] < 25, "stuck queue task stopped", f"row={row}")


def _test_delayed_task(config: Config, suite: TestSuite, max_wait: int = 40) -> None:
    """A delayed task (not_before_ts) runs once due, even after the workers ran newer tasks.

    Workers look for tasks after the last one they ran: a delayed task has a lower id by the
    time it is due (the notification fallback, 10 minutes after the summary)."""
    suite.start_test("delayed queue task runs once due")
    with config.queue_connection() as conn:
        cursor = conn.cursor()
        cursor.execute("INSERT INTO tasks (task_command, task_cwd, not_before_ts) "
                       "VALUES ('true', '/tmp', NOW() + INTERVAL 4 SECOND)")
        delayed_id = cursor.lastrowid
        # newer tasks on every queue index, so each worker's last task is after the delayed one
        newer = []
        for _ in range(6):
            cursor.execute("INSERT INTO tasks (task_command, task_cwd) VALUES ('true', '/tmp')")
            newer.append(cursor.lastrowid)
        conn.commit()
    row = None
    newer_done = 0
    for _ in range(max_wait):
        with config.queue_connection() as conn:
            cursor = conn.cursor()
            cursor.execute("SELECT finished_ts, exec_status FROM tasks WHERE task_id = %s AND finished_ts IS NOT NULL",
                           (delayed_id,))
            row = cursor.fetchone()
            cursor.execute("SELECT COUNT(*) FROM tasks WHERE task_id IN (%s) AND finished_ts IS NOT NULL"
                           % ",".join(str(i) for i in newer))
            newer_done = cursor.fetchone()[0]
        if row:
            break
        time.sleep(1)
    suite.check(row is not None and row[1] == 0 and newer_done == len(newer), "delayed queue task runs once due",
                f"row={row} newer_done={newer_done}/{len(newer)}")


def _health_rows(config: Config, cs_user_id: int) -> tuple[int, int]:
    s = _db_query(config, "SELECT COUNT(*) FROM health_summaries WHERE cs_user_id = %s", (cs_user_id,))[0][0]
    d = _db_query(config, "SELECT COUNT(*) FROM health_daily WHERE cs_user_id = %s", (cs_user_id,))[0][0]
    return s, d


def _health_flag(config: Config, cs_user_id: int):
    rows = _db_query(config, "SELECT enabled FROM health_settings WHERE cs_user_id = %s", (cs_user_id,))
    return rows[0][0] if rows else None


def _test_health_data(client: ConnectStatsClient, config: Config, suite: TestSuite, api_dir: str) -> None:
    """Health push endpoint over HTTP, health.php, and what logout, deregistration, login and
    the inactive-users cleanup do to health data (lib/Health.php; storing details in
    setup/test_health_db.php)."""
    cs_dir = os.path.join(api_dir, "connectstats")
    pushes = _load_sample("sample-health-pushes.json")
    dailies = copy.deepcopy(pushes[0])
    sleeps = copy.deepcopy(pushes[1])

    def for_user(push: dict, user_id: str) -> dict:
        push = copy.deepcopy(push)
        for records in push.values():
            for r in records:
                r["userId"] = user_id
        return push

    suite.start_test("health push: invalid JSON is a 400")
    resp = client._pool.request("POST", f"{client.base_url}/api/garmin/health", body=b"{not json",
                                headers={"Content-Type": "application/json"})
    suite.check(resp.status == 400, "health push: invalid JSON is a 400", f"status={resp.status}")

    resp = _oauth2_login(client, "health-user")
    login = resp.json_data or {}
    suite.start_test("health user logs in")
    suite.check(resp.ok and bool(login.get("cs_user_id")), "health user logs in", f"status={resp.status}")
    if not login.get("cs_user_id"):
        return
    cs_user_id = int(login["cs_user_id"])

    suite.start_test("health push for a user without the flag: 200, nothing stored")
    resp = client.post_json("api/garmin/health", for_user(dailies, "health-user"))
    suite.check(resp.status == 200 and _health_rows(config, cs_user_id) == (0, 0),
                "health push for a user without the flag: 200, nothing stored", f"status={resp.status}")

    suite.start_test("health.php --enable without --execute changes nothing")
    _run_php("health.php", [str(cs_user_id), "--enable"], cs_dir, verbose=suite.verbose)
    suite.check(_health_flag(config, cs_user_id) is None, "health.php --enable without --execute changes nothing")
    suite.start_test("health.php --enable --execute turns the flag on")
    ok = _run_php("health.php", [str(cs_user_id), "--enable", "--execute"], cs_dir, verbose=suite.verbose)
    suite.check(ok and _health_flag(config, cs_user_id) == 1, "health.php --enable --execute turns the flag on")

    suite.start_test("health push on the keyed URL: stored")
    resp = client.post_json("api/garmin/health/key123", {**for_user(dailies, "health-user"), **for_user(sleeps, "health-user"),
                                                         "epochs": [{"userId": "health-user"}]})
    rows = _db_query(config, "SELECT steps, sleep_score FROM health_daily WHERE cs_user_id = %s AND calendar_date = '2026-12-18'", (cs_user_id,))
    suite.check(resp.status == 200 and _health_rows(config, cs_user_id) == (2, 1) and [tuple(r) for r in rows] == [(9120, 84)],
                "health push on the keyed URL: stored", f"status={resp.status} rows={rows}")

    suite.start_test("health push: the answer has no body")
    suite.check(resp.body.strip() == b"", "health push: the answer has no body", f"body={resp.body[:200]!r}")

    for name, action in (
            ("logout keeps the health flag and rows",
             lambda: client.request("POST", "api/connectstats/user_disconnect", fields={"token_id": str(login["token_id"])},
                                    headers={"Authorization": f"Bearer {login['server_token']}"})),
            ("deregistration keeps the health flag and rows",
             lambda: client.post_json("api/garmin/deregistration", {"deregistrations": [{"userId": "health-user"}]})),
            ("login again: health flag and rows still there", lambda: _oauth2_login(client, "health-user"))):
        suite.start_test(name)
        resp = action()
        suite.check(resp.ok and _health_flag(config, cs_user_id) == 1 and _health_rows(config, cs_user_id) == (2, 1),
                    name, f"status={resp.status} flag={_health_flag(config, cs_user_id)} rows={_health_rows(config, cs_user_id)}")

    suite.start_test("health.php shows the state")
    result = subprocess.run(["php", "health.php", str(cs_user_id)], cwd=cs_dir, capture_output=True, text=True, timeout=60)
    suite.check(result.returncode == 0 and "Flag: ON" in result.stdout and "sleeps" in result.stdout and "HEALTH_EXPORT yes" in result.stdout,
                "health.php shows the state", result.stdout[-1000:] + result.stderr[-300:])

    suite.start_test("health.php --rebuild --execute")
    ok = _run_php("health.php", [str(cs_user_id), "--rebuild", "--execute"], cs_dir, verbose=suite.verbose)
    suite.check(ok and _health_rows(config, cs_user_id) == (2, 1), "health.php --rebuild --execute")

    suite.start_test("health.php --disable without --execute keeps the data")
    _run_php("health.php", [str(cs_user_id), "--disable"], cs_dir, verbose=suite.verbose)
    suite.check(_health_flag(config, cs_user_id) == 1 and _health_rows(config, cs_user_id) == (2, 1),
                "health.php --disable without --execute keeps the data")
    suite.start_test("health.php --disable --execute keeps the data")
    ok = _run_php("health.php", [str(cs_user_id), "--disable", "--execute"], cs_dir, verbose=suite.verbose)
    suite.check(ok and _health_flag(config, cs_user_id) == 0 and _health_rows(config, cs_user_id) == (2, 1),
                "health.php --disable --execute keeps the data")
    suite.start_test("health.php --delete --execute deletes the data")
    ok = _run_php("health.php", [str(cs_user_id), "--delete", "--execute"], cs_dir, verbose=suite.verbose)
    suite.check(ok and _health_flag(config, cs_user_id) == 0 and _health_rows(config, cs_user_id) == (0, 0),
                "health.php --delete --execute deletes the data")

    suite.start_test("health.php --cleanup runs")
    ok = _run_php("health.php", ["--cleanup", "--execute"], cs_dir, verbose=suite.verbose)
    suite.check(ok, "health.php --cleanup runs")

    # Inactive users lose their health data and flag; active ones keep them
    _run_php("health.php", [str(cs_user_id), "--enable", "--execute"], cs_dir, verbose=suite.verbose)
    client.post_json("api/garmin/health", for_user(dailies, "health-user"))
    active = _oauth2_login(client, "health-active").json_data or {}
    active_id = int(active.get("cs_user_id") or 0)
    _run_php("health.php", [str(active_id), "--enable", "--execute"], cs_dir, verbose=suite.verbose)
    client.post_json("api/garmin/health", for_user(dailies, "health-active"))
    for i, user in enumerate((cs_user_id, active_id)):
        _db_execute(config, "INSERT INTO activity_efforts (file_id, metric, cs_user_id, efforts_version) VALUES (%s, 'hr', %s, 1)", (990400001 + i, user))
        _db_execute(config, "INSERT INTO activity_tracks (file_id, cs_user_id, tracks_version) VALUES (%s, %s, 1)", (990400001 + i, user))
    _db_execute(config, "UPDATE users_usage SET last_ts = DATE_SUB(NOW(), INTERVAL 400 DAY) WHERE cs_user_id = %s", (cs_user_id,))
    suite.start_test("inactive users cleanup deletes health data and turns the flag off")
    ok = _run_php("cleanup_inactive_users.php", ["--days=180", "--skip-optimize"], cs_dir, verbose=suite.verbose)
    suite.check(ok and _health_flag(config, cs_user_id) == 0 and _health_rows(config, cs_user_id) == (0, 0)
                and _health_flag(config, active_id) == 1 and _health_rows(config, active_id) == (1, 1),
                "inactive users cleanup deletes health data and turns the flag off",
                f"inactive flag={_health_flag(config, cs_user_id)} rows={_health_rows(config, cs_user_id)}, "
                f"active flag={_health_flag(config, active_id)} rows={_health_rows(config, active_id)}")
    for table, what in (("activity_efforts", "best efforts"), ("activity_tracks", "tracks")):
        left = [u for u, in _db_query(config, f"SELECT cs_user_id FROM {table} WHERE file_id IN (990400001, 990400002)")]
        suite.start_test(f"and their {what}, not those of active users")
        suite.check(left == [active_id], f"and their {what}, not those of active users", f"left={left}")
        _db_execute(config, f"DELETE FROM {table} WHERE file_id = 990400002")


def _test_health_and_smoke(client: ConnectStatsClient, config: Config, suite: TestSuite, api_dir: str) -> None:
    cs_dir = os.path.join(api_dir, "connectstats")

    suite.start_test("health endpoint ok")
    resp = client.request("GET", "api/status/health")
    data = resp.json_data or {}
    checks = data.get("checks", {})
    suite.check(resp.ok and data.get("status") in ("ok", "warn") and checks.get("db", {}).get("status") == "ok"
                and checks.get("queue", {}).get("workers_alive", 0) > 0 and "revision" in data,
                "health endpoint ok", f"status={resp.status} body={resp.body[:300]!r}")

    suite.start_test("smoke account created, idempotent")
    ok = _run_php("smoke_account.php", ["--execute"], cs_dir, verbose=suite.verbose)
    ok = _run_php("smoke_account.php", ["--execute"], cs_dir, verbose=suite.verbose) and ok
    rows = _db_query(config, "SELECT COUNT(*) FROM tokens WHERE userId = 'cs-smoke-test'")[0][0]
    acts = _db_query(config, "SELECT COUNT(*) FROM activities a JOIN users u ON u.cs_user_id = a.cs_user_id WHERE u.userId = 'cs-smoke-test'")[0][0]
    suite.check(ok and rows == 1 and acts == 3, "smoke account created, idempotent", f"tokens={rows} activities={acts}")

    base = client.base_url
    suite.start_test("smoke test passes")
    ok = _run_php("smoke_test.php", [f"--base={base}"], cs_dir, verbose=suite.verbose)
    suite.check(ok, "smoke test passes")
    suite.start_test("smoke test fails on a wrong revision")
    ok = _run_php("smoke_test.php", [f"--base={base}", "--revision=0000000deadbeef"], cs_dir, verbose=suite.verbose)
    suite.check(not ok, "smoke test fails on a wrong revision")

    # Make the account look dormant for every script that disconnects or cleans up users
    cs_user_id = _db_query(config, "SELECT cs_user_id FROM users WHERE userId = 'cs-smoke-test'")[0][0]
    _db_execute(config, "UPDATE users SET created_ts = '2020-01-01' WHERE cs_user_id = %s", (cs_user_id,))
    _db_execute(config, "UPDATE tokens SET created_ts = '2020-01-01' WHERE userId = 'cs-smoke-test'")
    _db_execute(config, "DELETE FROM users_usage WHERE cs_user_id = %s", (cs_user_id,))
    _db_execute(config, "INSERT INTO users_usage (cs_user_id, days, last_ts, first_ts) VALUES (%s, 1, '2020-01-02', '2020-01-02')", (cs_user_id,))
    _run_php("deregister_dormant_users.php", ["--execute", "--rate=6000"], cs_dir, verbose=suite.verbose)
    _run_php("exchange_oauth2_tokens.php", ["--execute", "--rate=200"], cs_dir, verbose=suite.verbose)
    _run_php("cleanup_inactive_users.php", ["--days=180", "--skip-optimize"], cs_dir, verbose=suite.verbose)
    suite.start_test("scripts skip the smoke account")
    live = _db_query(config, "SELECT COUNT(*) FROM tokens WHERE userId = 'cs-smoke-test' AND userAccessTokenSecret IS NOT NULL AND oauth2_exchanged_ts IS NULL")[0][0]
    acts = _db_query(config, "SELECT COUNT(*) FROM activities WHERE cs_user_id = %s", (cs_user_id,))[0][0]
    assets = _db_query(config, "SELECT COUNT(*) FROM assets s JOIN activities a ON a.file_id = s.file_id WHERE a.cs_user_id = %s", (cs_user_id,))[0][0]
    suite.check(live == 1 and acts == 3 and assets == 3, "scripts skip the smoke account", f"live={live} activities={acts} assets={assets}")
    suite.start_test("smoke test passes after the scripts")
    ok = _run_php("smoke_test.php", [f"--base={base}"], cs_dir, verbose=suite.verbose)
    suite.check(ok, "smoke test passes after the scripts")


def _search(client: ConnectStatsClient, query: str, token_id: int = 1) -> dict:
    resp = client.get(f"api/connectstats/search?token_id={token_id}&{query}", token_id=token_id)
    return resp.json_data if resp.ok and isinstance(resp.json_data, dict) else {}


def _test_sync_cursor(client: ConnectStatsClient, config: Config, suite: TestSuite, garmin_dir: str) -> None:
    """search with after_activity_id: insertion order cursor (connectstats_server#14)."""
    cs_user_id = _db_query(config, "SELECT cs_user_id FROM tokens WHERE token_id = 1")[0][0]
    db_ids = [r[0] for r in _db_query(config, "SELECT activity_id FROM activities WHERE cs_user_id = %s ORDER BY activity_id", (cs_user_id,))]
    db_max = db_ids[-1] if db_ids else 0

    # Plain offset calls report the user's max activity_id, so the app can detect and seed the cursor
    suite.start_test("offset search reports max_activity_id")
    paging = _search(client, "start=0&limit=20").get("paging", {})
    suite.check(paging.get("max_activity_id") == db_max and paging.get("start") == 0 and paging.get("limit") == 20,
                "offset search reports max_activity_id", f"paging={paging}, db max={db_max}")

    # An int in every paging style, not null
    suite.start_test("search reports the total")
    db_total = _db_query(config, "SELECT COUNT(json) FROM activities WHERE cs_user_id = %s", (cs_user_id,))[0][0]
    totals = [_search(client, q).get("paging", {}).get("total") for q in
              ("start=0&limit=20", "summaryStartTimeInSeconds=0&summaryEndTimeInSeconds=2000000000", "after_activity_id=0&limit=100")]
    suite.check(db_total > 0 and totals == [db_total] * 3, "search reports the total", f"totals={totals}, db={db_total}")

    # Whole history from 0, ascending, every row once
    suite.start_test("cursor from 0 returns all in activity_id order")
    answer = _search(client, "after_activity_id=0&limit=100")
    # cs_activity_id is a string, as it has always been (mysqli); the paging ids are ints
    ids = [int(a["cs_activity_id"]) for a in answer.get("activityList", [])]
    paging = answer.get("paging", {})
    suite.check(ids == db_ids and paging.get("max_activity_id") == db_max and paging.get("more") is False
                and paging.get("after_activity_id") == 0 and paging.get("limit") == 100,
                "cursor from 0 returns all in activity_id order", f"ids={ids}, db={db_ids}, paging={paging}")

    # Limit is capped
    suite.start_test("cursor limit capped at 100")
    paging = _search(client, "after_activity_id=0&limit=1000").get("paging", {})
    suite.check(paging.get("limit") == 100, "cursor limit capped at 100", f"paging={paging}")

    # Paging across pages: follow max_activity_id while more, union is everything
    suite.start_test("cursor pages cover everything")
    cursor, seen, pages, ok = 0, set(), 0, True
    while pages < 50:
        answer = _search(client, f"after_activity_id={cursor}&limit=7")
        paging = answer.get("paging", {})
        new = [int(a["cs_activity_id"]) for a in answer.get("activityList", []) if int(a["cs_activity_id"]) > cursor]
        ok = ok and len(new) <= 7 and (not new or max(new) == paging.get("max_activity_id"))
        seen.update(new)
        pages += 1
        cursor = paging.get("max_activity_id", cursor)
        if not paging.get("more"):
            break
    suite.check(ok and seen == set(db_ids) and cursor == db_max, "cursor pages cover everything",
                f"pages={pages}, seen={len(seen)}, db={len(db_ids)}, cursor={cursor}")

    # Children stored before their parent are re-sent with the parent, now linked
    suite.start_test("cursor re-sends earlier children with their parent")
    linked = _db_query(config, "SELECT c.activity_id, p.activity_id FROM activities c, activities p "
                               "WHERE c.parent_activity_id = p.activity_id AND c.activity_id < p.activity_id AND p.cs_user_id = %s "
                               "ORDER BY p.activity_id LIMIT 1", (cs_user_id,))
    if linked:
        child_id, parent_id = linked[0]
        answer = _search(client, f"after_activity_id={parent_id - 1}&limit=1")
        rows = {int(a["cs_activity_id"]): a for a in answer.get("activityList", [])}
        suite.check(parent_id in rows and child_id in rows and int(rows[child_id].get("cs_parent_activity_id") or 0) == parent_id
                    and answer.get("paging", {}).get("max_activity_id") == parent_id,
                    "cursor re-sends earlier children with their parent", f"child={child_id}, parent={parent_id}, got {sorted(rows)}")
    else:
        suite.check(True, "cursor re-sends earlier children with their parent", "no child stored before its parent, skipped")

    # Nothing new: empty list, cursor echoed
    suite.start_test("cursor at the end is empty")
    answer = _search(client, f"after_activity_id={db_max}")
    paging = answer.get("paging", {})
    suite.check(answer.get("activityList") == [] and paging.get("max_activity_id") == db_max and paging.get("more") is False,
                "cursor at the end is empty", f"answer={answer}")

    # An old activity arriving late (backfill) is after the cursor, though older than everything
    template = copy.deepcopy(_load_sample("sample-backfill-activities.json")["activities"][0])
    old = dict(template, summaryId="9100000001", startTimeInSeconds=1262304000)  # 2010-01-01
    old.pop("parentSummaryId", None)
    suite.start_test("late old activity accepted")
    resp = client.post_json("api/garmin/activities", {"activities": [old]})
    suite.check(resp.ok, "late old activity accepted", f"status={resp.status}")
    _wait_for_caches(config, garmin_dir, suite)

    suite.start_test("cursor returns late old activity")
    answer = _search(client, f"after_activity_id={db_max}")
    found = [a.get("summaryId") for a in answer.get("activityList", [])]
    paging = answer.get("paging", {})
    suite.check(found == ["9100000001"] and paging.get("max_activity_id", 0) > db_max and paging.get("more") is False,
                "cursor returns late old activity", f"found={found}, paging={paging}")

    # Another user's cursor never sees these rows; a user without activities gets 0
    suite.start_test("cursor only returns own activities")
    answer = _search(client, "after_activity_id=0", token_id=2)
    other = [a.get("summaryId") for a in answer.get("activityList", []) if a.get("summaryId") in {"9100000001"} | {str(x) for x in found}]
    user2 = _db_query(config, "SELECT COUNT(*) FROM activities a, tokens t WHERE t.token_id = 2 AND a.cs_user_id = t.cs_user_id")[0][0]
    suite.check(not other and len(answer.get("activityList", [])) == user2 and "max_activity_id" in answer.get("paging", {}),
                "cursor only returns own activities", f"answer paging={answer.get('paging')}, user2 rows={user2}")


def run(client: ConnectStatsClient, config: Config, suite: TestSuite) -> None:
    """Run the full destructive integration test."""

    api_dir = os.path.join(PROJECT_ROOT, "api")
    garmin_dir = os.path.join(api_dir, "garmin")

    # 0. Push notification unit tests (no database, no network)
    suite.start_test("notification unit tests")
    result = subprocess.run(["php", os.path.join(PROJECT_ROOT, "setup", "test_notifications.php")],
                            capture_output=True, text=True, timeout=120)
    suite.check(result.returncode == 0, "notification unit tests", result.stdout[-2000:] + result.stderr[-500:])

    # 1. Reset database
    suite.start_test("reset database")
    resp = client.get("api/connectstats/reset", system=True)
    suite.check(resp.ok, "reset database", f"status={resp.status}")
    client.clear_token_cache()

    # 1b. Push notification integration tests: database + mock APNs, own rows only
    suite.start_test("notification integration tests")
    result = subprocess.run(["php", os.path.join(PROJECT_ROOT, "setup", "test_notifications_db.php")],
                            cwd=garmin_dir, capture_output=True, text=True, timeout=120)
    suite.check(result.returncode == 0, "notification integration tests", result.stdout[-3000:] + result.stderr[-500:])

    # 1c. Garmin backfill integration tests: database + backfill mock, own rows only
    suite.start_test("backfill integration tests")
    result = subprocess.run(["php", os.path.join(PROJECT_ROOT, "setup", "test_backfill_db.php")],
                            cwd=garmin_dir, capture_output=True, text=True, timeout=120)
    suite.check(result.returncode == 0, "backfill integration tests", result.stdout[-3000:] + result.stderr[-500:])

    # Import of old activities prepared by setup/garmin_history: own rows only
    suite.start_test("history import integration tests")
    result = subprocess.run(["php", os.path.join(PROJECT_ROOT, "setup", "test_import_history_db.php")],
                            cwd=garmin_dir, capture_output=True, text=True, timeout=120)
    suite.check(result.returncode == 0, "history import integration tests", result.stdout[-3000:] + result.stderr[-500:])

    # 1d. Garmin health data: unit tests, then storing against the database (own rows only)
    suite.start_test("health unit tests")
    result = subprocess.run(["php", os.path.join(PROJECT_ROOT, "setup", "test_health.php")],
                            capture_output=True, text=True, timeout=60)
    suite.check(result.returncode == 0, "health unit tests", result.stdout[-2000:] + result.stderr[-500:])
    suite.start_test("health integration tests")
    result = subprocess.run(["php", os.path.join(PROJECT_ROOT, "setup", "test_health_db.php")],
                            cwd=garmin_dir, capture_output=True, text=True, timeout=120)
    suite.check(result.returncode == 0, "health integration tests", result.stdout[-3000:] + result.stderr[-500:])

    # Health data as the app gets it, and its switch
    suite.start_test("health for the app integration tests")
    result = subprocess.run(["php", os.path.join(PROJECT_ROOT, "setup", "test_health_app_db.php")],
                            cwd=garmin_dir, capture_output=True, text=True, timeout=120)
    suite.check(result.returncode == 0, "health for the app integration tests", result.stdout[-3000:] + result.stderr[-500:])

    # 1e. Weather: both services mocked, own rows only
    suite.start_test("weather integration tests")
    result = subprocess.run(["php", os.path.join(PROJECT_ROOT, "setup", "test_weather_db.php")],
                            cwd=garmin_dir, capture_output=True, text=True, timeout=120)
    suite.check(result.returncode == 0, "weather integration tests", result.stdout[-3000:] + result.stderr[-500:])

    # 2. Register test users
    suite.start_test("register user 1")
    resp = client.get("api/connectstats/user_register?userAccessToken=testtoken&userAccessTokenSecret=testsecret")
    ok1 = resp.ok
    suite.check(ok1, "register user 1", f"status={resp.status}")

    suite.start_test("register user 2")
    resp = client.get("api/connectstats/user_register?userAccessToken=testtoken2&userAccessTokenSecret=testsecret2")
    ok2 = resp.ok
    suite.check(ok2, "register user 2", f"status={resp.status}")

    if not (ok1 and ok2):
        suite.start_test("cannot continue without users")
        suite.check(False, "cannot continue without registered users")
        return

    # 3. Upload activities
    activities_data = _load_sample("sample-backfill-activities.json")
    activities_data = _patch_timestamp(activities_data)
    sent_activities = activities_data.get("activities", [])

    suite.start_test("upload activities")
    resp = client.post_json("api/garmin/activities", activities_data)
    suite.check(resp.ok, "upload activities", f"status={resp.status}, sent {len(sent_activities)}")

    # 4. Upload file notification
    file_data = _load_sample("sample-file-local.json")
    file_data = _patch_timestamp(file_data)

    suite.start_test("upload file notification")
    resp = client.post_json("api/garmin/file", file_data)
    suite.check(resp.ok, "upload file notification", f"status={resp.status}")

    # 5. Process tasks — wait for queue worker, then handle any remaining
    #    The webhook POST triggers queue tasks; give the worker time to process
    suite.start_test("wait for queue processing")
    waited = 0
    max_wait = 10
    while waited < max_wait:
        with config.db_connection() as conn:
            cursor = conn.cursor()
            cursor.execute("SELECT COUNT(*) FROM cache_activities WHERE processed_ts IS NULL")
            pending_act = cursor.fetchone()[0]
            cursor.execute("SELECT COUNT(*) FROM cache_fitfiles WHERE processed_ts IS NULL")
            pending_fit = cursor.fetchone()[0]
        if pending_act == 0 and pending_fit == 0:
            break
        if waited == 0 and suite.verbose:
            print(f"    waiting for queue ({pending_act} activities, {pending_fit} fitfiles pending)...")
        time.sleep(1)
        waited += 1
    if pending_act > 0 or pending_fit > 0:
        # Queue didn't finish — process manually
        suite.check(True, "wait for queue processing", f"timed out, processing manually")

        with config.db_connection() as conn:
            cursor = conn.cursor()
            cursor.execute("SELECT cache_id FROM cache_activities WHERE processed_ts IS NULL ORDER BY cache_id")
            cache_rows = cursor.fetchall()

        suite.start_test("process activity caches")
        all_ok = True
        for (cache_id,) in cache_rows:
            ok = _run_php("runactivities.php", [str(cache_id)], garmin_dir, verbose=suite.verbose)
            if not ok:
                all_ok = False
        suite.check(all_ok, "process activity caches", f"{len(cache_rows)} caches")

        with config.db_connection() as conn:
            cursor = conn.cursor()
            cursor.execute("SELECT cache_id FROM cache_fitfiles WHERE processed_ts IS NULL ORDER BY cache_id")
            fit_cache_rows = cursor.fetchall()

        suite.start_test("process fitfile caches")
        all_ok = True
        for (cache_id,) in fit_cache_rows:
            ok = _run_php("runfitfiles.php", [str(cache_id)], garmin_dir, verbose=suite.verbose)
            if not ok:
                all_ok = False
        suite.check(all_ok, "process fitfile caches", f"{len(fit_cache_rows)} caches")
    else:
        suite.check(True, "wait for queue processing", f"done in {waited}s")

    # 6. Validate activities
    suite.start_test("fetch activities via search")
    resp = client.get("api/connectstats/search?token_id=1&start=0&limit=50", token_id=1)
    suite.check(
        resp.ok and resp.json_data is not None and "activityList" in resp.json_data,
        "fetch activities via search",
        f"status={resp.status}",
    )

    if resp.json_data and "activityList" in resp.json_data:
        fetched = resp.json_data["activityList"]

        # Count comparison
        suite.start_test("activity count matches")
        suite.check(
            len(fetched) == len(sent_activities),
            "activity count matches",
            f"sent={len(sent_activities)}, fetched={len(fetched)}",
        )

        # Check all summaryIds present
        fetched_ids = {a["summaryId"] for a in fetched}
        sent_ids = {a["summaryId"] for a in sent_activities}
        missing = sent_ids - fetched_ids
        suite.start_test("all summaryIds present")
        suite.check(len(missing) == 0, "all summaryIds present",
                     f"missing: {missing}" if missing else "")

        # Verify parent/child relationships
        cs_id_map = {a["cs_activity_id"]: a for a in fetched if "cs_activity_id" in a}
        parent_ok = True
        parent_msg = ""
        for a in fetched:
            if "cs_parent_activity_id" in a and a["cs_parent_activity_id"]:
                if a["cs_parent_activity_id"] not in cs_id_map:
                    parent_ok = False
                    parent_msg = f"orphan child {a.get('cs_activity_id')} -> parent {a['cs_parent_activity_id']}"
                    break
            if a.get("isParent"):
                children = [
                    s for s in fetched
                    if s.get("cs_parent_activity_id") == a["cs_activity_id"]
                ]
                if len(children) == 0:
                    parent_ok = False
                    parent_msg = f"parent {a.get('cs_activity_id')} has no children"
                    break

        suite.start_test("parent/child relationships valid")
        suite.check(parent_ok, "parent/child relationships valid", parent_msg)

    # 6b. Sync cursor: after_activity_id
    _test_sync_cursor(client, config, suite, garmin_dir)

    # 7. Validate auth: wrong token rejected
    suite.start_test("wrong token rejected after rebuild")
    resp = client.get("api/connectstats/search?token_id=1&start=0&limit=50", token_id=2)
    suite.check(resp.status == 401, "wrong token rejected after rebuild", f"got {resp.status}")

    # 8. Notifications without userAccessToken (format after the OAuth 2.0 migration)
    _test_notifications_without_token(client, config, suite, garmin_dir)

    # 8b. FIT extract with fitjson: a real activity gives its session in fitsession
    fit_file_id = _test_fit_extract(client, config, suite, garmin_dir)

    # 8c. activity_metrics at import, and the reprocessing script
    _test_activity_metrics(config, suite, api_dir, fit_file_id)

    # 8c. A user can't read another user's files by file_id or summary_id
    _test_file_access(client, config, suite)
    test_bugreport.run(client, config, suite)

    # 9. Deregistration by token and by userId
    _test_deregistration(client, config, suite)

    # 9a. OAuth 1.0 logins: signed out, or registered again with a secret Garmin didn't confirm
    _test_login_secrets(client, config, suite, api_dir)

    # 9b. Deregistration of dormant users with Garmin (script)
    _test_dormant_deregistration(config, suite, api_dir)

    # 10. Hostile values in notifications
    _test_sql_injection(client, config, suite, garmin_dir)

    # 11. Schema upgrade keeps AUTO_INCREMENT and only changes what changed
    _test_schema_upgrade(client, config, suite, api_dir)

    # 12. OAuth 2.0: login, Bearer auth, exchange, Bearer downloads, refresh, disconnect
    _test_oauth2(client, config, suite, api_dir, garmin_dir)

    # 13. Notification with the Garmin userId in a header instead of the body
    _test_user_id_header(client, config, suite, garmin_dir)

    # 13a. Quotes and accents in activity names, replay of failed pushes
    _test_quotes_and_replay(client, config, suite, garmin_dir)
    _test_manual_update(client, config, suite, garmin_dir)

    # 13b. Garmin health data: push endpoint, health.php, logout/deregistration/cleanups
    _test_health_data(client, config, suite, api_dir)

    # 13c. Health endpoint, smoke account and smoke test, scripts skip the smoke account
    _test_health_and_smoke(client, config, suite, api_dir)
    _test_task_timeout(config, suite)
    _test_delayed_task(config, suite)

    # 13d. Queue workers: database outage, queues whose process is gone, PIDs of other processes
    test_queue.run(config, suite)

    # 13e. MCP sign-in, the PHP side: pairing rules, access ending with every sign-out (own rows
    # only). Late, as its tokens move AUTO_INCREMENT and the tests above expect token 1
    suite.start_test("MCP pairing integration tests")
    result = subprocess.run(["php", os.path.join(PROJECT_ROOT, "setup", "test_mcp_db.php")],
                            cwd=garmin_dir, capture_output=True, text=True, timeout=120)
    suite.check(result.returncode == 0, "MCP pairing integration tests", result.stdout[-3000:] + result.stderr[-500:])

    # 13f. Its pushes and the FIT history of a new connection, against a mock APNs
    suite.start_test("MCP notices and FIT history integration tests")
    result = subprocess.run(["php", os.path.join(PROJECT_ROOT, "setup", "test_mcp_notices_db.php")],
                            cwd=garmin_dir, capture_output=True, text=True, timeout=120)
    suite.check(result.returncode == 0, "MCP notices and FIT history integration tests", result.stdout[-3000:] + result.stderr[-500:])

    # 13f2. Best efforts for the app: the job for the past ones, the cleanup, the answers
    suite.start_test("best efforts for the app integration tests")
    result = subprocess.run(["php", os.path.join(PROJECT_ROOT, "setup", "test_efforts_app_db.php")],
                            cwd=garmin_dir, capture_output=True, text=True, timeout=120)
    suite.check(result.returncode == 0, "best efforts for the app integration tests", result.stdout[-3000:] + result.stderr[-500:])
    test_efforts_app.run(client, config, suite)

    # 13g. The app's MCP endpoints over HTTP
    test_mcp_app.run(client, config, suite)

    # 13h. The app's health endpoints over HTTP
    test_health_app.run(client, config, suite)

    # Deleting one user
    test_delete_user.run(client, config, suite, api_dir)

    # 14. Run schema checks
    test_schema.run(config, suite)

    # Last, as its rows take the next token_id and file_id: a FIT file whose write to S3 fails
    # is kept in the database (own rows only)
    suite.start_test("storage fallback tests")
    result = subprocess.run(["php", os.path.join(PROJECT_ROOT, "setup", "test_storage_db.php")],
                            cwd=garmin_dir, capture_output=True, text=True, timeout=60)
    suite.check(result.returncode == 0, "storage fallback tests", result.stdout[-3000:] + result.stderr[-500:])
