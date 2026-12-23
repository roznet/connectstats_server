"""Inside an activity: laps, splits and strength sets, from the messages of its FIT file
(designs/mcp-tools.md, "Step 2"). FIT names and units in, our names with their unit out. A value
that isn't in the file is left out, never 0.
"""

from __future__ import annotations

import functools
import json
from dataclasses import dataclass
from pathlib import Path
from typing import Any

from .data import MEASURED, SAME_START_S, Activity, clean_text, format_pace, has_pace
from .fit_reader import FitFile

Message = dict[str, Any]

# What can be asked for: the FIT message each one comes from
DETAIL = {"laps": "lap", "splits": "split", "sets": "set"}

# FIT field(s), the first one present -> (output key, scale, decimals)
MOVEMENT: list[tuple[tuple[str, ...], str, float, int]] = [
    (("total_timer_time",), "timer_s", 1, 1),
    (("total_elapsed_time",), "elapsed_s", 1, 1),
    (("total_distance",), "distance_km", 0.001, 3),
    (("enhanced_avg_speed", "avg_speed"), "avg_speed_kmh", 3.6, 2),
    (("enhanced_max_speed", "max_speed"), "max_speed_kmh", 3.6, 2),
    (("avg_heart_rate",), "avg_hr_bpm", 1, 0),
    (("max_heart_rate",), "max_hr_bpm", 1, 0),
    (("avg_power",), "avg_power_w", 1, 0),
    (("max_power",), "max_power_w", 1, 0),
    (("normalized_power",), "normalized_power_w", 1, 0),
    (("total_ascent",), "elevation_gain_m", 1, 0),
    (("total_descent",), "elevation_loss_m", 1, 0),
    (("avg_vert_speed",), "avg_vertical_speed_m_per_h", 3600, 0),
    (("num_active_lengths",), "active_lengths", 1, 0),
]
# Cadence on foot is in strides in the file, one for two steps. `avg_cadence` is only given where
# its meaning is known: on foot and on a bike
STRIDES = (("avg_running_cadence", "avg_cadence"), "avg_run_cadence_spm")
CADENCE = [(("avg_swimming_cadence",), "avg_swim_cadence_spm"), (("avg_paddlesport_cadence",), "avg_paddle_cadence_spm")]
BIKE_CADENCE = (("avg_cadence",), "avg_bike_cadence_rpm")

DETAIL_SOURCES = {name: MEASURED for _, name, _, _ in MOVEMENT} | {
    name: MEASURED for name in ("avg_run_cadence_spm", "avg_swim_cadence_spm", "avg_paddle_cadence_spm", "avg_bike_cadence_rpm",
                                "avg_pace", "min_hr_bpm", "duration_s", "rest_after_s")}

NOTES = {
    "laps": "start_offset_s counts from the start of the activity, pauses included. trigger `distance` is an auto lap, `manual` the lap button. "
            "Speed and pace are over timer_s, which leaves out pauses but not standing still",
    "splits": "the watch's own segments of the activity. A negative vertical speed goes down",
    "sets": "exercise, reps and weight are what the watch counted or the user entered, as in the original file: a later correction in Garmin Connect "
            "isn't in it. No reps or weight means not recorded, not 0. exercise_candidates: the watch hesitated, so don't take any of them as certain. "
            "Without from_workout, the exercise may be the watch's guess too. HR is of the watch's segment around the set: hr_covers_sets says when that "
            "is more than one set",
}

# A ski tour can have 900 climb splits
MAX_ROWS = 300

# Why there is no detail, by status of the reader (api/lib/FitReader.php). What the user is told matters:
# "can't be read" isn't "there was none"
NOT_READ = {
    "no_file": "This activity has no FIT file: it was typed in by hand, or its file never arrived. Whether it had laps, splits, sets or streams isn't known.",
    "damaged": "The stored FIT file of this activity is damaged, as many from 2018 and 2019 are, so what is inside it can't be read. "
               "That says nothing about what it had.",
    "unreadable": "The stored FIT file of this activity can't be read, so what is inside it isn't known. That doesn't mean there was nothing.",
    "no_session": "The stored FIT file of this activity holds no activity data, so its laps, splits, sets and streams aren't known.",
    "no_records": "The FIT file of this activity holds no record during it, only totals: there are no streams.",
    "no_leg": "The FIT file has no session that starts with this leg, so what belongs to it isn't known. Ask for the parent activity.",
    "too_long": "The recording of this activity is too long to be read here, and trying again won't help. That says nothing about what it had.",
    "unavailable": "The inside of an activity can't be read right now. This says nothing about what it has: try again later.",
}
NOT_READ |= {"not_found": NOT_READ["no_file"], "no_fit_file": NOT_READ["no_file"]}


def detail_view(a: Activity, file: FitFile, wanted: list[str]) -> dict[str, Any]:
    """The part of the answer about `wanted` (keys of DETAIL): a list for each, empty when the file has none,
    or null for all of them and `detail_missing` that says why."""
    status = file.status
    part = own_part(a, file.messages) if status == "ok" else None
    if part is None:
        if status == "ok":
            status = "no_leg"
        return {**{name: None for name in wanted}, "detail_missing": NOT_READ.get(status, NOT_READ["unavailable"])}
    messages, start, several = part
    out: dict[str, Any] = {}
    for name in wanted:
        if name == "sets":
            out.update(sets_view(messages, start))
        else:
            out[name] = [movement_view(a, m, i + 1, start, several) for i, m in enumerate(messages[DETAIL[name]])]
        if out[name]:
            out[f"{name}_note"] = NOTES[name]
        if len(out[name]) > MAX_ROWS:
            out[f"{name}_left_out"] = f"the first {MAX_ROWS} of {len(out[name])}: tell the user that the rest isn't shown"
            out[name] = out[name][:MAX_ROWS]
    return out


@dataclass(frozen=True)
class Session:
    """The part of a file that is about an activity."""

    start: int
    end: float  # when the next one starts, in a multisport file
    sport: str
    several: bool  # the parent of a multisport activity: all of them


def own_session(a: Activity, messages: dict[str, list[Message]]) -> Session | None:
    """A multisport file holds every leg. A leg has its own session, the parent everything. None: no such session."""
    sessions = sorted((m for m in messages.get("session", []) if number(m, "start_time") is not None), key=lambda m: m["start_time"])
    if len(sessions) < 2:
        return Session(int(sessions[0]["start_time"]) if sessions else a.start_ts, float("inf"), str(sessions[0].get("sport") or "") if sessions else "", False)
    if not a.parent_activity_id:
        return Session(int(sessions[0]["start_time"]), float("inf"), "", True)
    own = min(sessions, key=lambda m: abs(m["start_time"] - a.start_ts))
    start = int(own["start_time"])
    if abs(start - a.start_ts) > SAME_START_S:
        return None
    return Session(start, next((m["start_time"] for m in sessions if m["start_time"] > start), float("inf")), str(own.get("sport") or ""), False)


def own_part(a: Activity, messages: dict[str, list[Message]]) -> tuple[dict[str, list[Message]], int, bool] | None:
    """(the messages about this activity, when it starts, whether they are of several sessions). A leg gets what
    starts during its own session."""
    found = {kind: list(messages.get(kind, [])) for kind in DETAIL.values()}
    session = own_session(a, messages)
    if session is None:
        return None
    if len(messages.get("session", [])) > 1 and not session.several:
        found = {kind: [m for m in rows if (s := number(m, "start_time")) is not None and session.start <= s < session.end] for kind, rows in found.items()}
    return found, session.start, session.several


def number(m: Message, *keys: str) -> float | int | None:
    """The first of these fields that has a number."""
    for key in keys:
        value = m.get(key)
        if isinstance(value, (int, float)) and not isinstance(value, bool):
            return value
    return None


def scaled(value: float, scale: float = 1, decimals: int = 0) -> float | int:
    value = round(value * scale, decimals)
    return int(value) if float(value).is_integer() else value


def movement_view(a: Activity, m: Message, index: int, start: int, several: bool) -> dict[str, Any]:
    """A lap or a split."""
    out: dict[str, Any] = {"index": index}
    if m.get("split_type"):
        out["type"] = clean_text(str(m["split_type"]))
    # `generic` on the laps of some activities: then what Garmin says it was
    sport = str(m.get("sport") or "")
    if several and sport:
        out["sport"] = clean_text(sport)
    on_foot = has_pace(sport) or not several and has_pace(a.activity_type)
    if (began := number(m, "start_time")) is not None:
        out["start_offset_s"] = scaled(began - start)
    for keys, name, scale, decimals in MOVEMENT:
        value = number(m, *keys)
        if value is not None and not (name.endswith("_hr_bpm") and value == 0):
            out[name] = scaled(value, scale, decimals)
    if on_foot and (pace := format_pace(60 / out["avg_speed_kmh"] if out.get("avg_speed_kmh") else None)):
        out["avg_pace"] = pace
    on_bike = sport in ("cycling", "e_biking") or not sport and any(t in a.activity_type.upper() for t in ("CYCLING", "BIKING"))
    cadences = [*CADENCE, *([STRIDES] if on_foot else [BIKE_CADENCE] if on_bike else [])]
    for keys, name in cadences:
        if (value := number(m, *keys)) is not None:
            value += number(m, "avg_fractional_cadence") or 0
            out[name] = scaled(value, 2 if name == STRIDES[1] else 1)
    for key, name in (("lap_trigger", "trigger"), ("intensity", "intensity"), ("swim_stroke", "swim_stroke")):
        if m.get(key) is not None:
            out[name] = clean_text(str(m[key]))
    return out


# --- strength


@functools.cache
def exercise_names() -> dict[str, dict[str, str]]:
    """Category -> number -> name, from the FIT profile (make_exercise_names.py)."""
    return json.loads((Path(__file__).parent / "exercise_names.json").read_text())


def as_list(value: Any) -> list[Any]:
    return value if isinstance(value, list) else [] if value is None else [value]


def exercise_name(category: str, number_: Any) -> str:
    if not isinstance(number_, int) or isinstance(number_, bool):
        return clean_text(category)
    return exercise_names().get(category, {}).get(str(number_)) or clean_text(f"{category} ({number_})")


def exercise_view(m: Message) -> dict[str, Any]:
    """`exercise` when the file gives exactly one, else `exercise_candidates`.

    In a free session the watch writes several categories for one set, or `unknown`, and the numbers
    can be fewer than the categories: then nothing says which belongs to which, and only the categories are given."""
    categories, numbers = as_list(m.get("category")), as_list(m.get("category_subtype"))
    paired = len(categories) == len(numbers)
    found = list(dict.fromkeys((str(c), numbers[i] if paired else None) for i, c in enumerate(categories) if c not in (None, "unknown")))
    if not found:
        return {"exercise": None}
    names = list(dict.fromkeys(exercise_name(c, n) for c, n in found))
    if len(found) == 1 and "unknown" not in categories and (paired or not any(n is not None for n in numbers)):
        return {"exercise": names[0], "exercise_category": clean_text(found[0][0])}
    return {"exercise": None, "exercise_candidates": names}


def sets_view(messages: dict[str, list[Message]], start: int) -> dict[str, Any]:
    """The active sets, each with the rest that follows it."""
    sets: list[dict[str, Any]] = []
    out: dict[str, Any] = {"sets": sets}
    segments: list[int | None] = []  # the split of each set
    for m in sorted(messages["set"], key=lambda m: number(m, "start_time", "timestamp") or 0):
        duration = number(m, "duration")
        if m.get("set_type") == "rest":
            if duration is not None:
                rest, key = (sets[-1], "rest_after_s") if sets else (out, "rest_before_first_set_s")
                rest[key] = scaled(rest.get(key, 0) + duration, 1, 1)
            continue
        began = number(m, "start_time")
        row: dict[str, Any] = {"set": len(sets) + 1}
        if began is not None:
            row["start_offset_s"] = scaled(began - start)
        row |= exercise_view(m)
        if number(m, "wkt_step_index_value", "wkt_step_index") is not None:
            row["from_workout"] = True
        if (reps := number(m, "repetitions")) is not None:
            row["reps"] = scaled(reps)
        if weight := number(m, "weight"):  # 0: none was entered
            row["weight_kg"] = scaled(weight, 1, 2)
        if duration is not None:
            row["duration_s"] = scaled(duration, 1, 1)
        sets.append(row)
        segments.append(segment_of(began, messages["split"]))
    for row, segment in zip(sets, segments):
        if segment is None:
            continue
        split = messages["split"][segment]
        hr = {name: scaled(value) for key, name in (("avg_heart_rate", "avg_hr_bpm"), ("max_heart_rate", "max_hr_bpm"), ("min_heart_rate", "min_hr_bpm"))
              if (value := number(split, key))}
        if hr and (shared := segments.count(segment)) > 1:
            hr["hr_covers_sets"] = shared
        rest = row.pop("rest_after_s", None)
        row |= hr
        if rest is not None:
            row["rest_after_s"] = rest
    return out


def segment_of(began: float | None, splits: list[Message]) -> int | None:
    """The split during which a set starts: by time, as one split can cover several sets. The latest one
    where two touch, since start times are whole seconds."""
    best = None
    for i, split in enumerate(splits):
        s, length = number(split, "start_time"), number(split, "total_elapsed_time", "total_timer_time")
        if began is None or s is None or length is None or not s - 1 <= began < s + length:
            continue
        if best is None or s >= number(splits[best], "start_time"):
            best = i
    return best
