"""Reading a user's activities from the ConnectStats database, and shaping them for Claude.

Sources, as stored by the PHP server:
- `activities.json`: the Garmin activity summary pushed by the Health API, as received.
- `fitsession.json`: the first FIT `session` message of the file, as `fitjson` writes it (FIT names
  and units: m, m/s; enums as names). Rows from before 6 Dec 2026 were written by
  phpFITFileAnalysis (km, km/h, enums as numbers) and carry no marker, except that `sport` is a
  number there. They are never returned: the user's account is converted first, with
  `reprocess_activity_metrics.php --fitsession` (designs/health-mcp.md).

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

# Fields of the Garmin summary never returned: credentials and identifiers of the account.
PRIVATE_SUMMARY_KEYS = {"userAccessToken", "userId"}

# Units of the FIT session fields, as in the FIT profile (what `fitjson` reports).
FIT_SESSION_UNITS = {
    "total_distance": "m",
    "avg_speed": "m/s", "max_speed": "m/s", "enhanced_avg_speed": "m/s", "enhanced_max_speed": "m/s",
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
    "avg_stance_time": "ms", "avg_stance_time_percent": "%", "avg_vertical_oscillation": "mm",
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

# Coordinates, under any name Garmin or FIT gives them (startingLatitudeInDegree,
# start_position_lat...). Never returned: where activities start shows where someone lives.
COORDINATE_KEY = re.compile(r"latitude|longitude|(^|_)(lat|long|lon|lng)($|_)|polyline", re.IGNORECASE)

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


def iso_utc(ts: int) -> str:
    return datetime.fromtimestamp(ts, tz=timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def activity_brief(a: Activity, has_fit_session: bool) -> dict[str, Any]:
    """The compact form used in lists: Garmin summary values, renamed with their units."""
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
        if isinstance(value, (int, float)) and not isinstance(value, bool):
            out[name] = _round(value, scale)
    pace = format_pace(s.get("averagePaceInMinutesPerKilometer"))
    if pace and "distance_km" in out:
        out["avg_pace"] = pace
    if s.get("deviceName"):
        out["device"] = clean_text(str(s["deviceName"]))
    if s.get("manual"):
        out["manual"] = True
    if a.is_multisport_parent:
        out["multisport_parent"] = True
    if a.parent_activity_id:
        out["multisport_parent_id"] = a.parent_activity_id
    out["has_fit_session"] = has_fit_session
    return out


def clean_text(value: str) -> str:
    """One line of visible text: no control, invisible or direction-changing characters (they
    can hide instructions from the person reading), at most MAX_TEXT characters."""
    visible = "".join(" " if c in "\r\n\t" else c for c in value
                      if c in "\r\n\t" or unicodedata.category(c) not in ("Cc", "Cf", "Co", "Cs", "Zl", "Zp"))
    return visible if len(visible) <= MAX_TEXT else visible[:MAX_TEXT] + "…"


def clean(value: Any) -> Any:
    """Any value read from the database, ready to be returned: coordinates removed at every
    level, texts cleaned."""
    if isinstance(value, dict):
        return {clean_text(str(k)): clean(v) for k, v in value.items() if not COORDINATE_KEY.search(str(k))}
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
    """A `fitjson` session without its bookkeeping fields, with timestamps as ISO UTC. Values
    are as in the file: a list (time_in_hr_zone...) is one field with several values."""
    out: dict[str, Any] = {}
    for k, v in raw.items():
        if k in FIT_SESSION_SKIP:
            continue
        if k in ("timestamp", "start_time") and isinstance(v, (int, float)):
            out["end_time_utc" if k == "timestamp" else "start_time_utc"] = iso_utc(int(v))
        else:
            out[k] = v
    return clean(out)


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


def public_summary(summary: dict[str, Any]) -> dict[str, Any]:
    return clean({k: v for k, v in summary.items() if k not in PRIVATE_SUMMARY_KEYS})
