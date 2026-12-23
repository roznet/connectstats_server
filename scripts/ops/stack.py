#!/usr/bin/env python3
"""A local Docker stack for this checkout, so parallel worktrees don't share one.

    stack.py up              create .env if needed, build, start, wait until healthy
    stack.py test [MODE]     up, then setup/test.py MODE (default: full; DESTRUCTIVE, local DB)
    stack.py test mcp        up, with the MCP service and its MySQL users, then setup/test.py mcp
    stack.py test mcp-public up, then the MCP service behind Caddy on its own networks, as on a server
    stack.py down            remove this worktree's containers, volumes, images and data/

docker-compose.yml fixes the project name to `connectstats`: a plain `docker compose up` in
a worktree takes over the main checkout's containers and remounts them on the worktree's
code. Here a git worktree gets a .env with its own COMPOSE_PROJECT_NAME, IMAGE_TAG and free
ports. After `up`, plain `docker compose ...` in that directory uses the worktree's stack.

In the main checkout, `up` and `test` use the ordinary stack (.env, or .env.sample copied)
and `down` refuses. Exit code: that of the command that failed, 2 for a refusal.
"""
from __future__ import annotations

import argparse
import os
import re
import shutil
import socket
import subprocess
import sys
from pathlib import Path

REPO = Path(__file__).resolve().parents[2]
ENV = REPO / ".env"


def git(*args: str) -> str:
    return subprocess.run(["git", *args], cwd=REPO, capture_output=True, text=True,
                          check=True).stdout.strip()


def is_worktree() -> bool:
    return (REPO / git("rev-parse", "--git-dir")).resolve() != \
           (REPO / git("rev-parse", "--git-common-dir")).resolve()


def slug(name: str) -> str:
    return re.sub(r"[^a-z0-9]+", "-", name.lower()).strip("-")[:40] or "worktree"


def read_env(text: str) -> dict[str, str]:
    return dict(re.findall(r"^([A-Z_]+)=(.*)$", text, re.M))


def free_port(start: int) -> int:
    for port in range(start, start + 200):
        with socket.socket() as s:
            try:
                s.bind(("127.0.0.1", port))
                return port
            except OSError:
                continue
    raise SystemExit(f"no free port in {start}-{start + 199}")


def worktree_env(sample: str, name: str, app_port: int, db_port: int, mcp_port: int) -> str:
    """The sample .env with this worktree's own project name, image tag and ports."""
    text = re.sub(r"^APP_PORT=.*$", f"APP_PORT={app_port}", sample, flags=re.M)
    text = re.sub(r"^DB_PORT=.*$", f"DB_PORT={db_port}", text, flags=re.M)
    text = re.sub(r"^MCP_PORT=.*$", f"MCP_PORT={mcp_port}", text, flags=re.M)
    return (text.rstrip("\n") + "\n\n# This worktree's own stack (scripts/ops/stack.py)\n"
            f"COMPOSE_PROJECT_NAME=cs-{name}\nIMAGE_TAG={name}\n")


def ensure_env() -> dict[str, str]:
    worktree = is_worktree()
    if not ENV.exists():
        sample = (REPO / ".env.sample").read_text()
        ENV.write_text(worktree_env(sample, slug(REPO.name), free_port(8090), free_port(3310), free_port(8490))
                       if worktree else sample)
    env = read_env(ENV.read_text())
    if worktree and env.get("COMPOSE_PROJECT_NAME", "connectstats") == "connectstats":
        print("refused: .env in this worktree has no COMPOSE_PROJECT_NAME of its own, it would "
              "take over the main checkout's stack. Move .env away and run again.", file=sys.stderr)
        raise SystemExit(2)
    # Docker would create missing bind-mount sources as root
    for d in ("mysql", "bugs", "state", "log", "assets", "mcp-log"):
        (REPO / "data" / d).mkdir(parents=True, exist_ok=True)
    return env


def compose(*args: str) -> int:
    return subprocess.run(["docker", "compose", *args], cwd=REPO).returncode


def up_mcp() -> int:
    """The MCP service and its FIT reader with their MySQL users, once the server has created its tables."""
    env = read_env(ENV.read_text())
    if rc := compose("exec", "-T", "-w", "/var/www/html/prod/api/connectstats", "app", "php", "mcp_pair.php", "--list"):
        return rc
    keys = ("CS_MCP_DB_PASSWORD", "CS_MCP_AUTH_DB_PASSWORD", "CS_FIT_READER_DB_PASSWORD", "CS_MCP_DB_NAME")
    if missing := [k for k in (*keys, "CS_FIT_READER_SECRET") if not env.get(k)]:
        print(f"refused: {', '.join(missing)} missing from .env, see .env.sample", file=sys.stderr)
        return 2
    script = (REPO / "mcp_server" / "create_db_user.sh").read_bytes()
    rc = subprocess.run(["docker", "compose", "exec", "-T", *(a for k in keys for a in ("-e", k)), "db", "bash"],
                        cwd=REPO, input=script, env={**os.environ, **{k: env[k] for k in keys}}).returncode
    return rc or compose("up", "-d", "--build", "--force-recreate", "--no-deps", "--wait", "fit-reader", "mcp")


# What must never be in the MCP service's log: tokens, and the query of a sign-in address
SECRET_IN_LOG = re.compile(r"csmcp_(?!login_dev)[A-Za-z0-9_-]{8}|code_challenge|code_verifier|[?&](code|state)=")


def check_mcp_log() -> int:
    log = subprocess.run(["docker", "compose", "logs", "--no-log-prefix", "mcp"], cwd=REPO, capture_output=True, text=True).stdout
    found = [line for line in log.splitlines() if SECRET_IN_LOG.search(line)]
    if "connection" not in log or found:
        print(f"FAIL: the MCP service's log has {len(found)} lines with a secret, or no sign-in at all", file=sys.stderr)
        return 1
    print("MCP service's log: no token, code or sign-in address")
    return 0


def up() -> int:
    env = ensure_env()
    rc = compose("up", "-d", "--build", "--wait")
    if rc == 0:
        print(f"stack {env.get('COMPOSE_PROJECT_NAME', 'connectstats')}: "
              f"http://127.0.0.1:{env.get('APP_PORT', '8080')}/prod/api/status/api", flush=True)
    return rc


def down() -> int:
    if not is_worktree():
        print("refused: this is the main checkout, `down` would delete its database", file=sys.stderr)
        return 2
    if not ENV.exists():
        print("no .env: no stack here")
        return 0
    tag = ensure_env().get("IMAGE_TAG", "")
    rc = compose("--profile", "tests", "--profile", "mcp", "down", "--volumes", "--remove-orphans")
    if rc:
        return rc
    if tag and tag != "latest":
        for image in ("app", "db", "test", "mcp", "mcp-test"):
            subprocess.run(["docker", "image", "rm", f"connectstats-{image}:{tag}"],
                           capture_output=True)
    shutil.rmtree(REPO / "data", ignore_errors=True)
    if (REPO / "data").exists():
        print("data/ not fully removed (files owned by the container user)", file=sys.stderr)
    ENV.unlink()
    return 0


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    sub = ap.add_subparsers(dest="cmd", required=True)
    sub.add_parser("up")
    t = sub.add_parser("test")
    t.add_argument("mode", nargs="?", default="full", choices=["full", "all", "schema", "smoke", "mcp", "mcp-public"])
    t.add_argument("-v", "--verbose", action="store_true")
    sub.add_parser("down")
    a = ap.parse_args()
    if a.cmd == "down":
        return down()
    rc = up()
    if rc or a.cmd == "up":
        return rc
    if a.mode in ("mcp", "mcp-public") and (rc := up_mcp()):
        return rc
    if a.mode == "mcp-public":
        from test_mcp_public import Public
        return Public(read_env(ENV.read_text()).get("COMPOSE_PROJECT_NAME", "connectstats")).run()
    rc = compose("run", "--rm", "--build", "tests", a.mode, *(["-v"] if a.verbose else []))
    return rc or (check_mcp_log() if a.mode == "mcp" else 0)


if __name__ == "__main__":
    sys.exit(main())
