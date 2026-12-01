"""Training totals over time, computed from the Garmin activity summaries.

Rules, because these are numbers people train by:
- Multisport parents are left out: their legs are stored as their own activities and carry
  the numbers, so counting the parent too would double them.
- Missing is not zero. Each average says how many activities it is over (`n_*`); an average
  over no activity is left out, not 0.
- Speed and pace are total distance over total time of the activities that have both, never
  an average of per-activity speeds or paces.
- Heart rate is the time-weighted average of the activities' average HR.
"""

from __future__ import annotations

from collections import defaultdict
from datetime import date, timedelta
from typing import Any, Iterable

from .data import Activity, format_pace

PERIODS = ("week", "month", "year")
PACE_TYPES = ("RUN", "WALK", "HIK")
MAX_PERIODS = 160


def matches_sport(activity_type: str, sport: str | None) -> bool:
    """`sport` matches any type containing it: RUNNING matches TRAIL_RUNNING and TREADMILL_RUNNING."""
    if not sport:
        return True
    return sport.strip().upper().replace(" ", "_") in activity_type.upper()


def period_start(d: date, period: str) -> date:
    if period == "week":
        return d - timedelta(days=d.weekday())
    if period == "month":
        return d.replace(day=1)
    return d.replace(month=1, day=1)


def next_period(d: date, period: str) -> date:
    if period == "week":
        return d + timedelta(days=7)
    if period == "month":
        return date(d.year + (d.month == 12), d.month % 12 + 1, 1)
    return date(d.year + 1, 1, 1)


def period_label(start: date, period: str) -> str:
    if period == "week":
        y, w, _ = start.isocalendar()
        return f"{y}-W{w:02d}"
    if period == "month":
        return start.strftime("%Y-%m")
    return str(start.year)


class _Acc:
    def __init__(self) -> None:
        self.count = 0
        self.duration_s = 0.0
        self.distance_m = 0.0
        self.n_distance = 0
        self.speed_distance_m = 0.0
        self.speed_duration_s = 0.0
        self.elevation_gain_m = 0.0
        self.n_elevation = 0
        self.hr_weighted = 0.0
        self.hr_duration_s = 0.0
        self.n_hr = 0
        self.kcal = 0.0
        self.n_kcal = 0

    def add(self, s: dict[str, Any]) -> None:
        def num(key: str) -> float | None:
            v = s.get(key)
            return float(v) if isinstance(v, (int, float)) and not isinstance(v, bool) else None

        self.count += 1
        duration = num("durationInSeconds")
        distance = num("distanceInMeters")
        hr = num("averageHeartRateInBeatsPerMinute")
        gain = num("totalElevationGainInMeters")
        kcal = num("activeKilocalories")
        if duration:
            self.duration_s += duration
        if distance is not None:
            self.distance_m += distance
            self.n_distance += 1
            if duration and distance > 0:
                self.speed_distance_m += distance
                self.speed_duration_s += duration
        if gain is not None:
            self.elevation_gain_m += gain
            self.n_elevation += 1
        if hr and duration:
            self.hr_weighted += hr * duration
            self.hr_duration_s += duration
            self.n_hr += 1
        if kcal is not None:
            self.kcal += kcal
            self.n_kcal += 1

    def result(self, with_pace: bool) -> dict[str, Any]:
        out: dict[str, Any] = {"count": self.count, "duration_h": round(self.duration_s / 3600, 2)}
        if self.n_distance:
            out["distance_km"] = round(self.distance_m / 1000, 2)
            out["n_with_distance"] = self.n_distance
        if self.speed_duration_s:
            speed_kmh = self.speed_distance_m / self.speed_duration_s * 3.6
            out["avg_speed_kmh"] = round(speed_kmh, 2)
            if with_pace and speed_kmh > 0:
                out["avg_pace"] = format_pace(60 / speed_kmh)
        if self.n_elevation:
            out["elevation_gain_m"] = round(self.elevation_gain_m)
            out["n_with_elevation"] = self.n_elevation
        if self.n_hr:
            out["avg_hr_bpm"] = round(self.hr_weighted / self.hr_duration_s)
            out["n_with_hr"] = self.n_hr
        if self.n_kcal:
            out["active_kcal"] = round(self.kcal)
        return out


def training_summary(activities: Iterable[Activity], period: str, start: date | None, end: date | None,
                     sport: str | None = None, by_type: bool = True) -> dict[str, Any]:
    if period not in PERIODS:
        raise ValueError(f"period must be one of {', '.join(PERIODS)}")
    selected = []
    parents = 0
    for a in activities:
        if not matches_sport(a.activity_type, sport):
            continue
        if a.is_multisport_parent:
            parents += 1
            continue
        selected.append(a)

    totals: dict[date, _Acc] = defaultdict(_Acc)
    types: dict[date, dict[str, _Acc]] = defaultdict(lambda: defaultdict(_Acc))
    for a in selected:
        p = period_start(a.local_date, period)
        totals[p].add(a.summary)
        if by_type:
            types[p][a.activity_type].add(a.summary)

    first = period_start(start, period) if start else (min(totals) if totals else None)
    last = period_start(end, period) if end else (max(totals) if totals else None)
    periods = []
    if first and last:
        p = first
        while p <= last:
            if len(periods) >= MAX_PERIODS:
                raise ValueError(f"More than {MAX_PERIODS} {period}s: narrow the dates or use a longer period")
            acc = totals.get(p) or _Acc()
            row: dict[str, Any] = {"period": period_label(p, period), "start": p.isoformat(),
                                   **acc.result(with_pace=bool(sport) and any(t in sport.upper() for t in PACE_TYPES))}
            if by_type and p in types:
                row["by_type"] = {t: v.result(with_pace=any(x in t for x in PACE_TYPES))
                                  for t, v in sorted(types[p].items(), key=lambda kv: -kv[1].duration_s)}
            periods.append(row)
            p = next_period(p, period)

    return {
        "period": period,
        "start": start.isoformat() if start else None,
        "end": end.isoformat() if end else None,
        "sport_filter": sport,
        "activities_counted": len(selected),
        "multisport_parents_excluded": parents,
        "periods": periods,
        "source": "Garmin activity summaries (activities table). Speed/pace = total distance / total time; "
                  "HR = time-weighted; n_with_* = activities that had that value.",
    }
