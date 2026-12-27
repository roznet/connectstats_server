#!/usr/bin/env python3
"""Turn what fetch.py downloaded into what the server stores, corrected where needed.

    python3 setup/garmin_history/clean.py ~/garmin-history [--fitjson PATH]

No network. Reads raw/, never changes it, and builds export/ again from scratch:

    export/activities.jsonl   one activity per line, as Garmin's Health API would push it (no userId)
    export/files.jsonl        one file per line: summaryId, startTimeInSeconds, fileType, path, sha256
    export/files/             the FIT files: dates corrected where the watch had none, TCX converted
    export/report.json        every correction, left out duplicate and doubt, by activity

What is corrected and why: designs/garmin-history.md.
"""
from __future__ import annotations

import argparse
import datetime as dt
import hashlib
import io
import json
import os
import re
import shutil
import subprocess
import sys
import xml.etree.ElementTree as ET
import zipfile
from collections import Counter, defaultdict
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

import fitdates
import tcx

# Garmin's list name: the Health API's name, digits
FIELDS = {
    "averageHR": ("averageHeartRateInBeatsPerMinute", 0),
    "maxHR": ("maxHeartRateInBeatsPerMinute", 0),
    "averageRunningCadenceInStepsPerMinute": ("averageRunCadenceInStepsPerMinute", 5),
    "maxRunningCadenceInStepsPerMinute": ("maxRunCadenceInStepsPerMinute", 5),
    "averageBikingCadenceInRevPerMinute": ("averageBikeCadenceInRoundsPerMinute", 5),
    "maxBikingCadenceInRevPerMinute": ("maxBikeCadenceInRoundsPerMinute", 5),
    "averageSwimCadenceInStrokesPerMinute": ("averageSwimCadenceInStrokesPerMinute", 5),
    "averageSpeed": ("averageSpeedInMetersPerSecond", 3),
    "maxSpeed": ("maxSpeedInMetersPerSecond", 3),
    "calories": ("activeKilocalories", 0),
    "distance": ("distanceInMeters", 2),
    "activeLengths": ("numberOfActiveLengths", 0),
    "steps": ("steps", 0),
    "startLatitude": ("startingLatitudeInDegree", None),
    "startLongitude": ("startingLongitudeInDegree", None),
    "elevationGain": ("totalElevationGainInMeters", 2),
    "elevationLoss": ("totalElevationLossInMeters", 2),
}
# Not measured rather than zero: Garmin's push leaves them out
NOT_ZERO = {"averageHR", "maxHR", "averageSpeed", "maxSpeed", "distance", "calories", "steps", "activeLengths",
            "averageRunningCadenceInStepsPerMinute", "maxRunningCadenceInStepsPerMinute",
            "averageBikingCadenceInRevPerMinute", "maxBikingCadenceInRevPerMinute",
            "averageSwimCadenceInStrokesPerMinute"}
# Faster than this (m/s) is a GPS jump. Missing is better than wrong
FASTEST = {"run": 12, "hik": 12, "walk": 12, "swim": 4, "cycl": 35, "bik": 35}
LOWEST_HR = 30  # what a sensor sends when it reads nothing
# The newest names, unknown to the app, which would drop the activity
OLD_TYPES = {"MOTORCYCLING_V2": "MOTORCYCLING", "BOATING_V2": "BOATING", "TENNIS_V2": "TENNIS"}
# As Garmin's push names them; the others are derived by device_name()
DEVICES = {"swim": "Garmin Swim", "fenix3": "fenix 3"}
# A file whose start is further than this from Garmin's has a wrong clock
WRONG_CLOCK_S = 86400
SAME_SECONDS, SAME_METERS = 2, 20


def seconds(text: str) -> int:
    return int(dt.datetime.fromisoformat(text).replace(tzinfo=dt.timezone.utc).timestamp())


def device_name(product: str | None) -> str | None:
    if not product or re.fullmatch(r"garmin_product_\d+|\d+", product):
        return None
    if product in DEVICES:
        return DEVICES[product]
    for pattern, name in ((r"fr(\d+\w*)", "Forerunner "), (r"edge_?(\d+\w*)", "Edge ")):
        match = re.fullmatch(pattern, product)
        if match:
            return name + match[1].replace("_", " ")
    return product


def convert(activity: dict) -> tuple[dict, list[str]]:
    """Garmin Connect's list entry as a Health API summary, and what was corrected."""
    fixes = []
    start = seconds(activity["startTimeGMT"])
    kind = activity["activityType"]["typeKey"].upper()
    if kind in OLD_TYPES:
        fixes.append(f"type {kind}")
        kind = OLD_TYPES[kind]
    summary = {
        "summaryId": str(activity["activityId"]),
        "durationInSeconds": int(activity["duration"]),
        "startTimeInSeconds": start,
        "startTimeOffsetInSeconds": seconds(activity["startTimeLocal"]) - start,
        "activityType": kind,
    }
    fastest = next((v for k, v in FASTEST.items() if k in kind.lower()), None)
    for name, (key, digits) in FIELDS.items():
        value = activity.get(name)
        if value is None or (value == 0 and name in NOT_ZERO):
            continue
        if name == "maxSpeed" and fastest and value > fastest:
            fixes.append(f"max speed {value:.0f} m/s")
            continue
        if name in ("averageHR", "maxHR") and value < LOWEST_HR:
            fixes.append(f"heart rate {value:.0f}")
            continue
        summary[key] = value if digits is None else round(value, digits) if digits else int(round(value))
    if "distanceInMeters" not in summary and not activity.get("elevationGain") and not activity.get("elevationLoss"):
        # Indoors: not measured
        summary.pop("totalElevationGainInMeters", None)
        summary.pop("totalElevationLossInMeters", None)
    for which in ("average", "max"):
        speed = summary.get(which + "SpeedInMetersPerSecond")
        if speed:
            summary[which + "PaceInMinutesPerKilometer"] = round(1000 / 60 / speed, 6)
    if activity.get("manualActivity"):
        summary["manual"] = True
    if activity.get("isParent") or activity.get("parent"):
        summary["isParent"] = True
    if activity.get("parentId"):
        summary["parentSummaryId"] = str(activity["parentId"])
    return summary, fixes


def duplicates(activities: list[dict], has_file) -> dict[int, int]:
    """{activity left out: the one kept}, for the same recording uploaded more than once."""
    out = {}
    groups = defaultdict(list)
    for activity in activities:
        groups[activity["startTimeGMT"]].append(activity)
    for group in groups.values():
        # Prefer one with a file, with a real type, then the first uploaded
        group.sort(key=lambda a: (not has_file(a["activityId"]), a["activityType"]["typeKey"] == "other", a["activityId"]))
        kept: list[dict] = []
        for activity in group:
            same = next((k for k in kept if abs(k["duration"] - activity["duration"]) <= SAME_SECONDS
                         and abs((k.get("distance") or 0) - (activity.get("distance") or 0)) <= SAME_METERS), None)
            if same:
                out[activity["activityId"]] = same["activityId"]
            else:
                kept.append(activity)
    return out


def overlapping(summaries: list[dict]) -> dict[str, str]:
    """Two recordings of one activity (two watches): kept, but worth knowing."""
    out, last = {}, None
    for summary in sorted(summaries, key=lambda s: s["startTimeInSeconds"]):
        end = summary["startTimeInSeconds"] + summary["durationInSeconds"]
        if last and summary["startTimeInSeconds"] < last[0]:
            out[summary["summaryId"]] = last[1]
        if not last or end > last[0]:
            last = (end, summary["summaryId"])
    return out


def unzip(path: Path) -> tuple[str, bytes]:
    with zipfile.ZipFile(path) as archive:
        members = [m for m in archive.infolist() if not m.is_dir()]
        if len(members) != 1:
            raise ValueError(f"{len(members)} files in the zip")
        data = archive.read(members[0])
    if data[8:12] == b".FIT":
        return "fit", data
    head = data[:2000].lstrip(b"\xef\xbb\xbf \r\n")
    if head.startswith(b"<?xml"):
        # The server and the app look for <?xml as the first bytes
        return ("tcx" if b"TrainingCenterDatabase" in head else "gpx"), data[data.index(b"<?xml"):]
    raise ValueError("neither FIT nor TCX or GPX")


def parse(fitjson: str, data: bytes, records: bool = False) -> dict:
    command = [fitjson, "activity", *([] if records else ["--no-records"]), "-"]
    result = subprocess.run(command, input=data, capture_output=True, timeout=60)
    if result.returncode:
        raise ValueError(f"fitjson exit {result.returncode}")
    document = json.loads(result.stdout)
    if not document["messages"].get("session"):
        raise ValueError("no session in the file")
    return document if records else document["messages"]


def clean_file(path: Path, summary: dict, fitjson: str) -> dict:
    """What to store for one activity: kind, data, device, fixes, doubts."""
    out = {"kind": None, "data": None, "device": None, "fixes": [], "doubts": []}
    try:
        out["kind"], out["data"] = unzip(path)
    except (ValueError, zipfile.BadZipFile) as error:
        out["doubts"].append(f"file left out: {error}")
        return out
    if out["kind"] != "fit":
        name = re.search(rb"<Creator[^>]*>\s*<Name>([^<]+)", out["data"])
        if name and b"generic" not in name[1].lower():
            out["device"] = name[1].decode("utf-8", "replace").strip()
        if out["kind"] == "tcx":
            try:
                new = tcx.to_fit(out["data"], summary)
                wrong = tcx.differences(out["data"], parse(fitjson, new, records=True))
                if wrong:
                    raise tcx.CannotConvert("; ".join(wrong))
                out["kind"], out["data"] = "fit", new
                out["fixes"].append("converted from TCX")
            except (tcx.CannotConvert, ET.ParseError, ValueError, KeyError, subprocess.TimeoutExpired) as error:
                out["doubts"].append(f"TCX not converted: {error}")
        return out
    try:
        messages = parse(fitjson, out["data"])
        start = messages["session"][0].get("start_time")
        off = summary["startTimeInSeconds"] - start if start else None
        if off is not None and abs(off) > WRONG_CLOCK_S:
            shifted = fitdates.shift(out["data"], off)
            again = parse(fitjson, shifted)
            if again["session"][0]["start_time"] != summary["startTimeInSeconds"]:
                raise fitdates.CannotShift("the new start isn't Garmin's")
            out["data"], messages = shifted, again
            out["fixes"].append(f"file dates moved from {dt.datetime.fromtimestamp(start, dt.timezone.utc):%Y-%m-%d}")
        elif off:
            out["doubts"].append(f"file starts {-off:+d} s from the summary")
        timer = sum(s.get("total_timer_time") or 0 for s in messages["session"])
        if abs(timer - summary["durationInSeconds"]) > max(60, 0.02 * timer):
            out["doubts"].append(f"file has {timer:.0f} s, the summary {summary['durationInSeconds']} s")
    except fitdates.CannotShift as error:
        out["doubts"].append(f"wrong dates in the file, not corrected: {error}")
    except (ValueError, KeyError, subprocess.TimeoutExpired) as error:
        out["doubts"].append(f"file kept but can't be parsed: {error}")
        return out
    creators = [d for d in messages.get("device_info", []) if d.get("device_index") == "creator"]
    for source in creators + messages.get("file_id", []):
        out["device"] = out["device"] or device_name(source.get("garmin_product"))
    return out


def load(folder: Path) -> list[dict]:
    activities = {}
    for pages in sorted((folder / "raw/list").iterdir()):
        if not (pages / "complete").exists():
            sys.exit(f"{pages} isn't complete: run fetch.py again")
        for page in sorted(pages.glob("*.json")):
            activities.update({a["activityId"]: a for a in json.loads(page.read_bytes())})
    return sorted(activities.values(), key=lambda a: (a["startTimeGMT"], a["activityId"]))


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    parser.add_argument("folder", type=Path)
    parser.add_argument("--fitjson", default=shutil.which("fitjson"), help="github.com/roznet/FitFileParser")
    options = parser.parse_args()
    if not options.fitjson:
        sys.exit("fitjson not found: give --fitjson PATH")
    os.umask(0o077)
    folder = options.folder.expanduser().resolve()
    raw, new, export = folder / "raw/files", folder / "export.new", folder / "export"
    activities = load(folder)
    no_file = folder / "raw/no_file.json"
    known_missing = set(json.loads(no_file.read_text())) if no_file.exists() else set()
    failed_list = folder / "raw/failed.json"
    failed = set(json.loads(failed_list.read_text())) if failed_list.exists() else set()
    left_out = duplicates(activities, lambda i: (raw / f"{i}.zip").exists())
    report = {str(i): {"duplicate_of": str(k)} for i, k in left_out.items()}
    kept = [convert(a) for a in activities if a["activityId"] not in left_out]
    counts = Counter(listed=len(activities), duplicates=len(left_out))

    shutil.rmtree(new, ignore_errors=True)
    (new / "files").mkdir(parents=True)
    paths = [raw / f"{s['summaryId']}.zip" for s, _ in kept]
    with ThreadPoolExecutor(4) as pool, (new / "activities.jsonl").open("w") as rows, (new / "files.jsonl").open("w") as files:
        results = pool.map(lambda pair: clean_file(pair[0], pair[1][0], options.fitjson) if pair[0].exists() else None,
                           zip(paths, kept))
        for (summary, fixes), file in zip(kept, results):
            key, doubts = summary["summaryId"], []
            if file is None:
                missing = int(key) in known_missing or "parentSummaryId" in summary
                doubts.append("no file at Garmin" if missing else "Garmin fails to give the file" if int(key) in failed
                              else "file not downloaded yet")
            else:
                fixes, doubts = fixes + file["fixes"], file["doubts"]
                if file["device"]:
                    summary["deviceName"] = file["device"]
                else:
                    doubts.append("device unknown")
                if file["kind"]:
                    name = f"files/{key}.{file['kind']}"
                    (new / name).write_bytes(file["data"])
                    files.write(json.dumps({
                        "summaryId": key, "startTimeInSeconds": summary["startTimeInSeconds"],
                        "fileType": file["kind"].upper(), "path": name, "bytes": len(file["data"]),
                        "sha256": hashlib.sha256(file["data"]).hexdigest()}) + "\n")
                    counts[file["kind"]] += 1
            rows.write(json.dumps(summary) + "\n")
            counts["activities"] += 1
            if fixes or doubts:
                report[key] = {k: v for k, v in (("fixes", fixes), ("doubts", doubts)) if v}
    for key, other in overlapping([s for s, _ in kept]).items():
        report.setdefault(key, {}).setdefault("doubts", []).append(f"overlaps {other}")
    (new / "report.json").write_text(json.dumps(report, indent=1))
    shutil.rmtree(export, ignore_errors=True)
    new.rename(export)

    print(dict(counts))
    for what in ("fixes", "doubts"):
        notes = Counter(re.sub(r"[-+]?\d[\d-]*", "N", n) for entry in report.values() for n in entry.get(what, []))
        print(f"{what}:", *(f"  {n:5d}  {text}" for text, n in notes.most_common()), sep="\n")
    return 0


if __name__ == "__main__":
    sys.exit(main())
