"""Every pass over a point or a section, across the whole history (designs/best-efforts.md, "Sections").

Each session's light track was stored at import (api/lib/ActivityTrack.php): about one point every 25 m, with running
totals of moving time, heart rate and power. Here tracks are skipped by their box, then decoded and searched. No FIT
file is opened.

- A track passes a point when the line between two of its points comes within `radius_m` of it. The pass is at the
  closest moment, interpolated along that line. A new pass counts only once a point of the track has been further
  than the radius: hill repeats are each one, and so are the way up and the way down past the top of a U-turn.
- A section is a pass at its first point followed by a pass at its second, the latest first point before each second
  one: only in the order asked. A section whose two points are the same is a loop, lap after lap.
- No line joins two points across a hole in the positions (ActivityTrack::LONGEST_HOLE_S): a tunnel or a lost signal
  gives no false pass.
"""

from __future__ import annotations

import itertools
import math
import statistics
import struct
import zlib
from dataclasses import dataclass
from typing import Any, Iterable

from .data import COMPUTED, SAME_START_S, Activity, ActivityStore, clean_text, format_pace, has_pace
from .detail import scaled

# As ActivityTrack::FIELDS: name and the step it is stored in, in the order stored
FIELDS = (("offset_s", 1), ("lat", 0.00001), ("lon", 0.00001), ("distance_m", 1), ("moving_s", 1),
          ("hr", 10), ("hr_s", 1), ("power", 10), ("power_s", 1), ("piece", 1))
TRACK_VERSION = 1  # the format below; newer rows are read only once this knows them
EARTH_M = 6371008.8
DEGREE_M = EARTH_M * math.pi / 180
RADIUS_M = 30
OTHER_WAY = 0.10  # a pass longer or shorter than the reference by more than this probably took another way
LEAVE = 1  # times the radius: a point of the track further than this has left the area
COMPASS = ("N", "NE", "E", "SE", "S", "SW", "W", "NW")

SOURCES = {name: COMPUTED for name in ("distance_km", "elapsed_s", "moving_s", "avg_hr_bpm", "avg_power_w", "avg_speed_kmh",
                                       "avg_pace", "heading_deg", "closest_m", "hr_source")}
POINT_NOTE = ("at_s counts from the start of the activity, pauses included, as in get_interval_stats. heading_deg is the direction "
              "of travel there, 0 north, 90 east. Several passes in one activity are each listed")
SECTION_NOTE = ("each pass goes from the first point to the second, never the other way. start_s and end_s count from the start of the "
                "activity, pauses included: give them to get_interval_stats for more. Ranked by elapsed_s, pauses included; moving_s "
                "leaves out standing still. Averages are over the records of the pass, weighted by time as in get_interval_stats. "
                "other_way: its length differs from the reference by more than 10%, so it probably went another way: don't compare its time")
POWER_NOTE = ("has_power false: no power was recorded. A fast pass without power or heart rate may not be the user's own effort: "
              "Garmin can file an e-bike ride as plain cycling, and a lift or a car as anything. Don't present it as fitness without saying so")
COUNTS_NOTE = ("with_track: had positions. no_position: indoor or without GPS. not_calculated: their FIT file wasn't read yet, or "
               "can't be read, so a pass may be in them: say so. searched: those whose track came near enough to be looked at")


class TrackError(Exception):
    """A question that can't be answered as asked: the message says why."""


@dataclass(frozen=True)
class Point:
    lat: float
    lon: float


def decode(blob: bytes | None) -> dict[str, list[float]] | None:
    """The points of ActivityTrack::encode(), one list per field, in their units. {} with no position, None when unreadable."""
    if blob is None:
        return None
    if len(blob) == 0:
        return {name: [] for name, _ in FIELDS}
    try:
        data = zlib.decompress(bytes(blob))
    except zlib.error:
        return None
    if len(data) < 4:
        return None
    (n,) = struct.unpack_from("<I", data)
    if len(data) != 4 + 4 * n * len(FIELDS):
        return None
    out: dict[str, list[float]] = {}
    for k, (name, step) in enumerate(FIELDS):
        out[name] = [total * step for total in itertools.accumulate(struct.unpack_from(f"<{n}i", data, 4 + 4 * n * k))]
    return out


@dataclass
class Moment:
    """A moment on a track, between its points `k` and `k + 1`, `f` of the way."""

    k: int
    f: float
    distance: float  # metres from the point asked about
    heading: float | None

    def value(self, track: dict[str, list[float]], field: str) -> float:
        column = track[field]
        if self.f == 0 or self.k + 1 >= len(column):
            return column[self.k]
        return column[self.k] + (column[self.k + 1] - column[self.k]) * self.f


def projected(track: dict[str, list[float]], at: Point) -> tuple[list[float], list[float]]:
    """Metres east and north of `at`, also across the 180° meridian. Exact enough near it, which is what counts."""
    scale = math.cos(math.radians(at.lat)) * DEGREE_M
    xs = [((lon - at.lon + 180) % 360 - 180) * scale for lon in track["lon"]]
    ys = [(lat - at.lat) * DEGREE_M for lat in track["lat"]]
    return xs, ys


def heading(dx: float, dy: float) -> float | None:
    return None if dx == 0 and dy == 0 else math.degrees(math.atan2(dx, dy)) % 360


def passes_at(track: dict[str, list[float]], at: Point, radius: float) -> list[Moment]:
    """Every pass of a track at a point, in order: its closest moment. A line between two points that comes within the
    radius is in the area; a point further than LEAVE times the radius has left it."""
    n = len(track["offset_s"])
    if n == 0:
        return []
    xs, ys = projected(track, at)
    pieces = track["piece"]
    found: list[Moment] = []
    best: Moment | None = None
    leave2, radius2 = (LEAVE * radius) ** 2, radius * radius
    for k in range(n):
        x, y = xs[k], ys[k]
        if best is not None and x * x + y * y > leave2:
            found.append(best)
            best = None
        joined = k + 1 < n and pieces[k + 1] == pieces[k]
        if joined:
            x1, y1 = xs[k + 1], ys[k + 1]
            if (x > radius and x1 > radius) or (x < -radius and x1 < -radius) or (y > radius and y1 > radius) or (y < -radius and y1 < -radius):
                continue  # the whole line is on one side, further than the radius: most of them
            dx, dy = x1 - x, y1 - y
            length2 = dx * dx + dy * dy
            f = 0.0 if length2 == 0 else min(1.0, max(0.0, -(x * dx + y * dy) / length2))
            cx, cy = x + f * dx, y + f * dy
            direction = heading(dx, dy)
        else:  # the last point of a piece, which may be alone
            f, cx, cy = 0.0, x, y
            direction = heading(x - xs[k - 1], y - ys[k - 1]) if k and pieces[k - 1] == pieces[k] else None
        d2 = cx * cx + cy * cy
        if d2 <= radius2 and (best is None or d2 < best.distance ** 2):
            best = Moment(k, f, math.sqrt(d2), direction)
    if best is not None:
        found.append(best)
    return found


def at_time(track: dict[str, list[float]], offset: float) -> Moment | None:
    """The moment `offset` seconds after the start, None outside the track or in a hole."""
    return _at(track, "offset_s", offset)


def at_distance(track: dict[str, list[float]], metres: float) -> Moment | None:
    return _at(track, "distance_m", metres)


def _at(track: dict[str, list[float]], field: str, value: float) -> Moment | None:
    column, pieces = track[field], track["piece"]
    for k in range(len(column) - 1):
        if column[k] <= value <= column[k + 1]:
            if pieces[k] != pieces[k + 1]:
                return None
            span = column[k + 1] - column[k]
            return Moment(k, 0 if span == 0 else (value - column[k]) / span, 0, None)
    return Moment(len(column) - 1, 0, 0, None) if column and column[-1] == value else None


def position(track: dict[str, list[float]], m: Moment) -> Point:
    lon0 = track["lon"][m.k]
    lon1 = track["lon"][min(m.k + 1, len(track["lon"]) - 1)]
    lon = lon0 + ((lon1 - lon0 + 180) % 360 - 180) * m.f
    return Point(m.value(track, "lat"), (lon + 180) % 360 - 180)


def sections(track: dict[str, list[float]], first: Point, second: Point, radius: float) -> list[tuple[Moment, Moment]]:
    """Every pass from `first` to `second`: the latest pass at `first` before each pass at `second`."""
    moments = [(track_offset(track, m), 1, m) for m in passes_at(track, first, radius)]
    moments += [(track_offset(track, m), 0, m) for m in passes_at(track, second, radius)]
    out = []
    started: Moment | None = None
    for offset, is_first, m in sorted(moments, key=lambda x: (x[0], x[1])):  # at the same moment, the end before the start
        if is_first:
            started = m
        elif started is not None:
            if offset > track_offset(track, started):
                out.append((started, m))
            started = None
    return out


def track_offset(track: dict[str, list[float]], m: Moment) -> float:
    return m.value(track, "offset_s")


def compass(degrees: float | None) -> str | None:
    return None if degrees is None else COMPASS[round(degrees / 45) % 8]


@dataclass(frozen=True)
class Found:
    """The track of one activity's session."""

    activity: Activity
    file_id: int
    session_index: int
    hr_source: str | None
    box: tuple[float, float, float, float] | None  # min and max latitude, min and max longitude
    point_count: int | None


def matched(activities: Iterable[Activity], rows: list[dict[str, Any]]) -> tuple[list[Found], int]:
    """(the track of each activity, how many activities have a file but no track known). A leg of a multisport file has
    the session that starts with it, as for the best efforts. A session is used once."""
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
        if own is None or own["point_count"] is None or int(own.get("track_version") or 0) > TRACK_VERSION:
            missing += 1
            continue
        session = (a.file_id, int(own["session_index"]))
        if session in used:
            continue
        used.add(session)
        box = None if own["min_lat"] is None else (float(own["min_lat"]), float(own["max_lat"]), float(own["min_lon"]), float(own["max_lon"]))
        found.append(Found(a, a.file_id, int(own["session_index"]), str(own["hr_source"]) if own.get("hr_source") else None,
                           box, int(own["point_count"])))
    return found, missing


def near(box: tuple[float, float, float, float] | None, at: Point, radius: float) -> bool:
    """Whether a track's box comes within `radius` of a point, with room to spare for the rounding."""
    if box is None:
        return False
    margin = radius * 1.01 + 1
    min_lat, max_lat, min_lon, max_lon = box
    dlat = margin / DEGREE_M
    if not min_lat - dlat <= at.lat <= max_lat + dlat:
        return False
    cos = math.cos(math.radians(min(abs(at.lat) + dlat, 90)))
    if cos < 1e-6 or max_lon - min_lon >= 180:  # near a pole, or a box that may go round the meridian: look anyway
        return True
    dlon = margin / (DEGREE_M * cos)
    return any(min_lon - dlon <= lon <= max_lon + dlon for lon in (at.lon - 360, at.lon, at.lon + 360))


def pass_view(f: Found, track: dict[str, list[float]], start: Moment, end: Moment) -> dict[str, Any]:
    def change(field: str) -> float:
        return end.value(track, field) - start.value(track, field)

    begin = track_offset(track, start)
    elapsed, metres, moving = change("offset_s"), change("distance_m"), change("moving_s")
    out: dict[str, Any] = {
        "activity_id": f.activity.activity_id, "type": clean_text(f.activity.activity_type), "date": f.activity.local_date.isoformat(),
        "start_s": scaled(begin, 1, 1), "end_s": scaled(begin + elapsed, 1, 1), "direction": compass(start.heading),
        "distance_km": scaled(metres, 0.001, 3), "elapsed_s": scaled(elapsed, 1, 1), "moving_s": scaled(moving, 1, 1)}
    if elapsed > 0 and metres > 0:
        out["avg_speed_kmh"] = scaled(metres / elapsed, 3.6, 2)
        if has_pace(f.activity.activity_type) and (pace := format_pace(elapsed / 60 / (metres / 1000))):
            out["avg_pace"] = pace
    if (seconds := change("hr_s")) > 0:
        out["avg_hr_bpm"] = scaled(change("hr") / seconds)
        out["hr_source"] = clean_text(f.hr_source or "unknown")
    seconds = change("power_s")
    out["has_power"] = seconds > 0
    if seconds > 0:
        out["avg_power_w"] = scaled(change("power") / seconds)
    return out


def section_view(store: ActivityStore, user: int, activities: list[Activity], points: list[Point] | None = None,
                 stretch: tuple[Activity, float | None, float | None, float | None, float | None] | None = None,
                 radius: float = RADIUS_M, limit: int = 50) -> dict[str, Any]:
    """`activities`: without the parents of multisport ones. Either `points` (one or two) or `stretch`: an activity, and
    start_s and end_s, or start_km and end_km, of the section in it."""
    reference: dict[str, Any] | None = None
    reference_m: float | None = None
    if stretch is not None:
        points, reference_m, reference = stretch_points(store, user, *stretch)
    assert points
    found, missing = matched(activities, store.tracks(user, activities))
    with_track = [f for f in found if f.point_count]
    candidates = [f for f in with_track if all(near(f.box, p, radius) for p in points)]
    blobs = store.track_points(user, [(f.file_id, f.session_index) for f in candidates])
    unreadable = 0
    results: list[tuple[Found, dict[str, list[float]], Any]] = []
    for f in candidates:
        track = decode(blobs.get((f.file_id, f.session_index)))
        if track is None:
            unreadable += 1
            continue
        if len(points) == 1:
            results += [(f, track, m) for m in passes_at(track, points[0], radius)]
        else:
            results += [(f, track, pair) for pair in sections(track, points[0], points[1], radius)]
    counts = {"in_range": len(activities), "with_track": len(with_track) - unreadable, "no_position": len(found) - len(with_track),
              "not_calculated": missing + unreadable, "searched": len(candidates) - unreadable}
    out: dict[str, Any] = {"radius_m": radius, "activities": counts, "activities_note": COUNTS_NOTE}
    if len(points) == 1:
        listed = [{"activity_id": f.activity.activity_id, "type": clean_text(f.activity.activity_type), "date": f.activity.local_date.isoformat(),
                   "at_s": scaled(track_offset(track, m), 1, 1), "direction": compass(m.heading),
                   **({"heading_deg": scaled(m.heading)} if m.heading is not None else {}), "closest_m": scaled(m.distance)}
                  for f, track, m in sorted(results, key=lambda r: (-r[0].activity.start_ts, track_offset(r[1], r[2])))]
        out |= {"passes_found": len(listed), "passes": listed[:limit], "note": POINT_NOTE}
    else:
        listed = [pass_view(f, track, *pair) for f, track, pair in results]
        if reference_m is None and listed:
            reference_m = statistics.median(p["distance_km"] for p in listed) * 1000
            reference = {"distance_km": scaled(reference_m, 0.001, 3), "from": "the median of the passes found"}
        for p in listed:
            if reference_m and abs(p["distance_km"] * 1000 - reference_m) > OTHER_WAY * reference_m:
                p["other_way"] = True
        listed.sort(key=lambda p: (p["elapsed_s"], p["date"]))
        out |= {"reference": reference, "passes_found": len(listed), "passes": listed[:limit], "note": SECTION_NOTE}
        if any(not p["has_power"] for p in listed[:limit]):
            out["power_note"] = POWER_NOTE
    if len(listed) > limit:
        out["truncated_note"] = f"Only the first {limit} of {len(listed)}: ask with a larger limit, or for fewer dates or one sport"
    if missing + unreadable:
        out["not_calculated_note"] = "a pass may be in the activities not_calculated: say so"
    shown = {k for p in out["passes"] for k in p}
    out["sources"] = {k: v for k, v in SOURCES.items() if k in shown}
    return out


def stretch_points(store: ActivityStore, user: int, a: Activity, start_s: float | None, end_s: float | None,
                   start_km: float | None, end_km: float | None) -> tuple[list[Point], float, dict[str, Any]]:
    """The two ends of a stretch of an activity, its length, and what to say about it."""
    found, _ = matched([a], store.tracks(user, [a]))
    if not found:
        raise TrackError(f"The track of activity {a.activity_id} isn't calculated yet, or its FIT file can't be read")
    if not found[0].point_count:
        raise TrackError(f"Activity {a.activity_id} has no position recorded")
    track = decode(store.track_points(user, [(found[0].file_id, found[0].session_index)]).get((found[0].file_id, found[0].session_index)))
    if not track:
        raise TrackError(f"The track of activity {a.activity_id} can't be read")
    if start_s is not None and end_s is not None:
        ends = [at_time(track, start_s), at_time(track, end_s)]
    else:
        assert start_km is not None and end_km is not None
        ends = [at_distance(track, start_km * 1000), at_distance(track, end_km * 1000)]
    if None in ends:
        raise TrackError("The start or the end of the stretch is outside the track, or where no position was recorded")
    first, last = ends
    assert first is not None and last is not None
    metres = last.value(track, "distance_m") - first.value(track, "distance_m")
    if metres <= 0:
        raise TrackError("The stretch has no length: give a start before the end")
    return ([position(track, first), position(track, last)], metres,
            {"activity_id": a.activity_id, "distance_km": scaled(metres, 0.001, 3), "elapsed_s": scaled(last.value(track, "offset_s") - first.value(track, "offset_s"), 1, 1),
             "from": "the stretch of this activity"})
