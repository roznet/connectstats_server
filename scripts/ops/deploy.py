#!/usr/bin/env python3
"""The mechanical half of /deploy. The skill keeps the confirmation gate and the judgement.

    deploy.py preflight [--no-rehearsal]     read-only on the server: what would deploy, is it safe
    deploy.py verify SERVER_SHA TARGET_SHA --since ISO
                                             after the switch: is the NEW code live and working
    deploy.py mark-prod SERVER_SHA TARGET_SHA --since ISO [--execute]
                                             verify again, then move the `prod` branch (dry run
                                             by default, fast-forward only)

SERVER_SHA is the commit the server runs, TARGET_SHA is origin/main; never the local tree.

The schema rehearsal (preflight, when api/ or docker/ changed) copies the production table
definitions without any row (mysqldump --no-data, plus the `schema` version table) into a
throwaway local MySQL, runs ensure_schema() of the TARGET code on it, and compares the result
with an empty database built by the same code. It finds what a test on a fresh database
can't: a table that already exists in an old format, a column that is never added, an index
that has to be created by hand, a type change that rewrites a big table. The copied tables
are empty, so a step that depends on the rows (drop if empty) can act differently for real.

Config values are never read off the server, only which keys are set.

Each check is ok / problem / unknown / warn / skip with its evidence; exit 0 ok (warnings
allowed), 1 a problem, 2 could not tell. `--host local --dir PATH --base-url URL` runs the
same checks on a local stack, to test this script.
"""
from __future__ import annotations

import argparse
import json
import re
import shlex
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
from dataclasses import dataclass, field
from datetime import datetime, timedelta, timezone
from pathlib import Path

REPO = Path(__file__).resolve().parents[2]
OK, PROBLEM, UNKNOWN, WARN, SKIP = "ok", "problem", "unknown", "warn", "skip"
DISK_WARN_PCT = 80
BIG_TABLE_ROWS = 100_000
# A queue task is stopped after 270 s by default, so an older one is worth a look
TASK_MAX_S = 300
REHEARSAL_PROJECT = "cs-schema-rehearsal"


@dataclass
class Report:
    title: str
    checks: list[tuple[str, str, str, str]] = field(default_factory=list)
    notes: list[str] = field(default_factory=list)

    def add(self, name: str, status: str, value="", evidence=""):
        self.checks.append((name, status, str(value), str(evidence)))

    @property
    def exit_code(self) -> int:
        statuses = {c[1] for c in self.checks}
        return 1 if PROBLEM in statuses else 2 if UNKNOWN in statuses else 0

    def render(self) -> str:
        width = max([18] + [len(c[0]) for c in self.checks])
        lines = [self.title]
        for name, status, value, evidence in self.checks:
            tail = f"  ({evidence})" if evidence else ""
            lines.append(f"  {status:<8} {name:<{width}} {value}{tail}".rstrip())
        return "\n".join(lines + self.notes)


def git(*args: str) -> subprocess.CompletedProcess:
    return subprocess.run(["git", *args], cwd=REPO, capture_output=True, text=True, timeout=120)


def remote(a, script: str, timeout: int = 120) -> subprocess.CompletedProcess:
    """Run a bash script in the server checkout, passed on stdin so nothing is quoted twice.

    Every `docker compose exec` in a script needs its own stdin (</dev/null or a heredoc),
    or it swallows the rest of the script.
    """
    shell = ["bash", "-s"] if a.host == "local" else \
        ["ssh", "-o", "BatchMode=yes", "-o", "ConnectTimeout=10", a.host, "bash", "-s"]
    where = shlex.quote(a.dir) if a.host == "local" else a.dir  # ~ expands on the server
    return subprocess.run(shell, input=f"cd {where} || exit 3\n{script}\n", capture_output=True,
                          text=True, timeout=timeout)


def sections(out: str) -> dict[str, str]:
    """Split output delimited by `@@name` lines into {name: body}."""
    parts = re.split(r"^@@(\w+)[ \t]*$", out, flags=re.M)
    return {name: body.strip() for name, body in zip(parts[1::2], parts[2::2])}


def parse_ts(s: str) -> datetime | None:
    """Aware ISO time, tolerating docker's nanoseconds and a trailing Z; naive = UTC."""
    s = re.sub(r"(\.\d{6})\d+", r"\1", s.strip()).replace("Z", "+00:00")
    try:
        t = datetime.fromisoformat(s)
    except ValueError:
        return None
    return t if t.tzinfo else t.replace(tzinfo=timezone.utc)


# --- what the code says, read from git ----------------------------------------------------

_KEY = re.compile(r"api_config\s*(?:\[|,)\s*['\"](\w+)['\"]|(?:config_int|_in_setting)\(\s*['\"](\w+)['\"]")
_SAMPLE_KEY = re.compile(r"^\s*(?://\s*)?'(\w+)'\s*=>", re.M)


def config_keys(text: str) -> set[str]:
    return {a or b for a, b in _KEY.findall(text)}


def sample_keys(text: str) -> set[str]:
    """The keys config.sample.php documents, commented out or not."""
    return set(_SAMPLE_KEY.findall(text))


def config_keys_at(sha: str) -> set[str]:
    """Read by the code, or documented in the sample: a key read through a constant or a variable is only seen there."""
    out = git("grep", "-hE", r"api_config|config_int\(|_in_setting\(", sha, "--", "api/*.php", "bugreport/*.php")
    return config_keys(out.stdout) | sample_keys(git("show", f"{sha}:api/config.sample.php").stdout)


def schema_version_at(sha: str, path: str) -> int | None:
    m = re.search(r"\$schema_version\s*=\s*(\d+)", git("show", f"{sha}:{path}").stdout)
    return int(m.group(1)) if m else None


def schema_check(got, old, want) -> tuple[str, str, str]:
    """Status, value and note for the schema version of the server, `old` being what the code before the deploy expects."""
    if got == want:
        return OK, got, ""
    if got is not None and old is not None and want is not None and got == old < want:
        return UNKNOWN, got, (f"{want} not applied yet: a Garmin push or a login does it, not the status or smoke test "
                              "requests. Run verify again; still so after a push: the upgrade fails")
    return PROBLEM, got, f"the code expects {want}"


def areas(changed: list[str]) -> set[str]:
    out = set()
    for p in changed:
        if p.startswith("docker/mysql/"):
            out.add("mysql")
        elif p.startswith("docker/dev/") or p == "docker-compose.dev.yml":
            out.add("dev")
        elif p.startswith(("designs/", ".claude/")) or p.endswith(".md"):
            out.add("docs")
        elif p.startswith(("docker/", "docker-compose")) or p == ".dockerignore":
            out.add("docker")
        elif p.startswith(("api/", "bugreport/")) or p == ".htaccess":
            out.add("php")
        elif p.startswith("mcp_server/"):
            out.add("mcp")
        elif p.startswith(("setup/", "scripts/", ".github/")):
            out.add("tests/tools")
        else:
            out.add("other")
    return out


def mcp_image_changed(changed: list[str]) -> bool:
    """Whether the MCP service's image or settings change, so that its container must be a new one."""
    return any(p in ("mcp_server/Dockerfile", "mcp_server/requirements.txt", "docker-compose.mcp.yml",
                     "docker-compose.mcp-public.yml", "setup/sample-backfill-activities.json")
               or p.startswith("mcp_server/connectstats_mcp/") for p in changed)


# --- state of the server -----------------------------------------------------------------

def long_running(ps: str, service: str) -> tuple[list[str], int]:
    """(php processes a restart would kill, number of ordinary queue workers).

    `ps` lines: pid ppid etimes args. Queue workers (runqueue.php) stop gracefully and their
    young child tasks finish first; anything else was started by hand or by cron.
    """
    procs = {}
    for line in ps.splitlines():
        f = line.split(None, 3)
        if len(f) == 4 and f[0].isdigit():
            procs[f[0]] = (f[1], int(f[2]), f[3])
    workers = {pid for pid, p in procs.items() if "runqueue.php" in p[2]}

    def under_worker(pid: str) -> bool:
        seen = set()
        while pid in procs and pid not in seen:
            if pid in workers:
                return True
            seen.add(pid)
            pid = procs[pid][0]
        return False

    others = [f"{service}: {args} ({age}s)" for pid, (_, age, args) in procs.items()
              if re.search(r"(^|/)php\d*(\.\d+)? ", args)
              and not (under_worker(pid) and (pid in workers or age < TASK_MAX_S))]
    return others, len(workers)


# Times of the deployment's crontab (UTC). The last two run on the 1st and can take hours:
# the process check sees them while they run.
CRON = [("refresh-oauth2", 2, 15, None), ("cleanup", 3, 33, None), ("health cleanup", 3, 47, None),
        ("maintenance", 4, 44, "sat"), ("S3 cleanup", 5, 22, "1st"),
        ("inactive cleanup", 5, 55, "1st"), ("check-status", 7, 35, None),
        ("check-status", 19, 35, None)]


def cron_near(now: datetime, before: int = 15, after: int = 10) -> list[str]:
    """Jobs that start within `before` minutes or started less than `after` minutes ago."""
    near = []
    for name, h, m, day in CRON:
        if (day == "sat" and now.weekday() != 5) or (day == "1st" and now.day != 1):
            continue
        at = now.replace(hour=h, minute=m, second=0, microsecond=0)
        if at - timedelta(minutes=before) <= now <= at + timedelta(minutes=after):
            near.append(f"{name} at {h:02}:{m:02}Z")
    return near


# --- schema rehearsal ---------------------------------------------------------------------

Columns = dict[tuple[str, str], tuple[str, str]]  # (table, column) -> (type, extra)
Indexes = dict[str, set[tuple[bool, tuple[str, ...]]]]  # table -> {(unique, columns)}


def compare_schema(before: Columns, after: Columns, fresh: Columns, after_idx: Indexes,
                   fresh_idx: Indexes, rows: dict[str, int]) -> list[tuple[str, str]]:
    """[(status, message)]: what the upgrade changed, and what it left different from a
    database built from scratch by the same code."""
    out: list[tuple[str, str]] = []
    b_tables, a_tables = {t for t, _ in before}, {t for t, _ in after}
    out += [(OK, f"creates table {t}") for t in sorted(a_tables - b_tables)]
    out += [(WARN, f"drops or renames table {t} (~{rows.get(t, 0)} rows)")
            for t in sorted(b_tables - a_tables)]
    out += [(WARN, f"removes {t}.{c} (~{rows.get(t, 0)} rows)")
            for t, c in sorted(set(before) - set(after)) if t in a_tables]
    for key in sorted(after):
        table, col = key
        if table not in b_tables:
            continue
        n = rows.get(table, 0)
        big = f", ~{n} rows" if n >= BIG_TABLE_ROWS else ""
        if key not in before:
            out.append((WARN if big else OK, f"adds {table}.{col}{big}"))
        elif before[key][0] != after[key][0]:
            out.append((WARN, f"changes {table}.{col} {before[key][0]} -> {after[key][0]}{big}"
                        + (": rewrites the table and locks it" if big else "")))
        elif "auto_increment" in before[key][1] and "auto_increment" not in after[key][1]:
            out.append((PROBLEM, f"{table}.{col} loses AUTO_INCREMENT"))
    for table in sorted({t for t, _ in fresh} - a_tables):
        out.append((PROBLEM, f"table {table} is missing after the upgrade"))
    for (table, col), (ctype, extra) in sorted(fresh.items()):
        if table not in a_tables:
            continue
        if (table, col) not in after:
            out.append((PROBLEM, f"{table}.{col} is missing after the upgrade"))
            continue
        has_type, has_extra = after[(table, col)]
        if has_type != ctype:
            out.append((WARN, f"{table}.{col} is {has_type}, the code expects {ctype}"))
        if "auto_increment" in extra and "auto_increment" not in has_extra:
            out.append((PROBLEM, f"{table}.{col} has no AUTO_INCREMENT"))
    for table, wanted in sorted(fresh_idx.items()):
        if table not in a_tables:
            continue
        for unique, cols in sorted(wanted - after_idx.get(table, set())):
            kind = "unique index" if unique else "index"
            out.append((PROBLEM if unique else WARN,
                        f"{table} has no {kind} on ({', '.join(cols)}): create it by hand"))
    return out


class Rehearsal:
    """The TARGET code's own app and db images, under a project of their own, no ports."""

    def __init__(self, sha: str):
        self.tmp = Path(tempfile.mkdtemp(prefix="cs-rehearsal-"))
        self.src = self.tmp / "src"
        self.src.mkdir()
        archive = subprocess.run(["git", "archive", sha], cwd=REPO, capture_output=True, check=True)
        subprocess.run(["tar", "-x", "-C", str(self.src)], input=archive.stdout, check=True)
        for d in ("mysql", "bugs", "state", "log"):
            (self.src / "data" / d).mkdir(parents=True)
        env = (self.src / ".env.sample").read_text()
        for key, val in {"COMPOSE_FILE": "docker-compose.yml",
                         "CS_DATABASES": "old_main old_queue new_main new_queue",
                         "CS_DEV_MARKER_DB": ""}.items():
            env = re.sub(rf"^{key}=.*$", f"{key}={val}", env, flags=re.M)
        (self.src / ".env").write_text(env + f"\nCOMPOSE_PROJECT_NAME={REHEARSAL_PROJECT}\n"
                                             "IMAGE_TAG=rehearsal\n")
        for name in ("old", "new"):
            (self.tmp / name).mkdir()
            (self.tmp / name / "config.php").write_text(
                "<?php\ninclude('/var/www/html/prod/docker/dev/config.php');\n"
                f"$api_config['database'] = '{name}_main';\n"
                f"$api_config['db_queue'] = '{name}_queue';\n")

    def compose(self, *args: str, stdin: str | None = None, timeout: int = 600) -> str:
        r = subprocess.run(["docker", "compose", *args], cwd=self.src, text=True,
                           input=stdin or "", capture_output=True, timeout=timeout)
        if r.returncode:
            raise RuntimeError(f"docker compose {args[0]}: {(r.stderr or r.stdout).strip()[-300:]}")
        return r.stdout

    def sql(self, db: str, text: str) -> str:
        return self.compose("exec", "-T", "db", "sh", "-c",
                            f'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -N -B {db}', stdin=text)

    def ensure_schema(self, name: str) -> str:
        php = ("<?php include_once('../shared.php'); include_once('../queue.php');\n"
               "$p = new GarminProcess(); $p->set_verbose(true); $p->ensure_schema();\n"
               "$q = new Queue(); $q->set_verbose(true); $q->ensure_schema();\n"
               "echo PHP_EOL.'REHEARSAL DONE'.PHP_EOL;")
        out = self.compose("run", "--rm", "--no-deps", "-T",
                           "-v", f"{self.src}:/var/www/html/prod",
                           "-v", f"{self.tmp / name}:/etc/connectstats:ro",
                           "-w", "/var/www/html/prod/api/garmin", "app", "php", stdin=php)
        if "REHEARSAL DONE" not in out:
            raise RuntimeError(f"ensure_schema stopped on {name}: {out.strip()[-300:]}")
        return out

    def describe(self, db: str) -> tuple[Columns, Indexes]:
        cols: Columns = {}
        for line in self.sql("", "SELECT table_name, column_name, column_type, extra FROM "
                             f"information_schema.columns WHERE table_schema = '{db}';").splitlines():
            t, c, ctype, extra = (line.split("\t") + [""])[:4]
            # MySQL 8 no longer reports integer display widths
            cols[(t, c)] = (re.sub(r"int\(\d+\)", "int", ctype.lower()), extra.lower())
        idx: Indexes = {}
        for line in self.sql("", "SELECT table_name, non_unique, GROUP_CONCAT(column_name ORDER BY "
                             "seq_in_index) FROM information_schema.statistics WHERE table_schema = "
                             f"'{db}' GROUP BY table_name, index_name, non_unique;").splitlines():
            t, non_unique, columns = line.split("\t")
            idx.setdefault(t, set()).add((non_unique == "0", tuple(columns.split(","))))
        return cols, idx

    def run(self, dumps: dict[str, str], rows: dict[str, int]) -> list[tuple[str, str]]:
        self.compose("build", "-q", "db", "app")
        self.compose("up", "-d", "--wait", "db")
        for kind, dump in dumps.items():
            self.sql(f"old_{kind}", dump)
        before = {k: self.describe(f"old_{k}") for k in dumps}
        self.ensure_schema("new")
        log = self.ensure_schema("old")
        found = [(PROBLEM, "SQL error: " + ln.split("ERROR", 1)[1].strip(" :")[:200])
                 for ln in log.splitlines() if re.search(r":ERROR\b", ln)]
        for kind in dumps:
            after, after_idx = self.describe(f"old_{kind}")
            fresh, fresh_idx = self.describe(f"new_{kind}")
            found += compare_schema(before[kind][0], after, fresh, after_idx, fresh_idx, rows)
        return found

    def close(self):
        subprocess.run(["docker", "compose", "down", "--volumes", "--remove-orphans"],
                       cwd=self.src, capture_output=True)
        for image in ("app", "db"):
            subprocess.run(["docker", "image", "rm", f"connectstats-{image}:rehearsal"],
                           capture_output=True)
        shutil.rmtree(self.tmp, ignore_errors=True)


def rehearse(a, rep: Report, sha: str, dbs: dict[str, str]):
    q = shlex.quote
    script = "".join(f"""
echo @@{kind}
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysqldump -uroot --no-data --skip-lock-tables --set-gtid-purged=OFF --no-tablespaces "$1"' sh {q(db)} </dev/null
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysqldump -uroot --no-create-info --skip-lock-tables --set-gtid-purged=OFF --no-tablespaces "$1" schema' sh {q(db)} </dev/null
""" for kind, db in dbs.items())
    names = ", ".join(f"'{d}'" for d in dbs.values())
    script += f"""
echo @@rows
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -N -B' <<'SQL'
SELECT table_name, COALESCE(table_rows, 0) FROM information_schema.tables WHERE table_schema IN ({names});
SQL
echo @@end"""
    s = sections(remote(a, script).stdout)
    dumps = {k: s.get(k, "") for k in dbs}
    if "end" not in s or not all("CREATE TABLE" in d for d in dumps.values()):
        rep.add("schema rehearsal", UNKNOWN, "", "could not read the table definitions")
        return
    rows = {f[0]: int(f[1]) for f in (ln.split("\t") for ln in s["rows"].splitlines()) if len(f) == 2}
    r = None
    try:
        r = Rehearsal(sha)
        found = r.run(dumps, rows)
    except (RuntimeError, OSError, subprocess.SubprocessError) as exc:
        rep.add("schema rehearsal", UNKNOWN, "", f"did not finish: {exc}")
        return
    finally:
        if r:
            r.close()
    worst = next((st for st in (PROBLEM, WARN) if any(f[0] == st for f in found)), OK)
    rep.add("schema rehearsal", worst,
            f"{len(found)} finding(s)" if found else "nothing to change, matches a fresh database")
    rep.notes += [f"    {st:<8} {msg}" for st, msg in found]


def mcp_plan(state: str, changed: list[str]) -> tuple[str, str, str]:
    if not state:
        return SKIP, "not on this server", "leave `mcp` out of the build and the switch"
    if state != "running":
        return WARN, f"off ({state})", "someone stopped it: build it, but leave it off"
    return OK, "running", "build and switch it too" + ("" if mcp_image_changed(changed) else ", nothing changes in it")


def fit_reader_settings(found: str) -> tuple[str, str, str]:
    """Which of the reader's settings the server's .env has (names only)."""
    missing = {"CS_FIT_READER_SECRET", "CS_FIT_READER_DB_PASSWORD"} - set(found.split())
    if missing:
        return WARN, f"{', '.join(sorted(missing))} not set", "set them in .env first, or `fit-reader` can't start: no laps, splits or sets"
    return OK, "its settings are there", "switch it with `mcp`: it runs the image of `app`"


# --- preflight ----------------------------------------------------------------------------

PREFLIGHT = r"""
echo @@head; git rev-parse HEAD
echo @@dirty; git status --short
echo @@disk; df -P / | tail -1
echo @@app; docker compose exec -T app ps -eo pid,ppid,etimes,args </dev/null
echo @@worker; docker compose exec -T worker ps -eo pid,ppid,etimes,args </dev/null
echo @@mcp; docker compose ps -a mcp --format "{{.State}}" </dev/null 2>/dev/null
echo @@fitreader; for k in CS_FIT_READER_SECRET CS_FIT_READER_DB_PASSWORD; do grep -q "^$k=." .env && echo "$k"; done
echo @@config; docker compose exec -T app php <<'PHP'
<?php
include('config.php');
echo json_encode(['set' => array_keys(array_filter($api_config, fn($v) => $v !== '' && $v !== null)),
                  'main' => $api_config['database'], 'queue' => $api_config['db_queue']]);
PHP
echo
echo @@end
"""


def cmd_preflight(a) -> Report:
    rep = Report("deploy preflight")
    if git("fetch", "-q", "origin").returncode:
        rep.add("fetch", UNKNOWN, "", "git fetch origin failed")
        return rep
    target = git("rev-parse", "origin/main").stdout.strip()
    r = remote(a, PREFLIGHT)
    s = sections(r.stdout)
    if "end" not in s:
        rep.add("server", UNKNOWN, a.host, (r.stderr or r.stdout).strip()[-200:])
        return rep
    server = s["head"]
    rep.notes += ["", f"SERVER_SHA={server}", f"TARGET_SHA={target}"]

    if server == target:
        rep.add("range", OK, "nothing to deploy", f"server already at {target[:7]}")
        return rep
    if git("merge-base", "--is-ancestor", server, target).returncode:
        rep.add("range", PROBLEM, f"{server[:7]}..{target[:7]}",
                "the server's commit is not an ancestor of origin/main: hotfix or rollback")
        return rep
    commits = git("log", "--format=%h %an: %s", f"{server}..{target}").stdout.strip()
    changed = git("diff", "--name-only", server, target).stdout.split()
    kinds = areas(changed)
    rep.add("range", OK, f"{server[:7]}..{target[:7]}", f"{len(commits.splitlines())} commits; "
            + ", ".join(sorted(kinds)))
    rep.notes = ["", "commits:"] + ["  " + c for c in commits.splitlines()] + rep.notes

    rep.add("server checkout", PROBLEM if s["dirty"] else OK, "dirty" if s["dirty"] else "clean",
            s["dirty"][:200])
    prod = git("rev-parse", "-q", "--verify", "origin/prod").stdout.strip()
    rep.add("prod branch", OK if prod == server else WARN, prod[:7] or "missing",
            "" if prod == server else f"the server runs {server[:7]}")
    here, dirty = git("rev-parse", "HEAD").stdout.strip(), git("status", "--porcelain").stdout
    same = here == target and not dirty
    rep.add("local checkout", OK if same else WARN, here[:7] + (" dirty" if dirty else ""),
            "" if same else "not what deploys: run the tests from a clean checkout of TARGET_SHA")

    code = kinds & {"php", "docker", "mysql", "mcp", "other"}
    rep.add("tests", OK if code else SKIP, "stack.py test full" if code else "none needed",
            "run them on TARGET_SHA" if code else "no server code in the range")
    if "mysql" in kinds:
        rep.add("mysql image", WARN, "docker/mysql changed",
                "db would be rebuilt: a deploy of its own, at a quiet time")
    for p in changed:
        if p.startswith("docker/worker/"):
            rep.add("worker script", WARN, p, "run it by hand after the deploy, cron won't tell you")
        elif p in ("docker-compose.yml", "docker-compose.prod.yml", "docker/Dockerfile",
                   "docker-compose.mcp.yml", "docker-compose.mcp-public.yml"):
            rep.add("docker", WARN, p, "read the diff: which services are recreated?")
        elif p.startswith("docker/caddy/"):
            rep.add("caddy", WARN, p, "caddy keeps the old file until it is recreated: a step of its own")
    rep.add("MCP service", *mcp_plan(s["mcp"], changed))
    if s["mcp"]:
        rep.add("FIT reader", *fit_reader_settings(s["fitreader"]))
    if s["mcp"] and "mcp_server/create_db_user.sh" in changed:
        rep.add("MCP database users", WARN, "create_db_user.sh changed",
                "run it after app is up (it creates the tables) and right before the new mcp starts")
    for path in ("api/shared.php", "api/queue.php"):
        old, new = schema_version_at(server, path), schema_version_at(target, path)
        if old != new:
            rep.add("schema version", WARN, f"{path} v{old} -> v{new}",
                    "applied by the first Garmin push or login after the deploy")

    try:
        conf = json.loads(s["config"])
    except ValueError:
        conf = None
        rep.add("config keys", UNKNOWN, "", "could not read the server's config keys")
    if conf:
        added = sorted(config_keys_at(target) - config_keys_at(server))
        for key in added:
            if key in conf["set"]:
                rep.add("config key", WARN, key, "newly read by the code but already set on the "
                        "server: check the value means what the new code expects")
            else:
                rep.add("config key", WARN, key, "newly read, not set on the server: is the "
                        "default right, or does it need setting first?")
        if not added:
            rep.add("config keys", OK, "no newly read key")

    busy = []
    for svc in ("app", "worker"):
        if not s[svc]:
            rep.add(f"{svc} processes", UNKNOWN, "", "ps returned nothing")
            continue
        busy += long_running(s[svc], svc)[0]
    rep.add("long-running", WARN if busy else OK, "; ".join(busy) or "only queue workers",
            "the switch would kill these" if busy else "")
    near = cron_near(datetime.now(timezone.utc))
    rep.add("cron window", WARN if near else OK, ", ".join(near) or "no job due")
    m = re.search(r"(\d+)%", s["disk"])
    pct = int(m.group(1)) if m else None
    rep.add("disk /", UNKNOWN if pct is None else WARN if pct >= DISK_WARN_PCT else OK, f"{pct}%",
            "offer `docker image prune -f`" if (pct or 0) >= DISK_WARN_PCT else "")

    if a.no_rehearsal:
        rep.add("schema rehearsal", SKIP, "", "--no-rehearsal")
    elif not code - {"mcp"}:
        rep.add("schema rehearsal", SKIP, "", "no server code in the range")
    elif conf:
        notes, rep.notes = rep.notes, []
        rehearse(a, rep, target, {"main": conf["main"], "queue": conf["queue"]})
        rep.notes += notes
    return rep


# --- verify -------------------------------------------------------------------------------

VERIFY = r"""
since=__SINCE__
echo @@head; git rev-parse HEAD
echo @@services
for s in $(docker compose ps --services); do
  id=$(docker compose ps -q "$s" | head -1)
  echo "$s $(docker inspect -f '{{.Created}} {{.State.Status}}{{if .State.Health}} {{.State.Health.Status}}{{end}}' "$id")"
done
echo @@mcp; docker compose ps -a mcp --format "{{.State}}" </dev/null 2>/dev/null
echo @@mcpurl; docker compose exec -T worker printenv CHECK_MCP_URL </dev/null
echo @@smoke
docker compose exec -T worker sh -c 'cd /var/www/html/prod/api/connectstats && php smoke_test.php "$@"' sh --revision=__SHA__ __BASE__ </dev/null 2>&1
echo "exit=$?"
echo @@fatal
docker compose logs --no-log-prefix --since "$since" app worker 2>&1 | grep -E "PHP Fatal|Uncaught" | cut -c1-200 | sort | uniq -c | head
echo @@webhooks
docker compose logs --no-log-prefix --since "$since" caddy 2>&1 | grep '"method": "POST"' | grep '"uri": "/prod/api/garmin/' | grep -oE '"status": [0-9]+' | awk '{print $2}' | sort | uniq -c
echo @@dbname; db=$(docker compose exec -T app php <<'PHP'
<?php include('config.php'); echo $api_config['database'];
PHP
); echo "$db"
run_sql() { docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" timeout 60 mysql -uroot -N -B "$1"' sh "$db"; }
echo @@rows
run_sql <<'SQL'
SELECT 'activities', COUNT(*) FROM (SELECT ts FROM activities ORDER BY activity_id DESC LIMIT 500) a WHERE ts > '__SQLTS__';
SELECT 'fitfiles', COUNT(*) FROM (SELECT ts FROM fitfiles ORDER BY file_id DESC LIMIT 500) f WHERE ts > '__SQLTS__';
SELECT 'with_asset', COALESCE(SUM(asset_id IS NOT NULL), 0) FROM (SELECT ts, asset_id FROM fitfiles ORDER BY file_id DESC LIMIT 500) f WHERE ts > '__SQLTS__';
SQL
echo "exit=$?"
echo @@errors
run_sql <<SQL | while read -r t; do echo "SELECT '$t', COUNT(*) FROM \`$t\` WHERE ts > '__SQLTS__';"; done | run_sql
SELECT table_name FROM information_schema.tables WHERE table_schema = '$db' AND table_name LIKE 'error\\_%';
SQL
echo "exit=${PIPESTATUS[*]}"
echo @@end
"""


def get_json(url: str):
    try:
        with urllib.request.urlopen(url, timeout=20) as resp:
            return json.loads(resp.read())
    except urllib.error.HTTPError as exc:  # health answers 503 with its JSON when it fails
        try:
            return json.loads(exc.read())
        except ValueError:
            return {"error": f"HTTP {exc.code}"}
    except (OSError, ValueError) as exc:
        return {"error": str(exc)[:120]}


def check_mcp(url: str) -> tuple[str, str, str]:
    """The public MCP service from here, as a client would: who it says it is, and that it refuses."""
    issuer = get_json(f"{url}/.well-known/oauth-authorization-server").get("issuer")
    if issuer != url:
        return PROBLEM, url, f"the metadata's issuer is {issuer}"
    try:
        req = urllib.request.Request(f"{url}/mcp", data=b"{}", headers={"Content-Type": "application/json"})
        status = urllib.request.urlopen(req, timeout=20).status
    except urllib.error.HTTPError as exc:
        status = exc.code
    except OSError as exc:
        return PROBLEM, url, str(exc)[:120]
    return OK if status == 401 else PROBLEM, url, f"{status} without a token" + ("" if status == 401 else ", expected 401")


def cmd_verify(a) -> Report:
    rep = Report(f"deploy verify {a.server_sha[:7]}..{a.target_sha[:7]}")
    since = parse_ts(a.since)
    if not since:
        rep.add("--since", UNKNOWN, a.since, "not an ISO time")
        return rep
    since = since.astimezone(timezone.utc)

    # The workers take up to a minute to start after the switch
    deadline = time.time() + a.wait
    while True:
        h = get_json(f"{a.base_url}/api/status/health")
        queue = h.get("checks", {}).get("queue", {})
        if (h.get("status") == "ok" and h.get("revision") == a.target_sha) or time.time() > deadline:
            break
        time.sleep(10)
    if "checks" not in h:
        rep.add("health", PROBLEM, "", h.get("error", "no checks in the answer"))
    else:
        bad = [f"{k}: {json.dumps(v)}" for k, v in h["checks"].items() if v.get("status") != "ok"]
        rep.add("health", {"ok": OK, "warn": WARN}.get(h["status"], PROBLEM), h["status"],
                "; ".join(bad))
        rep.add("revision", OK if h["revision"] == a.target_sha else PROBLEM, h["revision"][:7],
                "" if h["revision"] == a.target_sha else "the new image is not the one answering")
        alive, expected = queue.get("workers_alive"), queue.get("workers_expected")
        rep.add("queue workers", OK if alive and alive >= expected else PROBLEM, f"{alive}/{expected}")
    api = get_json(f"{a.base_url}/api/status/api")
    rep.add("app status", OK if api.get("status") == 1 else PROBLEM, api.get("status"),
            "/api/status/api, the app's first request")

    base = "http://app/prod" if a.host == "local" else a.base_url
    script = VERIFY
    for mark, val in {"__SINCE__": since.strftime("%Y-%m-%dT%H:%M:%SZ"), "__SHA__": a.target_sha,
                      "__SQLTS__": since.strftime("%Y-%m-%d %H:%M:%S"),
                      "__BASE__": shlex.quote(f"--base={base}")}.items():
        script = script.replace(mark, val)
    r = remote(a, script, timeout=300)
    s = sections(r.stdout)
    if "end" not in s:
        rep.add("server", UNKNOWN, a.host, (r.stderr or r.stdout).strip()[-200:])
        return rep
    # Read again, after the rest: traffic since the first answer may have applied the upgrade
    db = get_json(f"{a.base_url}/api/status/health").get("checks", {}).get("db", {})
    rep.add("schema version", *schema_check(db.get("schema_version"), schema_version_at(a.server_sha, "api/shared.php"),
                                            schema_version_at(a.target_sha, "api/shared.php")))
    rep.add("server HEAD", OK if s["head"] == a.target_sha else PROBLEM, s["head"][:7])

    seen = set()
    for line in s["services"].splitlines():
        svc, created, state = (line.split(None, 2) + ["", ""])[:3]
        seen.add(svc)
        new = (parse_ts(created) or since) > since
        up = state.startswith("running") and "unhealthy" not in state
        if svc in ("app", "worker"):
            rep.add(svc, OK if new and up else PROBLEM, state or "?",
                    "recreated" if new else f"created {created[:19]}, before the deploy")
        elif svc == "mcp":
            must = mcp_image_changed(git("diff", "--name-only", a.server_sha, a.target_sha).stdout.split())
            rep.add(svc, OK if up and (new or not must) else PROBLEM, state or "?", "recreated" if new else
                    "still the old one, and it changed: build and recreate it" if must else "nothing changed in it")
        elif svc == "fit-reader":  # the image of `app`, so always a new one
            rep.add(svc, OK if new and up else PROBLEM, state or "?",
                    "recreated" if new else "still on the old image: recreate it")
        else:
            rep.add(svc, PROBLEM if not up else WARN if new else OK, state or "?",
                    "was recreated: it must not restart in a routine deploy" if new else "untouched")
    for svc in {"app", "worker", "db"} - seen:
        rep.add(svc, PROBLEM, "not running")

    if "mcp" in seen and "fit-reader" not in seen:
        rep.add("fit-reader", WARN, "not running", "the MCP tools can't give laps, splits or sets")
    if s["mcp"] and "mcp" not in seen:
        rep.add("mcp", WARN, f"off ({s['mcp']})", "right only if it was off before the deploy")
    elif s["mcp"] and s["mcpurl"]:
        rep.add("MCP address", *check_mcp(s["mcpurl"]))

    smoke_ok = s["smoke"].endswith("exit=0")
    rep.add("smoke test", OK if smoke_ok else PROBLEM, "passed" if smoke_ok else "failed",
            "" if smoke_ok else s["smoke"][-400:])
    rep.add("PHP errors", PROBLEM if s["fatal"] else OK, s["fatal"] or "none since the deploy")
    codes = {f[1]: int(f[0]) for f in (ln.split() for ln in s["webhooks"].splitlines()) if len(f) == 2}
    refused = [c for c in codes if c[0] == "4"]  # wrong key: a scanner, or the portal's key changed
    status = PROBLEM if any(c[0] == "5" for c in codes) else WARN if refused or not codes else OK
    rep.add("Garmin webhooks", status, ", ".join(f"{n} x {c}" for c, n in codes.items()) or "none yet",
            "run verify again in a few minutes" if not codes else
            "4xx: a wrong webhook key, check it isn't Garmin" if refused else "")
    rows, _, rc = s["rows"].rpartition("exit=")
    if rc != "0":
        rep.add("new rows", UNKNOWN, "", "query failed")
    else:
        n = dict(ln.split("\t") for ln in rows.strip().splitlines())
        rep.add("new rows", OK if n["activities"] != "0" else WARN,
                f"{n['activities']} activities, {n['fitfiles']} FIT, {n['with_asset']} downloaded")
    errs, _, rc = s["errors"].rpartition("exit=")
    if set(rc.split()) != {"0"}:
        rep.add("error tables", UNKNOWN, "", "query failed")
    else:
        hits = [ln.replace("\t", ": ") for ln in errs.strip().splitlines() if not ln.endswith("\t0")]
        rep.add("error tables", WARN if hits else OK, ", ".join(hits) or "no new row",
                "compare with an ordinary day" if hits else "")
    return rep


def cmd_mark_prod(a) -> Report:
    rep = Report("mark prod" + ("" if a.execute else " (dry run; --execute to push)"))
    ver = cmd_verify(a)
    if ver.exit_code:
        rep.add("verify", PROBLEM, "failed: prod not moved")
        rep.notes = ["", ver.render()]
        return rep
    rep.add("verify", OK, f"{len(ver.checks)} checks")
    git("fetch", "-q", "origin")
    if git("merge-base", "--is-ancestor", "origin/prod", a.target_sha).returncode:
        rep.add("prod", PROBLEM, a.target_sha[:7], "not a fast-forward of origin/prod: not moved")
    elif not a.execute:
        rep.add("prod", SKIP, a.target_sha[:7], "would be pushed")
    else:
        push = git("push", "origin", f"{a.target_sha}:refs/heads/prod")
        rep.add("prod", PROBLEM if push.returncode else OK, a.target_sha[:7],
                push.stderr.strip()[-200:] if push.returncode else "pushed")
    return rep


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    ap.add_argument("--host", default="brice@connectstats.app", help="ssh target, or `local`")
    ap.add_argument("--dir", default="~/connectstats_server", help="checkout on the host")
    ap.add_argument("--base-url", default="https://connectstats.app/prod")
    sub = ap.add_subparsers(dest="cmd", required=True)
    p = sub.add_parser("preflight")
    p.add_argument("--no-rehearsal", action="store_true")
    for name in ("verify", "mark-prod"):
        p = sub.add_parser(name)
        p.add_argument("server_sha")
        p.add_argument("target_sha")
        p.add_argument("--since", required=True, help="UTC ISO time noted just before the deploy")
        p.add_argument("--wait", type=int, default=90, help="seconds to wait for a healthy answer")
        if name == "mark-prod":
            p.add_argument("--execute", action="store_true")
    a = ap.parse_args()
    for attr in ("server_sha", "target_sha"):
        if hasattr(a, attr):
            full = git("rev-parse", "-q", "--verify", getattr(a, attr) + "^{commit}").stdout.strip()
            if not full:
                print(f"unknown  {attr}: {getattr(a, attr)} is not a known commit (git fetch?)")
                return 2
            setattr(a, attr, full)
    try:
        rep = {"preflight": cmd_preflight, "verify": cmd_verify, "mark-prod": cmd_mark_prod}[a.cmd](a)
    except (subprocess.TimeoutExpired, OSError) as exc:
        print(f"unknown  {a.cmd}: {type(exc).__name__}: {exc}")
        return 2
    print(rep.render())
    return rep.exit_code


if __name__ == "__main__":
    sys.exit(main())
