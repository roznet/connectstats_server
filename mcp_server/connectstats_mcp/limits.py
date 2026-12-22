"""Rate limits, in memory: one process serves everything, and a restart may forget them."""

from __future__ import annotations

import ipaddress
import threading
import time
from collections.abc import Callable, Iterator
from contextlib import contextmanager

Network = ipaddress.IPv4Network | ipaddress.IPv6Network


class RateLimiter:
    """At most `limit` hits per `window` seconds for a name and a key, in fixed windows.

    Each name has its own table: filling one (sign-ins, from many addresses) doesn't close the
    others (the token requests of those already connected)."""

    MAX_KEYS = 20000  # per name

    def __init__(self, clock: Callable[[], float] = time.monotonic):
        self._clock = clock
        self._hits: dict[str, dict[str, tuple[float, int]]] = {}  # name -> key -> (end of the window, hits)
        self._lock = threading.Lock()

    def hit(self, name: str, key: str, limit: int, window: float) -> bool:
        """Count one. False: over the limit, refuse."""
        now = self._clock()
        with self._lock:
            table = self._hits.setdefault(name, {})
            end, hits = table.get(key, (0.0, 0))
            if end <= now:
                end, hits = now + window, 0
                if key not in table and len(table) >= self.MAX_KEYS:
                    table = self._hits[name] = {k: v for k, v in table.items() if v[0] > now}
                    if len(table) >= self.MAX_KEYS:
                        return False  # too many addresses at once: closed, not unlimited
            table[key] = (end, hits + 1)
            return hits < limit

    def over(self, name: str, key: str, limit: int) -> bool:
        """Whether the limit was reached, without counting."""
        with self._lock:
            end, hits = self._hits.get(name, {}).get(key, (0.0, 0))
            return end > self._clock() and hits >= limit


class Busy(Exception):
    pass


class Parallel:
    """At most `most` at once for a key; the next ones wait their turn, a few and not for long.

    Claude asks several things at once, so waiting is better than refusing. But those that wait
    hold a thread, so one user can't have many of them either."""

    def __init__(self, most: int, waiting: int, wait: float):
        self._most, self._waiting, self._wait = most, waiting, wait
        self._keys: dict[str, tuple[int, int]] = {}  # running, waiting
        self._changed = threading.Condition()

    def _add(self, key: str, running: int, waiting: int) -> None:
        r, w = self._keys.get(key, (0, 0))
        self._keys[key] = (r + running, w + waiting)
        if self._keys[key] == (0, 0):
            del self._keys[key]

    @contextmanager
    def one(self, key: str) -> Iterator[None]:
        """Raises Busy when there is no turn for this one."""
        def free() -> bool:
            return self._keys.get(key, (0, 0))[0] < self._most

        with self._changed:
            if not free():
                if self._keys[key][1] >= self._waiting:
                    raise Busy
                self._add(key, 0, 1)
                try:
                    if not self._changed.wait_for(free, self._wait):
                        raise Busy
                finally:
                    self._add(key, 0, -1)
            self._add(key, 1, 0)
        try:
            yield
        finally:
            with self._changed:
                self._add(key, -1, 0)
                self._changed.notify_all()


def parse_networks(value: str | None) -> tuple[Network, ...]:
    """`CS_MCP_TRUSTED_PROXIES`: addresses or networks, comma-separated. Raises on a typo."""
    return tuple(ipaddress.ip_network(v.strip()) for v in (value or "").split(",") if v.strip())


def client_address(peer: str | None, forwarded: list[str], proxies: tuple[Network, ...]) -> str:
    """The caller's address: the connection's, or what our own proxy says when it comes through it.

    `X-Forwarded-For` can be sent by anyone, so it's only read from a configured proxy, from the
    right, up to the first address that isn't one of ours. An IPv6 caller is its /64: it owns them all.
    """
    def parse(value: str):
        try:
            ip = ipaddress.ip_address(value.strip())
        except ValueError:
            return None
        return getattr(ip, "ipv4_mapped", None) or ip

    def trusted(ip) -> bool:
        return any(ip.version == n.version and ip in n for n in proxies)

    ip = parse(peer or "")
    if ip is None:
        return "unknown"
    hops = [h for line in forwarded for h in line.split(",")]
    while trusted(ip) and hops:
        hop = parse(hops.pop())
        if hop is None:
            break
        ip = hop
    return str(ipaddress.ip_network((ip, 64), strict=False)) if ip.version == 6 else str(ip)
