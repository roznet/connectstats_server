"""Best efforts, for one activity or over a date range (designs/best-efforts.md).

Each file's curves were calculated at import (api/lib/ActivityEfforts.php) and stored one row per session and
metric. Here they are only matched with the activities and compared.
"""

from __future__ import annotations

import json
from dataclasses import dataclass
from typing import Any, Callable, Iterable

from .data import COMPUTED, MEASURED, Activity, ActivityStore, by_activity, clean_text, format_pace, has_pace
from .detail import scaled


@dataclass(frozen=True)
class Metric:
    key: str
    better: int = 1  # -1: less is better


METRICS = {"power": Metric("avg_power_w"), "developer_power": Metric("avg_power_w"), "hr": Metric("avg_hr_bpm"), "pace": Metric("time_s", -1), "climb_rate": Metric("climb_rate_m_per_h")}
DISTANCES = {400: "400 m", 1000: "1 km", 1609.344: "1 mile", 5000: "5 km", 10000: "10 km", 21097.5: "half marathon", 30000: "30 km", 42195: "marathon"}
SOURCES = {m.key: COMPUTED for m in METRICS.values()} | {"avg_pace": COMPUTED, "standing_still_s": COMPUTED, "paused_s": MEASURED, "hr_source": COMPUTED}

NOTE = ("the best average over each duration, or the shortest time over each distance, from every record of the FIT files. start_s and end_s count "
        "from the start of the activity, pauses included, as in get_interval_stats. standing_still_s: seconds of it without moving but with "
        "the timer running, which count. A point never goes over a pause: across_pauses is a better one that does, with its paused_s. "
        "A duration or distance that is left out was in no activity read so far: the longest may be missing for older ones until their files are read again")
TOP_NOTE = ("next_best: rank 2 and on, one effort per activity, its best one. Never over a pause. next_best_across_pauses is the same ranking when pauses "
            "are allowed, only shown when it differs: an effort with paused_s went over one. Its rank 1 is across_pauses, or the main one without it")
METRIC_NOTES = {
    "hr": "A higher heart rate isn't better fitness, only a harder effort. A wrist sensor can jump and give a false best: see hr_source",
    "climb_rate": "net climb: the difference in altitude between start and end, per hour",
    "power": "power on foot and on a bike don't compare: ask for one sport. The watch's or the power meter's, never a foot pod's: that is developer_power",
    "developer_power": ("power of a foot pod (Stryd) or another Connect IQ app, on runs. Another measure than power: never compare the two, nor "
                        "present a change from one to the other as progress. get_streams and get_interval_stats don't have it"),
}


def makes_sense(metric: str, activity_type: str) -> bool:
    """An older watch has no mode for skiing: its file says cycling or running, and only Garmin's type, which the user can
    correct, knows better. The lifts of a resort are no climb, only what is on foot has a pace, and only a run the power of a foot pod."""
    if metric == "climb_rate":
        return not activity_type.upper().startswith("RESORT_")
    if metric == "developer_power":
        return "RUN" in activity_type.upper()
    return metric != "pace" or has_pace(activity_type)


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


def curves(metric: str, activities: Iterable[Activity], rows: list[dict[str, Any]]) -> tuple[list[Curve], int]:
    """(the curve of each activity, how many activities have a file but no curve)."""
    found, missing = [], 0
    for a, own in by_activity(activities, rows):
        if own and not makes_sense(metric, a.activity_type):
            found.append(Curve(a, [], [], None))
            continue
        points = decoded(own["points"]) if own else None
        if own is None or points is None:
            missing += 1
            continue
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


def best_efforts(metric: str, found: list[Curve], top: int = 1) -> list[dict[str, Any]]:
    """One entry per duration or distance, the shortest first. Of two equal ones, the older. With `top`, the next best
    activities too: a curve has one point per size, so each activity is there once."""
    better = METRICS[metric].better
    by_age = sorted(found, key=lambda c: c.activity.start_ts)

    def ranked(points_of: Callable[[Curve], Iterable[list[Any]]]) -> dict[float, list[tuple[Curve, list[Any]]]]:
        out: dict[float, list[tuple[Curve, list[Any]]]] = {}
        for c in by_age:
            for p in points_of(c):
                out.setdefault(p[0], []).append((c, p))
        return {size: sorted(efforts, key=lambda e: -e[1][1] * better)[:top] for size, efforts in out.items()}

    def either(c: Curve) -> Iterable[list[Any]]:
        """The better one of each size: a joined point is only stored when it is."""
        return ({p[0]: p for p in c.points} | {p[0]: p for p in c.joined}).values()

    def next_best(efforts: list[tuple[Curve, list[Any]]]) -> list[dict[str, Any]]:
        return [{"rank": rank} | effort_view(metric, *e) for rank, e in enumerate(efforts[1:], 2)]

    rankings, any_rankings = ranked(lambda c: c.points), ranked(either)
    unbroken, joined = ({size: r[0] for size, r in of.items()} for of in (rankings, ranked(lambda c: c.joined)))
    efforts = []
    for size in sorted(unbroken.keys() | joined.keys()):
        out: dict[str, Any] = {"distance": DISTANCES.get(size, f"{size} m"), "distance_km": scaled(size, 0.001, 3)} if metric == "pace" else {"duration_s": size}
        if size in unbroken:
            out |= effort_view(metric, *unbroken[size])
        if size in joined and (size not in unbroken or (joined[size][1][1] - unbroken[size][1][1]) * better > 0):
            out["across_pauses"] = effort_view(metric, *joined[size])
        following, any_following = next_best(rankings.get(size, [])), next_best(any_rankings[size])
        if following:
            out["next_best"] = following
        if any_following != following:
            out["next_best_across_pauses"] = any_following
        efforts.append(out)
    return efforts


def efforts_view(store: ActivityStore, user: int, metric: str, activities: list[Activity], hr_source: str | None = None, top: int = 1) -> dict[str, Any]:
    """`activities`: without the parents of multisport ones, whose legs count for their own sport."""
    found, missing = curves(metric, activities, store.efforts(user, metric, activities))
    with_metric = [c for c in found if c.points or c.joined]
    counts = {"in_range": len(activities), "with_metric": len(with_metric), "not_calculated": missing}
    if hr_source:
        with_metric = [c for c in with_metric if (c.hr_source or "unknown") == hr_source]
        counts[f"with_{hr_source}_hr"] = len(with_metric)
    efforts = best_efforts(metric, with_metric, top)
    shown = {key for e in efforts for one in (e, e.get("across_pauses", {}), *e.get("next_best", []), *e.get("next_best_across_pauses", [])) for key in one}
    out: dict[str, Any] = {"activities": counts, "best_efforts": efforts}
    out["activities_note"] = ("with_metric: recorded, and long enough for at least one point. Fewer of them, such as weeks without a power meter, isn't lost fitness")
    if missing:
        out["not_calculated_note"] = ("their FIT file wasn't read yet, or can't be read, so a better effort may be in them: say so. "
                                      "That says nothing about what they recorded")
    out["note"] = NOTE
    if top > 1:
        out["top_note"] = TOP_NOTE
    if metric in METRIC_NOTES:
        out["metric_note"] = METRIC_NOTES[metric]
    out["sources"] = {k: v for k, v in SOURCES.items() if k in shown}
    return out
