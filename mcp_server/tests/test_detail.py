"""Laps, splits and strength sets: from the messages of a FIT file to the answer. The messages are
invented, in the shape `fitjson activity` gives them."""

import json
import threading
from http.server import BaseHTTPRequestHandler, HTTPServer

import pytest
from mcp import Client

from connectstats_mcp.detail import exercise_view
from connectstats_mcp.fit_reader import FitFile, FitReader
from connectstats_mcp.server import build_server

pytestmark = pytest.mark.anyio

START = 1557209607  # of the ride in conftest.py
RUN_LAP = {"start_time": START, "sport": "running", "total_timer_time": 300.04, "total_elapsed_time": 330.5, "total_distance": 1000.0,
           "enhanced_avg_speed": 3.333, "enhanced_max_speed": 4.0, "avg_heart_rate": 150, "max_heart_rate": 162, "avg_running_cadence": 84,
           "avg_fractional_cadence": 0.5, "total_ascent": 0, "lap_trigger": "distance", "start_position_lat": 10.5, "nec_long": 20.5}


@pytest.fixture
def anyio_backend():
    return "asyncio"


class Fake:
    """A reader that answers what it's told, and keeps what it was asked."""

    def __init__(self, status="ok", **messages):
        self.file, self.asked = FitFile(status, {"session": [{"start_time": START}], **messages} if status == "ok" else {}), []

    def read(self, cs_user_id, file_id, records=False, location=False):
        self.asked.append((cs_user_id, file_id))
        return self.file


async def get(store, reader, activity_id, include=("laps", "splits", "sets"), user=1):
    async with Client(build_server(store, current_user=lambda: user, fit_reader=reader)) as client:
        result = await client.call_tool("get_activity", {"activity_id": activity_id, "include": list(include)})
    assert not result.is_error, result.content[0].text
    return json.loads(result.content[0].text)


def activity_id(db, summary_id="3625596416"):
    return db.query("SELECT activity_id FROM activities WHERE summaryId = %s", [summary_id])[0]["activity_id"]


async def test_the_file_is_only_read_when_asked_for(store, db):
    reader = Fake(lap=[RUN_LAP])
    plain = await get(store, reader, activity_id(db), ["location"])
    assert reader.asked == [] and not {"laps", "splits", "sets", "detail_missing"} & set(plain)
    out = await get(store, reader, activity_id(db), ["laps"])
    assert reader.asked == [(1, 501)] and "splits" not in out and "sets" not in out


async def test_a_run_lap(store, db):
    out = await get(store, Fake(lap=[RUN_LAP, {**RUN_LAP, "start_time": START + 331, "avg_heart_rate": 0, "lap_trigger": "session_end"}]), activity_id(db))
    assert out["laps"][0] == {
        "index": 1, "start_offset_s": 0, "timer_s": 300, "elapsed_s": 330.5, "distance_km": 1, "avg_speed_kmh": 12, "max_speed_kmh": 14.4,
        "avg_hr_bpm": 150, "max_hr_bpm": 162, "elevation_gain_m": 0, "avg_pace": "5:00 /km", "avg_run_cadence_spm": 169, "trigger": "distance"}
    second = out["laps"][1]
    assert second["start_offset_s"] == 331 and "avg_hr_bpm" not in second  # 0 is "not measured"
    assert out["splits"] == [] and out["sets"] == [] and "detail_missing" not in out  # read, and there are none
    assert "splits_note" not in out and "auto lap" in out["laps_note"]
    assert out["sources"]["avg_run_cadence_spm"] == "measured"


async def test_a_ride_lap_has_power_and_no_pace(store, db):
    lap = {"start_time": START, "sport": "cycling", "avg_speed": 5.0, "avg_cadence": 85, "avg_power": 180, "normalized_power": 195, "total_timer_time": 60}
    (row,) = (await get(store, Fake(lap=[lap]), activity_id(db)))["laps"]
    assert (row["avg_bike_cadence_rpm"], row["avg_power_w"], row["normalized_power_w"], row["avg_speed_kmh"]) == (85, 180, 195, 18)
    assert "avg_pace" not in row
    (row,) = (await get(store, Fake(lap=[{**lap, "sport": "rowing"}]), activity_id(db)))["laps"]
    assert not any("cadence" in k for k in row)  # what it counts isn't known there


async def test_a_very_long_list_is_cut_and_says_so(store, db):
    out = await get(store, Fake(split=[{"split_type": "ascent_split", "start_time": START + i} for i in range(301)]), activity_id(db))
    assert len(out["splits"]) == 300 and "300 of 301" in out["splits_left_out"] and "laps_left_out" not in out


async def test_splits_have_their_vertical_speed(store, db):
    splits = [{"split_type": "ascent_split", "start_time": START, "total_elapsed_time": 600, "total_ascent": 100, "avg_vert_speed": 0.167},
              {"split_type": "descent_split", "start_time": START + 600, "total_elapsed_time": 60, "total_descent": 90, "avg_vert_speed": -1.5}]
    up, down = (await get(store, Fake(split=splits), activity_id(db)))["splits"]
    assert (up["type"], up["elevation_gain_m"], up["avg_vertical_speed_m_per_h"]) == ("ascent_split", 100, 601)
    assert (down["type"], down["start_offset_s"], down["avg_vertical_speed_m_per_h"]) == ("descent_split", 600, -5400)


async def test_sets_of_a_workout(store, db):
    def a_set(at, kind="active", **fields):
        return {"start_time": START + at, "set_type": kind, "duration": 30.0, **fields}

    sets = [a_set(0, "rest", duration=5.0),
            a_set(5, category=["banded_exercises"], category_subtype=[35], repetitions=12, weight=0, wkt_step_index="message_index_0", wkt_step_index_value=0),
            a_set(35, "rest", duration=20.0), a_set(55, "rest", duration=10.5),
            a_set(66, category="hip_stability", category_subtype=1),
            a_set(96, category=["squat"], category_subtype=[9999], repetitions=5, weight=42.5)]
    splits = [{"start_time": START + 5, "total_elapsed_time": 30.4, "avg_heart_rate": 101, "max_heart_rate": 110, "min_heart_rate": 90},
              {"start_time": START + 35, "total_elapsed_time": 31, "avg_heart_rate": 80},
              {"start_time": START + 66, "total_elapsed_time": 60, "avg_heart_rate": 120}]
    out = await get(store, Fake(set=sets, split=splits), activity_id(db), ["sets"])
    assert out["rest_before_first_set_s"] == 5
    assert out["sets"] == [
        {"set": 1, "start_offset_s": 5, "exercise": "row", "exercise_category": "banded_exercises", "from_workout": True, "reps": 12, "duration_s": 30,
         "avg_hr_bpm": 101, "max_hr_bpm": 110, "min_hr_bpm": 90, "rest_after_s": 30.5},
        {"set": 2, "start_offset_s": 66, "exercise": "dead_bug", "exercise_category": "hip_stability", "duration_s": 30, "avg_hr_bpm": 120, "hr_covers_sets": 2},
        {"set": 3, "start_offset_s": 96, "exercise": "squat (9999)", "exercise_category": "squat", "reps": 5, "weight_kg": 42.5, "duration_s": 30,
         "avg_hr_bpm": 120, "hr_covers_sets": 2}]


@pytest.mark.parametrize("message, expected", [
    ({}, {"exercise": None}),
    ({"category": "unknown"}, {"exercise": None}),
    ({"category": ["unknown", None], "category_subtype": [None, None]}, {"exercise": None}),
    ({"category": ["plank"]}, {"exercise": "plank", "exercise_category": "plank"}),
    ({"category": ["calf_raise", None], "category_subtype": [9, None]},
     {"exercise": "single_leg_bent_knee_calf_raise", "exercise_category": "calf_raise"}),
    # as a free session has them: several, and fewer numbers than categories
    ({"category": ["deadlift", "deadlift", "squat"], "category_subtype": [0, 25]}, {"exercise": None, "exercise_candidates": ["deadlift", "squat"]}),
    ({"category": ["deadlift", "squat"], "category_subtype": [0, 6]}, {"exercise": None, "exercise_candidates": ["barbell_deadlift", "barbell_back_squat"]}),
    ({"category": ["deadlift"], "category_subtype": [0, 25]}, {"exercise": None, "exercise_candidates": ["deadlift"]}),
    ({"category": ["squat", "unknown"], "category_subtype": [6, 0]}, {"exercise": None, "exercise_candidates": ["barbell_back_squat"]}),
    ({"category": "exercise_category_99", "category_subtype": 2}, {"exercise": "exercise_category_99 (2)", "exercise_category": "exercise_category_99"}),
])
def test_an_exercise_is_only_named_when_the_file_is_sure(message, expected):
    assert exercise_view(message) == expected


@pytest.mark.parametrize("status, says", [("damaged", "damaged"), ("unreadable", "can't be read"), ("no_session", "holds no activity data"),
                                          ("unavailable", "right now"), ("not_found", "no FIT file"), ("no_fit_file", "no FIT file"), ("new_status", "right now")])
async def test_not_read_is_never_none(store, db, status, says):
    out = await get(store, Fake(status), activity_id(db))
    assert out["laps"] is None and out["splits"] is None and out["sets"] is None
    assert says in out["detail_missing"] and out["fit_session"]["sport"] == "cycling"  # the rest of the answer stays


async def test_no_file_and_no_reader(store, db):
    reader = Fake()
    out = await get(store, reader, activity_id(db, "3647218751"))
    assert out["laps"] is None and "no FIT file" in out["detail_missing"] and reader.asked == []
    assert "right now" in (await get(store, None, activity_id(db)))["detail_missing"]


async def test_another_users_activity_never_reaches_the_reader(store, db):
    reader = Fake()
    async with Client(build_server(store, current_user=lambda: 1, fit_reader=reader)) as client:
        result = await client.call_tool("get_activity", {"activity_id": db.other_activity_id, "include": ["laps"]})
    assert result.is_error and reader.asked == []


async def test_a_leg_gets_its_own_laps(store, db):
    parent = activity_id(db, "4018666911")
    db.execute("UPDATE activities SET file_id = 600 WHERE activity_id = %s OR parent_activity_id = %s", [parent, parent])
    legs = db.query("SELECT activity_id, startTimeInSeconds AS start FROM activities WHERE parent_activity_id = %s ORDER BY startTimeInSeconds", [parent])
    first, second = legs[0]["start"], legs[1]["start"]
    reader = Fake(session=[{"start_time": first}, {"start_time": second}],
                  lap=[{"start_time": first, "sport": "rowing"}, {"start_time": second - 1, "sport": "rowing"}, {"start_time": second, "sport": "transition"}])
    all_of_it = await get(store, reader, parent)
    assert [lap["sport"] for lap in all_of_it["laps"]] == ["rowing", "rowing", "transition"]
    assert all_of_it["laps"][2]["start_offset_s"] == second - first
    assert len((await get(store, reader, legs[0]["activity_id"]))["laps"]) == 2
    (own,) = (await get(store, reader, legs[1]["activity_id"]))["laps"]
    assert own["start_offset_s"] == 0
    third = await get(store, reader, legs[2]["activity_id"])
    assert third["laps"] is None and "parent activity" in third["detail_missing"]


# --- the HTTP client


@pytest.fixture
def service():
    """A stand-in for docker/fit-reader: answers `reply`, keeps the requests."""
    class Handler(BaseHTTPRequestHandler):
        reply, seen = (200, b"{}", {}), []

        def do_GET(self):
            Handler.seen.append((self.path, self.headers["X-Fit-Reader-Secret"]))
            status, body, headers = Handler.reply
            self.send_response(status)
            for k, v in headers.items():
                self.send_header(k, v)
            self.end_headers()
            self.wfile.write(body)

        def log_message(self, *args):
            pass

    server = HTTPServer(("127.0.0.1", 0), Handler)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    Handler.url = f"http://127.0.0.1:{server.server_port}"
    yield Handler
    server.shutdown()
    server.server_close()


def test_the_client_sends_the_secret_and_the_user(service, monkeypatch):
    monkeypatch.setenv("http_proxy", "http://127.0.0.1:1")  # not for the service next door
    service.reply = (200, json.dumps({"status": "ok", "messages": {"lap": [{"sport": "running"}, 3]}}).encode(), {})
    assert FitReader(service.url, "s3cret").read(7, 501) == FitFile("ok", {"lap": [{"sport": "running"}]})
    assert service.seen == [("/fit?file_id=501&cs_user_id=7", "s3cret")]


@pytest.mark.parametrize("reply", [(503, b'{"status":"unavailable"}', {}), (403, b"", {}), (200, b"<html>", {}), (200, b"[]", {}), (200, b'{"status":"ok","messages":[]}x', {}),
                                   (302, b"", {"Location": "http://127.0.0.1:1/"})])
def test_a_failing_reader_is_unavailable_and_logged(service, caplog, reply):
    service.reply = reply
    assert FitReader(service.url, "s3cret").read(7, 501).status == "unavailable"
    assert len(service.seen) == 1 and "fit-reader: failed" in caplog.text and "s3cret" not in caplog.text


def test_records_are_asked_for_and_must_come(service):
    service.reply = (200, json.dumps({"status": "ok", "messages": {}, "records": {"timestamp": [1, 2], "x": 3}}).encode(), {})
    assert FitReader(service.url, "s3cret").read(7, 501, records=True, location=True) == FitFile("ok", {}, {"timestamp": [1, 2]})
    assert service.seen == [("/fit?file_id=501&cs_user_id=7&records=1&location=1", "s3cret")]
    service.reply = (200, b'{"status":"ok","messages":{}}', {})  # a reader from before: not a file without records
    assert FitReader(service.url, "s3cret").read(7, 501, records=True).status == "unavailable"


def test_too_long_an_answer_is_not_unavailable(service, monkeypatch, caplog):
    monkeypatch.setattr("connectstats_mcp.fit_reader.MAX_BYTES", 40)
    service.reply = (200, b'{"status":"ok","messages":{},"records":{}}', {})
    assert FitReader(service.url, "s3cret").read(7, 501, records=True).status == "too_long"
    assert "over 40 bytes" in caplog.text and "s3cret" not in caplog.text


def test_no_reader_at_all(caplog):
    assert FitReader("http://127.0.0.1:1", "s3cret").read(7, 501).status == "unavailable"
    assert "fit-reader: failed, URLError" in caplog.text
