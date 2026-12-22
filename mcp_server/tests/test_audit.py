"""The log files, the alerts and the limits on parallel calls and answers."""

import logging
import threading
import time
from datetime import datetime, timedelta, timezone

import pytest
from mcp.server.mcpserver.exceptions import ToolError

from connectstats_mcp import audit, server
from connectstats_mcp.limits import Busy, Parallel
from connectstats_mcp.server import Caller, build_server


@pytest.fixture
def watch(caplog):
    now = [0.0]
    handler = audit.Watch(clock=lambda: now[0])
    log = logging.getLogger(audit.LOGGER)
    log.addHandler(handler)
    caplog.set_level(logging.INFO)
    yield log, now, lambda: [r.getMessage() for r in caplog.records if r.getMessage().startswith("ALERT")]
    log.removeHandler(handler)


def test_one_alert_per_window(watch):
    log, now, alerts = watch
    for _ in range(9):
        log.warning("wrong", extra=audit.WRONG_CODE)
    assert alerts() == []
    for _ in range(20):
        log.warning("wrong", extra=audit.WRONG_CODE)
    assert alerts() == ["ALERT 10 wrong pairing codes in an hour"]
    now[0] = 3601
    for _ in range(9):
        log.warning("wrong", extra=audit.WRONG_CODE)
    assert len(alerts()) == 1
    log.warning("wrong", extra=audit.WRONG_CODE)
    assert len(alerts()) == 2


def test_volume_is_per_connection(watch):
    log, _, alerts = watch
    log.info("a", extra=audit.answered(1, audit.BYTES - 1))
    log.info("a", extra=audit.answered(2, audit.BYTES - 1))
    log.info("a", extra=audit.answered(None, audit.BYTES * 2))  # stdio
    assert alerts() == []
    log.info("a", extra=audit.answered(2, 1))
    assert alerts() == ["ALERT connection 2: 50 MB in a day"]


def test_files_are_kept_90_days(tmp_path):
    today = datetime.now(timezone.utc)
    names = {d: f"mcp.log.{today - timedelta(days=d):%Y-%m-%d}" for d in (1, 90, 91, 400)}
    for name in (*names.values(), "other.log.2020-01-01"):
        (tmp_path / name).write_text("x")
    handler = audit.FileLog(str(tmp_path))
    handler.emit(logging.LogRecord("a", logging.INFO, "", 0, "hello", (), None))
    handler.close()
    assert {f.name for f in tmp_path.iterdir()} == {"mcp.log", names[1], names[90], "other.log.2020-01-01"}
    line = (tmp_path / "mcp.log").read_text()
    # check_status.sh compares the start of the line with a UTC time
    assert abs((datetime.strptime(line[:19], "%Y-%m-%d %H:%M:%S") - today.replace(tzinfo=None)).total_seconds()) < 5


def test_old_file_already_gone(tmp_path, monkeypatch):
    """Two containers starting at once: the other one deleted it first."""
    monkeypatch.setattr(audit.FileLog, "getFilesToDelete", lambda self: [str(tmp_path / "mcp.log.2020-01-01")])
    audit.FileLog(str(tmp_path)).close()


def test_no_log_no_service(tmp_path):
    with pytest.raises(ValueError, match="CS_MCP_LOG_DIR"):
        audit.start_logging(str(tmp_path / "missing"))


def test_parallel_waits_then_refuses():
    turns, release, started = Parallel(1, waiting=1, wait=5), threading.Event(), threading.Event()
    done = []

    def work(name):
        with turns.one("user"):
            started.set()
            release.wait(5)
            done.append(name)

    first = threading.Thread(target=work, args=("first",))
    first.start()
    started.wait(5)
    second = threading.Thread(target=work, args=("second",))
    second.start()
    while turns._keys["user"][1] == 0:
        time.sleep(0.01)
    with pytest.raises(Busy):  # one runs, one waits
        turns.one("user").__enter__()
    with turns.one("another user"):
        pass
    release.set()
    first.join(5), second.join(5)
    assert done == ["first", "second"] and turns._keys == {}


def test_parallel_gives_up():
    turns = Parallel(1, waiting=5, wait=0.05)
    with turns.one("user"), pytest.raises(Busy):
        turns.one("user").__enter__()
    assert turns._keys == {}


def tool(store, monkeypatch, connection_id=1):
    """list_activities as a signed-in caller would get it."""
    monkeypatch.setattr(server, "caller_from_token", lambda: Caller(1, frozenset(server.SCOPES), connection_id=connection_id))
    return build_server(store)._tool_manager.get_tool("list_activities").fn


def test_answer_too_large(store, monkeypatch):
    monkeypatch.setattr(server, "MAX_ANSWER", 10)
    with pytest.raises(ToolError, match="too large"):
        tool(store, monkeypatch)()


def test_calls_per_connection(store, monkeypatch):
    monkeypatch.setattr(server, "CONNECTION_CALLS", (2, 60))
    call = tool(store, monkeypatch)
    call(), call()
    with pytest.raises(ToolError, match="Too many calls"):
        call()
