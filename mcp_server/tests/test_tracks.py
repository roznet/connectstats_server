"""find_section_efforts, on the tracks of the shared cases: made by ActivityTracks.php, with the passes that the slow search of
setup/tracks_reference.py finds along every record."""

import base64
import json
import logging
import os
import zlib
from pathlib import Path

import pytest
from mcp import Client

from connectstats_mcp.data import Activity
from connectstats_mcp.fit_reader import FitFile
from connectstats_mcp.server import build_server
from connectstats_mcp.streams import Track, interval_view
from connectstats_mcp.tracks import Place, Trail, turn, usual

from conftest import add_activity

pytestmark = pytest.mark.anyio
DAY = 86400
START = 1700000000  # of every case, 2023-11-14 22:13:20 UTC
CASES = Path(os.environ.get("CS_MCP_TRACKS_CASES") or Path(__file__).resolve().parents[2] / "setup" / "tracks_cases")
NAMES = sorted(p.stem for p in CASES.glob("*.json"))


@pytest.fixture
def anyio_backend():
    return "asyncio"


def case(name):
    return json.loads((CASES / f"{name}.json").read_text())


def point(place):
    return {"lat": place[0], "lon": place[1]}


async def call(store, user=1, **args):
    async with Client(build_server(store, current_user=lambda: user)) as client:
        result = await client.call_tool("find_section_efforts", args)
    return result.content[0].text if result.is_error else json.loads(result.content[0].text)


@pytest.fixture
def add(db):
    """Adds the activities of a case, one per session, `days` after it. @return their activity_ids"""
    def one(name, file_id, days=0, user=1, offset=3600, points=None, hr_source="strap", kind=None):
        c = case(name)
        ids = []
        parent = None
        if len(c["sessions"]) > 1:
            parent = add_activity(db, user, {"summaryId": f"t{file_id}", "startTimeInSeconds": START + days * DAY, "activityType": "MULTI_SPORT", "isParent": True}, file_id)
        for i, (session, track) in enumerate(zip(c["sessions"], c["tracks"])):
            start = session["start_time"] + days * DAY
            ids.append(add_activity(db, user, {"summaryId": f"t{file_id}-{i}", "startTimeInSeconds": start, "startTimeOffsetInSeconds": offset,
                                               "activityType": kind or session["sport"].upper()}, file_id, parent))
            db.execute("INSERT INTO activity_tracks (file_id, session_index, cs_user_id, start_time, min_lat, max_lat, min_lon, max_lon, points) VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s)",
                       [file_id, i, user, start, *(track["box"] or [None] * 4), base64.b64decode(track["points"]) if points is None else points])
            db.execute("INSERT INTO activity_metrics (file_id, session_index, cs_user_id, start_time, hr_source) VALUES (%s, %s, %s, %s, %s)", [file_id, i, user, start, hr_source])
        return ids
    return one


def test_every_case_is_there():
    assert len(NAMES) == 11


@pytest.mark.parametrize("name", NAMES)
async def test_the_same_passes_as_the_slow_search(store, add, name):
    ids = add(name, 1)
    c = case(name)
    # What the track may be off, about 7 m at this speed, and the rounding
    late = 7 / min([3.0, *(s["moving_s"] and s["distance_m"] / s["moving_s"] or 3 for q in c["questions"] for e in q["expected"] for s in e if "end_s" in s)]) + 1
    for q in c["questions"]:
        places = [point(p) for p in q["places"]]
        out = await call(store, point=places[0], **({"to_point": places[1]} if len(places) == 2 else {}))
        assert out["activities"] == {"in_range": len(ids) + 23, "with_track": 0 if name == "no_position" else len(ids),
                                     "without_position": int(name == "no_position"), "not_calculated": 1}
        for activity, expected in zip(ids, q["expected"]):
            found = sorted((p for p in out["passes"] if p["activity_id"] == activity), key=lambda p: p.get("at_s", p.get("start_s")))
            assert len(found) == len(expected), (q["places"], found)
            for got, want in zip(found, expected):
                if "at_s" in want:
                    assert got["at_s"] == pytest.approx(want["at_s"], abs=late) and got["direction"] == want["direction"]
                    continue
                assert (got["start_s"], got["end_s"]) == (pytest.approx(want["start_s"], abs=late), pytest.approx(want["end_s"], abs=late))
                assert got["elapsed_s"] == pytest.approx(want["end_s"] - want["start_s"], abs=2 * late)
                assert got["moving_s"] == pytest.approx(want["moving_s"], abs=2 * late) and got.get("paused_s", 0) == pytest.approx(want["paused_s"], abs=1)
                assert got["distance_km"] == pytest.approx(want["distance_m"] / 1000, abs=0.015)
                assert got["avg_hr_bpm"] == pytest.approx(want["heart_rate"], abs=1.5) and got["avg_power_w"] == pytest.approx(want["power"], abs=4) and got["has_power"]


@pytest.mark.parametrize("name", ["hill_repeats", "pause_and_red_light", "irregular_recording", "loop"])
async def test_get_interval_stats_says_the_same(store, add, name):
    ids = add(name, 1)
    c = case(name)
    a = Activity(ids[0], {"activityType": c["sessions"][0]["sport"].upper()}, 1, None, START)
    track = Track(a, FitFile("ok", {"session": c["sessions"], "event": c["events"]}, c["columns"]))
    a, b = c["questions"][0]["places"]
    out = await call(store, point=point(a), to_point=point(b))
    assert out["passes"]
    for p in out["passes"]:
        row = interval_view(track, p["start_s"], p["end_s"])
        assert row["elapsed_s"] == pytest.approx(p["elapsed_s"], abs=0.6) and row["elapsed_s"] - row["timer_s"] == pytest.approx(p.get("paused_s", 0), abs=0.6)
        assert row["avg_hr_bpm"] == pytest.approx(p["avg_hr_bpm"], abs=1) and row["avg_power_w"] == pytest.approx(p["avg_power_w"], abs=2)
        assert row["distance_km"] == pytest.approx(p["distance_km"], abs=0.004)


async def test_a_section_ranks_every_pass_and_says_where_it_is(store, add):
    c = case("hill_repeats")
    first, second = add("hill_repeats", 1)[0], add("hill_repeats", 2, days=30, hr_source=None)[0]
    bottom, top = (point(p) for p in c["questions"][0]["places"])
    out = await call(store, point=bottom, to_point=top)
    assert out["total"] == 8 and [p["rank"] for p in out["passes"]] == list(range(1, 9)) and [p["elapsed_s"] for p in out["passes"]] == sorted(p["elapsed_s"] for p in out["passes"])
    best = out["passes"][0]
    assert best["activity_id"] == first and best["date"] == "2023-11-14" and best["type"] == "RUNNING" and best["direction"] == "E" and best["hr_source"] == "strap"
    assert out["passes"][1]["activity_id"] == second and out["passes"][1]["hr_source"] == "unknown" and out["passes"][1]["date"] == "2023-12-14"
    assert best["avg_pace"].endswith("/km") and "power_note" not in out and out["sources"]["elapsed_s"] == "computed" and "loop" not in out
    few = await call(store, point=bottom, to_point=top, limit=3, start_date="2023-12-01")
    assert (few["total"], few["returned"], len(few["passes"])) == (4, 3, 3) and few["activities"]["in_range"] == 1
    assert (await call(store, point=bottom, to_point=top, sport="CYCLING"))["passes"] == []
    text = json.dumps(out)
    assert not any(str(v)[:7] in text for v in (*bottom.values(), *top.values()))  # where they live isn't repeated


async def test_a_point_gives_every_pass_newest_first(store, add):
    old, new = add("hill_repeats", 1)[0], add("hill_repeats", 2, days=30)[0]
    out = await call(store, point=point(case("hill_repeats")["questions"][2]["places"][0]))
    assert [p["activity_id"] for p in out["passes"]] == [new] * 8 + [old] * 8 and out["passes"][0]["direction"] == "S"
    last = out["passes"][-1]
    assert last["time_local"] == "23:20" and set(last) == {"activity_id", "type", "date", "time_local", "at_s", "direction"}


async def test_another_way_is_flagged_and_last(store, add):
    add("detour", 1)
    a, b = (point(p) for p in case("detour")["questions"][0]["places"])
    out = await call(store, point=a, to_point=b)
    assert [(p.get("rank"), p.get("other_way")) for p in out["passes"]] == [(1, None), (2, None), (None, True)] and out["other_way"] == 1
    assert out["reference"]["distance_km"] == pytest.approx(0.8, abs=0.01) and "most of these passes" in out["reference"]["from"]


def test_the_usual_length():
    assert usual([800, 805, 1000, 5000, 9000]) == 800 and usual([]) is None and usual([300]) == 300 and usual([2000, 500]) == 500
    assert usual([500, 2000, 2050, 2100]) == 2000


async def test_a_stretch_of_an_activity(store, add):
    c = case("detour")
    first, again = add("detour", 1)[0], add("detour", 2, days=1)[0]
    whole = c["questions"][0]["expected"][0]
    by_time = await call(store, stretch={"activity_id": first, "start_s": whole[1]["start_s"], "end_s": whole[1]["end_s"]})
    assert by_time["reference"]["activity_id"] == first and by_time["reference"]["distance_km"] == pytest.approx(1.06, abs=0.01)
    assert [(p["activity_id"], p.get("rank")) for p in by_time["passes"]][:2] == [(first, 1), (again, 2)] and by_time["other_way"] == 4
    by_distance = await call(store, stretch={"activity_id": again, "start_km": 0.2, "end_km": 1.0})
    assert by_distance["total"] == 6 and by_distance["other_way"] == 2 and by_distance["reference"]["start_s"] == pytest.approx(29, abs=1.5)
    assert "100 m or more" in await call(store, stretch={"activity_id": first, "start_s": 30, "end_s": 40})
    assert "No position was recorded" in await call(store, stretch={"activity_id": first, "start_s": 30, "end_s": 99999})


async def test_a_loop(store, add):
    ride = add("loop", 1)[0]
    lap = case("loop")["questions"][0]["expected"][0][1]
    out = await call(store, stretch={"activity_id": ride, "start_s": lap["start_s"], "end_s": lap["end_s"]})
    assert out["loop"] and out["total"] == 3 and [p["rank"] for p in out["passes"]] == [1, 2, 3] and out["passes"][0]["start_s"] > out["passes"][1]["start_s"]
    # Two laps are found as two laps, though the place is passed in the middle
    two = await call(store, stretch={"activity_id": ride, "start_s": lap["start_s"], "end_s": case("loop")["questions"][0]["expected"][0][2]["end_s"]})
    assert [round(p["distance_km"]) for p in two["passes"] if p.get("rank")] == [4]


async def test_what_is_not_known_is_said(store, db, add):
    add("detour", 1)
    add("no_position", 2)
    broken = add("detour", 3, points=b"not a track")[0]
    add("detour", 4, days=1)
    db.execute("UPDATE activity_tracks SET points = NULL, min_lat = NULL WHERE file_id = 4")  # its records couldn't be read
    indoor, unread = (db.query("SELECT activity_id FROM activities WHERE file_id = %s", [f])[0]["activity_id"] for f in (2, 4))
    a = point(case("detour")["questions"][0]["places"][0])
    out = await call(store, point=a, start_date="2023-11-01", end_date="2023-11-30")
    assert out["activities"] == {"in_range": 4, "with_track": 1, "without_position": 1, "not_calculated": 2} and "more passes" in out["not_calculated_note"]
    stretch = {"start_s": 0, "end_s": 100}
    assert "without GPS" in await call(store, stretch={"activity_id": indoor, **stretch})
    assert "wasn't read yet" in await call(store, stretch={"activity_id": unread, **stretch})
    assert "track of this activity can't be read" in await call(store, stretch={"activity_id": broken, **stretch})
    db.execute("UPDATE activity_tracks SET points = '' WHERE file_id = 3")  # a box, but nothing in it
    assert "track of this activity can't be read" in await call(store, stretch={"activity_id": broken, **stretch})


async def test_without_power_it_could_be_an_e_bike(store, db, add):
    add("detour", 1)
    raw = bytearray(zlib.decompress(db.query("SELECT points FROM activity_tracks WHERE file_id = 1")[0]["points"]))
    raw[1] &= ~4
    db.execute("UPDATE activity_tracks SET points = %s", [zlib.compress(bytes(raw[:18 + (len(raw) - 18) * 9 // 11]))])
    a, b = (point(p) for p in case("detour")["questions"][0]["places"])
    out = await call(store, point=a, to_point=b)
    assert all(p["has_power"] is False and "avg_power_w" not in p for p in out["passes"]) and "e-bike" in out["power_note"]


async def test_a_leg_and_its_parent(store, db, add):
    ride, run = add("multisport", 1)
    parent = db.query("SELECT activity_id FROM activities WHERE file_id = 1 AND parent_activity_id IS NULL")[0]["activity_id"]
    refused = await call(store, stretch={"activity_id": parent, "start_s": 0, "end_s": 100})
    assert str(ride) in refused and str(run) in refused
    out = await call(store, stretch={"activity_id": run, "start_s": 100, "end_s": 400}, sport="CYCLING")
    assert [p["activity_id"] for p in out["passes"]] == [ride]
    # 300 s at 3 m/s: the run's own track, not that of the ride before it in the file
    assert out["reference"]["distance_km"] == pytest.approx(0.9, abs=0.01)
    out = await call(store, stretch={"activity_id": run, "start_s": 100, "end_s": 400}, sport="RUNNING")
    assert [(p["activity_id"], p["rank"]) for p in out["passes"]] == [(run, 1)] and out["passes"][0]["elapsed_s"] == pytest.approx(300, abs=3)


async def test_another_users_tracks_never_show(store, db, add):
    theirs = add("detour", 1, user=2)[0]
    add_activity(db, 1, {"summaryId": "wrong", "startTimeInSeconds": START, "activityType": "CYCLING"}, 1)  # a row that wrongly points to their file
    a, b = (point(p) for p in case("detour")["questions"][0]["places"])
    out = await call(store, point=a, to_point=b, start_date="2023-11-01")
    assert out["passes"] == [] and out["activities"] == {"in_range": 1, "with_track": 0, "without_position": 0, "not_calculated": 1} and "reference" not in out
    assert "No activity" in await call(store, stretch={"activity_id": theirs, "start_s": 30, "end_s": 140})


async def test_what_to_ask(store, caplog):
    p = {"lat": 10.51234, "lon": 20.61234}
    caplog.set_level(logging.DEBUG)
    for wrong in ({}, {"to_point": p}, {"point": p, "stretch": {"activity_id": 1, "start_s": 0, "end_s": 9}}):
        assert "Give a point" in await call(store, **wrong)
    assert "stretch needs start_s and end_s" in await call(store, stretch={"activity_id": 1, "start_s": 5})
    await call(store, point=p)
    await call(store, point=p | {"lat": 91.51234})
    assert not any(v in r.getMessage() for r in caplog.records if r.name.startswith(("connectstats", "mcp.server.mcpserver")) for v in ("51234", "61234"))


def test_the_box():
    box = (10.0, 10.1, 179.9, 180.2)  # over the meridian
    assert turn(box, Place(10.05, 179.95), 45) == 0 and turn(box, Place(10.05, -179.9), 45) == 360 and turn(box, Place(10.05, -179.7), 45) is None
    assert turn(box, Place(10.1003, 180), 45) == 0 and turn(box, Place(10.1005, 180), 45) is None
    assert turn((0, 1, -180.0, -179.9), Place(0.5, 180), 45) == -360


def test_a_track_of_another_format_is_not_read():
    raw = zlib.decompress(base64.b64decode(case("waiting")["tracks"][0]["points"]))
    for wrong in (b"\x02" + raw[1:], raw[:-1], raw[:18]):
        with pytest.raises(ValueError):
            Trail(zlib.compress(wrong))
