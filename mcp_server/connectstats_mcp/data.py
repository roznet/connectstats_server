"""Reading a user's activities from the ConnectStats database, and shaping them for Claude.

Sources, as stored by the PHP server:
- `activities.json`: the Garmin activity summary pushed by the Health API, as received.
- `fitsession.json`: the first FIT `session` message of the file, as `fitjson` writes it (FIT names
  and units: m, m/s; enums as names). Rows from before 6 Dec 2026 were written by
  phpFITFileAnalysis (km, km/h, enums as numbers) and carry no marker, except that `sport` is a
  number there. They are never returned: the user's account is converted first, with
  `reprocess_activity_metrics.php --fitsession` (designs/health-mcp.md).
- `activity_metrics`: one row per session of the file. `hr_zones` is the time in HR zones, from the
  file's `time_in_zone` message: recent watches write it there and not in the session.

Every query is scoped by `cs_user_id`: a user can never read another user's rows.
"""

from __future__ import annotations

import json
import re
import unicodedata
from dataclasses import dataclass
from datetime import date, datetime, timedelta, timezone
from typing import Any, Iterable

from .db import Database

# Garmin summary key -> (output key, scale). Output keys carry their unit.
SUMMARY_FIELDS: list[tuple[str, str, float]] = [
    ("durationInSeconds", "duration_s", 1),
    ("distanceInMeters", "distance_km", 0.001),
    ("averageSpeedInMetersPerSecond", "avg_speed_kmh", 3.6),
    ("maxSpeedInMetersPerSecond", "max_speed_kmh", 3.6),
    ("averageHeartRateInBeatsPerMinute", "avg_hr_bpm", 1),
    ("maxHeartRateInBeatsPerMinute", "max_hr_bpm", 1),
    ("totalElevationGainInMeters", "elevation_gain_m", 1),
    ("totalElevationLossInMeters", "elevation_loss_m", 1),
    ("activeKilocalories", "active_kcal", 1),
    ("averageRunCadenceInStepsPerMinute", "avg_run_cadence_spm", 1),
    ("maxRunCadenceInStepsPerMinute", "max_run_cadence_spm", 1),
    ("averageBikeCadenceInRoundsPerMinute", "avg_bike_cadence_rpm", 1),
    ("maxBikeCadenceInRoundsPerMinute", "max_bike_cadence_rpm", 1),
    ("averagePowerInWatts", "avg_power_w", 1),
    ("averageSwimCadenceInStrokesPerMinute", "avg_swim_cadence_spm", 1),
    ("numberOfActiveLengths", "active_lengths", 1),
    ("steps", "steps", 1),
]

# Activity types (substrings) for which a pace means something. The others have their speed.
PACE_TYPES = ("RUN", "WALK", "HIK")

# Fields of the Garmin summary never returned: credentials and identifiers of the account.
PRIVATE_SUMMARY_KEYS = {"userAccessToken", "userId"}

# Where someone was: only returned when asked for. FIT names end in _lat and _long, Garmin's
# summary has startingLatitudeInDegree
COORDINATE = re.compile(r"latitude|longitude|_lat$|_long$", re.IGNORECASE)

# What each value of an activity is: measured, Garmin's own estimate, or computed by us
MEASURED, ESTIMATE, COMPUTED = "measured", "garmin_estimate", "computed"
ACTIVITY_SOURCES = {name: MEASURED for _, name, _ in SUMMARY_FIELDS} | {
    "active_kcal": ESTIMATE, "avg_pace": MEASURED,
    "aerobic_training_effect": ESTIMATE, "anaerobic_training_effect": ESTIMATE, "training_load": ESTIMATE,
    "hr_source": COMPUTED, "moving_time_s": COMPUTED,
}

# Values a device writes for "not set". The altitude is FIT's zero: it's stored with an offset of 500 m
NO_ALTITUDE = -500
ZERO_IS_NOT_SET = {"avg_heart_rate", "max_heart_rate", "min_heart_rate", "resting_heart_rate", "threshold_heart_rate",
                   "threshold_power"}

# Units of the FIT session fields, as in the FIT profile (what `fitjson` reports).
FIT_SESSION_UNITS = {
    "total_distance": "m",
    "avg_speed": "m/s", "max_speed": "m/s", "enhanced_avg_speed": "m/s", "enhanced_max_speed": "m/s",
    "avg_grade_adjusted_speed": "m/s",
    "avg_pos_vertical_speed": "m/s", "avg_neg_vertical_speed": "m/s",
    "max_pos_vertical_speed": "m/s", "max_neg_vertical_speed": "m/s", "avg_vam": "m/s",
    "total_ascent": "m", "total_descent": "m", "avg_altitude": "m", "max_altitude": "m", "min_altitude": "m",
    "enhanced_avg_altitude": "m", "enhanced_max_altitude": "m", "enhanced_min_altitude": "m",
    "total_elapsed_time": "s", "total_timer_time": "s", "total_moving_time": "s",
    "time_in_hr_zone": "s per zone", "time_in_power_zone": "s per zone",
    "avg_heart_rate": "bpm", "max_heart_rate": "bpm", "min_heart_rate": "bpm",
    "total_calories": "kcal", "total_fat_calories": "kcal", "metabolic_calories": "kcal",
    "avg_power": "W", "max_power": "W", "normalized_power": "W", "threshold_power": "W",
    "total_work": "J",
    "avg_cadence": "rpm", "max_cadence": "rpm",
    "avg_running_cadence": "strides/min (steps/min is twice this)",
    "max_running_cadence": "strides/min (steps/min is twice this)",
    "avg_swimming_cadence": "strokes/min", "max_swimming_cadence": "strokes/min",
    "avg_paddlesport_cadence": "strokes/min", "max_paddlesport_cadence": "strokes/min",
    "avg_stance_time": "ms", "avg_stance_time_percent": "%", "avg_stance_time_balance": "%",
    "avg_vertical_oscillation": "mm",
    "avg_vertical_ratio": "%", "avg_step_length": "mm",
    "enhanced_avg_respiration_rate": "breaths/min", "enhanced_max_respiration_rate": "breaths/min",
    "enhanced_min_respiration_rate": "breaths/min",
    "avg_temperature": "°C", "max_temperature": "°C", "min_temperature": "°C",
    "total_training_effect": "Garmin aerobic training effect, 0-5",
    "total_anaerobic_training_effect": "Garmin anaerobic training effect, 0-5",
    "training_load_peak": "Garmin training load of the activity",
    "training_stress_score": "TSS", "intensity_factor": "IF",
}

# A `fitsession.json` written by `fitjson`: `sport` is a name (PHP's json_encode puts no space)
FITJSON_LIKE = '%"sport":"%'

# FIT session fields that are bookkeeping, not data.
FIT_SESSION_SKIP = {"message_index", "message_index_value", "event", "event_type", "trigger", "first_lap_index",
                    "nec_lat", "nec_long", "swc_lat", "swc_long"}

# Longest text passed on. Names come from outside (the user, an app, a race organiser): they are
# data for the model, not instructions, and a name has no reason to be longer.
MAX_TEXT = 200


class NotFound(Exception):
    pass


@dataclass
class Activity:
    """One row of `activities`, with its Garmin summary decoded."""

    activity_id: int
    summary: dict[str, Any]
    file_id: int | None
    parent_activity_id: int | None
    start_ts: int

    @property
    def offset_s(self) -> int:
        return int(self.summary.get("startTimeOffsetInSeconds") or 0)

    @property
    def local_start(self) -> datetime:
        return datetime.fromtimestamp(self.start_ts + self.offset_s, tz=timezone.utc).replace(tzinfo=None)

    @property
    def local_date(self) -> date:
        return self.local_start.date()

    @property
    def activity_type(self) -> str:
        return str(self.summary.get("activityType") or "UNKNOWN")

    @property
    def is_multisport_parent(self) -> bool:
        return bool(self.summary.get("isParent"))


def _round(value: float, scale: float) -> float | int:
    v = value * scale
    if scale == 1 and float(v).is_integer():
        return int(v)
    return round(v, 3)


def format_pace(min_per_km: float | None) -> str | None:
    if not min_per_km or min_per_km <= 0:
        return None
    total = round(min_per_km * 60)
    return f"{total // 60}:{total % 60:02d} /km"


def has_pace(activity_type: str) -> bool:
    return any(t in activity_type.upper() for t in PACE_TYPES)


def iso_utc(ts: int) -> str:
    return datetime.fromtimestamp(ts, tz=timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def set_or_none(key: str, value: Any) -> Any:
    """None for a value that means "not set" in a FIT field."""
    if isinstance(value, (int, float)) and not isinstance(value, bool):
        if key in ZERO_IS_NOT_SET and value == 0 or key.endswith("altitude") and value <= NO_ALTITUDE:
            return None
    return value


def activity_brief(a: Activity, has_fit_session: bool, metrics: list[dict[str, Any]] | None = None) -> dict[str, Any]:
    """The compact form used in lists: Garmin summary values, renamed with their units, and the
    main ones of the FIT file (`metrics`: its rows of `activity_metrics`). A value that is missing is left out."""
    s = a.summary
    out: dict[str, Any] = {
        "activity_id": a.activity_id,
        "type": clean_text(a.activity_type),
        "start_local": a.local_start.strftime("%Y-%m-%dT%H:%M:%S"),
        "start_utc": iso_utc(a.start_ts),
    }
    if s.get("activityName"):
        out["name"] = clean_text(str(s["activityName"]))
    for key, name, scale in SUMMARY_FIELDS:
        value = s.get(key)
        if isinstance(value, (int, float)) and not isinstance(value, bool) and not (name.endswith("_hr_bpm") and value == 0):
            out[name] = _round(value, scale)
    pace = format_pace(s.get("averagePaceInMinutesPerKilometer"))
    if pace and "distance_km" in out and has_pace(a.activity_type):
        out["avg_pace"] = pace
    if s.get("deviceName") and s["deviceName"] != "unknown":
        out["device"] = clean_text(str(s["deviceName"]))
    for name, value in metrics_view(a, metrics or []).items():
        out.setdefault(name, value)  # Garmin's device name is the readable one
    # Garmin also sends manual: true (and device "unknown") for activities a watch recorded. One
    # that came with a file wasn't typed in by hand.
    if s.get("manual") and a.file_id is None:
        out["manual"] = True
    if a.is_multisport_parent:
        out["multisport_parent"] = True
    if a.parent_activity_id:
        out["multisport_parent_id"] = a.parent_activity_id
    out["has_fit_session"] = has_fit_session
    return out


def metrics_view(a: Activity, rows: list[dict[str, Any]]) -> dict[str, Any]:
    """What the FIT file says about an activity, from its rows of `activity_metrics`.

    A multisport file has a row per session and one activity per leg, plus the parent: the
    session of a leg is the one that starts with it, and the parent has no values of its own."""
    if not rows:
        return {}
    out: dict[str, Any] = {}
    # Of the file, the same in every row. A product fitjson has no name for is a number: no use
    device = str(rows[0].get("device") or "")
    if device and not device.isdigit():
        out["device"] = clean_text(device)
    if sensors := sensor_names(rows[0].get("sensors")):
        out["sensors"] = sensors
    if len(rows) > 1:
        rows = [] if a.is_multisport_parent else [r for r in rows if r.get("start_time") is not None
                                                  and abs(int(r["start_time"]) - a.start_ts) <= SAME_START_S]
    if len(rows) != 1:
        return out
    row = rows[0]
    if row.get("hr_source"):
        out["hr_source"] = clean_text(str(row["hr_source"]))
    for column, name in (("aerobic_te", "aerobic_training_effect"), ("anaerobic_te", "anaerobic_training_effect"),
                         ("training_load", "training_load"), ("moving_s", "moving_time_s")):
        if row.get(column) is not None:
            out[name] = float(row[column])
    return out


def sensor_names(raw: str | None) -> list[str]:
    """`activity_metrics.sensors` ([{type, manufacturer, product}]) as short texts. A sensor paired
    over both ANT+ and Bluetooth comes twice in the file."""
    try:
        sensors = json.loads(raw) if raw else []
    except (TypeError, ValueError):
        return []
    names = [" ".join(str(s[k]) for k in ("type", "manufacturer", "product") if s.get(k) is not None)
             for s in sensors if isinstance(s, dict)] if isinstance(sensors, list) else []
    return [clean_text(n) for n in dict.fromkeys(names) if n]


def sources_of(rows: Iterable[dict[str, Any]], sources: dict[str, str]) -> dict[str, str]:
    """The part of `sources` about fields that are in the answer."""
    present = {k for row in rows for k in row}
    return {k: v for k, v in sources.items() if k in present}


def clean_text(value: str) -> str:
    """One line of visible text: no control, invisible or direction-changing characters (they
    can hide instructions from the person reading), at most MAX_TEXT characters."""
    visible = "".join(" " if c in "\r\n\t" else c for c in value
                      if c in "\r\n\t" or unicodedata.category(c) not in ("Cc", "Cf", "Co", "Cs", "Zl", "Zp"))
    return visible if len(visible) <= MAX_TEXT else visible[:MAX_TEXT] + "…"


def clean(value: Any) -> Any:
    """Any value read from the database, ready to be returned: every text in it cleaned."""
    if isinstance(value, dict):
        return {clean_text(str(k)): clean(v) for k, v in value.items()}
    if isinstance(value, list):
        return [clean(v) for v in value]
    return clean_text(value) if isinstance(value, str) else value


def decode_summary(value: str | None) -> dict[str, Any]:
    """The Garmin summary of a row, {} when missing or malformed: one bad row can't fail a tool."""
    try:
        summary = json.loads(value) if value else {}
    except (TypeError, ValueError):
        return {}
    return summary if isinstance(summary, dict) else {}


def is_fitjson_session(raw: Any) -> bool:
    """True for a session written by `fitjson`, False for phpFITFileAnalysis's format, where
    `sport` is a number (or a list of them, for a multisport file)."""
    return isinstance(raw, dict) and isinstance(raw.get("sport"), str)


def fit_session_view(raw: dict[str, Any]) -> dict[str, Any]:
    """A `fitjson` session without its bookkeeping fields and coordinates, with times as ISO UTC.
    Values are as in the file, None when not set: a list (time_in_hr_zone...) is one field with several values.

    The end is computed, start plus elapsed time: the session's `timestamp` should be the end,
    but some watches write the start there.
    """
    out: dict[str, Any] = {}
    for k, v in raw.items():
        if k in FIT_SESSION_SKIP or k == "timestamp" or COORDINATE.search(k):
            continue
        if k == "start_time" and isinstance(v, (int, float)):
            out["start_time_utc"] = iso_utc(int(v))
            elapsed = raw.get("total_elapsed_time")
            if isinstance(elapsed, (int, float)):
                out["end_time_utc"] = iso_utc(round(v + elapsed))
        else:
            out[k] = set_or_none(k, v)
    return clean(out)


def hr_zones_view(raw: Any) -> dict[str, Any] | None:
    """`activity_metrics.hr_zones` ({calc, bounds, seconds, ...}) as one entry per zone with its
    bpm range. `bounds` are upper limits; the last zone has none when there is one more time than
    bounds. Zones aren't numbered: whether the first is "zone 1" or below it depends on the watch.
    The settings (maximum, resting and threshold HR) are the watch's for this sport on that day.
    """
    if not isinstance(raw, dict) or not isinstance(raw.get("seconds"), list) or not raw["seconds"]:
        return None
    seconds, bounds = raw["seconds"], raw.get("bounds")
    out = {k: set_or_none(k, v) for k, v in raw.items() if k not in ("seconds", "bounds") and v is not None}
    if isinstance(bounds, list) and len(seconds) - len(bounds) in (0, 1):
        zones = []
        for i, s in enumerate(seconds):
            zone = {"above_bpm": bounds[i - 1] if i else None,
                    "up_to_bpm": bounds[i] if i < len(bounds) else None, "seconds": s}
            zones.append({k: v for k, v in zone.items() if v is not None or k == "seconds"})
        out["zones"] = zones
    else:  # no way to tell which range each time belongs to: give both as stored
        out["seconds"], out["bounds"] = seconds, bounds
    return clean(out)


# A leg of a multisport activity and its session in the file start together. Not more: a transition
# can be over in half a minute
SAME_START_S = 5


def by_activity(activities: Iterable[Activity], rows: list[dict[str, Any]]) -> list[tuple[Activity, dict[str, Any] | None]]:
    """Each activity that has a file, with the row of its own session, None without. `rows`: one per session, of any file.
    A leg of a multisport file has the session that starts with it. A session is given once, also when two activities point to its file."""
    by_file: dict[int, list[dict[str, Any]]] = {}
    for row in rows:
        by_file.setdefault(int(row["file_id"]), []).append(row)
    used: set[tuple[int, int]] = set()
    out = []
    for a in activities:
        if a.file_id is None:
            continue
        sessions = by_file.get(a.file_id, [])
        own = sessions[0] if len(sessions) == 1 else next(
            (r for r in sessions if r["start_time"] is not None and abs(int(r["start_time"]) - a.start_ts) <= SAME_START_S), None)
        if own is not None:
            session = (a.file_id, int(own["session_index"]))
            if session in used:
                continue
            used.add(session)
        out.append((a, own))
    return out


class ActivityStore:
    def __init__(self, db: Database):
        self.db = db

    def activities(self, cs_user_id: int, start_ts: int | None = None, end_ts: int | None = None) -> list[Activity]:
        """All of a user's activities, newest first, optionally within [start_ts, end_ts) UTC.

        A summaryId stored twice (a re-sent push) is returned once, the most recent row.
        """
        sql = ("SELECT activity_id, file_id, parent_activity_id, startTimeInSeconds, summaryId, json "
               "FROM activities WHERE cs_user_id = %s")
        params: list[Any] = [cs_user_id]
        if start_ts is not None:
            sql += " AND startTimeInSeconds >= %s"
            params.append(start_ts)
        if end_ts is not None:
            sql += " AND startTimeInSeconds < %s"
            params.append(end_ts)
        sql += " ORDER BY startTimeInSeconds DESC, activity_id DESC"
        seen: set[str] = set()
        out = []
        for row in self.db.query(sql, params):
            summary_id = row.get("summaryId")
            if summary_id:
                if summary_id in seen:
                    continue
                seen.add(summary_id)
            summary = decode_summary(row.get("json"))
            start = row.get("startTimeInSeconds") or summary.get("startTimeInSeconds")
            if start is None:
                continue
            out.append(Activity(
                activity_id=int(row["activity_id"]),
                summary=summary,
                file_id=int(row["file_id"]) if row.get("file_id") is not None else None,
                parent_activity_id=int(row["parent_activity_id"]) if row.get("parent_activity_id") else None,
                start_ts=int(start),
            ))
        return out

    def activities_between(self, cs_user_id: int, start: date | None, end: date | None) -> list[Activity]:
        """Activities whose local start date is within [start, end], both inclusive.

        The SQL range is widened by 14 h each side (the largest UTC offset), then refined on the
        local date, so an early morning run in Asia or a late one in America lands on its own day.
        """
        margin = 14 * 3600
        start_ts = int(datetime(start.year, start.month, start.day, tzinfo=timezone.utc).timestamp()) - margin if start else None
        end_ts = None
        if end:
            nxt = end + timedelta(days=1)
            end_ts = int(datetime(nxt.year, nxt.month, nxt.day, tzinfo=timezone.utc).timestamp()) + margin
        acts = self.activities(cs_user_id, start_ts, end_ts)
        return [a for a in acts if (start is None or a.local_date >= start) and (end is None or a.local_date <= end)]

    def activity(self, cs_user_id: int, activity_id: int) -> Activity:
        rows = self.db.query(
            "SELECT activity_id, file_id, parent_activity_id, startTimeInSeconds, json "
            "FROM activities WHERE cs_user_id = %s AND activity_id = %s", [cs_user_id, activity_id])
        if not rows:
            raise NotFound(f"No activity {activity_id} for this account")
        row = rows[0]
        summary = decode_summary(row.get("json"))
        return Activity(
            activity_id=int(row["activity_id"]),
            summary=summary,
            file_id=int(row["file_id"]) if row.get("file_id") is not None else None,
            parent_activity_id=int(row["parent_activity_id"]) if row.get("parent_activity_id") else None,
            start_ts=int(row.get("startTimeInSeconds") or summary.get("startTimeInSeconds") or 0),
        )

    def children(self, cs_user_id: int, activity_id: int) -> list[Activity]:
        rows = self.db.query(
            "SELECT activity_id, file_id, parent_activity_id, startTimeInSeconds, json FROM activities "
            "WHERE cs_user_id = %s AND parent_activity_id = %s ORDER BY startTimeInSeconds",
            [cs_user_id, activity_id])
        return [Activity(int(r["activity_id"]), decode_summary(r.get("json")),
                         int(r["file_id"]) if r.get("file_id") is not None else None,
                         int(r["parent_activity_id"]), int(r["startTimeInSeconds"] or 0)) for r in rows]

    def fit_session_file_ids(self, cs_user_id: int, file_ids: Iterable[int | None] | None = None) -> set[int]:
        """The user's file_ids that have a FIT session in the `fitjson` format: among `file_ids` when given (one page of
        a list), otherwise all of them.

        Never `fitsession WHERE cs_user_id = ...` alone: `fitsession` has no `cs_user_id` index,
        so on prod (2.4 M rows) that scans the whole table, which took 72 s. Go through its
        primary key instead: `file_id IN (...)`, or a join from `activities` (indexed on
        `cs_user_id`). The `cs_user_id` condition stays, as a filter, so rows stay scoped.
        """
        if file_ids is not None:
            ids = sorted({int(f) for f in file_ids if f is not None})
            if not ids:
                return set()
            marks = ", ".join(["%s"] * len(ids))
            rows = self.db.query(f"SELECT file_id FROM fitsession WHERE file_id IN ({marks}) "
                                 "AND cs_user_id = %s AND json LIKE %s", [*ids, cs_user_id, FITJSON_LIKE])
        else:
            rows = self.db.query(
                "SELECT f.file_id FROM activities a "
                "JOIN fitsession f ON f.file_id = a.file_id AND f.cs_user_id = a.cs_user_id "
                "WHERE a.cs_user_id = %s AND f.json LIKE %s", [cs_user_id, FITJSON_LIKE])
        return {int(r["file_id"]) for r in rows}

    def fit_session(self, cs_user_id: int, file_id: int | None) -> dict[str, Any] | None:
        """The stored session in the `fitjson` format, None when there is none or it's still in
        the old format (its units differ, and nothing in the answer would say so)."""
        if file_id is None:
            return None
        rows = self.db.query("SELECT json FROM fitsession WHERE cs_user_id = %s AND file_id = %s", [cs_user_id, file_id])
        if not rows or not rows[0].get("json"):
            return None
        try:
            raw = json.loads(rows[0]["json"])
        except (TypeError, ValueError):
            return None
        return raw if is_fitjson_session(raw) else None

    def metrics(self, cs_user_id: int, file_ids: Iterable[int | None]) -> dict[int, list[dict[str, Any]]]:
        """The rows of `activity_metrics` of these files, by file, one per session of the file."""
        ids = sorted({int(f) for f in file_ids if f is not None})
        out: dict[int, list[dict[str, Any]]] = {}
        if ids:
            marks = ", ".join(["%s"] * len(ids))
            for row in self.db.query(
                    "SELECT file_id, session_index, start_time, device, hr_source, sensors, aerobic_te, anaerobic_te, training_load, moving_s "
                    f"FROM activity_metrics WHERE file_id IN ({marks}) AND cs_user_id = %s ORDER BY file_id, session_index",
                    [*ids, cs_user_id]):
                out.setdefault(int(row["file_id"]), []).append(row)
        return out

    def efforts(self, cs_user_id: int, metric: str, activities: list[Activity]) -> list[dict[str, Any]]:
        """The rows of `activity_efforts` of one metric for the files of these activities, with the HR source of their session.

        By user, metric and time, the table's index."""
        return self._of_sessions(
            "SELECT e.file_id, e.session_index, e.start_time, e.points, e.joined, m.hr_source FROM activity_efforts e "
            "LEFT JOIN activity_metrics m ON m.file_id = e.file_id AND m.session_index = e.session_index AND m.cs_user_id = e.cs_user_id "
            "WHERE e.cs_user_id = %s AND e.metric = %s", [cs_user_id, metric], activities)

    def tracks(self, cs_user_id: int, activities: list[Activity]) -> list[dict[str, Any]]:
        """The rows of `activity_tracks` for the files of these activities, without the points: `unread` says that they aren't known,
        no min_lat that there was no position. By user and time, the table's index."""
        return self._of_sessions(
            "SELECT e.file_id, e.session_index, e.start_time, e.min_lat, e.max_lat, e.min_lon, e.max_lon, e.points IS NULL AS unread, m.hr_source "
            "FROM activity_tracks e "
            "LEFT JOIN activity_metrics m ON m.file_id = e.file_id AND m.session_index = e.session_index AND m.cs_user_id = e.cs_user_id "
            "WHERE e.cs_user_id = %s", [cs_user_id], activities)

    def track_points(self, cs_user_id: int, rows: Iterable[dict[str, Any]]) -> dict[tuple[int, int], bytes]:
        """The points of these rows of `tracks`, by file and session."""
        ids = sorted({int(r["file_id"]) for r in rows})
        if not ids:
            return {}
        found = self.db.query("SELECT file_id, session_index, points FROM activity_tracks "
                              f"WHERE file_id IN ({', '.join(['%s'] * len(ids))}) AND cs_user_id = %s", [*ids, cs_user_id])
        return {(int(r["file_id"]), int(r["session_index"])): bytes(r["points"]) for r in found if r["points"]}

    def _of_sessions(self, select: str, params: list[Any], activities: list[Activity]) -> list[dict[str, Any]]:
        """The rows of a table with one per session, aliased `e`, for the files of these activities.

        By time, then by file for those not found: a watch whose clock was wrong writes another start than Garmin's, and one
        activity needs no more. A day more on both sides: every leg of a multisport file must be there to tell which one is whose."""
        wanted = {a.file_id for a in activities if a.file_id is not None}
        if not wanted:
            return []
        rows: list[dict[str, Any]] = []
        if len(wanted) > 1:
            first, last = min(a.start_ts for a in activities), max(a.start_ts for a in activities)
            rows = self.db.query(select + " AND e.start_time >= %s AND e.start_time < %s", [*params, first - 86400, last + 86400])
        if missing := sorted(wanted - {int(r["file_id"]) for r in rows}):
            rows += self.db.query(select + f" AND e.file_id IN ({', '.join(['%s'] * len(missing))})", [*params, *missing])
        return sorted(rows, key=lambda r: (int(r["file_id"]), int(r["session_index"])))

    def hr_zones(self, cs_user_id: int, file_id: int | None) -> dict[str, Any] | None:
        """Time in HR zones of the file's first session, the one `fit_session` returns."""
        if file_id is None:
            return None
        rows = self.db.query("SELECT hr_zones FROM activity_metrics WHERE cs_user_id = %s AND file_id = %s "
                             "AND session_index = 0", [cs_user_id, file_id])
        try:
            return hr_zones_view(json.loads(rows[0]["hr_zones"])) if rows and rows[0].get("hr_zones") else None
        except (TypeError, ValueError):
            return None


def public_summary(summary: dict[str, Any], location: bool) -> dict[str, Any]:
    """Garmin's summary as received, without the account's identifiers, nor coordinates unless `location`."""
    return clean({k: v for k, v in summary.items()
                  if k not in PRIVATE_SUMMARY_KEYS and (location or not COORDINATE.search(k))})


def location_view(summary: dict[str, Any], fit: dict[str, Any] | None) -> dict[str, Any] | None:
    """Where the activity started and ended, in degrees. None when it wasn't recorded."""
    def point(source: dict[str, Any], lat: str, lng: str) -> list[float] | None:
        p = [source.get(lat), source.get(lng)]
        ok = all(isinstance(v, (int, float)) and not isinstance(v, bool) for v in p) and p != [0, 0]
        return p if ok else None

    fit = fit or {}
    start = (point(fit, "start_position_lat", "start_position_long")
             or point(summary, "startingLatitudeInDegree", "startingLongitudeInDegree"))
    end = point(fit, "end_position_lat", "end_position_long")
    return {"start_lat_lng_deg": start, "end_lat_lng_deg": end} if start or end else None
