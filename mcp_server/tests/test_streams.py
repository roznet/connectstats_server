"""Streams and interval stats, from invented records in the shape `fitjson activity` gives them."""

import json

import pytest
from mcp import Client

from connectstats_mcp.data import Activity
from connectstats_mcp.fit_reader import FitFile
from connectstats_mcp.server import build_server
from connectstats_mcp.streams import MAX_POINTS, Track, climbed, interval_view

pytestmark = pytest.mark.anyio
START = 1557209607  # of the ride in conftest.py


@pytest.fixture
def anyio_backend():
    return "asyncio"


def timer(*moments):
    """Timer events, stop and start in turn."""
    return [{"event": "timer", "event_type": kind, "timestamp": START + at} for at, kind in zip(moments, ["stop_all", "start"] * len(moments))]


def recorded(times, sport="cycling", events=(), sessions=None, **columns):
    return FitFile("ok", {"session": sessions or [{"start_time": START, "sport": sport}], "event": list(events)},
                   {"timestamp": [START + t for t in times], **columns})


def track(*args, activity_type="CYCLING", **kwargs):
    return Track(Activity(1, {"activityType": activity_type}, 501, None, START), recorded(*args, **kwargs))


class Fake:
    def __init__(self, file):
        self.file, self.asked = file, []

    def read(self, cs_user_id, file_id, records=False, location=False):
        self.asked.append((cs_user_id, file_id, records, location))
        return self.file


async def call(store, reader, tool, activity_id, user=1, **args):
    async with Client(build_server(store, current_user=lambda: user, fit_reader=reader)) as client:
        result = await client.call_tool(tool, {"activity_id": activity_id, **args})
    return result.content[0].text if result.is_error else json.loads(result.content[0].text)


@pytest.fixture
def ride(db):
    return db.query("SELECT activity_id FROM activities WHERE summaryId = '3625596416'")[0]["activity_id"]


async def test_a_stream(store, ride):
    reader = Fake(recorded(range(0, 31), heart_rate=[0] + [100] * 10 + [130] * 20, distance=[i * 5.0 for i in range(31)], enhanced_speed=[5.0] * 31))
    out = await call(store, reader, "get_streams", ride, metrics=["hr", "speed", "distance", "power"])
    assert out["streams"] == {"time_s": [0, 10, 20, 30], "hr_bpm": [None, 100, 130, 130], "speed_kmh": [18] * 4, "distance_km": [0, 0.05, 0.1, 0.15]}
    assert out["not_recorded"] == ["power"] and not out["truncated"] and out["pauses"] == [] and reader.asked == [(1, 501, True, False)]
    part = await call(store, reader, "get_streams", ride, metrics=["hr"], start_s=5, end_s=12, resolution_s=1)
    assert part["streams"]["time_s"] == list(range(5, 13))


async def test_averages_are_weighted_by_time(store, ride):
    # 9 s at 100, then five records in a second or so at 200
    out = await call(store, Fake(recorded([0, 9, 10], heart_rate=[100, 100, 200])), "get_streams", ride, metrics=["hr"], resolution_s=10)
    assert out["streams"] == {"time_s": [0, 10], "hr_bpm": [100, 110]}


async def test_the_position_only_when_asked_for(store, ride):
    reader = Fake(recorded([0, 1], heart_rate=[90, 90], position_lat=[10.1234567, None], position_long=[20.5, 20.5]))
    assert "latitude" not in (await call(store, reader, "get_streams", ride))["streams"]
    out = await call(store, reader, "get_streams", ride, metrics=["location"], resolution_s=1)
    assert out["streams"]["latitude"] == [10.12346, None] and [a[3] for a in reader.asked] == [False, True]


async def test_a_long_stream_is_cut_and_goes_on(store, ride):
    n = MAX_POINTS + 50
    reader = Fake(recorded(range(n), heart_rate=[100] * n))
    out = await call(store, reader, "get_streams", ride, metrics=["hr"], resolution_s=1)
    assert out["truncated"] and out["points"] == MAX_POINTS and out["next_start_s"] == MAX_POINTS and out["recorded_until_s"] == n - 1
    rest = await call(store, reader, "get_streams", ride, metrics=["hr"], resolution_s=1, start_s=out["next_start_s"])
    assert rest["points"] == 50 and not rest["truncated"]


@pytest.mark.parametrize("status,says", [("damaged", "is damaged"), ("unavailable", "right now"), ("too_long", "too long"), ("not_found", "no FIT file")])
async def test_not_read_is_never_empty(store, ride, status, says):
    for tool, key, args in (("get_streams", "streams", {}), ("get_interval_stats", "intervals", {"intervals": [{"start_s": 0, "end_s": 9}]})):
        out = await call(store, Fake(FitFile(status)), tool, ride, **args)
        assert out[key] is None and says in out["detail_missing"]
        out = await call(store, Fake(recorded([])), tool, ride, **args)
        assert out[key] is None and "only totals" in out["detail_missing"]


async def test_another_users_activity_is_not_read(store, db):
    reader = Fake(recorded([0, 1]))
    assert "No activity" in await call(store, reader, "get_streams", db.other_activity_id)
    assert "No activity" in await call(store, reader, "get_interval_stats", db.other_activity_id, intervals=[{"start_s": 0, "end_s": 9}])
    assert reader.asked == []


async def test_intervals_by_time_and_distance(store, ride):
    reader = Fake(recorded(range(0, 101), distance=[i * 10.0 for i in range(101)], heart_rate=[120] * 51 + [140] * 50, power=[200] * 101))
    out = await call(store, reader, "get_interval_stats", ride, intervals=[
        {"start_s": 0, "end_s": 100}, {"start_km": 0.255, "end_km": 0.5}, {"start_s": 90, "end_s": 500}, {"start_km": 3, "end_km": 4}])
    whole, part, cut, outside = out["intervals"]
    assert whole == {"index": 1, "start_s": 0, "end_s": 100, "elapsed_s": 100, "timer_s": 100, "distance_km": 1, "avg_speed_kmh": 36, "avg_hr_bpm": 130,
                     "max_hr_bpm": 140, "hr_first_half_bpm": 120, "hr_second_half_bpm": 140, "hr_drift_bpm": 20, "avg_power_w": 200, "max_power_w": 200}
    assert (part["start_s"], part["end_s"], part["distance_km"]) == (25.5, 50, 0.245)
    assert cut["end_s"] == 100 and "cut_short" in cut and "outside" in outside["missing"]
    assert out["sources"]["avg_hr_bpm"] == "computed" and out["sources"]["max_hr_bpm"] == "measured"
    for wrong in ({"start_s": 5}, {"start_s": 5, "end_s": 5}, {"start_s": 0, "end_km": 1}, {"start_s": 0, "end_s": 5, "start_km": 0, "end_km": 1}, {}):
        assert "Interval 1 needs" in await call(store, reader, "get_interval_stats", ride, intervals=[wrong])
    nowhere = await call(store, Fake(recorded([0, 9], heart_rate=[90, 90])), "get_interval_stats", ride, intervals=[{"start_km": 0, "end_km": 1}])
    assert "no distance" in nowhere["intervals"][0]["missing"]


def test_a_pause_counts_for_nothing():
    # 10 s at 150, 100 s stopped, 10 s at 170
    t = track([0, 10, 110, 120], events=timer(10, 110), distance=[0, 100, 100, 200], heart_rate=[150, 150, 90, 170])
    assert t.pauses == [(10, 110)] and t.clock == [0, 10, 10, 20]
    row = interval_view(t, 0, 120)
    assert (row["elapsed_s"], row["timer_s"], row["avg_speed_kmh"], row["avg_hr_bpm"], row["hr_drift_bpm"]) == (120, 20, 36, 160, 20)
    assert interval_view(t, 20, 100) == {"start_s": 20, "end_s": 100, "elapsed_s": 80, "timer_s": 0}
    assert t.when(150) == 115


def test_a_hole_in_the_recording_says_how_much_hr_there_is():
    row = interval_view(track([0, 10, 400], heart_rate=[100, 100, 160], distance=[0, 50, 2000]), 0, 400)
    assert row["avg_hr_bpm"] == 145 and row["heart_rate_covers_s"] == 40 and row["timer_s"] == 400  # the last value stands for 30 s, not 390


def test_a_run_has_its_pace_and_steps():
    row = interval_view(track([0, 5, 10], "running", activity_type="RUNNING", distance=[0, 15, 30], cadence=[80, 84, 84], fractional_cadence=[0, 0.5, 0.5]), 0, 10)
    assert row["avg_pace"] == "5:33 /km" and row["avg_run_cadence_spm"] == 169
    assert not any("cadence" in k or "pace" in k for k in interval_view(track([0, 5], "rowing", activity_type="ROWING", distance=[0, 9], cadence=[20, 20]), 0, 5))


def test_climb():
    assert climbed([100, 101, 100, 101, 100]) == (0, 0)  # the altimeter
    assert climbed([100, 110, 108, 120, 100]) == (20, 20)
    assert climbed([100, 90, 95]) == (5, 10)
    row = interval_view(track([0, 5, 10], enhanced_altitude=[500, 505, 510]), 0, 10)
    assert (row["elevation_gain_m"], row["elevation_loss_m"], row["net_vertical_m_per_h"]) == (10, 0, 3600)


def test_a_leg_has_its_own_records():
    file = recorded([0, 10, 20, 30], sessions=[{"start_time": START, "sport": "cycling"}, {"start_time": START + 20, "sport": "running"}], heart_rate=[1, 2, 3, 4], cadence=[80] * 4)
    leg = Track(Activity(2, {"activityType": "RUNNING"}, 501, 1, START + 21), file)
    assert leg.t == [0, 10] and leg.columns["heart_rate"] == [3, 4] and leg.on_foot
    parent = Track(Activity(1, {"activityType": "MULTI_SPORT"}, 501, None, START), file)
    assert len(parent.t) == 4 and parent.cadence is None
    assert "parent activity" in Track(Activity(3, {"activityType": "RUNNING"}, 501, 1, START + 900), file).missing


def test_only_forward_in_time():
    t = track([0, 5, 5, 3, 8], heart_rate=[1, 2, 3, 4, 5])
    assert t.t == [0, 5, 8] and t.columns["heart_rate"] == [1, 2, 5]
