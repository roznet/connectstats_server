"""What the service writes down, for how long, and when it calls for help (designs/mcp-auth.md).

- `FileLog`: the log in a file of its own, kept 90 days. The container's own log goes away with it.
- `Watch`: counts what the audit log says and writes a line with ALERT when it's unusual. The status
  check of the deployment (docker/worker/check_status.sh) looks for that word, nothing else does.

Lines hold numbers, addresses and names from our own lists: never a token, a code or an answer.
"""

from __future__ import annotations

import logging
import os
import time
from collections.abc import Callable
from datetime import datetime, timedelta, timezone
from logging.handlers import TimedRotatingFileHandler
from pathlib import Path

LOGGER = "connectstats_mcp.audit"
FORMAT = "%(asctime)s %(levelname)s %(name)s: %(message)s"
KEEP_DAYS = 90
HOUR, DAY = 3600, 86400

# What a log call can say it is, `extra=WRONG_CODE`: (what the alert says, how many, in how long)
WRONG_CODE, REFUSED, FAILURE = {"watch": "wrong_code"}, {"watch": "refused"}, {"watch": "failure"}
LIMITS = {
    "wrong_code": ("wrong pairing codes", 10, HOUR),
    "refused": ("refused requests", 100, HOUR),
    "failure": ("failed requests", 20, HOUR),
}
# One connection. A long conversation is a few dozen calls of some 10 kB
CALLS, BYTES = 1000, 50_000_000  # a day


def answered(connection_id: int | None, size: int) -> dict:
    """`extra` of the line about an answer."""
    return {"watch": "answer", "connection": connection_id, "size": size}


class Watch(logging.Handler):
    """Counts in fixed windows, in memory: a restart starts again. One alert per window."""

    def __init__(self, clock: Callable[[], float] = time.monotonic):
        super().__init__()
        self._clock = clock
        self._counts: dict[tuple[str, object], tuple[float, int, bool]] = {}  # end of the window, count, alerted

    def emit(self, record: logging.LogRecord) -> None:
        what = getattr(record, "watch", None)
        if what in LIMITS:
            text, most, window = LIMITS[what]
            self._count((what, None), 1, most, window, f"{most} {text} in an hour")
        elif what == "answer" and record.connection is not None:
            who = f"connection {record.connection}"
            self._count(("calls", record.connection), 1, CALLS, DAY, f"{who}: {CALLS} calls in a day")
            self._count(("bytes", record.connection), record.size, BYTES, DAY, f"{who}: {BYTES // 1_000_000} MB in a day")

    def _count(self, key: tuple[str, object], n: int, most: int, window: float, message: str) -> None:
        now = self._clock()
        end, count, alerted = self._counts.get(key, (0.0, 0, False))
        if end <= now:
            self._counts = {k: v for k, v in self._counts.items() if v[0] > now}
            end, count, alerted = now + window, 0, False
        count += n
        alert = count >= most and not alerted
        self._counts[key] = (end, count, alerted or alert)
        if alert:
            logging.getLogger(LOGGER).error("ALERT %s", message)


class FileLog(TimedRotatingFileHandler):
    """`mcp.log`, a new one each day (UTC). Kept by age and not by number: a day without a line has no file."""

    def __init__(self, folder: str):
        super().__init__(os.path.join(folder, "mcp.log"), when="midnight", utc=True, backupCount=KEEP_DAYS, encoding="utf-8")
        formatter = logging.Formatter(FORMAT)
        # UTC, and FORMAT starts with the time: check_status.sh compares the start of each line with `date -u`
        formatter.converter = time.gmtime
        self.setFormatter(formatter)
        for old in self.getFilesToDelete():
            Path(old).unlink(missing_ok=True)  # another container may be starting too

    def getFilesToDelete(self) -> list[str]:
        oldest = (datetime.now(timezone.utc) - timedelta(days=KEEP_DAYS)).strftime("mcp.log.%Y-%m-%d")
        return [str(f) for f in Path(self.baseFilename).parent.glob("mcp.log.????-??-??") if f.name < oldest]


def start_logging(folder: str | None) -> None:
    """To the container's log and, with a folder, to its files. A folder that can't be written stops
    the start-up: a public service that keeps no log would be noticed too late."""
    logging.basicConfig(level=logging.INFO, format=FORMAT)
    if folder:
        try:
            logging.getLogger().addHandler(FileLog(folder))
        except OSError as e:
            raise ValueError(f"can't write the log in CS_MCP_LOG_DIR ({e.strerror})") from None
    logging.getLogger(LOGGER).addHandler(Watch())
