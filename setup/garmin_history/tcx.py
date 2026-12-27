"""A FIT file from a TCX one, for the few old activities Garmin only has as TCX.

The points and laps come from the TCX. What it lacks, or has wrong, comes from Garmin's summary (already
cleaned by clean.convert): the sport, the climb, the steps and the averages. What neither has is left out.
Needs Garmin's SDK: requirements.txt.
"""
from __future__ import annotations

import datetime as dt
import xml.etree.ElementTree as ET

from fitdates import FIT_EPOCH

SPORTS = {"RUNNING": ("running", "generic"), "TRAIL_RUNNING": ("running", "trail"), "CYCLING": ("cycling", "generic"),
          "ROAD_BIKING": ("cycling", "road"), "MOUNTAIN_BIKING": ("cycling", "mountain"),
          "HIKING": ("hiking", "generic"), "WALKING": ("walking", "generic")}
TRIGGERS = {"Manual": "manual", "Distance": "distance", "Location": "position_lap", "Time": "time"}


class CannotConvert(Exception):
    pass


def _seconds(text: str) -> float:
    when = dt.datetime.fromisoformat(text.strip().replace("Z", "+00:00"))
    return (when if when.tzinfo else when.replace(tzinfo=dt.timezone.utc)).timestamp()


def _number(element, path: str) -> float | None:
    text = element.findtext(path)
    return float(text) if text and text.strip() else None


def _known(**fields) -> dict:
    return {name: value for name, value in fields.items() if value is not None}


def read(data: bytes) -> tuple[list[dict], list[dict]]:
    """(laps, points): times in UTC seconds, m, m/s, bpm, and cadence per minute of one leg or crank."""
    root = ET.fromstring(data)
    for element in root.iter():
        element.tag = element.tag.rsplit("}", 1)[-1]
    activities = root.findall(".//Activity")
    if len(activities) != 1:
        raise CannotConvert(f"{len(activities)} activities in the file")
    laps, points = [], []
    for lap in activities[0].findall("Lap"):
        laps.append(_known(
            start=_seconds(lap.get("StartTime")), timer=_number(lap, "TotalTimeSeconds"), distance=_number(lap, "DistanceMeters"),
            calories=_number(lap, "Calories"), max_speed=_number(lap, "MaximumSpeed"),
            average_hr=_number(lap, "AverageHeartRateBpm/Value"), max_hr=_number(lap, "MaximumHeartRateBpm/Value"),
            trigger=TRIGGERS.get(lap.findtext("TriggerMethod") or "")))
        for point in lap.iter("Trackpoint"):
            if not point.findtext("Time"):
                continue
            cadence = _number(point, "Cadence")
            points.append(_known(
                time=_seconds(point.findtext("Time")), lat=_number(point, "Position/LatitudeDegrees"),
                long=_number(point, "Position/LongitudeDegrees"), altitude=_number(point, "AltitudeMeters"),
                distance=_number(point, "DistanceMeters"), hr=_number(point, "HeartRateBpm/Value"),
                speed=_number(point, "Extensions/TPX/Speed"),
                cadence=cadence if cadence is not None else _number(point, "Extensions/TPX/RunCadence")))
    if not laps or not points:
        raise CannotConvert("no laps or no points")
    return laps, points


def to_fit(data: bytes, summary: dict) -> bytes:
    try:
        from garmin_fit_sdk import Encoder, Profile
    except ImportError:
        raise CannotConvert("Garmin's SDK isn't installed (requirements.txt)") from None
    if summary["activityType"] not in SPORTS:
        raise CannotConvert(f"no FIT sport for {summary['activityType']}")
    sport, sub_sport = SPORTS[summary["activityType"]]
    laps, points = read(data)
    fit = lambda seconds: round(seconds) - FIT_EPOCH
    whole = lambda value: None if value is None else round(value)
    circles = lambda degrees: None if degrees is None else round(degrees * 2**31 / 180)
    start, end = summary["startTimeInSeconds"], points[-1]["time"]
    if abs(laps[0]["start"] - start) > 2 or end < start:
        raise CannotConvert("the file's start isn't Garmin's")

    encoder = Encoder()

    def write(message: str, **fields) -> None:
        encoder.on_mesg(Profile["mesg_num"][message], _known(**fields))

    write("FILE_ID", type="activity", manufacturer="development", product=0, time_created=fit(start))
    write("EVENT", timestamp=fit(start), event="timer", event_type="start")
    for p in points:
        write("RECORD", timestamp=fit(p["time"]), position_lat=circles(p.get("lat")), position_long=circles(p.get("long")),
              enhanced_altitude=p.get("altitude"), distance=p.get("distance"), heart_rate=whole(p.get("hr")),
              enhanced_speed=p.get("speed"), cadence=whole(p.get("cadence")))
    write("EVENT", timestamp=fit(end), event="timer", event_type="stop_all")
    for n, lap in enumerate(laps):
        lap_end = max(laps[n + 1]["start"] if n + 1 < len(laps) else end, lap["start"])
        # The summary's maximum was removed as impossible: the lap's is the same GPS jump
        speed = lap.get("max_speed") if "maxSpeedInMetersPerSecond" in summary else None
        write("LAP", message_index=n, timestamp=fit(lap_end), start_time=fit(lap["start"]), event="lap", event_type="stop",
              total_elapsed_time=lap_end - lap["start"], total_timer_time=lap.get("timer"), total_distance=lap.get("distance"),
              total_calories=whole(lap.get("calories")), enhanced_max_speed=speed, avg_heart_rate=whole(lap.get("average_hr")),
              max_heart_rate=whole(lap.get("max_hr")), lap_trigger=lap.get("trigger"), sport=sport, sub_sport=sub_sport)
    get = summary.get
    # The Health API counts steps of both feet, FIT those of one
    per_leg = 2 if "averageRunCadenceInStepsPerMinute" in summary or "maxRunCadenceInStepsPerMinute" in summary else 1
    average = get("averageRunCadenceInStepsPerMinute", get("averageBikeCadenceInRoundsPerMinute"))
    maximum = get("maxRunCadenceInStepsPerMinute", get("maxBikeCadenceInRoundsPerMinute"))
    write("SESSION", message_index=0, timestamp=fit(end), start_time=fit(start), event="session", event_type="stop",
          sport=sport, sub_sport=sub_sport, total_elapsed_time=end - start,
          total_timer_time=sum(lap.get("timer", 0) for lap in laps), total_distance=get("distanceInMeters"),
          total_calories=get("activeKilocalories"), total_cycles=whole(summary["steps"] / 2) if get("steps") else None,
          enhanced_avg_speed=get("averageSpeedInMetersPerSecond"), enhanced_max_speed=get("maxSpeedInMetersPerSecond"),
          avg_heart_rate=get("averageHeartRateInBeatsPerMinute"), max_heart_rate=get("maxHeartRateInBeatsPerMinute"),
          avg_cadence=int(average / per_leg) if average else None,
          avg_fractional_cadence=average / per_leg % 1 if average else None,
          max_cadence=whole(maximum / per_leg) if maximum else None,
          total_ascent=whole(get("totalElevationGainInMeters")), total_descent=whole(get("totalElevationLossInMeters")),
          first_lap_index=0, num_laps=len(laps), trigger="activity_end")
    write("ACTIVITY", timestamp=fit(end), total_timer_time=sum(lap.get("timer", 0) for lap in laps), num_sessions=1,
          type="manual", event="activity", event_type="stop", local_timestamp=fit(end) + summary["startTimeOffsetInSeconds"])
    return bytes(encoder.close())


def differences(data: bytes, document: dict) -> list[str]:
    """What a parse of the new file (`fitjson activity`, with records) says differently from the TCX."""
    laps, points = read(data)
    messages, records = document["messages"], document["records"]
    columns, session = records["columns"], messages["session"][0]
    out = []

    def same(what, old, new, within) -> None:
        if (old is None) != (new is None) or (old is not None and abs(old - new) > within):
            out.append(f"{what}: {old} in the TCX, {new} in the FIT")

    same("points", len(points), records["count"], 0)
    same("laps", len(laps), len(messages["lap"]), 0)
    same("duration", sum(lap.get("timer", 0) for lap in laps), session.get("total_timer_time"), 1)
    same("distance", sum(lap.get("distance", 0) for lap in laps), session.get("total_distance", 0), 5)
    first = lambda names: next((columns[n] for n in names if n in columns), [])
    for name, names, within in (("time", ["timestamp"], 0.51), ("lat", ["position_lat"], 1e-6), ("long", ["position_long"], 1e-6),
                                ("altitude", ["enhanced_altitude", "altitude"], 0.11), ("distance", ["distance"], 0.01),
                                ("hr", ["heart_rate"], 0.51), ("speed", ["enhanced_speed", "speed"], 0.001),
                                ("cadence", ["cadence"], 0.51)):
        old, new = [p.get(name) for p in points], first(names) or [None] * len(points)
        wrong = [i for i, (a, b) in enumerate(zip(old, new)) if (a is None) != (b is None) or (a is not None and abs(a - b) > within)]
        if wrong:
            out.append(f"{name}: {len(wrong)} points differ, first {old[wrong[0]]} and {new[wrong[0]]}")
    return out
