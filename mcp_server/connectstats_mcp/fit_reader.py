"""The `fit-reader` service (docker/fit-reader/, designs/mcp-tools.md): a FIT file's laps, splits
and sets. This service never gets the storage's keys, so it asks for a parsed file."""

from __future__ import annotations

import http.client
import json
import logging
import urllib.error
import urllib.request
from dataclasses import dataclass, field
from typing import Any, Protocol
from urllib.parse import urlencode

from .audit import FAILURE

log = logging.getLogger("connectstats_mcp.audit")

TIMEOUT = 25  # seconds. The reader gives up on the storage and on the parser after 10 each
MAX_BYTES = 10_000_000
UNAVAILABLE = "unavailable"


@dataclass(frozen=True)
class FitFile:
    status: str  # "ok", or why there is nothing to read: see NOT_READ in detail.py
    messages: dict[str, list[dict[str, Any]]] = field(default_factory=dict)


class Reader(Protocol):
    def read(self, cs_user_id: int, file_id: int) -> FitFile: ...


class NoReader:
    """Where the service isn't set up (sample data, no secret)."""

    def read(self, cs_user_id: int, file_id: int) -> FitFile:
        return FitFile(UNAVAILABLE)


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    """The secret goes to the reader and nowhere else."""

    def redirect_request(self, *args: Any) -> None:
        return None


class FitReader:
    def __init__(self, url: str, secret: str):
        self._url, self._secret = url.rstrip("/"), secret
        # No proxy from the environment: the reader is next door
        self._opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), _NoRedirect())

    def read(self, cs_user_id: int, file_id: int) -> FitFile:
        """`cs_user_id` comes from the token. The reader checks that the file is this user's."""
        request = urllib.request.Request(f"{self._url}/fit?{urlencode({'file_id': file_id, 'cs_user_id': cs_user_id})}",
                                         headers={"X-Fit-Reader-Secret": self._secret})
        try:
            with self._opener.open(request, timeout=TIMEOUT) as response:
                body = response.read(MAX_BYTES + 1)
            if len(body) > MAX_BYTES:
                raise ValueError("answer too large")
            answer = json.loads(body)
            status, messages = answer["status"], answer.get("messages") or {}
            return FitFile(str(status), {str(name): [m for m in found if isinstance(m, dict)] for name, found in messages.items()})
        except (OSError, http.client.HTTPException, ValueError, KeyError, TypeError, AttributeError) as e:
            why = f"HTTP {e.code}" if isinstance(e, urllib.error.HTTPError) else type(e).__name__
            log.error("fit-reader: failed, %s", why, extra=FAILURE)
            return FitFile(UNAVAILABLE)
