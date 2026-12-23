"""Second by second: the records of a FIT file, as streams and as averages over intervals
(designs/mcp-tools.md, "Step 2"). FIT columns and units in, our names with their unit out.

A watch may write a record every second, or only when something changes. So a record stands for the time since
the one before it, pauses left out, and every average is weighted by that time.
"""

from __future__ import annotations

import functools
from bisect import bisect_left, bisect_right
from dataclasses import dataclass
from typing import Any, Iterable

from .data import COMPUTED, MEASURED, Activity, format_pace, has_pace
from .detail import NOT_READ, number, own_session, scaled
from .fit_reader import FitFile

MAX_POINTS = 1000
MAX_INTERVALS = 100
MAX_WEIGHT_S = 30  # a value says nothing about a longer hole in the recording
CLIMB_STEP_M = 3  # smaller ups and downs are the altimeter's. Closest to the watches' own totals on eight sample files

STARTS, STOPS = {"start"}, {"stop", "stop_all", "stop_disable", "stop_disable_all"}


@dataclass(frozen=True)
class Metric:
    columns: tuple[str, ...]  # the first one that has a value is used
    key: str
    scale: float = 1
    decimals: int = 0
    mean: bool = True  # else the value at that moment


HR = Metric(("heart_rate",), "hr_bpm")
SPEED = Metric(("enhanced_speed", "speed"), "speed_kmh", 3.6, 2)
POWER = Metric(("power",), "power_w")
ALTITUDE = Metric(("enhanced_altitude", "altitude"), "altitude_m", 1, 1, mean=False)
DISTANCE = Metric(("distance",), "distance_km", 0.001, 3, mean=False)
METRICS: dict[str, tuple[Metric, ...]] = {
    "hr": (HR,), "speed": (SPEED,), "power": (POWER,), "altitude": (ALTITUDE,), "distance": (DISTANCE,),
    "cadence": (),  # its name and scale depend on the sport: Track.cadence
    "temperature": (Metric(("temperature",), "temperature_c"),),
    "respiration": (Metric(("enhanced_respiration_rate", "respiration_rate"), "respiration_brpm", 1, 1),),
    "location": (Metric(("position_lat",), "latitude", 1, 5, mean=False), Metric(("position_long",), "longitude", 1, 5, mean=False)),
}
INTERVAL_SOURCES = {name: COMPUTED for name in (
    "timer_s", "distance_km", "avg_speed_kmh", "avg_pace", "avg_hr_bpm", "hr_first_half_bpm", "hr_second_half_bpm", "hr_drift_bpm", "avg_power_w",
    "avg_run_cadence_spm", "avg_bike_cadence_rpm", "elevation_gain_m", "elevation_loss_m", "net_vertical_m_per_h")} | {"max_hr_bpm": MEASURED, "max_power_w": MEASURED}

STREAMS_NOTE = ("time_s counts from the start of the activity, pauses included, and is the real time of a record. distance, altitude and position are "
                "those at time_s; the others are averages over the time since the point before, weighted by time. null: not recorded then. "
                "No point is given for a pause or a hole in the recording")
INTERVALS_NOTE = ("computed from every record, weighted by time, pauses left out (timer_s is without them, elapsed_s with them). Speed and pace are distance over "
                  "timer_s. hr_drift_bpm is the second half's average minus the first's, halves of equal timer time. Elevation comes from the "
                  "altitudes, so it can differ from the watch's total")


class Track:
    """The records of an activity: offsets from its start, and the timer's time at each of them."""

    def __init__(self, a: Activity, file: FitFile):
        found = own_session(a, file.messages)
        self.missing: str | None = NOT_READ["no_leg"] if found is None else None
        self.columns: dict[str, list[Any]] = {}
        self.t: list[float] = []
        self.pauses: list[tuple[float, float]] = []
        if found is None:
            return
        start, end, sport = found.start, found.end, found.sport
        times = file.records.get("timestamp") or []
        keep: list[int] = []
        for i, at in enumerate(times):  # a clock set back during the activity, or two records in a second: only forward
            if isinstance(at, (int, float)) and start <= at < end and (not keep or at > times[keep[-1]]):
                keep.append(i)
        if not keep:
            self.missing = NOT_READ["no_records"]
            return
        self.t = [times[i] - start for i in keep]
        self.columns = {name: [values[i] for i in keep] for name, values in file.records.items() if len(values) == len(times)}
        self.columns["heart_rate"] = [v or None for v in self.columns.get("heart_rate", [])]  # 0: no contact
        self.pauses = pauses(file.messages.get("event", []), start, self.t[-1])
        self._starts = [s for s, _ in self.pauses]
        self._before = [0.0]  # paused time before each pause
        for s, e in self.pauses:
            self._before.append(self._before[-1] + e - s)
        self.clock = [self.clock_at(t) for t in self.t]
        # Several sports: no single meaning for a pace or a cadence
        self.on_foot = not found.several and (has_pace(sport) or has_pace(a.activity_type))
        self.on_bike = not found.several and sport in ("cycling", "e_biking")

    def clock_at(self, t: float) -> float:
        """The timer at offset `t`: the time since the start, without the pauses."""
        i = bisect_right(self._starts, t)
        paused = self._before[i]
        if i and t < self.pauses[i - 1][1]:
            paused -= self.pauses[i - 1][1] - t
        return t - paused

    def values(self, m: Metric) -> list[Any] | None:
        """The column of a metric, None when it was never recorded."""
        for name in m.columns:
            column = self.columns.get(name)
            if column and any(isinstance(v, (int, float)) for v in column):
                return column
        return None

    @functools.cached_property
    def cadence(self) -> tuple[Metric, list[Any]] | None:
        """On foot FIT counts strides, two steps each. Elsewhere than on foot or a bike its meaning isn't known."""
        column = self.columns.get("cadence")
        if not column or not (self.on_foot or self.on_bike) or all(v is None for v in column):
            return None
        fraction = self.columns.get("fractional_cadence") or [0] * len(column)
        metric = Metric((), "run_cadence_spm", 2) if self.on_foot else Metric((), "bike_cadence_rpm")
        return metric, [None if v is None else v + (f or 0) for v, f in zip(column, fraction)]

    def mean(self, column: list[Any], first: int, last: int, start: float | None = None, end: float | None = None) -> tuple[float | None, float]:
        """(time-weighted mean of the records first..last, seconds it is over), each counted only between `start` and `end`."""
        total = weight = 0.0
        plain = []
        lo = None if start is None else self.clock_at(start)
        hi = None if end is None else self.clock_at(end)
        for i in range(first, last + 1):
            if column[i] is None:
                continue
            plain.append(column[i])
            began = self.clock[i - 1] if i else self.clock[i]
            until = self.clock[i]
            began, until = began if lo is None else max(began, lo), until if hi is None else min(until, hi)
            w = min(max(until - began, 0), MAX_WEIGHT_S)
            total, weight = total + column[i] * w, weight + w
        if weight:
            return total / weight, weight
        return (sum(plain) / len(plain) if plain else None), 0  # the very first record

    def at(self, column: list[Any], t: float) -> float | None:
        """A value between two records, in proportion to the timer's time: it doesn't change in a pause."""
        i = bisect_left(self.t, t)
        before = next((j for j in range(min(i, len(self.t) - 1), -1, -1) if self.t[j] <= t and column[j] is not None), None)
        after = next((j for j in range(i, len(self.t)) if column[j] is not None), None)
        if before is None or after is None:
            return None if before is None and after is None else column[after if before is None else before]
        span = self.clock[after] - self.clock[before]
        part = (self.clock_at(t) - self.clock[before]) / span if span else 0
        return column[before] + (column[after] - column[before]) * part

    @property
    def has_distance(self) -> bool:
        return self.values(DISTANCE) is not None

    def when(self, metres: float) -> float | None:
        """The offset at which this distance was reached."""
        column = self.values(DISTANCE)
        if column is None:
            return None
        before = None
        for i, d in enumerate(column):
            if d is None:
                continue
            if d >= metres:
                if before is None or d == column[before]:
                    return self.t[i]
                left = (d - metres) / (d - column[before]) * (self.clock[i] - self.clock[before])
                return max(self.t[i] - left, self.t[before])
            before = i
        return None


def pauses(events: Iterable[dict[str, Any]], start: float, last: float) -> list[tuple[float, float]]:
    """When the timer was stopped, by the button or by itself, as offsets from `start`."""
    out: list[tuple[float, float]] = []
    stopped: float | None = None
    for e in sorted((e for e in events if e.get("event") == "timer" and number(e, "timestamp") is not None), key=lambda e: e["timestamp"]):
        at, kind = e["timestamp"] - start, e.get("event_type")
        if kind in STOPS and stopped is None:
            stopped = at
        elif kind in STARTS and stopped is not None:
            if 0 <= stopped < at <= last:
                out.append((stopped, at))
            stopped = None
    return out


def streams_view(track: Track, metrics: list[str], resolution_s: int, start_s: float | None, end_s: float | None) -> dict[str, Any]:
    columns: list[tuple[Metric, list[Any]]] = []
    not_recorded = []
    for name in dict.fromkeys(metrics):
        found = [track.cadence] if name == "cadence" else [(m, v) if (v := track.values(m)) else None for m in METRICS[name]]
        columns += [c for c in found if c]
        if not any(found):
            not_recorded.append(name)
    first = bisect_left(track.t, start_s or 0)
    end = len(track.t) if end_s is None else bisect_right(track.t, end_s)
    streams: dict[str, list[Any]] = {"time_s": []} | {m.key: [] for m, _ in columns}
    more = None
    while first < end:
        # Records up to a multiple of the resolution, a record being the end of what it stands for
        until = -(-track.t[first] // resolution_s) * resolution_s
        last = min(bisect_right(track.t, until), end) - 1
        if len(streams["time_s"]) == MAX_POINTS:
            more = track.t[first]
            break
        streams["time_s"].append(scaled(track.t[last], 1, 1))
        for m, column in columns:
            value = track.mean(column, first, last)[0] if m.mean else next((column[i] for i in range(last, first - 1, -1) if column[i] is not None), None)
            streams[m.key].append(None if value is None else scaled(value, m.scale, m.decimals))
        first = last + 1
    out: dict[str, Any] = {"resolution_s": resolution_s, "points": len(streams["time_s"]), "recorded_until_s": scaled(track.t[-1], 1, 1), "truncated": more is not None}
    if more is not None:
        out["next_start_s"] = scaled(more, 1, 1)
        out["truncated_note"] = f"At most {MAX_POINTS} points: this stops before the end. Ask again from next_start_s, or with a larger resolution_s"
    out["streams"] = streams
    out["pauses"] = [{"start_s": scaled(s, 1, 1), "end_s": scaled(e, 1, 1)} for s, e in track.pauses
                     if e > (start_s or 0) and (end_s is None or s < end_s) and (more is None or s < more)]
    if not_recorded:
        out["not_recorded"] = not_recorded
    out["note"] = STREAMS_NOTE
    out["sources"] = {key: MEASURED for key in streams}
    return out


def climbed(altitudes: list[float]) -> tuple[float, float]:
    """(gain, loss), counting a change of direction only once it's CLIMB_STEP_M."""
    gain = loss = 0.0
    low = high = altitudes[0]
    direction = 0
    for h in altitudes:
        if direction >= 0 and h > high or direction == 0 and h < low:
            low, high = min(low, h), max(high, h)
        elif direction < 0 and h < low:
            low = h
        if direction >= 0 and high - h >= CLIMB_STEP_M:
            gain += high - low if direction > 0 else 0
            direction, low = -1, h
        elif direction <= 0 and h - low >= CLIMB_STEP_M:
            loss += high - low if direction < 0 else 0
            direction, high = 1, h
    if direction > 0:
        gain += high - low
    elif direction < 0:
        loss += high - low
    return gain, loss


def interval_view(track: Track, start: float, end: float) -> dict[str, Any]:
    """Averages between two offsets, from every record."""
    timer = track.clock_at(end) - track.clock_at(start)
    out: dict[str, Any] = {"start_s": scaled(start, 1, 1), "end_s": scaled(end, 1, 1), "elapsed_s": scaled(end - start, 1, 1), "timer_s": scaled(timer, 1, 1)}
    first = bisect_right(track.t, start)
    last = min(bisect_left(track.t, end), len(track.t) - 1)  # stands for the end of the interval too
    inside = range(first, bisect_right(track.t, end))
    if timer <= 0 or first > last:
        return out
    if distances := track.values(DISTANCE):
        d0, d1 = track.at(distances, start), track.at(distances, end)
        if d0 is not None and d1 is not None and d1 >= d0:
            out["distance_km"] = scaled(d1 - d0, 0.001, 3)
            if d1 > d0:
                kmh = (d1 - d0) / timer * 3.6
                out["avg_speed_kmh"] = scaled(kmh, 1, 2)
                if track.on_foot and (pace := format_pace(60 / kmh)):
                    out["avg_pace"] = pace
    for metric, name in ((HR, "hr_bpm"), (POWER, "power_w")):
        column = track.values(metric)
        value, covered = track.mean(column, first, last, start, end) if column else (None, 0)
        if value is None:
            continue
        out[f"avg_{name}"] = scaled(value)
        if (top := max((column[i] for i in inside if column[i] is not None), default=None)) is not None:
            out[f"max_{name}"] = scaled(top)
        if covered < 0.9 * timer:
            out[f"{metric.columns[0]}_covers_s"] = scaled(covered)
        if metric is HR:
            # The offset at half of the timer's time
            half = track.clock_at(start) + timer / 2
            middle = half
            for s, e in track.pauses:
                if s <= middle:
                    middle += e - s
            halves = [track.mean(column, bisect_right(track.t, s), min(bisect_left(track.t, e), len(track.t) - 1), s, e)[0] for s, e in ((start, middle), (middle, end))]
            if None not in halves:
                out["hr_first_half_bpm"], out["hr_second_half_bpm"] = (scaled(h, 1, 1) for h in halves)
                out["hr_drift_bpm"] = scaled(halves[1] - halves[0], 1, 1)
    if track.cadence:
        metric, column = track.cadence
        if (value := track.mean(column, first, last, start, end)[0]) is not None:
            out[f"avg_{metric.key}"] = scaled(value, metric.scale)
    if altitudes := track.values(ALTITUDE):
        h0, h1 = track.at(altitudes, start), track.at(altitudes, end)
        if h0 is not None and h1 is not None:
            gain, loss = climbed([h0, *(altitudes[i] for i in inside if altitudes[i] is not None), h1])
            out["elevation_gain_m"], out["elevation_loss_m"] = scaled(gain), scaled(loss)
            out["net_vertical_m_per_h"] = scaled((h1 - h0) / timer, 3600)
    return out
