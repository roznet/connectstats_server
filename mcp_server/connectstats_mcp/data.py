"""Reading a user's activities from the ConnectStats database, and shaping them for Claude.

Sources, as stored by the PHP server:
- `activities.json`: the Garmin activity summary pushed by the Health API, as received.
- `fitsession.json`: the FIT `session` message as parsed by phpFITFileAnalysis at import,
  in its metric units (distance km, speed km/h). Coverage varies by account: today's import
  skips activities recorded more than `ignore_fitextract_hours_threshold` (5 days) ago, so
  activities backfilled from now on get none, but history extracted earlier is stored (2,781 of
  2,891 activities on one long-standing account, Dec 2026). Report it from the data
  (`get_data_overview`), never assume it.

Every query is scoped by `cs_user_id`: a user can never read another user's rows.
"""

from __future__ import annotations

import json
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

# FIT profile `sport` enum (FIT SDK Profile.xlsx)
FIT_SPORTS = [
    "generic", "running", "cycling", "transition", "fitness_equipment", "swimming", "basketball",
    "soccer", "tennis", "american_football", "training", "walking", "cross_country_skiing",
    "alpine_skiing", "snowboarding", "rowing", "mountaineering", "hiking", "multisport", "paddling",
    "flying", "e_biking", "motorcycling", "boating", "driving", "golf", "hang_gliding",
    "horseback_riding", "hunting", "fishing", "inline_skating", "rock_climbing", "sailing",
    "ice_skating", "sky_diving", "snowshoeing", "snowmobiling", "stand_up_paddleboarding", "surfing",
    "wakeboarding", "water_skiing", "kayaking", "rafting", "windsurfing", "kitesurfing", "tactical",
    "jumpmaster", "boxing", "floor_climbing",
]

# Units of the fitsession values as phpFITFileAnalysis stores them (metric option).
FIT_SESSION_UNITS = {
    "total_distance": "km",
    "avg_speed": "km/h", "max_speed": "km/h", "enhanced_avg_speed": "km/h", "enhanced_max_speed": "km/h",
    "avg_pos_vertical_speed": "km/h", "avg_neg_vertical_speed": "km/h",
    "max_pos_vertical_speed": "km/h", "max_neg_vertical_speed": "km/h",
    "total_ascent": "m", "total_descent": "m", "avg_altitude": "m", "max_altitude": "m", "min_altitude": "m",
    "enhanced_avg_altitude": "m", "enhanced_max_altitude": "m", "enhanced_min_altitude": "m",
    "total_elapsed_time": "s", "total_timer_time": "s", "total_moving_time": "s",
    "avg_heart_rate": "bpm", "max_heart_rate": "bpm", "min_heart_rate": "bpm",
    "total_calories": "kcal", "total_fat_calories": "kcal",
    "avg_power": "W", "max_power": "W", "normalized_power": "W", "threshold_power": "W",
    "total_work": "J",
    "avg_cadence": "rpm (running: strides/min, steps/min is twice this)",
    "max_cadence": "rpm (running: strides/min, steps/min is twice this)",
    "avg_stance_time": "ms", "avg_stance_time_percent": "%", "avg_vertical_oscillation": "mm",
    "avg_temperature": "°C", "max_temperature": "°C",
    "start_position_lat": "degrees", "start_position_long": "degrees",
    "total_training_effect": "Garmin aerobic training effect, 0-5",
    "training_stress_score": "TSS", "intensity_factor": "IF",
}

# FIT session fields that are bookkeeping, not data.
FIT_SESSION_SKIP = {"message_index", "event", "event_type", "trigger", "first_lap_index",
                    "nec_lat", "nec_long", "swc_lat", "swc_long"}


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
        "type": a.activity_type,
        "start_local": a.local_start.strftime("%Y-%m-%dT%H:%M:%S"),
        "start_utc": iso_utc(a.start_ts),
    }
    if s.get("activityName"):
        out["name"] = s["activityName"]
    for key, name, scale in SUMMARY_FIELDS:
        value = s.get(key)
        if isinstance(value, (int, float)) and not isinstance(value, bool):
            out[name] = _round(value, scale)
    pace = format_pace(s.get("averagePaceInMinutesPerKilometer"))
    if pace and "distance_km" in out:
        out["avg_pace"] = pace
    if s.get("deviceName"):
        out["device"] = s["deviceName"]
    if s.get("manual"):
        out["manual"] = True
    if a.is_multisport_parent:
        out["multisport_parent"] = True
    if a.parent_activity_id:
        out["multisport_parent_id"] = a.parent_activity_id
    out["has_fit_session"] = has_fit_session
    return out


def fit_session_view(raw: dict[str, Any]) -> list[dict[str, Any]]:
    """The fitsession JSON as a list of sessions (phpFITFileAnalysis stores arrays when a file
    has several), each with timestamps as ISO UTC and the sport named."""
    n = max((len(v) for v in raw.values() if isinstance(v, list)), default=1)
    sessions = []
    for i in range(n):
        one: dict[str, Any] = {}
        for k, v in raw.items():
            if k in FIT_SESSION_SKIP:
                continue
            if isinstance(v, list):
                if i >= len(v):
                    continue
                v = v[i]
            if k in ("timestamp", "start_time") and isinstance(v, (int, float)):
                one["end_time_utc" if k == "timestamp" else "start_time_utc"] = iso_utc(int(v))
                continue
            if k == "sport" and isinstance(v, int) and 0 <= v < len(FIT_SPORTS):
                one["sport"] = FIT_SPORTS[v]
                continue
            one[k] = v
        sessions.append(one)
    return sessions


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
            try:
                summary = json.loads(row["json"]) if row.get("json") else {}
            except (TypeError, ValueError):
                summary = {}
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
        summary = json.loads(row["json"]) if row.get("json") else {}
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
        return [Activity(int(r["activity_id"]), json.loads(r["json"]) if r.get("json") else {},
                         int(r["file_id"]) if r.get("file_id") is not None else None,
                         int(r["parent_activity_id"]), int(r["startTimeInSeconds"] or 0)) for r in rows]

    def fit_session_file_ids(self, cs_user_id: int, file_ids: Iterable[int | None] | None = None) -> set[int]:
        """The user's file_ids that have a FIT session: among `file_ids` when given (one page of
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
            rows = self.db.query(f"SELECT file_id FROM fitsession WHERE file_id IN ({marks}) AND cs_user_id = %s",
                                 [*ids, cs_user_id])
        else:
            rows = self.db.query(
                "SELECT f.file_id FROM activities a "
                "JOIN fitsession f ON f.file_id = a.file_id AND f.cs_user_id = a.cs_user_id "
                "WHERE a.cs_user_id = %s", [cs_user_id])
        return {int(r["file_id"]) for r in rows}

    def fit_session(self, cs_user_id: int, file_id: int | None) -> dict[str, Any] | None:
        if file_id is None:
            return None
        rows = self.db.query("SELECT json FROM fitsession WHERE cs_user_id = %s AND file_id = %s", [cs_user_id, file_id])
        if not rows or not rows[0].get("json"):
            return None
        try:
            return json.loads(rows[0]["json"])
        except (TypeError, ValueError):
            return None


def public_summary(summary: dict[str, Any]) -> dict[str, Any]:
    return {k: v for k, v in summary.items() if k not in PRIVATE_SUMMARY_KEYS}
