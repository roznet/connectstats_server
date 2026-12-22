"""Queue workers through a database outage, and queues whose process is gone.

Runs real `queuectl.php` and `runqueue.php` processes, next to the stack's own workers and apart
from them: their queue tables are copies in the main (dev) database, dropped at the end, and
their config comes from a temporary directory. They reach MySQL through a local TCP proxy;
closing it is the outage, so the database itself is never restarted.
"""

import os
import re
import select
import shutil
import signal
import socket
import subprocess
import tempfile
import threading
import time

from .config import Config
from .runner import TestSuite

PROJECT_ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
QUEUE_DIR = os.path.join(PROJECT_ROOT, "api", "queue")

QUEUE_COUNT = 5
QUEUE_TIMEOUT = 40          # seconds; the tests finish well before a stale heartbeat times out
FIRST_QUEUE_ID = 7_000_001  # never the id of one of the stack's own workers


class Proxy:
    """TCP proxy to MySQL. stop() refuses new connections and cuts the open ones."""

    def __init__(self, host: str, port: int = 3306):
        self.target = (host, port)
        self.port = 0
        self.listener: socket.socket | None = None
        self.pairs: list[tuple[socket.socket, socket.socket]] = []
        self.lock = threading.Lock()

    def start(self) -> None:
        self.listener = socket.socket()
        self.listener.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        self.listener.bind(("127.0.0.1", self.port))
        self.listener.listen(64)
        self.port = self.listener.getsockname()[1]
        threading.Thread(target=self._accept, args=(self.listener,), daemon=True).start()

    def stop(self) -> None:
        listener, self.listener = self.listener, None
        if listener:
            listener.shutdown(socket.SHUT_RDWR)  # wakes accept(), close() alone doesn't
            listener.close()
        with self.lock:
            pairs, self.pairs = self.pairs, []
        for pair in pairs:
            for s in pair:
                try:
                    s.shutdown(socket.SHUT_RDWR)
                except OSError:
                    pass

    def _accept(self, listener: socket.socket) -> None:
        while True:
            try:
                client, _ = listener.accept()
            except OSError:
                return
            try:
                server = socket.create_connection(self.target)
            except OSError:
                client.close()
                continue
            with self.lock:
                if self.listener is not listener:
                    client.close()
                    server.close()
                    return
                self.pairs.append((client, server))
            threading.Thread(target=self._pump, args=(client, server), daemon=True).start()

    @staticmethod
    def _pump(client: socket.socket, server: socket.socket) -> None:
        try:
            while True:
                for s in select.select([client, server], [], [])[0]:
                    data = s.recv(65536)
                    if not data:
                        return
                    (server if s is client else client).sendall(data)
        except (OSError, ValueError):
            pass
        finally:
            client.close()
            server.close()


class QueueSandbox:
    def __init__(self, config: Config):
        self.config = config
        self.proxy = Proxy(config.db_host)
        self.tmp = tempfile.mkdtemp(prefix="cs_queue_test_")
        self.log_dir = os.path.join(self.tmp, "log")

    def __enter__(self) -> "QueueSandbox":
        os.mkdir(self.log_dir)
        self.proxy.start()
        with self.config.db_connection() as conn:
            cursor = conn.cursor()
            for table in ("tasks", "queues"):
                cursor.execute(f"DROP TABLE IF EXISTS `{table}`")
                cursor.execute(f"CREATE TABLE `{table}` LIKE `{self.config.db_queue}`.`{table}`")
            cursor.execute(f"ALTER TABLE queues AUTO_INCREMENT = {FIRST_QUEUE_ID}")
        with open(os.path.join(self.tmp, "config.php"), "w") as f:
            f.write(f"""<?php $api_config = array(
                'db_host' => '127.0.0.1', 'db_username' => '{self.config.db_username}',
                'db_password' => '{self.config.db_password}',
                'database' => '{self.config.database}', 'db_queue' => '{self.config.database}',
                'log' => '{self.log_dir}', 'queue_count' => {QUEUE_COUNT}, 'queue_sleep' => 1,
                'queue_timeout' => {QUEUE_TIMEOUT} );""")
        # Through the environment and not `php -d`: the workers queuectl starts need it too
        with open(os.path.join(self.tmp, "queue_test.ini"), "w") as f:
            f.write(f'include_path = "{self.tmp}:."\nmysqli.default_port = {self.proxy.port}\n')
        self.env = dict(os.environ, PHP_INI_SCAN_DIR=f"{os.environ.get('PHP_INI_SCAN_DIR', '')}:{self.tmp}")
        return self

    def __exit__(self, *exc) -> None:
        for pid in self.processes().values():
            _kill(pid)
        self.proxy.stop()
        with self.config.db_connection() as conn:
            conn.cursor().execute("DROP TABLE IF EXISTS `tasks`, `queues`")
        shutil.rmtree(self.tmp, ignore_errors=True)

    def queuectl(self, *args: str) -> tuple[str, float]:
        """Output and duration; the exit code goes to self.exit_code. The workers it starts write to their own log, not to this pipe."""
        start = time.monotonic()
        r = subprocess.run(["php", "queuectl.php", *args], cwd=QUEUE_DIR, env=self.env,
                           capture_output=True, text=True, timeout=QUEUE_TIMEOUT * 4)
        self.exit_code = r.returncode
        return r.stdout + r.stderr, time.monotonic() - start

    def rows(self, query: str) -> list:
        with self.config.db_connection() as conn:
            cursor = conn.cursor()
            cursor.execute(query)
            return cursor.fetchall()

    def execute(self, query: str) -> int:
        with self.config.db_connection() as conn:
            cursor = conn.cursor()
            cursor.execute(query)
            conn.commit()
            return cursor.lastrowid

    @staticmethod
    def processes() -> dict[int, int]:
        """queue_id -> pid of this test's workers."""
        out = subprocess.run(["/bin/ps", "ax", "-o", "pid,command"], capture_output=True, text=True).stdout
        found = re.findall(r"^ *(\d+) +\S*php runqueue\.php (\d+)$", out, re.M)
        return {int(q): int(p) for p, q in found if int(q) >= FIRST_QUEUE_ID}

    def alive(self) -> dict[int, int]:
        """queue_index -> pid, for the queues recorded as running with a live process."""
        processes = self.processes()
        rows = self.rows("SELECT queue_index, queue_id, queue_pid FROM queues WHERE status = 'running' "
                         f"AND heartbeat_ts > NOW() - INTERVAL {QUEUE_TIMEOUT} SECOND")
        return {index: pid for index, queue_id, pid in rows if processes.get(queue_id) == pid}

    def all_alive(self, wait: float = 15) -> bool:
        return _wait(lambda: len(self.alive()) == QUEUE_COUNT and len(self.processes()) == QUEUE_COUNT, wait)

    def add_task(self, command: str) -> int:
        return self.execute(f"INSERT INTO tasks (task_command, task_cwd) VALUES ('{command}', '/tmp')")

    def finished(self, task_id: int, wait: float = 15) -> bool:
        return _wait(lambda: self.rows(f"SELECT 1 FROM tasks WHERE task_id = {task_id} AND exec_status = 0 "
                                       "AND finished_ts IS NOT NULL"), wait)

    def logs(self) -> str:
        text = ""
        for name in sorted(os.listdir(self.log_dir)):
            if name.startswith("queue_"):
                with open(os.path.join(self.log_dir, name)) as f:
                    text += f.read()
        return text


def _wait(condition, seconds: float) -> bool:
    deadline = time.monotonic() + seconds
    while not condition():
        if time.monotonic() > deadline:
            return False
        time.sleep(0.25)
    return True


def _kill(pid: int) -> None:
    try:
        os.kill(pid, signal.SIGKILL)
    except ProcessLookupError:
        pass


def _kill_workers(sandbox: QueueSandbox) -> None:
    """The container is gone: no process left, the rows as they were."""
    for pid in sandbox.processes().values():
        _kill(pid)
    _wait(lambda: not sandbox.processes(), 5)


def run(config: Config, suite: TestSuite) -> None:
    if not config.db_queue or config.db_queue == config.database:
        suite.start_test("queue outage tests")
        suite.check(False, "queue outage tests", "need a queue database apart from the main one")
        return
    with QueueSandbox(config) as sandbox:
        _test_outage(sandbox, suite)
        _test_dead_queues(sandbox, suite)
        _test_unrelated_pid(sandbox, suite)


def _test_outage(sandbox: QueueSandbox, suite: TestSuite) -> None:
    sandbox.queuectl("start")
    suite.start_test("queue: all workers start")
    suite.check(sandbox.all_alive(), "queue: all workers start", f"alive={sandbox.alive()} {sandbox.logs()[-1500:]}")
    before = sandbox.alive()

    # One task is running when the database goes away and ends before it is back
    marker = os.path.join(sandbox.tmp, "runs")
    task_id = sandbox.add_task(f"echo run >> {marker}; sleep 3")
    _wait(lambda: os.path.exists(marker), 10)
    sandbox.proxy.stop()
    time.sleep(6)
    during = len(sandbox.processes())
    sandbox.queuectl("stop")
    stop_exit_code = sandbox.exit_code
    sandbox.proxy.start()

    # The worker container's shutdown asks again until the stop is recorded
    name = "queue: stop reports that it couldn't reach the database"
    suite.start_test(name)
    suite.check(stop_exit_code != 0, name)

    name = "queue: workers survive a database outage"
    suite.start_test(name)
    back = _wait(lambda: sandbox.logs().count("database back after") == QUEUE_COUNT, 15)
    logs = sandbox.logs()
    suite.check(back and during == QUEUE_COUNT and sandbox.alive() == before and "PHP Fatal" not in logs,
                name, f"during={during} before={before} after={sandbox.alive()} {logs[-1500:]}")

    name = "queue: an outage is logged once per worker"
    suite.start_test(name)
    suite.check(logs.count("database failed") == QUEUE_COUNT, name, logs[-1500:])

    name = "queue: task that ended during the outage is finished, run once"
    suite.start_test(name)
    done = sandbox.finished(task_id)
    with open(marker) as f:
        runs = f.read().count("run")
    suite.check(done and runs == 1, name, f"done={done} runs={runs}")

    name = "queue: tasks run after the outage on every queue"
    suite.start_test(name)
    tasks = [sandbox.add_task("true") for _ in range(QUEUE_COUNT)]
    suite.check(all(sandbox.finished(t) for t in tasks), name)


def _test_dead_queues(sandbox: QueueSandbox, suite: TestSuite) -> None:
    for status in ("running", "stop"):
        name = f"queue: '{status}' queues without a process restart at once"
        suite.start_test(name)
        sandbox.all_alive()
        _kill_workers(sandbox)
        sandbox.execute(f"UPDATE queues SET status = '{status}' WHERE status = 'running'")
        out, seconds = sandbox.queuectl("start")
        ok = sandbox.all_alive()
        suite.check(ok and "Wait for Queue" not in out and seconds < 10, name,
                    f"alive={sandbox.alive()} seconds={seconds:.0f} {out[-1500:]}")

    name = "queue: stop marks queues without a process dead"
    suite.start_test(name)
    _kill_workers(sandbox)
    sandbox.queuectl("stop")
    rows = sandbox.rows("SELECT status, COUNT(*), COUNT(queue_pid) FROM queues GROUP BY status")
    suite.check(rows == [("dead:gone", QUEUE_COUNT, 0)], name, f"got {rows}")

    name = "queue: start after that, then a stop of live workers"
    suite.start_test(name)
    out, _ = sandbox.queuectl("start")
    started = sandbox.all_alive()
    sandbox.queuectl("stop")
    stopped = _wait(lambda: not sandbox.processes(), 10)
    rows = sandbox.rows("SELECT COUNT(*) FROM queues WHERE status = 'dead:stopped'")
    suite.check(started and stopped and rows[0][0] == QUEUE_COUNT and "Wait for Queue" not in out,
                name, f"started={started} stopped={stopped} rows={rows} {out[-1500:]}")

    # A replacement can have its first heartbeat in the same second as the dead queue's last one
    name = "queue: stop picks the newest queue when heartbeats are equal"
    suite.start_test(name)
    _wait(lambda: not sandbox.processes(), 10)
    sandbox.execute("DELETE FROM queues")
    for status in ("dead:gone", "running"):
        for index in range(QUEUE_COUNT):
            sandbox.execute("INSERT INTO queues (queue_index, status, heartbeat_ts) "
                            f"VALUES ({index}, '{status}', DATE(NOW()))")
    sandbox.queuectl("stop")
    rows = sandbox.rows("SELECT status, COUNT(*) FROM queues GROUP BY status")
    suite.check(rows == [("dead:gone", 2 * QUEUE_COUNT)], name, f"got {rows}")

    name = "queue: a worker marked dead by another container exits"
    suite.start_test(name)
    sandbox.queuectl("start")
    started = sandbox.all_alive()
    sandbox.execute("UPDATE queues SET status = 'dead:gone', queue_pid = NULL WHERE status = 'running'")
    suite.check(started and _wait(lambda: not sandbox.processes(), 10), name, f"processes={sandbox.processes()}")


def _test_unrelated_pid(sandbox: QueueSandbox, suite: TestSuite) -> None:
    """A PID left by a previous container is another process in this one."""
    for name, command, status, age in (("a timed out queue", "start", "running", QUEUE_TIMEOUT + 60),
                                       ("a queue told to stop", "start", "stop", 0),
                                       ("kill", "kill", "running", 0)):
        name = f"queue: unrelated process with the queue's PID survives {name}"
        suite.start_test(name)
        _kill_workers(sandbox)
        bystander = subprocess.Popen(["sleep", "300"])
        try:
            sandbox.execute("DELETE FROM queues")
            for index in range(QUEUE_COUNT):
                sandbox.execute("INSERT INTO queues (queue_index, queue_pid, status, heartbeat_ts) VALUES "
                                f"({index}, {bystander.pid}, '{status}', NOW() - INTERVAL {age} SECOND)")
            out, _ = sandbox.queuectl(command)
            ok = sandbox.all_alive() if command == "start" else \
                sandbox.rows("SELECT COUNT(*) FROM queues WHERE status = 'dead:killed'")[0][0] == QUEUE_COUNT
            time.sleep(0.5)
            suite.check(ok and bystander.poll() is None, name,
                        f"ok={ok} bystander={bystander.poll()} {out[-1500:]}")
        finally:
            bystander.kill()
            bystander.wait()

    name = "queue: kill stops the live workers"
    suite.start_test(name)
    sandbox.queuectl("start")
    started = sandbox.all_alive()
    sandbox.queuectl("kill")
    suite.check(started and not sandbox.processes(), name, f"started={started} processes={sandbox.processes()}")
