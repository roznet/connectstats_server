"""Daily health: one flat row per date, from `health_daily` (designs/mcp-tools.md, "Step 1").

- A row per date, days without data included, so that a gap shows. None for what wasn't measured.
- A sleep belongs to the date of waking up, as Garmin dates it.
- A night that isn't there is either `not_synced` (the watch hasn't sent that day in full yet) or
  `no_data`. What the watch has sent is read from the `dailies` records: each covers its day
  from midnight, for as long as the watch had data at its last sync.

The app's API has the same definitions of `night` and `day_complete` (api/lib/HealthApp.php) and the
app the same averages: all run setup/health_cases/*.json.

Every query is scoped by `cs_user_id`, on a key that starts with it.
"""

from __future__ import annotations

from collections.abc import Callable
from datetime import date, datetime, timedelta, timezone
from typing import Any

from .data import COMPUTED, ESTIMATE, MEASURED, clean_text, iso_utc
from .db import Database

DEFAULT_DAYS = 28
MAX_DAYS = 184
AVERAGE_DAYS = (7, 28)
DAY_S = 86400

# health_daily column -> (field, what it is, scale). The order is the one of the answer
FIELDS: list[tuple[str, str, str, float | None]] = [
    ("sleep_s", "sleep_min", ESTIMATE, 1 / 60),
    ("deep_s", "deep_min", ESTIMATE, 1 / 60),
    ("light_s", "light_min", ESTIMATE, 1 / 60),
    ("rem_s", "rem_min", ESTIMATE, 1 / 60),
    ("awake_s", "awake_min", ESTIMATE, 1 / 60),
    ("nap_s", "nap_min", ESTIMATE, 1 / 60),
    ("sleep_score", "sleep_score", ESTIMATE, None),
    ("sleep_qualifier", "sleep_quality", ESTIMATE, None),
    ("hrv_avg", "hrv_ms", MEASURED, None),
    ("sleep_respiration", "respiration_brpm", COMPUTED, None),
    ("skin_temp_dev_c", "skin_temp_deviation_c", MEASURED, None),
    ("sleep_spo2", "spo2_avg_pct", COMPUTED, None),
    ("sleep_spo2_min", "spo2_min_pct", COMPUTED, None),
    ("resting_hr", "resting_hr_bpm", MEASURED, None),
    ("steps", "steps", MEASURED, None),
    ("avg_stress", "stress_avg", ESTIMATE, None),
    ("bb_high", "body_battery_high", ESTIMATE, None),
    ("bb_low", "body_battery_low", ESTIMATE, None),
    ("bb_wake", "body_battery_at_wake", ESTIMATE, None),
]
# Averaged over the last days: column -> (field, name of the number of values)
AVERAGED = {"hrv_avg": ("hrv_{n}d_avg_ms", "hrv_{n}d_nights"),
            "resting_hr": ("resting_hr_{n}d_avg_bpm", "resting_hr_{n}d_days")}

SOURCES = {"sleep_start": ESTIMATE, "sleep_end": ESTIMATE} | {field: source for _, field, source, _ in FIELDS} | {
    avg.format(n=n): COMPUTED for avg, _ in AVERAGED.values() for n in AVERAGE_DAYS}

COLUMNS = ("calendar_date", "sleep_start_ts", "sleep_end_ts", "sleep_offset_s", *(c for c, *_ in FIELDS))


def _date(value: Any) -> date:
    return value if isinstance(value, date) else date.fromisoformat(value)


def _number(value: Any) -> int | float:
    """MySQL's DECIMAL comes as Decimal, which JSON doesn't have."""
    v = float(value)
    return int(v) if v.is_integer() else v


def local_time(ts: int | None, offset_s: int | None) -> str | None:
    """Local time with its UTC offset. Without a known offset: in UTC, and it says so."""
    if ts is None:
        return None
    return datetime.fromtimestamp(int(ts), timezone(timedelta(seconds=int(offset_s or 0)))).isoformat()


class HealthStore:
    def __init__(self, db: Database, now: Callable[[], datetime] = lambda: datetime.now(timezone.utc)):
        self.db, self._now = db, now

    def enabled(self, cs_user_id: int) -> bool:
        """The user's own switch for health data, asked at every call: it can be turned off at any time."""
        rows = self.db.query("SELECT enabled FROM health_settings WHERE cs_user_id = %s", [cs_user_id])
        return bool(rows) and int(rows[0]["enabled"]) == 1

    def daily(self, cs_user_id: int, start: date | None, end: date | None) -> dict[str, Any] | None:
        """The days from `start` to `end`, both included. Never a day before the first one we have, nor
        after today where the user is: neither says anything about the user. None: more than MAX_DAYS."""
        first_row = self.db.query("SELECT MIN(calendar_date) AS first_date FROM health_daily WHERE cs_user_id = %s", [cs_user_id])
        if not first_row or first_row[0]["first_date"] is None:
            return {"data_since": None, "watch_synced_until_utc": None, "days": [],
                    "note": "ConnectStats has received no health data for this account yet"}
        first = _date(first_row[0]["first_date"])
        latest = self._latest_day(cs_user_id)
        last = max(self._today(cs_user_id), latest["date"] if latest else first)
        end = min(end or last, last)
        start = max(start or end - timedelta(days=DEFAULT_DAYS - 1), first)

        if (end - start).days >= MAX_DAYS:
            return None

        # The days before are for the averages only
        before = start - timedelta(days=max(AVERAGE_DAYS) - 1)
        rows = {_date(r["calendar_date"]): r for r in self.db.query(
            f"SELECT {', '.join(COLUMNS)} FROM health_daily WHERE cs_user_id = %s AND calendar_date >= %s AND calendar_date <= %s",
            [cs_user_id, before.isoformat(), end.isoformat()])}
        covered = self._covered(cs_user_id, start, end)
        # A sleep can arrive before its day's `dailies`. The last one of all, not only of the days asked for
        slept = self.db.query("SELECT calendar_date FROM health_daily WHERE cs_user_id = %s AND sleep_s IS NOT NULL "
                              "ORDER BY calendar_date DESC LIMIT 1", [cs_user_id])
        seen = max([_date(r["calendar_date"]) for r in slept] + ([latest["date"]] if latest else []), default=first)

        days = []
        d = start
        while d <= end:
            days.append(self._day(d, rows, covered.get(d, False), seen))
            d += timedelta(days=1)
        return {
            "data_since": first.isoformat(),
            "watch_synced_until_utc": iso_utc(latest["until"]) if latest else None,
            "last_received_utc": iso_utc(latest["received"]) if latest and latest["received"] else None,
            "days": days,
            "sources": SOURCES,
        }

    @staticmethod
    def _day(d: date, rows: dict[date, dict[str, Any]], complete: bool, seen: date) -> dict[str, Any]:
        r = rows.get(d) or {}
        if r.get("sleep_s") is not None:
            night = "recorded"
        else:
            night = "not_synced" if d > seen or (d == seen and not complete) else "no_data"
        out: dict[str, Any] = {
            "date": d.isoformat(), "night": night, "day_complete": complete,
            "sleep_start": local_time(r.get("sleep_start_ts"), r.get("sleep_offset_s")),
            "sleep_end": local_time(r.get("sleep_end_ts"), r.get("sleep_offset_s")),
        }
        for column, field, _, scale in FIELDS:
            v = r.get(column)
            if v is not None:
                v = clean_text(v) if isinstance(v, str) else round(float(v) * scale) if scale else _number(v)
            out[field] = v
        for column, (average, count) in AVERAGED.items():
            for n in AVERAGE_DAYS:
                values = [float(x[column]) for i in range(n)
                          if (x := rows.get(d - timedelta(days=i))) and x[column] is not None]
                out[average.format(n=n)] = round(sum(values) / len(values), 1) if values else None
                out[count.format(n=n)] = len(values)
        return out

    def _latest_day(self, cs_user_id: int) -> dict[str, Any] | None:
        """The last day the watch sent, and how far into it."""
        rows = self.db.query("SELECT calendar_date, start_ts, duration_s, received_ts FROM health_summaries "
                             "WHERE cs_user_id = %s AND type = 'dailies' ORDER BY start_ts DESC LIMIT 1", [cs_user_id])
        if not rows:
            return None
        r = rows[0]
        return {"date": _date(r["calendar_date"]), "until": int(r["start_ts"]) + int(r["duration_s"] or 0),
                "received": int(r["received_ts"] or 0) // 1000}

    def _today(self, cs_user_id: int) -> date:
        """Today where the user last slept: their time zone isn't stored anywhere else."""
        rows = self.db.query("SELECT sleep_offset_s FROM health_daily WHERE cs_user_id = %s AND sleep_offset_s IS NOT NULL "
                             "ORDER BY calendar_date DESC LIMIT 1", [cs_user_id])
        offset = int(rows[0]["sleep_offset_s"]) if rows else 0
        return (self._now() + timedelta(seconds=offset)).date()

    def _covered(self, cs_user_id: int, start: date, end: date) -> dict[date, bool]:
        """Whether the watch sent each day in full: until the next day starts, or for 24 hours when
        there is no next day yet. Days aren't all 24 h: clock changes, flights."""
        rows = self.db.query("SELECT calendar_date, start_ts, duration_s FROM health_summaries "
                             "WHERE cs_user_id = %s AND type = 'dailies' AND calendar_date >= %s AND calendar_date <= %s",
                             [cs_user_id, start.isoformat(), (end + timedelta(days=1)).isoformat()])
        begin: dict[date, int] = {}
        until: dict[date, int] = {}
        for r in rows:
            d, s = _date(r["calendar_date"]), int(r["start_ts"])
            begin[d] = min(s, begin.get(d, s))
            until[d] = max(s + int(r["duration_s"] or 0), until.get(d, 0))
        return {d: until[d] >= begin.get(d + timedelta(days=1), begin[d] + DAY_S) for d in begin}
