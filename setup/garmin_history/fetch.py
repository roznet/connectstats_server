#!/usr/bin/env python3
"""Download your own Garmin history with a Garmin Connect personal API key.

    GARMIN_PERSONAL_API_KEY=... python3 setup/garmin_history/fetch.py ~/garmin-history \\
        --start 2011-01-01 --end 2019-12-31 [--limit-files N] [--list-only]

Reads only from Garmin, writes only to the archive directory:

    raw/list/START_END/00000.json   Garmin's activity list as received, one page per file
    raw/files/<activity id>.zip     the original file as received
    raw/no_file.json                activities Garmin has no file for (404)
    raw/failed.json                 activities whose file Garmin failed to give (500): asked again next time

Run it again to resume: files already there are not asked for again. It goes slowly on purpose, and
stops on repeated 429 answers (exit 2). Next step: clean.py. See designs/garmin-history.md.

The key gives access to one person's account and is for personal use only: never run this for
somebody else, and never on the server.
"""
from __future__ import annotations

import argparse
import datetime as dt
import io
import json
import os
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import zipfile
from pathlib import Path

HOST = "https://personal.connectapi.garmin.com"
TOKEN_PATH = "/personalapitoken-service/personal-api/personal-api-key/token"
LIST_PATH = "/activitylist-service/activities/search/activities"
FILE_PATH = "/download-service/files/activity/%d"
PAGE = 100
MAX_WAIT_S = 900
# One activity can fail for good (typed in by hand, it has no file and Garmin answers 500). This many in a row is an outage
FAILED_IN_A_ROW = 5


class Stop(Exception):
    """Stop the run: what is already saved stays, and a new run resumes."""


class NotFound(Exception):
    pass


class ServerError(Stop):
    """Garmin keeps answering 5xx for this request."""


class Garmin:
    def __init__(self, key: str, pause: float, opener=urllib.request.urlopen, sleep=time.sleep):
        self.key, self.pause, self.opener, self.sleep = key, pause, opener, sleep
        self.token: str | None = None

    def _send(self, method: str, path: str, authorization: str) -> bytes:
        request = urllib.request.Request(
            HOST + path, method=method, data=b"" if method == "POST" else None,
            headers={"Authorization": authorization, "User-Agent": "garmin-history/1.0"})
        with self.opener(request, timeout=60) as answer:
            return answer.read()

    def _login(self) -> None:
        # The answer is the bare token, not JSON
        self.token = self._send("POST", TOKEN_PATH, "ApiKey " + self.key).decode().strip().strip('"')
        if self.token.count(".") != 2:
            raise Stop("Garmin's token answer isn't a token")

    def get(self, path: str, server_error_waits: tuple[int, ...] = (60, 300, 900)) -> bytes:
        waits, server_waits = [60, 300, 900], list(server_error_waits)
        logins = 0
        while True:
            self.sleep(self.pause)
            try:
                if self.token is None:
                    self._login()
                return self._send("GET", path, f"Bearer {self.token}")
            except urllib.error.HTTPError as error:
                if error.code == 404:
                    raise NotFound(path) from None
                if error.code == 401 and self.token and logins == 0:
                    logins, self.token = 1, None  # tokens last 24 hours
                    continue
                if error.code != 429 and error.code < 500:
                    raise Stop(f"HTTP {error.code} for {path.split('?')[0]}") from None
                if error.code >= 500:
                    if not server_waits:
                        raise ServerError(f"HTTP {error.code}, repeatedly") from None
                    self.sleep(server_waits.pop(0))
                    continue
                reason, after = f"HTTP {error.code}", error.headers.get("Retry-After") if error.headers else None
            except (urllib.error.URLError, TimeoutError, ConnectionError) as error:
                reason, after = f"no answer ({error})", None
            if not waits:
                raise Stop(f"{reason}, repeatedly")
            wait = waits.pop(0)
            if after and after.isdigit():
                wait = max(wait, int(after))
            if wait > MAX_WAIT_S:
                raise Stop(f"{reason}, Garmin asks to wait {wait} s")
            print(f"{reason}: waiting {wait} s", flush=True)
            self.sleep(wait)


def write(path: Path, data: bytes) -> None:
    """All of it or nothing: an interrupted run must not leave half a file that looks done."""
    path.parent.mkdir(parents=True, exist_ok=True)
    part = path.with_suffix(path.suffix + ".part")
    part.write_bytes(data)
    part.replace(path)


def fetch_list(garmin: Garmin, folder: Path, start: str, end: str) -> list[dict]:
    """All activities of the range, oldest first, the legs of multisport activities included."""
    pages = folder / "raw/list" / f"{start}_{end}"
    done = pages / "complete"
    activities: list[dict] = []
    offset = 0
    while True:
        page = pages / f"{offset:05d}.json"
        if done.exists() and not page.exists():
            break
        if not done.exists():
            # Never resumed half way: an activity added or removed meanwhile shifts the offsets
            query = urllib.parse.urlencode({"start": offset, "limit": PAGE, "startDate": start, "endDate": end,
                                            "sortOrder": "asc", "excludeChildren": "false"})
            write(page, garmin.get(f"{LIST_PATH}?{query}"))
        found = json.loads(page.read_bytes())
        activities += found
        if not found:
            break
        offset += len(found)
    write(done, b"")
    return list({a["activityId"]: a for a in activities}.values())


def check_zip(data: bytes) -> None:
    with zipfile.ZipFile(io.BytesIO(data)) as archive:
        if not archive.namelist() or archive.testzip():
            raise zipfile.BadZipFile("empty or damaged")


def fetch_files(garmin: Garmin, folder: Path, activities: list[dict], limit: int | None) -> dict[str, int]:
    files, missing_path = folder / "raw/files", folder / "raw/no_file.json"
    missing = set(json.loads(missing_path.read_text())) if missing_path.exists() else set()
    # A leg of a multisport activity has no file of its own: it is in its parent's
    todo = [a["activityId"] for a in activities if not a.get("parentId")]
    todo = [i for i in todo if i not in missing and not (files / f"{i}.zip").exists()]
    todo = todo[:limit]
    count = {"downloaded": 0, "no file": 0, "bad zip": 0, "failed": 0}
    failed_path = folder / "raw/failed.json"
    failed = set(json.loads(failed_path.read_text())) if failed_path.exists() else set()
    in_a_row = 0
    began = time.monotonic()
    for n, activity_id in enumerate(todo, 1):
        try:
            data = garmin.get(FILE_PATH % activity_id, (10,))
            in_a_row = 0
            check_zip(data)
            write(files / f"{activity_id}.zip", data)
            count["downloaded"] += 1
            if activity_id in failed:
                failed.remove(activity_id)
                write(failed_path, json.dumps(sorted(failed)).encode())
        except ServerError:
            in_a_row += 1
            if in_a_row == FAILED_IN_A_ROW:
                raise
            print(f"{activity_id}: Garmin fails to give the file, going on", flush=True)
            failed.add(activity_id)
            write(failed_path, json.dumps(sorted(failed)).encode())
            count["failed"] += 1
        except NotFound:
            in_a_row = 0
            missing.add(activity_id)
            write(missing_path, json.dumps(sorted(missing)).encode())
            count["no file"] += 1
        except zipfile.BadZipFile as error:
            # Not saved, so the next run asks again
            print(f"{activity_id}: bad zip ({error})", flush=True)
            count["bad zip"] += 1
        if n % 100 == 0 or n == len(todo):
            left = (time.monotonic() - began) / n * (len(todo) - n) / 60
            print(f"{n}/{len(todo)} files, about {left:.0f} min left", flush=True)
    return count


def prepare(folder: Path) -> None:
    """GPS tracks and health data: readable by the owner only, and never inside a git repository."""
    folder.mkdir(mode=0o700, parents=True, exist_ok=True)
    folder.chmod(0o700)
    inside = subprocess.run(["git", "-C", str(folder), "rev-parse", "--is-inside-work-tree"], capture_output=True)
    if inside.returncode == 0:
        sys.exit(f"{folder} is inside a git repository: choose another place")


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    parser.add_argument("folder", type=Path)
    parser.add_argument("--start", required=True, type=dt.date.fromisoformat)
    parser.add_argument("--end", required=True, type=dt.date.fromisoformat)
    parser.add_argument("--pause", type=float, default=1.0, help="seconds between requests (default 1)")
    parser.add_argument("--limit-files", type=int, help="download at most this many files")
    parser.add_argument("--list-only", action="store_true")
    options = parser.parse_args()
    key = os.environ.get("GARMIN_PERSONAL_API_KEY", "").strip().strip("\"'")
    if not key:
        sys.exit("GARMIN_PERSONAL_API_KEY is not set")
    os.umask(0o077)
    folder = options.folder.expanduser().resolve()
    prepare(folder)
    garmin = Garmin(key, options.pause)
    try:
        activities = fetch_list(garmin, folder, options.start.isoformat(), options.end.isoformat())
        legs = sum(1 for a in activities if a.get("parentId"))
        print(f"{len(activities)} activities listed, {legs} of them legs of multisport activities", flush=True)
        if not options.list_only:
            print(fetch_files(garmin, folder, activities, options.limit_files))
    except Stop as error:
        print(f"stopped: {error}. Run again later to resume.")
        return 2
    return 0


if __name__ == "__main__":
    sys.exit(main())
