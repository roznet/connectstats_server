from datetime import date

import pytest

from connectstats_mcp.data import Activity
from connectstats_mcp.stats import matches_sport, training_summary


def act(i, start_ts, **summary):
    summary.setdefault("activityType", "RUNNING")
    return Activity(activity_id=i, summary=summary, file_id=None, parent_activity_id=None, start_ts=start_ts)


MON = 1764547200  # 2025-12-01 00:00 UTC, a Monday


def test_speed_is_total_distance_over_total_time_not_mean_of_speeds():
    acts = [
        act(1, MON + 3600, durationInSeconds=3600, distanceInMeters=10000),  # 10 km/h
        act(2, MON + 7200, durationInSeconds=600, distanceInMeters=3000),    # 18 km/h
    ]
    out = training_summary(acts, "week", date(2025, 12, 1), date(2025, 12, 7), sport="RUNNING")
    week = out["periods"][0]
    assert week["avg_speed_kmh"] == pytest.approx(13000 / 4200 * 3.6, abs=0.01)  # 11.14, not 14
    assert week["avg_pace"] == "5:23 /km"


def test_hr_is_time_weighted_and_missing_is_not_zero():
    acts = [
        act(1, MON, durationInSeconds=3000, averageHeartRateInBeatsPerMinute=150),
        act(2, MON, durationInSeconds=1000, averageHeartRateInBeatsPerMinute=110),
        act(3, MON, durationInSeconds=5000),  # no HR strap, no wrist HR
    ]
    week = training_summary(acts, "week", date(2025, 12, 1), date(2025, 12, 7))["periods"][0]
    assert week["avg_hr_bpm"] == 140
    assert week["n_with_hr"] == 2
    assert week["count"] == 3
    assert "distance_km" not in week  # no activity had a distance


def test_activity_without_distance_does_not_lower_speed():
    acts = [
        act(1, MON, durationInSeconds=3600, distanceInMeters=10000),
        act(2, MON, activityType="STRENGTH_TRAINING", durationInSeconds=3600),
    ]
    week = training_summary(acts, "week", date(2025, 12, 1), date(2025, 12, 7))["periods"][0]
    assert week["avg_speed_kmh"] == 10.0
    assert week["duration_h"] == 2.0
    assert set(week["by_type"]) == {"RUNNING", "STRENGTH_TRAINING"}


def test_multisport_parent_is_not_counted_twice():
    parent = act(1, MON, activityType="MULTI_SPORT", isParent=True, durationInSeconds=3600)
    legs = [act(2, MON, activityType="CYCLING", durationInSeconds=2400, distanceInMeters=20000),
            act(3, MON + 2400, activityType="RUNNING", durationInSeconds=1200, distanceInMeters=4000)]
    out = training_summary([parent, *legs], "week", date(2025, 12, 1), date(2025, 12, 7))
    assert out["periods"][0]["duration_h"] == 1.0
    assert out["periods"][0]["distance_km"] == 24.0
    assert out["multisport_parents_excluded"] == 1


def test_local_date_decides_the_period():
    # Sunday 2025-11-30 23:30 local in New York is Monday 04:30 UTC: belongs to the previous week
    late = act(1, MON + 4 * 3600 + 1800, startTimeOffsetInSeconds=-5 * 3600, durationInSeconds=1800)
    out = training_summary([late], "week", date(2025, 11, 24), date(2025, 12, 7))
    assert [(p["period"], p["count"]) for p in out["periods"]] == [("2025-W48", 1), ("2025-W49", 0)]


def test_too_many_periods_is_refused():
    with pytest.raises(ValueError):
        training_summary([], "week", date(2000, 1, 1), date(2025, 1, 1))


def test_sport_substring():
    assert matches_sport("TRAIL_RUNNING", "running")
    assert matches_sport("TREADMILL_RUNNING", "RUNNING")
    assert not matches_sport("CYCLING", "RUNNING")
    assert matches_sport("CYCLING", None)
