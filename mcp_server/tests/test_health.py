"""get_daily_health: what each day says, and what a gap means. Invented values."""

import json
import os
from datetime import date, datetime, timedelta, timezone
from pathlib import Path

import pytest
from mcp import Client

from connectstats_mcp.health import COLUMNS, FIELDS, MAX_DAYS, SOURCES, HealthStore
from connectstats_mcp.server import MAX_ANSWER, build_server

pytestmark = pytest.mark.anyio
HOUR, DAY = 3600, 86400
D18 = date(2026, 12, 18)


@pytest.fixture
def anyio_backend():
    return "asyncio"


def midnight(d, offset=HOUR):
    return int(datetime(d.year, d.month, d.day, tzinfo=timezone.utc).timestamp()) - offset


class Watch:
    """What the server stored for one user."""

    def __init__(self, db, user=1):
        self.db, self.user = db, user
        db.execute("INSERT INTO health_settings (cs_user_id, enabled) VALUES (%s, 1)", [user])

    def row(self, d, **values):
        self.db.execute("INSERT OR IGNORE INTO health_daily (cs_user_id, calendar_date) VALUES (%s, %s)", [self.user, d.isoformat()])
        for k, v in values.items():
            self.db.execute(f"UPDATE health_daily SET {k} = %s WHERE cs_user_id = %s AND calendar_date = %s", [v, self.user, d.isoformat()])

    def day(self, d, hours=24, start=None, **values):
        start = midnight(d) if start is None else start
        self.db.execute("INSERT INTO health_summaries (cs_user_id, type, start_ts, calendar_date, duration_s, received_ts) VALUES (%s, 'dailies', %s, %s, %s, %s)",
                        [self.user, start, d.isoformat(), hours * HOUR, (start + hours * HOUR + 60) * 1000])
        self.row(d, **values)

    def night(self, d, **values):
        self.row(d, sleep_s=26400, sleep_offset_s=HOUR, **values)


@pytest.fixture
def watch(db):
    return Watch(db)


def days_of(db, start=None, end=None, now=datetime(2026, 12, 18, 12, tzinfo=timezone.utc), user=1):
    out = HealthStore(db, now=lambda: now).daily(user, start, end)
    return out, {r["date"]: r for r in out["days"]}


async def call(db, args=None, user=1):
    async with Client(build_server(store_of(db), current_user=lambda: user)) as client:
        result = await client.call_tool("get_daily_health", args or {})
    return {"error": result.content[0].text} if result.is_error else json.loads(result.content[0].text)


def store_of(db):
    from connectstats_mcp.data import ActivityStore
    return ActivityStore(db)


def test_a_day(db, watch):
    watch.day(D18, resting_hr=49, steps=0, avg_stress=28, bb_high=80, bb_low=20, bb_wake=78)
    watch.night(D18, sleep_start_ts=1797546600, sleep_end_ts=1797573600, deep_s=5400, light_s=15600, rem_s=5400, awake_s=620, nap_s=0,
                sleep_score=84, sleep_qualifier="GOOD", hrv_avg=52, sleep_respiration=14.2, skin_temp_dev_c=-0.4)
    out, days = days_of(db)
    assert days["2026-12-18"] == {
        "date": "2026-12-18", "night": "recorded", "day_complete": True,
        "sleep_start": "2026-12-17T23:30:00+01:00", "sleep_end": "2026-12-18T07:00:00+01:00",
        "sleep_min": 440, "deep_min": 90, "light_min": 260, "rem_min": 90, "awake_min": 10, "nap_min": 0,
        "sleep_score": 84, "sleep_quality": "GOOD", "hrv_ms": 52, "respiration_brpm": 14.2, "skin_temp_deviation_c": -0.4,
        "spo2_avg_pct": None, "spo2_min_pct": None, "resting_hr_bpm": 49, "steps": 0, "stress_avg": 28,
        "body_battery_high": 80, "body_battery_low": 20, "body_battery_at_wake": 78,
        "hrv_7d_avg_ms": 52.0, "hrv_7d_nights": 1, "hrv_28d_avg_ms": 52.0, "hrv_28d_nights": 1,
        "resting_hr_7d_avg_bpm": 49.0, "resting_hr_7d_days": 1, "resting_hr_28d_avg_bpm": 49.0, "resting_hr_28d_days": 1}
    assert out["watch_synced_until_utc"] == "2026-12-18T23:00:00Z"
    values = set(days["2026-12-18"]) - {"date", "night", "day_complete"}
    assert {k for k in values if not k.endswith(("_nights", "_days"))} == set(SOURCES)


def test_averages_count_their_nights_and_look_before_the_period(db, watch):
    for i in range(40):
        d = D18 - timedelta(days=i)
        watch.day(d, resting_hr=50)
        if i != 2:
            watch.night(d, hrv_avg=40 if i < 7 else 60)
    out, days = days_of(db, D18, D18)
    r = days["2026-12-18"]
    assert len(days) == 1
    assert (r["hrv_7d_avg_ms"], r["hrv_7d_nights"]) == (40.0, 6)
    assert (r["hrv_28d_avg_ms"], r["hrv_28d_nights"]) == (round((6 * 40 + 21 * 60) / 27, 1), 27)
    assert (r["resting_hr_28d_avg_bpm"], r["resting_hr_28d_days"]) == (50.0, 28)


def test_the_7_day_hrv_is_the_mean_of_the_nights_with_a_value(db, watch):
    # Our own definition, not Garmin's "HRV Status": nothing here may compare the two
    for i, hrv in enumerate([61, 72, None, 65, 70, 68, 63, 200]):  # the 8th night back is outside
        watch.day(D18 - timedelta(days=i))
        watch.night(D18 - timedelta(days=i), hrv_avg=hrv)
    out, days = days_of(db, D18, D18)
    r = days["2026-12-18"]
    assert (r["hrv_7d_avg_ms"], r["hrv_7d_nights"]) == (66.5, 6)  # 399 / 6, not rounded down
    assert out["sources"]["hrv_7d_avg_ms"] == out["sources"]["hrv_28d_avg_ms"] == "computed"


def test_a_night_not_sent_yet_is_not_a_night_without_data(db, watch):
    watch.day(D18 - timedelta(days=3))
    watch.night(D18 - timedelta(days=3))
    watch.day(D18 - timedelta(days=2))            # not worn at night
    watch.day(D18 - timedelta(days=1), hours=10)  # last sync at 10 in the morning
    out, days = days_of(db)
    assert [(d[-2:], r["night"], r["day_complete"]) for d, r in days.items()] == [
        ("15", "recorded", True), ("16", "no_data", True), ("17", "not_synced", False), ("18", "not_synced", False)]
    assert days["2026-12-18"]["steps"] is None and days["2026-12-18"]["hrv_7d_nights"] == 0
    # the watch sends the rest
    watch.db.execute("DELETE FROM health_summaries WHERE calendar_date = '2026-12-17'")
    watch.day(D18 - timedelta(days=1))
    assert days_of(db)[1]["2026-12-17"]["night"] == "no_data"


def test_a_scale_says_nothing_about_the_watch(db, watch):
    watch.day(D18 - timedelta(days=2), hours=8)
    watch.row(D18)  # a weight, say
    assert [r["night"] for r in days_of(db)[1].values()] == ["not_synced"] * 3


def test_a_sleep_before_its_day_arrives(db, watch):
    watch.day(D18 - timedelta(days=1), hours=20)
    watch.night(D18)
    days = days_of(db)[1]
    assert [r["night"] for r in days.values()] == ["no_data", "recorded"]


def test_days_of_a_trip(db, watch):
    """23 h, then a flight west: 33 h. Each day is complete because the next one starts where it ends."""
    first = midnight(D18 - timedelta(days=2))
    watch.day(D18 - timedelta(days=2), hours=23, start=first)
    watch.day(D18 - timedelta(days=1), hours=33, start=first + 23 * HOUR)
    watch.day(D18, hours=5, start=first + 56 * HOUR)
    for i in range(3):
        watch.night(D18 - timedelta(days=i))
    days = days_of(db)[1]
    assert [r["day_complete"] for r in days.values()] == [True, True, False]
    assert list(days) == ["2026-12-16", "2026-12-17", "2026-12-18"]


def test_not_beyond_today_nor_before_the_first_day(db, watch):
    watch.day(D18, hours=8)
    watch.night(D18)
    out, days = days_of(db, date(2026, 1, 1), date(2027, 6, 1))
    assert list(days) == ["2026-12-18"] and out["data_since"] == "2026-12-18"
    # 23:30 UTC is already the 19th where the user is
    assert list(days_of(db, now=datetime(2026, 12, 18, 23, 30, tzinfo=timezone.utc))[1]) == ["2026-12-18", "2026-12-19"]
    assert days_of(db, date(2026, 1, 1), date(2026, 2, 1))[1] == {}


def test_only_the_users_own(db, watch):
    other = Watch(db, user=2)
    other.day(D18 - timedelta(days=5), resting_hr=70)
    watch.day(D18, resting_hr=49)
    out, days = days_of(db)
    assert list(days) == ["2026-12-18"] and days["2026-12-18"]["resting_hr_7d_avg_bpm"] == 49.0


CASES = Path(os.environ.get("CS_MCP_HEALTH_CASES") or Path(__file__).resolve().parents[2] / "setup" / "health_cases")
CASE_COLUMNS = {"sleep_utc_offset_s": "sleep_offset_s", "hrv_ms": "hrv_avg", "resting_hr_bpm": "resting_hr"}


@pytest.mark.parametrize("name", ["nights_missing", "sleep_before_its_day", "trip", "nap_only", "scale_only", "averages"])
def test_the_cases_shared_with_the_app(db, watch, name):
    case = json.loads((CASES / f"{name}.json").read_text())
    assert len(list(CASES.glob("*.json"))) == 6
    for r in case["days"]:
        watch.row(date.fromisoformat(r["date"]), **{CASE_COLUMNS.get(k, k): v for k, v in r.items() if k != "date"})
    for r in case["dailies"]:
        db.execute("INSERT INTO health_summaries (cs_user_id, type, start_ts, calendar_date, duration_s, received_ts) VALUES (1, 'dailies', %s, %s, %s, 0)",
                   [r["start_ts"], r["date"], r["duration_s"]])
    dates = [date.fromisoformat(r["date"]) for r in case["expected"]]
    days = days_of(db, min(dates), max(dates), now=datetime.fromtimestamp(case["now"], timezone.utc))[1]
    assert [{k: days[r["date"]][k] for k in r} for r in case["expected"]] == case["expected"]


def test_a_later_sleep_counts_when_not_asked_for(db, watch):
    watch.day(D18 - timedelta(days=3), hours=10)
    watch.night(D18)
    d = D18 - timedelta(days=2)
    assert days_of(db, d, d)[1][d.isoformat()]["night"] == days_of(db, d, D18)[1][d.isoformat()]["night"] == "no_data"


async def test_the_tool(db, watch):
    out = await call(db)
    assert out["days"] == [] and "no health data" in out["note"]
    today = datetime.now(timezone.utc).date()
    for i in range(MAX_DAYS + 10):
        watch.day(today - timedelta(days=i), resting_hr=50, steps=12345, sleep_qualifier="EXCELLENT")
        watch.night(today - timedelta(days=i), hrv_avg=50, sleep_start_ts=1797546600, sleep_end_ts=1797573600)
    assert len((await call(db))["days"]) in (28, 29)
    longest = await call(db, {"start_date": (today - timedelta(days=MAX_DAYS - 1)).isoformat(), "end_date": today.isoformat()})
    assert len(longest["days"]) == MAX_DAYS >= 90 and len(json.dumps(longest)) < MAX_ANSWER / 2
    assert "shorter period" in (await call(db, {"start_date": "2020-01-01"}))["error"]
    assert "after end_date" in (await call(db, {"start_date": "2026-12-18", "end_date": "2026-12-17"}))["error"]
    assert "YYYY-MM-DD" in (await call(db, {"start_date": "18/12/2026"}))["error"]
    assert "turned off" in (await call(db, user=2))["error"]


def test_the_mysql_user_may_read_every_column():
    """A column the tool reads and the script doesn't grant fails on a server only."""
    script = Path(__file__).resolve().parents[1] / "create_db_user.sh"
    if not script.exists():
        pytest.skip("not in the image")
    line = next(x for x in script.read_text().splitlines() if x.startswith("grant") and "health_daily" in x)
    granted = {c.strip() for c in line[line.index("(") + 1:line.index(")")].split(",")}
    assert granted == set(COLUMNS) | {"cs_user_id"} and len(COLUMNS) == 4 + len(FIELDS)
