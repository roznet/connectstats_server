"""get_best_efforts, on invented rows of `activity_efforts` as ActivityEfforts.php writes them, and on the shared cases."""

import json
import os
from pathlib import Path

import pytest
from mcp import Client

from connectstats_mcp.data import Activity
from connectstats_mcp.efforts import best_efforts, Curve
from connectstats_mcp.fit_reader import FitFile
from connectstats_mcp.server import build_server
from connectstats_mcp.streams import Track, interval_view

from conftest import add_activity, stored

pytestmark = pytest.mark.anyio
DAY = 86400
MAY = 1777593600  # 2026-05-01 00:00 UTC


@pytest.fixture
def anyio_backend():
    return "asyncio"


async def call(store, user=1, **args):
    async with Client(build_server(store, current_user=lambda: user)) as client:
        result = await client.call_tool("get_best_efforts", args)
    return result.content[0].text if result.is_error else json.loads(result.content[0].text)


@pytest.fixture
def add(db):
    """Adds an activity with its curves. @return its activity_id"""
    def one(file_id, start, curves=None, kind="CYCLING", user=1, session=0, hr_source=None, offset=0, parent=None, is_parent=False):
        summary = {"summaryId": f"e{file_id}-{session}-{is_parent}", "startTimeInSeconds": start, "startTimeOffsetInSeconds": offset, "activityType": kind}
        activity = add_activity(db, user, summary | ({"isParent": True} if is_parent else {}), file_id, parent)
        for metric, (points, joined) in (curves or {}).items():
            db.execute("INSERT INTO activity_efforts (file_id, session_index, metric, cs_user_id, start_time, points, joined) VALUES (%s, %s, %s, %s, %s, %s, %s)",
                       [file_id, session, metric, user, start, None if points is None else stored(points), joined and stored(joined)])
        if curves:
            db.execute("INSERT INTO activity_metrics (file_id, session_index, cs_user_id, start_time, hr_source) VALUES (%s, %s, %s, %s, %s)", [file_id, session, user, start, hr_source])
        return activity
    return one


async def test_the_best_of_a_period(store, add):
    a = add(1, MAY, {"power": ([[5, 500, 10, 0], [300, 250.4, 60, 12]], None)})
    b = add(2, MAY + DAY, {"power": ([[5, 480, 0, 0], [300, 260, 90, None], [600, 200, 0, 0]], [[300, 280.2, 100, 0, 45], [600, 199, 0, 0, 45]])})
    add(3, MAY + 2 * DAY, {"power": ([], None)})  # no power meter
    add(4, MAY + 2 * DAY + 9, {"power": (None, None)})  # its records couldn't be read
    add(5, MAY + 3 * DAY)  # not calculated yet
    add(None, MAY + 3 * DAY + 9)  # typed in by hand
    out = await call(store, metric="power", start_date="2026-05-01", end_date="2026-05-31")
    assert out["activities"] == {"in_range": 6, "with_metric": 2, "not_calculated": 2} and "better effort may be in them" in out["not_calculated_note"]
    five, minutes, ten = out["best_efforts"]
    assert five == {"duration_s": 5, "avg_power_w": 500, "activity_id": a, "type": "CYCLING", "date": "2026-05-01", "start_s": 10, "end_s": 15, "standing_still_s": 0}
    assert (minutes["avg_power_w"], minutes["activity_id"], minutes["end_s"]) == (260, b, 390) and "standing_still_s" not in minutes
    assert minutes["across_pauses"] == {"avg_power_w": 280, "activity_id": b, "type": "CYCLING", "date": "2026-05-02", "start_s": 100, "end_s": 445, "standing_still_s": 0, "paused_s": 45}
    assert "across_pauses" not in ten  # not better
    assert out["sources"] == {"avg_power_w": "computed", "standing_still_s": "computed", "paused_s": "measured"}


async def test_pace_is_a_time_and_a_pace(store, add):
    add(1, MAY, {"pace": ([[1000, 240.5, 10.2, 0], [1609.344, 400, 0, 0]], None)}, "RUNNING")
    add(2, MAY + DAY, {"pace": ([[1000, 238, 7, 0]], None)}, "TRAIL_RUNNING")
    out = await call(store, metric="pace", sport="running")
    km, mile = out["best_efforts"]
    assert (km["distance"], km["distance_km"], km["time_s"], km["avg_pace"], km["type"], km["end_s"]) == ("1 km", 1, 238, "3:58 /km", "TRAIL_RUNNING", 245)
    assert (mile["distance"], mile["distance_km"], mile["avg_pace"]) == ("1 mile", 1.609, "4:09 /km")


async def test_skiing_filed_as_another_sport_by_the_watch(store, add):
    """The file says cycling, so it has curves: the type of the activity decides."""
    climb = {"climb_rate": ([[600, 4028, 0, 0]], [[1200, 3000, 0, 0, 9]]), "pace": ([[400, 60, 0, 0]], None), "hr": ([[60, 170, 0, 0]], None)}
    resort = add(1, MAY, climb, "RESORT_SKIING_SNOWBOARDING_WS")
    tour = add(2, MAY + DAY, {"climb_rate": ([[600, 700, 0, 0]], None), "pace": ([[400, 90, 0, 0]], None)}, "BACKCOUNTRY_SKIING")
    out = await call(store, metric="climb_rate", start_date="2026-05-01")
    assert [e["activity_id"] for e in out["best_efforts"]] == [tour] and out["activities"] == {"in_range": 2, "with_metric": 1, "not_calculated": 0}
    assert (await call(store, metric="climb_rate", activity_id=resort))["best_efforts"] == []
    assert (await call(store, metric="pace", start_date="2026-05-01"))["best_efforts"] == []
    assert (await call(store, metric="hr", start_date="2026-05-01"))["best_efforts"][0]["activity_id"] == resort


async def test_the_power_of_a_foot_pod_is_its_own_metric(store, add):
    a = add(1, MAY, {"power": ([[300, 300, 0, 0]], None), "developer_power": ([[300, 250, 60, 0]], [[300, 260, 90, 0, 45]])}, "RUNNING")
    b = add(2, MAY + DAY, {"power": ([], None), "developer_power": ([[300, 255, 0, 0]], None)}, "TRAIL_RUNNING")
    add(3, MAY + 2 * DAY, {"power": ([[300, 310, 0, 0]], None), "developer_power": ([], None)}, "RUNNING")  # no foot pod
    add(4, MAY + 3 * DAY, {"power": ([[300, 290, 0, 0]], None)}, "RUNNING")  # calculated before there was such a metric
    add(5, MAY + 4 * DAY, {"developer_power": ([[300, 400, 0, 0]], None)}, "CYCLING")  # the watch said running, the user corrected it
    pod = await call(store, metric="developer_power", start_date="2026-05-01")
    best, = pod["best_efforts"]
    assert (best["avg_power_w"], best["activity_id"], best["across_pauses"]["avg_power_w"]) == (255, b, 260)
    assert pod["activities"] == {"in_range": 5, "with_metric": 2, "not_calculated": 1} and "never compare" in pod["metric_note"]
    watch = await call(store, metric="power", sport="RUNNING")
    assert watch["best_efforts"][0]["avg_power_w"] == 310 and watch["activities"]["with_metric"] == 3
    assert (await call(store, metric="developer_power", activity_id=a))["best_efforts"][0]["avg_power_w"] == 250


async def test_the_best_three(store, add):
    a, b, c, d = (add(i + 1, MAY + i * DAY, {"power": ([[1200, w, 0, 0]], None)}) for i, w in enumerate((250, 270, 250, 260)))
    one, = (await call(store, metric="power"))["best_efforts"]
    assert one["activity_id"] == b and "next_best" not in one
    out = await call(store, metric="power", top=3)
    three, = out["best_efforts"]
    assert {k: v for k, v in three.items() if k != "next_best"} == one and "top_note" in out
    assert [(e["rank"], e["activity_id"], e["avg_power_w"]) for e in three["next_best"]] == [(2, d, 260), (3, a, 250)]  # of two equal ones, the older
    assert "next_best_across_pauses" not in three
    assert [e["activity_id"] for e in (await call(store, metric="power", top=10))["best_efforts"][0]["next_best"]] == [d, a, c]
    assert "top ranks" in await call(store, metric="power", activity_id=a, top=3)
    assert "top" in await call(store, metric="power", top=11)


async def test_the_best_three_with_pauses(store, add):
    """A marathon with a stop is only in the ranking that allows pauses."""
    a = add(1, MAY, {"pace": ([[42195, 12000, 0, 0]], None)}, "RUNNING")
    b = add(2, MAY + DAY, {"pace": ([], [[42195, 12500, 0, 0, 60]])}, "RUNNING")
    c = add(3, MAY + 2 * DAY, {"pace": ([[42195, 13000, 0, 0]], [[42195, 12800, 0, 0, 30]])}, "RUNNING")
    best, = (await call(store, metric="pace", top=3))["best_efforts"]
    assert (best["distance"], best["activity_id"], best["time_s"]) == ("marathon", a, 12000) and "across_pauses" not in best
    assert [(e["rank"], e["activity_id"], e["time_s"]) for e in best["next_best"]] == [(2, c, 13000)]
    assert [(e["rank"], e["activity_id"], e["time_s"], e["paused_s"]) for e in best["next_best_across_pauses"]] == [(2, b, 12500, 60), (3, c, 12800, 30)]
    only, = (await call(store, metric="pace", top=3, start_date="2026-05-02"))["best_efforts"]
    assert only["across_pauses"]["activity_id"] == b and only["activity_id"] == c and "next_best" not in only
    assert [(e["rank"], e["activity_id"]) for e in only["next_best_across_pauses"]] == [(2, c)]


async def test_the_ranking_with_pauses_only_when_it_differs(store, add):
    """Rank 1 differs: across_pauses says so. Then only rank 3 does."""
    a = add(1, MAY, {"power": ([[1200, 300, 0, 0]], [[1200, 310, 0, 0, 60]])})
    b = add(2, MAY + DAY, {"power": ([[1200, 280, 0, 0]], None)})
    first, = (await call(store, metric="power", top=3))["best_efforts"]
    assert first["across_pauses"]["activity_id"] == a and "next_best_across_pauses" not in first
    c = add(3, MAY + 2 * DAY, {"power": ([[1200, 250, 0, 0]], [[1200, 260, 0, 0, 60]])})
    third, = (await call(store, metric="power", top=3))["best_efforts"]
    assert [(e["activity_id"], e["avg_power_w"]) for e in third["next_best"]] == [(b, 280), (c, 250)]
    assert [(e["activity_id"], e["avg_power_w"]) for e in third["next_best_across_pauses"]] == [(b, 280), (c, 260)]
    assert "read so far" in (await call(store, metric="power"))["note"]


async def test_the_heart_rate_says_its_source(store, add):
    add(1, MAY, {"hr": ([[60, 190, 0, 0]], None)}, hr_source="wrist")
    add(2, MAY + DAY, {"hr": ([[60, 175, 0, 0]], None)}, hr_source="strap")
    add(3, MAY + DAY + 9, {"hr": ([[60, 150, 0, 0]], None)})
    every = await call(store, metric="hr")
    assert every["best_efforts"][0]["avg_hr_bpm"] == 190 and every["best_efforts"][0]["hr_source"] == "wrist" and "isn't better fitness" in every["metric_note"]
    strap = await call(store, metric="hr", hr_source="strap")
    assert strap["best_efforts"][0]["avg_hr_bpm"] == 175 and strap["activities"]["with_metric"] == 3 and strap["activities"]["with_strap_hr"] == 1
    assert (await call(store, metric="hr", hr_source="unknown"))["best_efforts"][0]["avg_hr_bpm"] == 150
    assert "only for metric hr" in await call(store, metric="power", hr_source="strap")


async def test_the_days_are_local(store, add):
    late = add(1, MAY + DAY - 1800, {"power": ([[5, 500, 0, 0]], None)}, offset=3600)  # 00:30 on 2 May there
    early = add(2, MAY + 1800, {"power": ([[5, 400, 0, 0]], None)}, offset=-3600)  # 23:30 on 30 April
    first = await call(store, metric="power", start_date="2026-05-01", end_date="2026-05-01")
    assert first["activities"]["in_range"] == 0 and first["best_efforts"] == [] and "not_calculated_note" not in first
    assert (await call(store, metric="power", start_date="2026-05-02", end_date="2026-05-02"))["best_efforts"][0]["activity_id"] == late
    assert (await call(store, metric="power", end_date="2026-04-30", start_date="2026-04-30"))["best_efforts"][0]["activity_id"] == early
    assert "start_date is after" in await call(store, metric="power", start_date="2026-05-02", end_date="2026-05-01")


async def test_a_leg_counts_for_its_own_sport(store, add):
    parent = add(1, MAY, kind="MULTI_SPORT", is_parent=True)
    ride = add(1, MAY + 2, {"power": ([[5, 300, 0, 0]], None)}, "CYCLING", session=0, parent=parent)
    run = add(1, MAY + DAY - 60, {"power": ([[5, 350, 0, 0]], None)}, "RUNNING", session=1, parent=parent)
    assert (await call(store, metric="power", sport="CYCLING"))["best_efforts"][0]["avg_power_w"] == 300
    one = await call(store, metric="power", activity_id=run)
    assert one["best_efforts"][0]["avg_power_w"] == 350 and one["activities"] == {"in_range": 1, "with_metric": 1, "not_calculated": 0}
    refused = await call(store, metric="power", activity_id=parent)
    assert str(ride) in refused and str(run) in refused


async def test_only_existing_activities_and_each_file_once(store, db, add):
    gone = add(1, MAY, {"power": ([[5, 900, 0, 0]], None)})
    kept = add(2, MAY + 60, {"power": ([[5, 400, 0, 0]], None)})
    add_activity(db, 1, {"summaryId": "again", "startTimeInSeconds": MAY + 60, "activityType": "CYCLING"}, 2)
    db.execute("DELETE FROM activities WHERE activity_id = %s", [gone])
    out = await call(store, metric="power", start_date="2026-05-01")
    assert [e["avg_power_w"] for e in out["best_efforts"]] == [400] and out["activities"]["with_metric"] == 1
    assert (await call(store, metric="power", activity_id=kept))["best_efforts"][0]["avg_power_w"] == 400


async def test_a_watch_with_a_wrong_clock(store, db, add):
    """Its file starts years from what Garmin says."""
    wrong = add(1, MAY, {"power": ([[5, 500, 0, 0]], None)})
    add(2, MAY + 60, {"power": ([[5, 400, 0, 0]], None)})
    db.execute("UPDATE activity_efforts SET start_time = 700000000 WHERE file_id = 1")
    out = await call(store, metric="power", start_date="2026-05-01")
    assert out["best_efforts"][0]["activity_id"] == wrong and out["activities"]["not_calculated"] == 0
    assert (await call(store, metric="power", activity_id=wrong))["best_efforts"][0]["avg_power_w"] == 500


async def test_another_users_never_show(store, add):
    theirs = add(1, MAY, {"power": ([[5, 900, 0, 0]], None)}, user=2)
    mine = add(1, MAY)  # a row that wrongly points to their file
    assert (await call(store, metric="power", start_date="2026-05-01"))["best_efforts"] == []
    assert "No activity" in await call(store, metric="power", activity_id=theirs)
    assert (await call(store, metric="power", activity_id=mine))["activities"] == {"in_range": 1, "with_metric": 0, "not_calculated": 1}
    assert "not both" in await call(store, metric="power", activity_id=mine, sport="CYCLING")


CASES = Path(os.environ.get("CS_MCP_EFFORTS_CASES") or Path(__file__).resolve().parents[2] / "setup" / "efforts_cases")


@pytest.mark.parametrize("name", ["steady_effort", "one_hard_interval", "pause", "standing_still", "irregular_recording", "climb_and_cable_car", "marathon"])
def test_an_interval_over_a_best_has_the_same_average(name):
    """Of the shared cases of the calculation: what get_interval_stats says of the window of each point."""
    case = json.loads((CASES / f"{name}.json").read_text())
    session = case["sessions"][0]
    a = Activity(1, {"activityType": "RUNNING"}, 1, None, session["start_time"])
    track = Track(a, FitFile("ok", {"session": case["sessions"], "event": case["events"]}, case["columns"]))
    seen = 0
    for metric, key in (("power", "avg_power_w"), ("hr", "avg_hr_bpm"), ("pace", "timer_s"), ("climb_rate", "net_vertical_m_per_h")):
        curve = case["expected"][0][metric]
        for effort in best_efforts(metric, [Curve(a, curve["points"], curve["joined"] or [], None)]):
            for found in (effort, effort.get("across_pauses")):
                if not found or "start_s" not in found:
                    continue
                row = interval_view(track, found["start_s"], found["end_s"])
                value = found.get(key) or found.get("climb_rate_m_per_h") or found["time_s"]
                assert row[key] == pytest.approx(value, abs=1), (metric, effort)
                if metric == "pace":
                    assert row["distance_km"] == pytest.approx(effort["distance_km"], abs=0.002)
                seen += 1
    assert seen >= 8
