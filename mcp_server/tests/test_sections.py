"""find_section_efforts: the search on the shared cases (setup/track_cases/, written by api/lib/ActivityTrack.php) against a
slow search on every record, and the tool on rows of `activity_tracks` as the server stores them."""

import base64
import json
import math
import os
import statistics
from pathlib import Path

import pytest
from mcp import Client

from connectstats_mcp.fit_reader import FitFile
from connectstats_mcp.sections import FIELDS, LEAVE, OTHER_WAY, Point, decode, near, passes_at, sections, track_offset
from connectstats_mcp.server import build_server

from conftest import add_activity

pytestmark = pytest.mark.anyio
CASES = Path(os.environ.get("CS_MCP_TRACK_CASES") or Path(__file__).resolve().parents[2] / "setup" / "track_cases")
NAMES = ["hill_repeats", "loop_with_hole", "detour", "multisport", "meridian", "indoor"]
USER, OTHER = 5, 6


@pytest.fixture
def anyio_backend():
    return "asyncio"


def case(name):
    return json.loads((CASES / f"{name}.json").read_text())


def tracks(c):
    return [decode(base64.b64decode(t["points"])) for t in c["tracks"]]


def metres(lat1, lon1, lat2, lon2):
    p1, p2 = math.radians(lat1), math.radians(lat2)
    a = math.sin((p2 - p1) / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(math.radians(lon2 - lon1) / 2) ** 2
    return 2 * 6371008.8 * math.asin(min(1, math.sqrt(a)))


def records(c, index):
    """The records of a session with a position: (offset, lat, lon, distance, hr, power)."""
    session, columns = c["input"]["sessions"][index], c["input"]["columns"]
    start = session["start_time"]
    end = start + session["total_elapsed_time"] if len(c["input"]["sessions"]) > 1 else math.inf
    return [(t - start, columns["position_lat"][i], columns["position_long"][i], columns["distance"][i], columns["heart_rate"][i],
             (columns.get("power") or [None] * len(columns["timestamp"]))[i])
            for i, t in enumerate(columns["timestamp"]) if start <= t < end and columns["position_lat"][i] is not None]


def slow_passes(recs, at, radius):
    """Every record against the point: the closest record of each time it came within the radius."""
    found, best = [], None
    for r in recs:
        d = metres(r[1], r[2], at[0], at[1])
        if d <= radius:
            if best is None or d < best[0]:
                best = (d, r)
        elif d > LEAVE * radius and best is not None:
            found.append(best[1])
            best = None
    return found + ([best[1]] if best else [])


def slow_sections(recs, first, second, radius):
    moments = sorted([(r[0], 1, r) for r in slow_passes(recs, first, radius)] + [(r[0], 0, r) for r in slow_passes(recs, second, radius)])
    out, started = [], None
    for t, is_first, r in moments:
        if is_first:
            started = r
        elif started is not None:
            if t > started[0]:
                out.append((started, r))
            started = None
    return out


def recs_of(c, track):
    """The records of the session of this track."""
    return records(c, tracks(c).index(track))


def test_the_cases_are_there():
    assert sorted(p.stem for p in CASES.glob("*.json")) == sorted(NAMES)


@pytest.mark.parametrize("name", NAMES)
def test_reads_the_binary_as_written(name):
    c = case(name)
    for stored, track in zip(c["tracks"], tracks(c)):
        assert len(track["offset_s"]) == stored["point_count"]
        if stored["point_count"]:
            assert [min(track["lat"]), max(track["lat"]), min(track["lon"]), max(track["lon"])] == pytest.approx(stored["box"], abs=1e-9)
            assert {name: track[name][-1] for name, _ in FIELDS} == pytest.approx(stored["last_point"], abs=1e-9)
        else:
            assert stored["box"] is None and stored["points"] == ""


def test_unreadable_is_none_never_a_wrong_track():
    assert decode(None) is None and decode(b"not zlib") is None and decode(base64.b64decode("eJwrycgsVgCh4tLUvJRUhXSFhJzEnKqiSgBTAQhG")) is None
    assert decode(b"") == {name: [] for name, _ in FIELDS}


@pytest.mark.parametrize("name", [n for n in NAMES if n != "indoor"])
def test_passes_against_every_record(name):
    """The number worked out by hand, and the time, length and averages of each pass as every record gives them."""
    c = case(name)
    for q in c["questions"]:
        found, slow = [], []
        for index, track in enumerate(tracks(c)):
            recs = records(c, index)
            if len(q["points"]) == 1:
                found += [(track, m) for m in passes_at(track, Point(*q["points"][0]), 30)]
                slow += slow_passes(recs, q["points"][0], 30)
            else:
                found += [(track, pair) for pair in sections(track, Point(*q["points"][0]), Point(*q["points"][1]), 30)]
                slow += slow_sections(recs, q["points"][0], q["points"][1], 30)
        assert len(found) == len(slow) == q["passes"], q["about"]
        for (track, got), want in zip(found, slow):
            if len(q["points"]) == 1:
                # Standing at the point during a pause: any moment of it is right
                after = next((r[0] for r in recs_of(c, track) if r[0] > want[0]), want[0])
                assert want[0] - 1.5 <= track_offset(track, got) <= max(after, want[0] + 1.5), q["about"]
                assert got.distance <= metres(want[1], want[2], *q["points"][0]) + 0.5
                continue
            start, end = got
            # Within the spacing of the points: at a corner next to the point, a line between two points cuts it
            assert track_offset(track, start) == pytest.approx(want[0][0], abs=2.5) and track_offset(track, end) == pytest.approx(want[1][0], abs=2.5)
            length = end.value(track, "distance_m") - start.value(track, "distance_m")
            assert length == pytest.approx(want[1][3] - want[0][3], rel=0.02, abs=5), q["about"]
            hr = [r[4] for r in records(c, 0) if want[0][0] < r[0] <= want[1][0] and r[4] is not None]
            seconds = end.value(track, "hr_s") - start.value(track, "hr_s")
            assert (end.value(track, "hr") - start.value(track, "hr")) / seconds == pytest.approx(statistics.mean(hr), abs=1), q["about"]


def test_a_pass_starts_after_leaving_the_area():
    """A track that comes in and out of the radius passes once; one that goes away and comes back, twice."""
    def line(*ys):
        n = len(ys)
        return {"offset_s": [float(i) for i in range(n)], "lat": [y / 111195.08 for y in ys], "lon": [0.0] * n, "distance_m": [0.0] * n,
                "moving_s": [0.0] * n, "hr": [0.0] * n, "hr_s": [0.0] * n, "power": [0.0] * n, "power_s": [0.0] * n, "piece": [0.0] * n}
    assert len(passes_at(line(-100, -20, 0, 25, 20, 100), Point(0, 0), 30)) == 1
    assert len(passes_at(line(-100, 0, 100, 0, -100), Point(0, 0), 30)) == 2
    track = line(-100, -50, 50, 100)
    track["piece"] = [0.0, 0.0, 1.0, 1.0]  # a hole between -50 and 50 m: no line over it
    assert passes_at(track, Point(0, 0), 30) == []


def test_the_box_with_its_margin():
    box = (10.0, 10.01, 20.0, 20.01)
    assert near(box, Point(10.005, 20.005), 30) and near(box, Point(10.0102, 20.005), 30) and not near(box, Point(10.0105, 20.005), 30)
    assert near((-16.6, -16.4, 179.9, 179.9999), Point(-16.5, -180.0), 30)  # across the meridian
    assert not near(None, Point(0, 0), 30)


# The tool, on rows as the server stores them

DAY = 86400


@pytest.fixture
def add(db):
    """Adds the activities of a case with their tracks. @return their activity_ids, legs only for a multisport one."""
    def one(name, file_id, user=USER, kind="CYCLING", days=0, hr_source="strap", stored=True):
        c = case(name)
        sessions = c["input"]["sessions"]
        start = sessions[0]["start_time"] + days * DAY
        legs = []
        parent = None
        if len(sessions) > 1:
            parent = add_activity(db, user, {"summaryId": f"t{file_id}p", "startTimeInSeconds": start, "activityType": "MULTI_SPORT", "isParent": True}, file_id)
        for index, (session, track) in enumerate(zip(sessions, c["tracks"])):
            at = session["start_time"] + days * DAY
            kinds = {"running": "RUNNING", "cycling": kind}
            legs.append(add_activity(db, user, {"summaryId": f"t{file_id}-{index}", "startTimeInSeconds": at, "activityType": kinds[session["sport"]]}, file_id, parent))
            db.execute("INSERT INTO activity_metrics (file_id, session_index, cs_user_id, start_time, hr_source) VALUES (%s, %s, %s, %s, %s)",
                       [file_id, index, user, at, hr_source])
            if stored:
                box = track["box"] or [None] * 4
                db.execute("INSERT INTO activity_tracks (file_id, session_index, cs_user_id, start_time, track_version, point_count, min_lat, max_lat, "
                           "min_lon, max_lon, points) VALUES (%s, %s, %s, %s, 1, %s, %s, %s, %s, %s, %s)",
                           [file_id, index, user, at, track["point_count"], *box, base64.b64decode(track["points"])])
        return legs
    return one


async def call(store, user=USER, reader=None, tool="find_section_efforts", **args):
    async with Client(build_server(store, current_user=lambda: user, **({"fit_reader": reader} if reader else {}))) as client:
        result = await client.call_tool(tool, args)
    return result.content[0].text if result.is_error else json.loads(result.content[0].text)


def where(points):
    return [{"lat": lat, "lon": lon} for lat, lon in points]


async def test_a_climb_every_time(store, add):
    hill = case("hill_repeats")["questions"]
    [first] = add("hill_repeats", 901)
    [second] = add("hill_repeats", 902, days=7, hr_source="wrist")
    out = await call(store, points=where(hill[1]["points"]))
    assert out["passes_found"] == 6 and out["activities"] == {"in_range": 2, "with_track": 2, "no_position": 0, "not_calculated": 0, "searched": 2}
    passes = out["passes"]
    assert [p["elapsed_s"] for p in passes] == sorted(p["elapsed_s"] for p in passes)  # the fastest first
    assert [p["elapsed_s"] for p in passes] == pytest.approx([166.7] * 4 + [191.7] * 2, abs=0.5)  # the second climb has a pause of 25 s
    assert {p["activity_id"] for p in passes[-2:]} == {first, second}
    p = next(p for p in passes if p["activity_id"] == first)
    assert p["distance_km"] == pytest.approx(0.5, abs=0.005) and p["moving_s"] == pytest.approx(p["elapsed_s"], abs=0.1) and p["direction"] == "N"
    assert p["avg_hr_bpm"] == 151 and p["hr_source"] == "strap" and p["has_power"] and p["avg_power_w"] == 250 and next(p for p in passes if p["activity_id"] == second)["hr_source"] == "wrist"
    assert passes[-1]["moving_s"] == pytest.approx(passes[-1]["elapsed_s"] - 25, abs=0.2)  # the pause is in elapsed only
    assert out["reference"]["from"] == "the median of the passes found" and not any(p.get("other_way") for p in passes)
    assert "power_note" not in out and set(out["sources"]) >= {"elapsed_s", "avg_hr_bpm", "avg_power_w"}
    down = await call(store, points=where(hill[2]["points"]), limit=2)
    assert down["passes_found"] == 6 and len(down["passes"]) == 2 and "truncated_note" in down and down["passes"][0]["direction"] == "S"
    point = await call(store, points=where(hill[0]["points"]))
    assert point["passes_found"] == 12 and [p["direction"] for p in point["passes"][:6]] == ["N", "S"] * 3
    assert point["passes"][0]["activity_id"] == second and point["passes"][0]["heading_deg"] == 0 and point["passes"][0]["closest_m"] == 0


async def test_another_way_is_flagged(store, add):
    detour = case("detour")["questions"]
    add("detour", 903)
    out = await call(store, points=where(detour[0]["points"]))
    assert [bool(p.get("other_way")) for p in out["passes"]] == [False, False, True] and out["passes"][2]["distance_km"] == pytest.approx(0.8, abs=0.01)
    assert not out["passes"][0]["has_power"] and "e-bike" in out["power_note"]  # no power meter on that bike
    assert (await call(store, points=where(detour[2]["points"])))["passes_found"] == 0


async def test_a_stretch_of_an_activity(store, add):
    [ride] = add("hill_repeats", 904)
    add("detour", 905)
    out = await call(store, stretch={"activity_id": ride, "start_s": 20, "end_s": 180})
    assert out["passes_found"] == 3 and out["reference"]["activity_id"] == ride and out["reference"]["distance_km"] == pytest.approx(0.48, abs=0.001)
    assert out["passes"][0]["start_s"] == pytest.approx(20, abs=0.5) and out["passes"][0]["elapsed_s"] == pytest.approx(160, abs=1)
    assert out["activities"]["searched"] == 1  # the detour is elsewhere: skipped by its box
    by_km = await call(store, stretch={"activity_id": ride, "start_km": 0.65, "end_km": 1.1})  # down the hill
    assert by_km["passes_found"] == 3 and by_km["passes"][0]["direction"] == "S"
    assert "outside the track" in await call(store, stretch={"activity_id": ride, "start_km": 1, "end_km": 99})
    assert "start before the end" in await call(store, stretch={"activity_id": ride, "start_s": 30, "end_s": 20})
    assert "not both" in await call(store, stretch={"activity_id": ride, "start_s": 0, "end_s": 20}, points=where([[10.5, 20.25]]))
    assert "not both" in await call(store)


async def test_a_loop_lap_after_lap(store, add):
    loop = case("loop_with_hole")["questions"]
    [run] = add("loop_with_hole", 906, kind="RUNNING")
    out = await call(store, points=where(loop[1]["points"]))
    assert out["passes_found"] == 2 and all("avg_pace" in p for p in out["passes"])
    assert (await call(store, points=where(loop[2]["points"])))["passes_found"] == 1  # the second lap lost its positions there
    assert "no position" in await call(store, stretch={"activity_id": run, "start_s": 400, "end_s": 430})  # the start is in the hole


async def test_multisport_legs_and_counts(store, add, db):
    [run, ride] = add("multisport", 907)
    add("indoor", 908)
    add("meridian", 909, stored=False)  # not calculated yet
    add("meridian", 910, days=1)
    db.execute("UPDATE activity_tracks SET points = NULL, point_count = NULL WHERE file_id = 910")  # a file whose records couldn't be read
    out = await call(store, points=where(case("multisport")["questions"][0]["points"]))
    assert {p["activity_id"] for p in out["passes"]} == {run, ride}
    assert out["activities"] == {"in_range": 5, "with_track": 2, "no_position": 1, "not_calculated": 2, "searched": 2} and "not_calculated_note" in out
    assert (await call(store, points=where(case("multisport")["questions"][0]["points"]), sport="RUNNING"))["passes"][0]["activity_id"] == run
    parent = db.query("SELECT parent_activity_id FROM activities WHERE activity_id = %s", [run])[0]["parent_activity_id"]
    assert "one of its legs" in await call(store, stretch={"activity_id": parent, "start_s": 0, "end_s": 100})


async def test_across_the_meridian(store, add):
    meridian = case("meridian")["questions"]
    add("meridian", 911)
    assert (await call(store, points=where(meridian[0]["points"])))["passes_found"] == 1
    assert (await call(store, points=where(meridian[1]["points"])))["passes"][0]["direction"] == "E"


async def test_another_users_tracks_never_show(store, add):
    hill = case("hill_repeats")["questions"]
    [theirs] = add("hill_repeats", 912, user=OTHER)
    [mine] = add("hill_repeats", 913, days=3)
    out = await call(store, points=where(hill[1]["points"]))
    assert {p["activity_id"] for p in out["passes"]} == {mine} and out["activities"]["in_range"] == 1
    assert "No activity" in await call(store, stretch={"activity_id": theirs, "start_s": 0, "end_s": 100})


async def test_dates_and_an_empty_range(store, add):
    hill = case("hill_repeats")["questions"]
    add("hill_repeats", 914)
    out = await call(store, points=where(hill[1]["points"]), start_date="2030-01-01")
    assert out["passes"] == [] and out["activities"]["in_range"] == 0 and out["reference"] is None
    assert "after end_date" in await call(store, points=where(hill[1]["points"]), start_date="2030-01-02", end_date="2030-01-01")


async def test_interval_stats_over_a_pass_give_the_same_averages(store, add):
    """What get_interval_stats says, from every record of the FIT file, between the start and the end of each pass."""
    c = case("hill_repeats")
    [ride] = add("hill_repeats", 915)

    class Reader:
        def read(self, cs_user_id, file_id, records=False, location=False):
            sessions = [s | {"start_time": s["start_time"]} for s in c["input"]["sessions"]]
            return FitFile("ok", {"session": sessions, "event": c["input"]["events"]}, c["input"]["columns"])

    out = await call(store, points=where(c["questions"][1]["points"]))
    intervals = [{"start_s": p["start_s"], "end_s": p["end_s"]} for p in out["passes"]]
    stats = await call(store, reader=Reader(), tool="get_interval_stats", activity_id=ride, intervals=intervals)
    for p, s in zip(out["passes"], stats["intervals"]):
        assert s["avg_hr_bpm"] == p["avg_hr_bpm"] and s["avg_power_w"] == p["avg_power_w"] and s["elapsed_s"] == pytest.approx(p["elapsed_s"], abs=0.2)
        assert s["distance_km"] == pytest.approx(p["distance_km"], abs=0.002)


def test_other_way_is_ten_percent():
    assert OTHER_WAY == 0.10


async def test_positions_asked_about_are_not_logged(store, add, caplog):
    import logging
    add("hill_repeats", 916)
    caplog.set_level(logging.INFO)
    out = await call(store, points=where([[10.5012345, 20.2500123]]))
    assert out["passes_found"] >= 1 and caplog.records
    assert not [r for r in caplog.records if "10.501" in r.getMessage() or "20.2500" in r.getMessage()]
    assert "lat" not in json.dumps(out["passes"]) and "10.5" not in json.dumps(out)  # nor tracks in the answer
