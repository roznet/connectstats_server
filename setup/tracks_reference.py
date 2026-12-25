#!/usr/bin/env python3
"""Every pass over a point or a section (designs/best-efforts.md, "Sections"), found the slow way: along every record, half a metre at a
time. It shares nothing with api/lib/ActivityTracks.php nor mcp_server/connectstats_mcp/tracks.py but the definition, so it can prove them.

    python3 setup/tracks_reference.py --write     make setup/tracks_cases/*.json again (all invented; needs php)

A case has the columns of a file, the questions, and for each the expected passes. setup/test_activity_tracks.php adds the stored track
(`tracks`) and checks it, mcp_server/tests/test_tracks.py asks the questions.
"""
from __future__ import annotations

import json
import math
import random
import subprocess
import sys
from pathlib import Path

CASES = Path(__file__).resolve().parent / "tracks_cases"
START = 1700000000
DEGREE_M = 111195


def flat(lat: float, lon: float, base: tuple[float, float]) -> tuple[float, float]:
    dlon = (lon - base[1] + 180) % 360 - 180
    return dlon * DEGREE_M * math.cos(math.radians(base[0])), (lat - base[0]) * DEGREE_M


def rows_of(case: dict, session: dict) -> list[dict]:
    c = case["columns"]
    end = session["start_time"] + session["total_elapsed_time"] if len(case["sessions"]) > 1 else math.inf
    return [{k: v[i] for k, v in c.items()} | {"t": t - session["start_time"]} for i, t in enumerate(c["timestamp"]) if session["start_time"] <= t < end]


def paused_between(case: dict, session: dict, a: float, b: float) -> float:
    at = [(e["timestamp"] - session["start_time"], e["event_type"]) for e in case["events"]]
    return sum(max(0, min(b, on) - max(a, off)) for (off, kind), (on, _) in zip(at, at[1:]) if kind == "stop_all")


def passes(case: dict, session: dict, places: list[tuple[float, float]], within: float = 30) -> list[dict]:
    rows = rows_of(case, session)
    lines = []  # every place at every half metre: (t, x, y), one list per stretch without a hole
    for a, b in zip([r for r in rows if r.get("position_lat") is not None], [r for r in rows if r.get("position_lat") is not None][1:]):
        (x0, y0), (x1, y1) = (flat(r["position_lat"], r["position_long"], places[0]) for r in (a, b))
        far = math.hypot(x1 - x0, y1 - y0)
        n = max(1, math.ceil(far / 0.5))
        if far > 50 and b["t"] - a["t"] > 30:
            lines.append([])
            continue
        if not lines:
            lines.append([])
        lines[-1] += [(a["t"] + (b["t"] - a["t"]) * i / n, x0 + (x1 - x0) * i / n, y0 + (y1 - y0) * i / n) for i in range(n + 1)]
    seen = []
    for p in places:
        px, py = flat(*p, places[0])
        found, near = [], []
        for line in lines:
            for t, x, y in line:
                d = math.hypot(x - px, y - py)
                if d <= 1.5 * within:
                    near.append((t, d, x, y))
                elif near:
                    found.append(near)
                    near = []
        found.append(near)
        seen.append([v for v in found if v and min(d for _, d, *_ in v) <= within])

    def moment(visit: list, last: bool) -> float:
        least = min(d for _, d, *_ in visit)
        low = [t for i, (t, d, *_) in enumerate(visit) if d <= least + 5 and all(d <= visit[j][1] + 1e-6 for j in (max(i - 1, 0), min(i + 1, len(visit) - 1)))]
        return low[-1] if last else low[0]

    if len(places) == 1:
        return [{"at_s": round(min(v, key=lambda s: s[1])[0], 1), "direction": compass(v)} for v in seen[0]]
    loop = math.dist(flat(*places[0], places[0]), flat(*places[1], places[0])) <= 1.5 * within
    out = []
    used = -1
    for b in seen[1]:
        before = [k for k, a in enumerate(seen[0]) if (a[-1][0] < b[0][0] if loop else moment(a, True) < moment(b, False))]
        if before and before[-1] != used:
            used = before[-1]
            out.append(over(case, session, rows, moment(seen[0][used], True), moment(b, False)))
    return out


def compass(visit: list) -> str:
    x, y = visit[-1][2] - visit[0][2], visit[-1][3] - visit[0][3]
    if math.hypot(x, y) < 10:
        nearest = min(visit, key=lambda s: s[1])
        x, y = nearest[2] - visit[0][2], nearest[3] - visit[0][3]
    return ["N", "NE", "E", "SE", "S", "SW", "W", "NW"][round(math.degrees(math.atan2(x, y)) / 45) % 8]


def over(case: dict, session: dict, rows: list[dict], start: float, end: float) -> dict:
    sums = {"heart_rate": [0.0, 0.0], "power": [0.0, 0.0]}
    moving = 0.0
    distance = {}
    for a, b in zip(rows, rows[1:]):
        for name, t in (("start", start), ("end", end)):
            if a["t"] <= t <= b["t"]:
                distance[name] = a["distance"] + (b["distance"] - a["distance"]) * (t - a["t"]) / (b["t"] - a["t"])
        lo, hi = max(a["t"], start), min(b["t"], end)
        if hi <= lo:
            continue
        ran = hi - lo - paused_between(case, session, lo, hi)
        if session["sport"] == "running" or b["speed"] >= 0.5:
            moving += ran
        for name, total in sums.items():
            if b.get(name) is not None:
                total[0] += b[name] * min(ran, 30)
                total[1] += min(ran, 30)
    out = {"start_s": round(start, 1), "end_s": round(end, 1), "distance_m": round(distance["end"] - distance["start"]), "moving_s": round(moving),
           "paused_s": round(paused_between(case, session, start, end))}
    for name, (total, seconds) in sums.items():
        out[name] = round(total / seconds, 1) if seconds else None
    return out


# --- invented activities

BASE = (10.5, 20.25)


class Course:
    """Someone who goes from place to place, in metres from BASE, recorded every now and then."""

    def __init__(self, base: tuple[float, float] = BASE, sport: str = "cycling", every: int = 2, noise: float = 0.0, seed: int = 86):
        self.base, self.sport, self.every, self.noise, self.random = base, sport, every, noise, random.Random(seed)
        self.x = self.y = self.distance = 0.0
        self.t = 0
        self.hidden = self.stopped = False
        self.seconds: list[list] = [[0, 0.0, 0.0, 0.0, 0.0, 120, 200, True, False]]
        self.events = [{"event": "timer", "event_type": "start", "timestamp": START}]

    def second(self, speed: float, hr: int, power: int | None) -> None:
        self.t += 1
        self.seconds.append([self.t, self.x, self.y, self.distance, speed, hr, power, not self.hidden, self.stopped])

    def to(self, x: float, y: float, speed: float, hr: int = 130, power: int | None = 180) -> "Course":
        left = math.hypot(x - self.x, y - self.y)
        n = max(1, round(left / speed))
        dx, dy = (x - self.x) / n, (y - self.y) / n
        for i in range(n):
            self.x, self.y, self.distance = self.x + dx, self.y + dy, self.distance + left / n
            self.second(left / n, hr + i * 15 // n, None if power is None else power + (i * 7) % 40)
        return self

    def along(self, points: list, speed: float, **kw) -> "Course":
        for p in points:
            self.to(*p, speed, **kw)
        return self

    def stand(self, seconds: int, hr: int = 110) -> "Course":
        for _ in range(seconds):
            self.second(0.0, hr, 0)
        return self

    def pause(self, seconds: int) -> "Course":
        self.events.append({"event": "timer", "event_type": "stop_all", "timestamp": START + self.t})
        self.stopped = True
        for _ in range(seconds):
            self.second(0.0, 90, 0)
        self.stopped = False
        self.events.append({"event": "timer", "event_type": "start", "timestamp": START + self.t})
        return self

    def case(self, **session) -> dict:
        columns: dict[str, list] = {k: [] for k in ("timestamp", "position_lat", "position_long", "distance", "speed", "heart_rate", "power")}
        due = 0
        for i, (t, x, y, distance, speed, hr, power, there, stopped) in enumerate(self.seconds):
            if (stopped and not (i + 1 < len(self.seconds) and not self.seconds[i + 1][8])) or (t < due and i + 1 < len(self.seconds) and not stopped):
                continue
            due = t + (self.every if self.every > 0 else self.random.randint(1, 7))
            x, y = x + self.random.gauss(0, self.noise), y + self.random.gauss(0, self.noise)
            lat, lon = self.base[0] + y / DEGREE_M, self.base[1] + x / DEGREE_M / math.cos(math.radians(self.base[0]))
            values = [START + t, round(lat, 6) if there else None, round((lon + 180) % 360 - 180, 6) if there else None, round(distance, 1), round(speed, 2), hr, power]
            for k, v in zip(columns, values):
                columns[k].append(v)
        return {"sessions": [{"sport": self.sport, "start_time": START, "total_elapsed_time": self.t} | session], "events": self.events,
                "columns": {k: v for k, v in columns.items() if any(w is not None for w in v)}}

    def at(self, x: float, y: float) -> tuple[float, float]:
        return round(self.base[0] + y / DEGREE_M, 6), round((self.base[1] + x / DEGREE_M / math.cos(math.radians(self.base[0])) + 180) % 360 - 180, 6)


BENDS = [(200, 60), (260, 200), (180, 330), (240, 480), (400, 520), (520, 640)]


def circle(cx: float, cy: float, r: float) -> list:
    return [(cx - r * math.cos(k * math.pi / 18), cy + r * math.sin(k * math.pi / 18)) for k in range(1, 37)]


def reference_cases() -> dict[str, tuple[str, dict, list]]:
    out = {}
    c = Course(sport="running")
    c.to(-300, -200, 3).to(0, 0, 3)
    for k in range(4):
        c.along(BENDS, 2.5 + k / 5, hr=150 + 4 * k, power=290).to(600, 700, 3).stand(20 * k).to(520, 640, 3).along([*BENDS[::-1][1:], (0, 0)], 4, hr=125, power=150).to(-80, -50, 3).to(0, 0, 3)
    out["hill_repeats"] = ("Four times up and down a road with bends", c.case(), [[c.at(0, 0), c.at(520, 640)], [c.at(520, 640), c.at(0, 0)], [c.at(180, 330)]])
    c = Course()
    c.to(400, 0, 8).to(700, 0, 8).stand(40).to(1000, 0, 8, hr=140).pause(125).to(1500, 0, 7, hr=145).to(2000, 300, 7)
    out["pause_and_red_light"] = ("40 s at a red light and 125 s with the timer stopped, between the two points", c.case(), [[c.at(400, 0), c.at(1500, 0)]])
    c = Course(sport="running", every=3)
    c.to(100, 0, 3)
    for k in range(3):
        c.along(circle(400, 0, 300), 3 + k / 4, hr=140 + 5 * k)
    c.to(50, -100, 3)
    out["loop"] = ("Three laps, that start and end at the same place", c.case(), [[c.at(100, 0), c.at(100, 0)], [c.at(700, 0)]])
    c = Course()
    c.to(1000, 0, 8).to(1000, 48, 4).to(0, 48, 9)
    out["parallel_road"] = ("Back on a road 48 m away: a point between them is near one of them only", c.case(), [[c.at(500, 0)], [c.at(500, 70)], [c.at(500, -31)], [c.at(200, 0), c.at(800, 0)]])
    c = Course()
    for k in range(3):
        c.to(200, 0, 7)
        c.along([(1000, 0)] if k != 1 else [(400, 0), (500, 250), (700, 250), (1000, 0)], 7 + k)
        c.to(1200, 0, 7).to(1200, -300, 7).to(0, -300, 9).to(0, 0, 7)
    out["detour"] = ("The second of three times is 200 m longer", c.case(), [[c.at(200, 0), c.at(1000, 0)]])
    c = Course()
    c.to(500, 0, 10)
    c.hidden = True
    c.to(1100, 300, 10)
    c.hidden = False
    c.to(1700, 300, 10)
    out["tunnel"] = ("67 s without a position: nobody was seen in the middle, but both ends count", c.case(), [[c.at(800, 150)], [c.at(300, 0), c.at(1400, 300)]])
    c = Course(base=(-17.0, 179.995), sport="running", every=3)
    c.along([(400, 50), (900, 0), (1300, 200)], 3.5).to(0, 0, 3)
    out["meridian"] = ("Over the 180° meridian and back", c.case(), [[c.at(200, 25), c.at(1300, 200)], [c.at(1300, 200), c.at(200, 25)], [c.at(900, 0)]])
    c = Course()
    c.to(300, 0, 8).stand(90).to(900, 0, 5, hr=150).to(1000, 0, 5).stand(60).to(1300, 0, 8)
    out["waiting"] = ("A wait at the start and at the end of the section: neither is part of it", c.case(), [[c.at(300, 0), c.at(1000, 0)]])
    c = Course(every=0, noise=1.5)
    for k in range(3):
        c.to(0, 0, 8).along(BENDS, 6 + k).to(900, 640, 8).to(900, 0, 9)
    out["irregular_recording"] = ("A record every 1 to 7 s, each a little off", c.case(), [[c.at(0, 0), c.at(520, 640)], [c.at(240, 480)]])
    c = Course()
    c.to(1500, 0, 7).to(1500, 100, 7).to(0, 100, 7)
    ride = c.t
    c.sport = "running"
    c.to(0, 0, 3).to(1500, 0, 3, hr=160)
    both = c.case()
    both["sessions"] = [{"sport": "cycling", "start_time": START, "total_elapsed_time": ride}, {"sport": "running", "start_time": START + ride, "total_elapsed_time": c.t - ride + 1}]
    out["multisport"] = ("A ride, then a run on the same road", both, [[c.at(200, 0), c.at(1200, 0)], [c.at(700, 0)]])
    c = Course()
    c.hidden = True
    c.to(3000, 0, 8)
    out["no_position"] = ("On a trainer: no position at all", c.case(), [[c.at(0, 0)]])
    return out


def write() -> None:
    CASES.mkdir(exist_ok=True)
    for name, (about, case, questions) in reference_cases().items():
        asked = [{"places": q, "expected": [passes(case, s, q) for s in case["sessions"]]} for q in questions]
        parts = {"about": about, **{k: case[k] for k in ("sessions", "events")}}
        lines = [f"{json.dumps(k)}: {json.dumps(v, separators=(',', ':'), ensure_ascii=False)}" for k, v in parts.items()]
        # One line per column and per question, to read a change in a diff
        lines.append('"columns": {\n  ' + ",\n  ".join(f"{json.dumps(k)}: {json.dumps(v, separators=(',', ':'))}" for k, v in case["columns"].items()) + "\n }")
        lines.append('"questions": [\n  ' + ",\n  ".join(json.dumps(q, separators=(",", ":")) for q in asked) + "\n ]")
        (CASES / f"{name}.json").write_text("{\n " + ",\n ".join(lines) + "\n}\n")
    subprocess.run(["php", str(CASES.parent / "test_activity_tracks.php"), "--write"], check=True)
    print(f"{len(reference_cases())} cases written")


if __name__ == "__main__":
    if sys.argv[1:] != ["--write"]:
        sys.exit("Usage: python3 setup/tracks_reference.py --write")
    write()
