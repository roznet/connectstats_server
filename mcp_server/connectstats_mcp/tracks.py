"""Every pass over a point or a section, from the light tracks of the activities (designs/best-efforts.md, "Sections").

A track was made at import (api/lib/ActivityTracks.php): a point about every 25 m, with its time and running totals. It
is a line: distances are to the line between two points. A moment is a position along it, the number of the point before
plus the part of the way to the next one, so that every value is read in proportion between the two.
"""

from __future__ import annotations

import math
import struct
import zlib
from bisect import bisect_right
from collections.abc import Callable, Iterable
from dataclasses import dataclass
from datetime import timedelta
from itertools import accumulate
from typing import Any

from .data import COMPUTED, MEASURED, Activity, ActivityStore, by_activity, clean_text, format_pace, has_pace
from .detail import scaled

FORMAT, BIAS, DEGREE = 1, 0x80000080, 100_000  # as in ActivityTracks.php
HAS_MOVING, HAS_HR, HAS_POWER = 1, 2, 4
METRES = 111_195 / DEGREE  # per unit of latitude

LEAVE = 1.5  # a pass is over beyond this many times the distance asked for: the GPS wavers around the edge
SAME_M = 5  # moments this close to the point are as near: what the track itself may be off
STANDING = 0.3  # m/s, below it someone waits
OTHER_WAY = 0.1  # another way, when the length differs by more
MIN_SECTION_M = 100
LATE = 60  # seconds, or metres
FILES_AT_ONCE = 200
UNREADABLE = (KeyError, ValueError, struct.error, zlib.error)  # what a missing or damaged track raises

SOURCES = {name: COMPUTED for name in ("start_s", "end_s", "at_s", "distance_km", "elapsed_s", "moving_s", "avg_speed_kmh", "avg_pace", "avg_hr_bpm",
                                       "avg_power_w", "direction", "hr_source")} | {"paused_s": MEASURED}


class CantRead(Exception):
    """Why there is no section to look for, for the user."""


@dataclass(frozen=True)
class Place:
    lat: float
    lon: float


class Trail:
    """A stored track, decoded."""

    def __init__(self, stored: bytes):
        raw = zlib.decompress(stored)
        fmt, self.flags, t, lat, lon, distance = struct.unpack_from("<BBiiii", raw)
        if fmt != FORMAT:
            raise ValueError(f"track format {fmt}")
        names = ["t", "lat", "lon", "distance", "hole", "paused"] + ["still"] * bool(self.flags & HAS_MOVING) \
            + ["no_hr", "hr"] * bool(self.flags & HAS_HR) + ["no_power", "power"] * bool(self.flags & HAS_POWER)
        head = struct.calcsize("<BBiiii")
        n, rest = divmod(len(raw) - head, 4 * len(names))
        if rest or n < 1:
            raise ValueError("track cut short")
        self._steps: dict[str, tuple[int, ...]] = {}
        for c, name in enumerate(names):
            at = head + 4 * n * c
            column = bytearray(4 * n)
            for byte in range(4):
                column[byte::4] = raw[at + byte * n:at + (byte + 1) * n]
            self._steps[name] = struct.unpack(f"<{n}I", column)
        self._totals = {name: self._total(name, first) for name, first in (("t", t), ("lat", lat), ("lon", lon), ("distance", distance))}
        self.lat, self.lon = self._totals["lat"], self._totals["lon"]
        self.holes = {i for i, v in enumerate(self._steps["hole"]) if v != BIAS}  # no line from point i to the next
        self.last = float(n)

    def _total(self, name: str, first: int = 0) -> list[int]:
        return list(accumulate((v - BIAS for v in self._steps[name]), initial=first))

    def value(self, name: str, p: float) -> float:
        """A total at a moment. t: seconds from the start of the activity, pauses included."""
        if name not in self._totals:
            self._totals[name] = self._total(name)
        column = self._totals[name]
        i = min(int(p), len(column) - 2)
        return column[i] + (column[i + 1] - column[i]) * (p - i)

    def when(self, name: str, value: float) -> float | None:
        """The moment at which t or distance reached this. None outside of the track, but for the first and last LATE of it:
        the GPS often starts after the watch."""
        column = self._totals[name]
        if not column[0] - LATE <= value <= column[-1] + LATE:
            return None
        value = min(max(value, column[0]), column[-1])
        i = min(max(bisect_right(column, value) - 1, 0), len(column) - 2)
        step = column[i + 1] - column[i]
        return i + ((value - column[i]) / step if step else 0.0)

    def place(self, p: float) -> Place | None:
        """Where someone was. None in a hole."""
        if int(p) in self.holes and p != int(p):
            return None
        return Place(self.value("lat", p) / DEGREE, (self.value("lon", p) / DEGREE + 180) % 360 - 180)

    def way(self, p: float, q: float) -> tuple[float, float]:
        """Metres to the east and to the north from one moment to another."""
        lat = self.value("lat", p)
        return (self.value("lon", q) - self.value("lon", p)) * METRES * math.cos(math.radians(lat / DEGREE)), (self.value("lat", q) - lat) * METRES


def metres(a: Place, b: Place) -> float:
    east = ((b.lon - a.lon + 180) % 360 - 180) * math.cos(math.radians(a.lat))
    return math.hypot(east, b.lat - a.lat) * METRES * DEGREE


def turn(box: tuple[float, float, float, float], place: Place, margin: float) -> int | None:
    """None when the place is further than `margin` metres from the box (min_lat, max_lat, min_lon, max_lon). Else the degrees to
    add to its longitude: a track over the 180° meridian goes on past 180."""
    lat = margin / (METRES * DEGREE)
    lon = lat / max(math.cos(math.radians(place.lat)), 0.001)
    if not box[0] - lat <= place.lat <= box[1] + lat:
        return None
    return next((d for d in (0, 360, -360) if box[2] - lon <= place.lon + d <= box[3] + lon), None)


@dataclass(frozen=True)
class Visit:
    """From coming near a place to leaving it, as moments."""

    enter: float
    leave: float
    nearest: float
    first: float  # the nearest moment, but before any wait there: the end of a section
    last: float  # and after it: the start of one


def visits(trail: Trail, place: Place, within: float, degrees: int = 0) -> list[Visit]:
    """Each time the line came within this distance, in order. The next visit begins only after going further than LEAVE times it."""
    away = within * LEAVE
    y = place.lat * DEGREE
    x = (place.lon + degrees) * DEGREE
    east = METRES * math.cos(math.radians(place.lat))
    dy, dx = away / METRES, away / max(east, METRES / 1000)
    south, north, west, right = y - dy, y + dy, x - dx, x + dx
    lats, lons, times = trail.lat, trail.lon, trail._totals["t"]
    found: list[list[tuple[float, float, float, float, bool]]] = []  # pieces: enter, leave, nearest, metres, waiting
    y1, x1 = lats[0], lons[0]
    for i in range(len(lats) - 1):
        y0, x0, y1, x1 = y1, x1, lats[i + 1], lons[i + 1]
        if (y0 < south and y1 < south) or (y0 > north and y1 > north) or (x0 < west and x1 < west) or (x0 > right and x1 > right) or i in trail.holes:
            continue
        ax, ay, bx, by = (x0 - x) * east, (y0 - y) * METRES, (x1 - x0) * east, (y1 - y0) * METRES
        length2, along, from2 = bx * bx + by * by, ax * bx + ay * by, ax * ax + ay * ay
        if length2 == 0:
            if from2 > away * away:
                continue
            enter, leave, near = 0.0, 1.0, 0.0
        else:
            inside = along * along - length2 * (from2 - away * away)
            if inside < 0:
                continue
            root = math.sqrt(inside)
            enter, leave = max(0.0, (-along - root) / length2), min(1.0, (-along + root) / length2)
            if enter > leave:
                continue
            near = min(max(-along / length2, 0.0), 1.0)
        piece = (i + enter, i + leave, i + near, math.hypot(ax + near * bx, ay + near * by), length2 < (STANDING * (times[i + 1] - times[i])) ** 2)
        before = found[-1][-1][1] if found else None
        # Also over a hole: nobody was seen leaving
        if before is not None and (before == piece[0] or (enter == 0 and before == i - 1 and i - 1 in trail.holes)):
            found[-1].append(piece)
        else:
            found.append([piece])
    out = []
    for pieces in found:
        nearest = min(pieces, key=lambda p: p[3])
        if nearest[3] > within:
            continue
        # Each time it came as near as that, and turned away or waited
        turns = [p for k, p in enumerate(pieces) if p[3] <= nearest[3] + SAME_M and (k == 0 or p[3] <= pieces[k - 1][3] + 1e-6)
                 and (k == len(pieces) - 1 or p[3] <= pieces[k + 1][3] + 1e-6)]
        first, last = turns[0], turns[-1]
        out.append(Visit(pieces[0][0], pieces[-1][1], nearest[2], first[0] if first[4] else first[2], last[1] if last[4] else last[2]))
    return out


Pass = tuple[Visit, Visit]


def sections(trail: Trail, starts: list[Visit], ends: list[Visit], loop: bool, length: float | None) -> list[Pass]:
    """From a visit of the start to the next one of the end. Of several starts, the last before the end. `loop`: both are the same
    place, so it takes leaving it. With a known `length`, the visits that fit it go first: a section can cross its own start."""
    def follows(a: Visit, b: Visit) -> bool:
        return a.leave < b.enter if loop else a.last < b.first

    out: list[Pass] = []
    if length is not None:
        for b in ends:
            for a in reversed(starts):
                if follows(a, b) and (not out or a.last >= out[-1][1].first) and not other_way(trail.value("distance", b.first) - trail.value("distance", a.last), length):
                    out.append((a, b))
                    break
    for b in ends:
        a = next((a for a in reversed(starts) if follows(a, b)), None)
        if a is not None and not any(a is c or (a.last < d.first and c.last < b.first) for c, d in out):
            out.append((a, b))
    return sorted(out, key=lambda p: p[0].last)


def other_way(metres_: float, reference: float) -> bool:
    return abs(metres_ - reference) > OTHER_WAY * reference


def usual(lengths: list[float]) -> float | None:
    """The length that the most passes share, within OTHER_WAY: the way most often taken. Of equals, the shortest."""
    ordered = sorted(lengths)
    best, most = None, 0
    for v in ordered:
        n = bisect_right(ordered, v * (1 + OTHER_WAY)) - bisect_right(ordered, v * (1 - OTHER_WAY) - 1e-9)
        if n > most:
            best, most = v, n
    return best


def direction(trail: Trail, moments: Iterable[tuple[float, float]]) -> str | None:
    """The compass direction between the first two moments that are far enough apart to tell."""
    for p, q in moments:
        east, north = trail.way(p, q)
        if math.hypot(east, north) >= 10:
            return ("N", "NE", "E", "SE", "S", "SW", "W", "NW")[round(math.degrees(math.atan2(east, north)) / 45) % 8]
    return None


def direction_after(trail: Trail, start: float, leave: float) -> str | None:
    return direction(trail, ((start, q) for q in (leave, *map(float, range(math.ceil(leave), int(trail.last) + 1)))))


def direction_past(trail: Trail, v: Visit) -> str | None:
    """Of someone who turns around there, the way they came."""
    return direction(trail, ((v.enter, v.leave), (v.enter, v.nearest), (v.nearest, v.leave)))


@dataclass(frozen=True)
class Found:
    """A pass, with what to say about it."""

    activity: Activity
    start_s: float
    metres: float
    seconds: float
    view: dict[str, Any]


def about(a: Activity) -> dict[str, Any]:
    return {"activity_id": a.activity_id, "type": clean_text(a.activity_type), "date": a.local_date.isoformat()}


def point_view(a: Activity, trail: Trail, v: Visit) -> Found:
    at = trail.value("t", v.nearest)
    view = about(a) | {"time_local": (a.local_start + timedelta(seconds=round(at))).strftime("%H:%M"), "at_s": scaled(at), "direction": direction_past(trail, v)}
    return Found(a, at, 0, 0, view)


def section_view(a: Activity, trail: Trail, p: Pass, hr_source: str | None) -> Found:
    start, end = p[0].last, p[1].first

    def over(name: str) -> float:
        return trail.value(name, end) - trail.value(name, start)

    t0, elapsed, length, paused = trail.value("t", start), over("t"), over("distance"), over("paused")
    active = elapsed - paused
    view = about(a) | {"start_s": scaled(t0, 1, 1), "end_s": scaled(t0 + elapsed, 1, 1), "direction": direction_after(trail, start, p[0].leave),
                       "distance_km": scaled(length, 0.001, 3), "elapsed_s": scaled(elapsed)}
    if trail.flags & HAS_MOVING:
        view["moving_s"] = scaled(max(active - over("still"), 0))
    if paused >= 0.5:
        view["paused_s"] = scaled(paused)
    if length > 0 and elapsed > 0:
        kmh = length / elapsed * 3.6
        view["avg_speed_kmh"] = scaled(kmh, 1, 2)
        if has_pace(a.activity_type) and (pace := format_pace(60 / kmh)):
            view["avg_pace"] = pace
    for flag, name, key in ((HAS_HR, "hr", "avg_hr_bpm"), (HAS_POWER, "power", "avg_power_w")):
        covered = active - over(f"no_{name}") if trail.flags & flag else 0
        if covered >= 1:
            view[key] = scaled(over(name) / covered)
            if covered < 0.9 * active:
                view[f"{name}_covers_s"] = scaled(covered)
    if "avg_hr_bpm" in view:
        view["hr_source"] = clean_text(hr_source or "unknown")
    view["has_power"] = "avg_power_w" in view
    return Found(a, t0, length, elapsed, view)


@dataclass(frozen=True)
class Known:
    """A stretch of an activity, to find again."""

    start: Place
    end: Place
    metres: float
    view: dict[str, Any]


def known_section(store: ActivityStore, user: int, a: Activity, name: str, start: float, end: float) -> Known:
    """Between two values of t (seconds) or of distance (metres) of the activity."""
    row = by_activity([a], store.tracks(user, [a]))[0][1] if a.file_id is not None else None
    if row is None or row["unread"]:
        raise CantRead("The track of this activity isn't there: its FIT file wasn't read yet, can't be read, or never arrived. Give two points, or the same section of another activity")
    if row["min_lat"] is None:
        raise CantRead("This activity has no position: it was recorded without GPS. Give another activity")
    try:  # by session: a multisport file has a track for each leg
        trail = Trail(store.track_points(user, [row])[int(row["file_id"]), int(row["session_index"])])
    except UNREADABLE:
        raise CantRead("The stored track of this activity can't be read. Give two points, or the same section of another activity")
    p, q = trail.when(name, start), trail.when(name, end)
    places = [None if m is None else trail.place(m) for m in (p, q)]
    if None in places:
        raise CantRead("No position was recorded at the start or at the end of this section: choose another one")
    length = trail.value("distance", q) - trail.value("distance", p)
    if length < MIN_SECTION_M:
        raise CantRead(f"A section needs {MIN_SECTION_M} m or more. For a place, give a point")
    return Known(places[0], places[1], length, about(a) | {"start_s": scaled(trail.value("t", p), 1, 1), "end_s": scaled(trail.value("t", q), 1, 1),
                                                           "distance_km": scaled(length, 0.001, 3)})


def search(store: ActivityStore, user: int, activities: list[Activity], places: list[Place], within: float,
           look: Callable[[Activity, Trail, dict[str, Any], list[list[Visit]]], list[Found]]) -> tuple[list[Found], dict[str, int]]:
    """What `look` finds in every activity that came near all the places, and how many activities there were."""
    matched = by_activity(activities, store.tracks(user, activities))
    known = [(a, r) for a, r in matched if r is not None and not r["unread"]]
    located = [(a, r) for a, r in known if r["min_lat"] is not None]
    counts = {"in_range": len(activities), "with_track": len(located), "without_position": len(known) - len(located), "not_calculated": len(matched) - len(known)}
    near = []
    for a, r in located:
        box = tuple(float(r[c]) for c in ("min_lat", "max_lat", "min_lon", "max_lon"))
        turns = [turn(box, p, within * LEAVE) for p in places]
        if None not in turns:
            near.append((a, r, turns))
    found: list[Found] = []
    for i in range(0, len(near), FILES_AT_ONCE):
        page = near[i:i + FILES_AT_ONCE]
        points = store.track_points(user, [r for _, r, _ in page])
        for a, r, turns in page:
            try:
                trail = Trail(points[int(r["file_id"]), int(r["session_index"])])
            except UNREADABLE:  # one bad row can't fail the tool, nor pass for an activity elsewhere
                counts["with_track"] -= 1
                counts["not_calculated"] += 1
                continue
            seen = [visits(trail, p, within, d) for p, d in zip(places, turns)]
            if all(seen):
                found += look(a, trail, r, seen)
    return found, counts


COUNTS_NOTE = "without_position: recorded without GPS, such as indoors. An activity without a file, typed in by hand, is only in in_range"
NOT_CALCULATED = "their FIT file wasn't read yet, or can't be read, so there may be more passes: say so"
POINT_NOTE = "newest first. at_s: the moment nearest to the point, in seconds from the start of the activity, pauses included. direction: the way they went"
SECTION_NOTE = ("the fastest first, by elapsed_s, which includes pauses and standing still; moving_s doesn't, by the rule of the sport, and is left out for a sport without one. "
                "start_s and end_s count from the start of the activity, pauses included, as in get_interval_stats. direction: the way they set off. "
                "Speed and pace are over elapsed_s. A few seconds more or less are within the GPS's error")
OTHER_WAY_NOTE = f"other_way: its distance differs by more than {OTHER_WAY:.0%} from the reference, so probably another way: listed last, without a rank, and not to be compared"
POWER_NOTE = ("has_power false on a bike: Garmin can file an e-bike ride as plain cycling, and nothing here tells them apart. Don't present such a pass as fitness, "
              "nor as a record: say that it could be an e-bike")


def limited(out: dict[str, Any], found: list[Found], limit: int) -> dict[str, Any]:
    out |= {"total": len(found), "returned": min(len(found), limit), "passes": [f.view for f in found[:limit]]}
    if out["activities"]["not_calculated"]:
        out["not_calculated_note"] = NOT_CALCULATED
    out["activities_note"] = COUNTS_NOTE
    return out


def point_passes(store: ActivityStore, user: int, activities: list[Activity], place: Place, within: float, limit: int) -> dict[str, Any]:
    found, counts = search(store, user, activities, [place], within, lambda a, trail, _, seen: [point_view(a, trail, v) for v in seen[0]])
    found.sort(key=lambda f: (f.activity.start_ts, f.start_s), reverse=True)
    out = limited({"activities": counts}, found, limit)
    return out | {"note": POINT_NOTE, "sources": {k: SOURCES[k] for k in ("at_s", "direction")} if found else {}}


def section_passes(store: ActivityStore, user: int, activities: list[Activity], start: Place, end: Place, within: float, limit: int,
                   known: Known | None = None) -> dict[str, Any]:
    loop = metres(start, end) <= within * LEAVE
    found, counts = search(store, user, activities, [start, end], within, lambda a, trail, row, seen: [
        section_view(a, trail, p, row.get("hr_source")) for p in sections(trail, *seen, loop, known.metres if known else None)])
    reference = known.metres if known else usual([f.metres for f in found])
    found.sort(key=lambda f: (other_way(f.metres, reference), f.seconds, f.activity.start_ts))
    others = 0
    for rank, f in enumerate(found, 1):
        if other_way(f.metres, reference):
            f.view["other_way"] = True
            others += 1
        else:
            f.view["rank"] = rank
    out: dict[str, Any] = {"loop": True} if loop else {}
    if known:
        out["reference"] = known.view
    elif reference is not None:
        out["reference"] = {"distance_km": scaled(reference, 0.001, 3), "from": "the distance that most of these passes share"}
    out = limited(out | {"activities": counts}, found, limit)
    shown = out["passes"]
    out["note"] = SECTION_NOTE + (". A loop: from leaving the place to coming back to it" if loop else "")
    if others:
        out["other_way"] = others
        out["other_way_note"] = OTHER_WAY_NOTE
    if any(not p["has_power"] for p in shown):
        out["power_note"] = POWER_NOTE
    return out | {"sources": {k: v for k, v in SOURCES.items() if any(k in p for p in shown)}}
