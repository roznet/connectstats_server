"""`stack.py test mcp-public`: goes public as a server would (docker-compose.mcp-public.yml), on this
worktree's stack, and checks what only shows with real networks and a real Caddy."""
from __future__ import annotations

import json
import os
import subprocess
import time
import zlib
from pathlib import Path

REPO = Path(__file__).resolve().parents[2]
FILES = ("docker-compose.yml", "docker-compose.dev.yml", "docker-compose.mcp.yml", "docker-compose.prod.yml",
         "docker-compose.mcp-public.yml", "scripts/ops/mcp_public_test.yml")
URL = "https://mcp.internal"
CA = "/tmp/caddy-root.crt"
HEALTH = "http://127.0.0.1/prod/api/status/api"

# From inside the MCP container: what it can open a connection to
REACH = """
import json, socket, sys
from concurrent.futures import ThreadPoolExecutor
def reach(target):
    host, port = target.rsplit(":", 1)
    try:
        socket.create_connection((host, int(port)), 3).close()
        return True
    except OSError:
        return False
targets = json.loads(sys.argv[1])
with ThreadPoolExecutor(20) as pool:
    print(json.dumps(dict(zip(targets, pool.map(reach, targets)))))
"""

# In the `tests` container: test_mcp.py's own browser and phone, but over HTTPS through Caddy
SIGN_IN = """
import json, urllib3
from connectstats_test import test_mcp as t
from connectstats_test.client import ConnectStatsClient
from connectstats_test.config import Config
from connectstats_test.runner import TestSuite
config = Config.from_php_config("/etc/connectstats/config.php")
s = t.Stack(ConnectStatsClient(config, "http://app/prod"), config, TestSuite("mcp-public"))
s.pool = urllib3.PoolManager(retries=False, timeout=30, ca_certs="/tmp/root.crt")
try:
    t._users(s)
    b, tokens = t.connect(s)
    print(json.dumps({"cookie": b.cookie.split("=")[0], "call": s.call(tokens["access_token"])[0],
                      "refresh": b.refresh(tokens["refresh_token"]).status}))
finally:
    t._delete(s)
"""


class Public:
    def __init__(self, project: str):
        # Stacks of other worktrees may run at the same time: a network of its own for each
        net = f"172.31.{zlib.crc32(project.encode()) % 250}"
        self.project, self.failed, self.began = project, 0, time.monotonic()
        self.env = {**os.environ, "COMPOSE_FILE": ":".join(FILES), "MCP_HOST": "mcp.internal", "SITE_ADDRESSES": "app.internal",
                    "MCP_WEB_SUBNET": f"{net}.0/28", "MCP_WEB_RANGE": f"{net}.8/29", "MCP_CADDY_IP": f"{net}.2"}

    def compose(self, *args: str, stdin: str = "") -> subprocess.CompletedProcess:
        return subprocess.run(["docker", "compose", *args], cwd=REPO, env=self.env, input=stdin, capture_output=True, text=True)

    def check(self, name: str, ok: bool, detail: object = "") -> None:
        self.failed += not ok
        print(f"  {time.monotonic() - self.began:4.0f}s {'ok  ' if ok else 'FAIL'} {name}" + ("" if ok else f": {str(detail).strip()[-600:]}"), flush=True)

    def curl(self, path: str, *args: str) -> tuple[str, str]:
        """(status, body), from the worker: another container, through Caddy's own certificate."""
        r = self.compose("exec", "-T", "worker", "curl", "-s", "-m", "30", "--cacert", CA, "-w", "\n%{http_code}", *args, URL + path)
        body, _, status = r.stdout.rpartition("\n")
        return status, body

    def status_check(self) -> subprocess.CompletedProcess:
        return self.compose("exec", "-T", "-e", f"CURL_CA_BUNDLE={CA}", "-e", "CHECK_BASE_URL=http://app/prod", "worker",
                            "connectstats-check-status")

    def ids(self, *services: str) -> list[str]:
        return [self.compose("ps", "-q", s).stdout.strip() for s in services]

    def run(self) -> int:
        try:
            self.start()
            self.networks()
            self.caddy()
            self.sign_in()
            self.logs_and_alerts()
            self.off_switch()
        finally:
            self.back()
        print(f"mcp-public: {'all passed' if not self.failed else f'{self.failed} FAILED'}")
        return 1 if self.failed else 0

    def start(self) -> None:
        # The status check's account; the service of `test mcp`; and don't wait for the queue to stop
        self.compose("exec", "-T", "-w", "/var/www/html/prod/api/connectstats", "worker", "php", "smoke_account.php", "--execute")
        self.compose("rm", "-sf", "mcp", "fit-reader")
        self.compose("kill", "worker")
        r = self.compose("up", "-d", "--no-build", "--wait")
        self.check("db, app, worker and caddy start with the new networks", r.returncode == 0, r.stderr)
        self.check("a plain `up` starts neither the MCP service nor its FIT reader", self.ids("mcp", "fit-reader") == ["", ""], self.compose("ps").stdout)
        before = self.ids("db", "app", "worker", "caddy")
        r = self.compose("up", "-d", "--no-build", "--no-deps", "--wait", "fit-reader", "mcp")
        self.check("the MCP service and its FIT reader start", r.returncode == 0, r.stderr + self.compose("logs", "--tail", "20", "mcp", "fit-reader").stdout)
        self.check("starting it recreates nothing else", self.ids("db", "app", "worker", "caddy") == before)
        for _ in range(20):
            root = self.compose("exec", "-T", "caddy", "cat", "/data/caddy/pki/authorities/local/root.crt").stdout
            if root:
                break
            time.sleep(1)
        self.root = root
        self.compose("exec", "-T", "worker", "sh", "-c", f"cat > {CA}", stdin=root)

    def networks(self) -> None:
        def addresses(service: str) -> dict[str, dict]:
            return json.loads(subprocess.run(["docker", "inspect", "-f", "{{json .NetworkSettings.Networks}}", self.ids(service)[0]],
                                             capture_output=True, text=True).stdout)
        app, worker = (addresses(s)[f"{self.project}_default"] for s in ("app", "worker"))
        mcp = addresses("mcp")
        self.check("the MCP service is on its three networks only", set(mcp) == {f"{self.project}_mcp-{n}" for n in ("db", "web", "fit")}, mcp)
        reader = addresses("fit-reader")
        self.check("the FIT reader is on the default network and theirs", set(reader) == {f"{self.project}_default", f"{self.project}_mcp-fit"}, reader)
        # Not the reader's address on the default network, and no other port of it
        closed = [f"{reader[f'{self.project}_default']['IPAddress']}:8091", "fit-reader:80", f"{app['IPAddress']}:80", "app:80", f"{worker['IPAddress']}:80", "1.1.1.1:443", "example.com:443",
                  *(f"{n['IPAddress'].rsplit('.', 1)[0]}.1:{port}" for n in mcp.values() for port in (22, 80)),
                  f"{app['Gateway']}:22", f"{app['Gateway']}:80"]
        r = self.compose("exec", "-T", "mcp", "python", "-c", REACH, json.dumps(["db:3306", "fit-reader:8091", *closed]))
        reached = json.loads(r.stdout or "{}")
        self.check("it reaches MySQL and the FIT reader", reached.get("db:3306") is True and reached.get("fit-reader:8091") is True, r.stderr or reached)
        self.check("it reaches neither app, worker, the server nor the internet", bool(reached) and not any(reached[t] for t in closed), reached)
        r = self.compose("exec", "-T", "worker", "curl", "-s", "-m", "5", "http://mcp:8090/health")
        self.check("nobody but Caddy reaches it", r.returncode != 0, r.stdout)
        ports = [json.loads(subprocess.run(["docker", "inspect", "-f", "{{json .HostConfig.PortBindings}}", container],
                                           capture_output=True, text=True).stdout) for container in self.ids("mcp", "fit-reader")]
        self.check("no port on the host", len(ports) == 2 and not any(ports), ports)

    def caddy(self) -> None:
        status, body = self.curl("/.well-known/oauth-authorization-server")
        self.check("metadata through Caddy, with the public address", status == "200" and json.loads(body)["issuer"] == URL, (status, body))
        self.check("resource metadata", self.curl("/.well-known/oauth-protected-resource/mcp")[0] == "200")
        self.check("/mcp without a token is 401", self.curl("/mcp", "-X", "POST", "-d", "{}")[0] == "401")
        for path in ("/health", "/", "/prod/api/status/api", "/mcp/other"):
            self.check(f"{path} isn't there", self.curl(path)[0] == "404", self.curl(path))
        status, _ = self.curl("/mcp", "-X", "POST", "-H", "Content-Type: application/json", "-d", '{"a":"' + "x" * 110_000 + '"}')
        self.check("a body the service accepts passes", status == "401", status)
        r = self.compose("exec", "-T", "worker", "sh", "-c", "head -c 300000 /dev/zero | tr '\\0' a | curl -s -o /dev/null -w '%{http_code}' "
                         f"--cacert {CA} --data-binary @- {URL}/mcp")
        self.check("a larger one is refused", r.stdout == "413", r.stdout)
        # A caller that says it's someone else: the log must have its real address
        self.curl("/authorize?client_id=nobody&state=SECRETSTATE&code=SECRETCODE", "-H", "X-Forwarded-For: 203.0.113.9")

    def sign_in(self) -> None:
        # Its container gets the variables of docker-compose.dev.yml, for the local address: ours here
        r = self.compose("run", "--rm", "-T", "--no-deps", "-e", f"CS_MCP_PUBLIC_URL={URL}", "-e", f"CS_MCP_TEST_ADDRESS={URL}",
                         "--entrypoint", "sh", "tests", "-c", 'cat > /tmp/root.crt && exec python3 -c "$0"', SIGN_IN, stdin=self.root)
        try:
            got = json.loads(r.stdout.strip().splitlines()[-1])
        except (ValueError, IndexError):
            got = {}
        self.check("a sign-in from pairing code to a tool's answer, then a refresh",
                   got == {"cookie": "__Host-csmcp_login", "call": 200, "refresh": 200}, got or r.stdout + r.stderr)

    def logs_and_alerts(self) -> None:
        log = self.compose("exec", "-T", "worker", "cat", "/var/www/mcp-log/mcp.log").stdout
        self.check("the refusal is in the log file, read by the worker", "sign-in refused from" in log, log)
        self.check("with the caller's address, not the one it claimed", "203.0.113.9" not in log and "from 172.31." not in log, log)
        self.check("the worker can't change that log", self.compose("exec", "-T", "worker", "sh", "-c", "echo x >> /var/www/mcp-log/mcp.log").returncode != 0)
        r = self.status_check()
        # Only what it says about the service: test data left by `full` can fail its other checks
        self.check("status check: nothing to say about it", "MCP service" not in r.stdout and "health " in r.stdout, r.stdout + r.stderr)
        self.compose("exec", "-T", "mcp", "sh", "-c", "echo \"$(date -u '+%F %T'),000 ERROR test: ALERT made up\" >> /var/log/mcp/mcp.log")
        r = self.status_check()
        self.check("status check: shows an alert", r.returncode == 1 and "ALERT made up" in r.stdout, r.stdout)
        self.compose("exec", "-T", "mcp", "sh", "-c", "sed 's/^20../2020/' /var/log/mcp/mcp.log > /tmp/l; cat /tmp/l > /var/log/mcp/mcp.log")
        r = self.status_check()
        self.check("status check: forgets it after a day", "MCP service" not in r.stdout and "health " in r.stdout, r.stdout)

    def off_switch(self) -> None:
        r = self.compose("stop", "mcp")
        self.check("off", r.returncode == 0, r.stderr)
        status, _ = self.curl("/authorize?state=SECRETSTATE&code=SECRETCODE")
        self.check("off: 503, so clients keep their tokens", status == "503", status)
        r = self.compose("exec", "-T", "app", "curl", "-s", "-o", "/dev/null", "-w", "%{http_code}", HEALTH)
        self.check("off: the app answers as before", r.stdout == "200", r.stdout + r.stderr)
        self.compose("up", "-d", "--no-build", "--wait", "db", "app", "worker", "caddy")
        self.check("off: a deploy of the others leaves it off", "mcp" not in self.compose("ps", "--services").stdout.split())
        self.check("off: the status check says so", "MCP service" in self.status_check().stdout)
        logs = self.compose("logs", "--no-log-prefix", "caddy", "mcp").stdout
        self.check("no sign-in query in any log, errors included", "/authorize" in logs and "SECRET" not in logs,
                   [line for line in logs.splitlines() if "SECRET" in line])
        r = self.compose("up", "-d", "--no-build", "--no-deps", "--wait", "mcp")
        self.check("on again", r.returncode == 0 and self.curl("/mcp", "-X", "POST", "-d", "{}")[0] == "401", r.stderr)

    def back(self) -> None:
        """The ordinary stack again."""
        self.compose("kill", "worker")
        self.compose("rm", "-sf", "mcp", "fit-reader", "caddy")
        subprocess.run(["docker", "compose", "up", "-d", "--wait"], cwd=REPO, capture_output=True)
        subprocess.run(["docker", "network", "rm", f"{self.project}_mcp-db", f"{self.project}_mcp-web", f"{self.project}_mcp-fit"], capture_output=True)
