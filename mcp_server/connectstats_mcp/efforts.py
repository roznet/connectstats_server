"""Best efforts, for one activity or over a date range (designs/best-efforts.md).

Each file's curves were calculated at import (api/lib/ActivityEfforts.php) and stored one row per session and
metric. Here they are only matched with the activities and compared.
"""

from __future__ import annotations

import json
from dataclasses import dataclass
from typing import Any, Iterable

from .data import COMPUTED, MEASURED, SAME_START_S, Activity, ActivityStore, clean_text, format_pace
from .detail import scaled


@dataclass(frozen=True)
class Metric:
    key: str
    better: int = 1  # -1: less is better


METRICS = {"power": Metric("avg_power_w"), "hr": Metric("avg_hr_bpm"), "pace": Metric("time_s", -1), "climb_rate": Metric("climb_rate_m_per_h")}
DISTANCES = {400: "400 m", 1000: "1 km", 1609.344: "1 mile", 5000: "5 km", 10000: "10 km", 21097.5: "half marathon"}
SOURCES = {m.key: COMPUTED for m in METRICS.values()} | {"avg_pace": COMPUTED, "standing_still_s": COMPUTED, "paused_s": MEASURED, "hr_source": COMPUTED}

NOTE = ("the best average over each duration, or the shortest time over each distance, from every record of the FIT files. start_s and end_s count "
        "from the start of the activity, pauses included, as in get_interval_stats. standing_still_s: seconds of it without moving but with "
        "the timer running, which count. A point never goes over a pause: across_pauses is a better one that does, with its paused_s. "
        "A duration or distance that is left out was in no activity")
METRIC_NOTES = {
    "hr": "A higher heart rate isn't better fitness, only a harder effort. A wrist sensor can jump and give a false best: see hr_source",
    "climb_rate": "net climb: the difference in altitude between start and end, per hour",
    "power": "power on foot and on a bike don't compare: ask for one sport",
}


@dataclass(frozen=True)
class Curve:
    activity: Activity
    points: list[list[Any]]
    joined: list[list[Any]]
    hr_source: str | None


def decoded(raw: str | None) -> list[list[Any]] | None:
    """The points of a row. None: not calculated, or not readable."""
    try:
        points = json.loads(raw) if raw else None
    except ValueError:
        return None
    return points if isinstance(points, list) else None


def curves(activities: Iterable[Activity], rows: list[dict[str, Any]]) -> tuple[list[Curve], int]:
    """(the curve of each activity, how many activities have a file but no curve). A leg of a multisport file has the
    session that starts with it. A session is used once, also when two activities point to its file."""
    by_file: dict[int, list[dict[str, Any]]] = {}
    for row in rows:
        by_file.setdefault(int(row["file_id"]), []).append(row)
    used: set[tuple[int, int]] = set()
    found, missing = [], 0
    for a in activities:
        if a.file_id is None:
            continue
        sessions = by_file.get(a.file_id, [])
        own = sessions[0] if len(sessions) == 1 else next(
            (r for r in sessions if r["start_time"] is not None and abs(int(r["start_time"]) - a.start_ts) <= SAME_START_S), None)
        points = decoded(own["points"]) if own else None
        if own is None or points is None:
            missing += 1
            continue
        session = (a.file_id, int(own["session_index"]))
        if session in used:
            continue
        used.add(session)
        found.append(Curve(a, points, decoded(own["joined"]) or [], str(own["hr_source"]) if own.get("hr_source") else None))
    return found, missing


def value_view(metric: str, point: list[Any]) -> dict[str, Any]:
    value = point[1]
    if metric != "pace":
        return {METRICS[metric].key: scaled(value)}
    return {"time_s": value, "avg_pace": format_pace(value / 60 / (point[0] / 1000))}


def effort_view(metric: str, curve: Curve, point: list[Any]) -> dict[str, Any]:
    """One point: [seconds or metres, value, start, seconds standing still, and seconds paused for a joined one]."""
    size, value, start, still, *paused = point
    seconds = value if metric == "pace" else size
    out = value_view(metric, point) | {
        "activity_id": curve.activity.activity_id, "type": clean_text(curve.activity.activity_type), "date": curve.activity.local_date.isoformat(),
        "start_s": start, "end_s": scaled(start + seconds + (paused[0] if paused else 0), 1, 1)}
    if still is not None:
        out["standing_still_s"] = still
    if paused:
        out["paused_s"] = paused[0]
    if metric == "hr":
        out["hr_source"] = clean_text(curve.hr_source or "unknown")
    return out


def best_efforts(metric: str, found: list[Curve]) -> list[dict[str, Any]]:
    """One entry per duration or distance, the shortest first. Of two equal ones, the older."""
    better = METRICS[metric].better

    def best(kind: str) -> dict[float, tuple[Curve, list[Any]]]:
        out: dict[float, tuple[Curve, list[Any]]] = {}
        for c in sorted(found, key=lambda c: c.activity.start_ts):
            for p in getattr(c, kind):
                if p[0] not in out or (p[1] - out[p[0]][1][1]) * better > 0:
                    out[p[0]] = (c, p)
        return out

    unbroken, joined = best("points"), best("joined")
    efforts = []
    for size in sorted(unbroken.keys() | joined.keys()):
        out: dict[str, Any] = {"distance": DISTANCES.get(size, f"{size} m"), "distance_km": scaled(size, 0.001, 3)} if metric == "pace" else {"duration_s": size}
        if size in unbroken:
            out |= effort_view(metric, *unbroken[size])
        if size in joined and (size not in unbroken or (joined[size][1][1] - unbroken[size][1][1]) * better > 0):
            out["across_pauses"] = effort_view(metric, *joined[size])
        efforts.append(out)
    return efforts


def efforts_view(store: ActivityStore, user: int, metric: str, activities: list[Activity], hr_source: str | None = None) -> dict[str, Any]:
    """`activities`: without the parents of multisport ones, whose legs count for their own sport."""
    found, missing = curves(activities, store.efforts(user, metric, activities))
    with_metric = [c for c in found if c.points or c.joined]
    counts = {"in_range": len(activities), "with_metric": len(with_metric), "not_calculated": missing}
    if hr_source:
        with_metric = [c for c in with_metric if (c.hr_source or "unknown") == hr_source]
        counts[f"with_{hr_source}_hr"] = len(with_metric)
    efforts = best_efforts(metric, with_metric)
    shown = {key for e in efforts for key in [*e, *e.get("across_pauses", {})]}
    out: dict[str, Any] = {"activities": counts, "best_efforts": efforts}
    out["activities_note"] = ("with_metric: recorded, and long enough for at least one point. Fewer of them, such as weeks without a power meter, isn't lost fitness")
    if missing:
        out["not_calculated_note"] = ("their FIT file wasn't read yet, or can't be read, so a better effort may be in them: say so. "
                                      "That says nothing about what they recorded")
    out["note"] = NOTE
    if metric in METRIC_NOTES:
        out["metric_note"] = METRIC_NOTES[metric]
    out["sources"] = {k: v for k, v in SOURCES.items() if k in shown}
    return out
