"""Bug reports: what an upload keeps, the limits, one email per report (bugreport/new.php), and that nothing in a
report is hidden from the admin or differs from what an agent gets (review.php, list.php, export.php)."""

import base64
import html
import io
import os
import re
import subprocess
import warnings
import zipfile
from datetime import datetime, timedelta
from pathlib import Path

from .client import ConnectStatsClient
from .config import Config
from .runner import TestSuite

DATABASE = "connectstats_bugs"  # docker/dev/config_bugreport.php
BUGS_DIR = Path("/var/www/bugs")  # the same, mounted in the tests container (docker-compose.dev.yml)
BUGREPORT_DIR = Path(__file__).resolve().parents[2] / "bugreport"
MB = 1024 * 1024
ADMIN = {"Authorization": "Basic " + base64.b64encode(b"dev:dev").decode()}  # docker/dev/htpasswd


def _zip() -> bytes:
    data = io.BytesIO()
    with zipfile.ZipFile(data, "w") as z:
        z.writestr("bugreport.log", "test")
    return data.getvalue()


def _hostile_zip() -> bytes:
    """What someone could try so that the admin reads one thing and an agent another."""
    line = "2026-12-20 10:00:00.000 1234 - INFO:GCAppDelegate.m:10:-[GCAppDelegate start]; "
    data = io.BytesIO()
    with zipfile.ZipFile(data, "w") as z, warnings.catch_warnings():
        warnings.simplefilter("ignore")  # two files with one name
        z.writestr("bugreport.log", line + "normal\nFREE-TEXT not a log line\n" + line + "a\u200bb \u202eback \U000e0041\U000e0042 end\n"
                   + line + "<b style='color:white'>WHITE</b>\n" + line + "far" + " " * 300 + "RIGHT\n" + "\n" * 50 + "BELOW\n"
                   + (line + "again\n") * 4 + "AFTER-REPEATS\n")
        z.writestr("bugreport.log", "SECOND-COPY\n")
        z.writestr("BugReport.log", "THIRD-COPY\n")
        z.writestr("settings_\u200bx.json", b'{"a": "broken \xff byte"}')
        z.writestr("track_1.db", b"SQLite format 3\0IN-DATABASE")
        z.writestr("photo.bin", b"\0\1IN-BINARY")
        z.writestr("long.txt", "x" * (MB + 10) + "PAST-THE-LIMIT")
    return data.getvalue()


def run(client: ConnectStatsClient, config: Config, suite: TestSuite) -> None:
    def check(name: str, ok: bool, details: object = "") -> None:
        suite.start_test(f"bug report: {name}")
        suite.check(bool(ok), f"bug report: {name}", str(details))

    def sql(query: str) -> list:
        with config.db_connection(DATABASE) as conn:
            cursor = conn.cursor()
            cursor.execute(query)
            rows = cursor.fetchall() if cursor.with_rows else []
            conn.commit()
            return rows

    def upload(address: str, data: bytes, **fields: str):
        """As the app sends it. The address is believed because the request comes from the Docker network."""
        r = client._pool.request("POST", f"{client.base_url}/bugreport/new", headers={"X-Forwarded-For": address},
                                 fields={"applicationName": "ConnectStats", "version": "11.0", "commonid": "-1", **fields,
                                         "file": ("bugreport.zip", data, "application/zip")})
        body = r.data.decode()
        form = re.search(r'action="\?id=(\d+)&amp;t=([0-9a-f]+)"', body)
        return r.status, body, (int(form[1]), form[2]) if form else (0, "")

    def row(report_id: int) -> tuple:
        return (sql(f"SELECT filename, filesize, description, email FROM gc_bugreports WHERE id = {report_id}") or [()])[0]

    client.request("GET", "bugreport/new")  # creates the tables
    sql("DROP TABLE IF EXISTS gc_bug_uploads")
    sql("DELETE FROM gc_bugreports")
    good = _zip()

    # --- what is kept
    status, body, (rid, token) = upload("198.51.100.1", good, description="x", email="a@example.com")
    check("a zip is kept, with the form", status == 200 and token and 'id="commonid"' in body
          and re.fullmatch(r"\d{4}/\d{2}/bugreport_\d{8}_\d+\.zip", row(rid)[0]) and row(rid)[1] == len(good), (status, row(rid)))
    check("the upload doesn't set description or email", row(rid)[2:] == (None, None), row(rid))
    status, body, (other, _) = upload("198.51.100.1", b"not a zip")
    check("another file isn't, but the report is taken", status == 200 and other == rid + 1
          and row(other)[0].startswith("ERROR: not kept") and row(other)[1] is None and "could not be saved" in body, (status, row(other)))

    # --- the form: stored, and one notification
    def describe(text: str, t: str):
        return client.request("POST", f"bugreport/new?id={rid}&t={t}", fields={"description": text, "email": "a@example.com"})

    describe("wrong token", "0" * 32)
    check("the form needs the report's token", row(rid)[2] is None, row(rid))
    first = describe("first", token)
    check("the form is stored", first.ok and row(rid)[2:] == ("first", "a@example.com") and b"Thank you" in first.body, row(rid))
    sql(f"UPDATE gc_bugreports SET notified = '2020-01-01' WHERE id = {rid} AND notified IS NOT NULL")
    describe("second", token)
    check("and notified once", str(sql(f"SELECT notified FROM gc_bugreports WHERE id = {rid}")[0][0]).startswith("2020-01-01")
          and row(rid)[2] == "second", row(rid))

    # --- the review: the admin sees everything, an agent gets exactly that
    status, _, (bad, bad_token) = upload("198.51.100.5", _hostile_zip(), version="11.0\u200b", platformString="iPhone\u202e")
    def tell(text: str) -> None:
        client.request("POST", f"bugreport/new?id={bad}&t={bad_token}", fields={"description": text, "email": "a@example.com"})

    tell("It crashes\u200b <script>x</script>\n| not mine")
    path = f"bugreport/list?id={bad}"
    check("the page needs the admin's password", client.request("GET", path).status == 401)
    page = client.request("GET", path, headers=ADMIN).body.decode()
    code = re.search(rf"/bugreport {bad} ([0-9a-f]{{16}})</code>", page)
    check("the page has a review code", code, page[:300])
    code = code[1] if code else ""

    def export(given: str):
        return client.request("GET", f"bugreport/export?id={bad}&review={given}", headers=ADMIN)

    given = export(code)
    text = given.body.decode()
    shown = html.unescape(re.sub(r"<[^>]*>", "", re.search(r'<pre class="review">(.*)</pre>', page, re.S)[1]))
    check("the export is what the page shows, to the character", given.status == 200 and shown == text.rstrip("\n"), (given.status, len(shown), len(text)))
    for what, part in {"a line that isn't in the log's format": "| FREE-TEXT", "a second file of the same name": "| SECOND-COPY",
                       "the same name in other capitals": "| THIRD-COPY", "a zero width space": "a[U+200B]b", "a change of direction": "[U+202E]back",
                       "invisible tag letters": "[U+E0041][U+E0042]", "a broken byte": "broken [byte FF] byte", "text pushed to the right": "far [300 blanks] RIGHT",
                       "text pushed down": "| BELOW", "a hidden character in a field": "| 11.0[U+200B]", "in the description": "| It crashes[U+200B] <script>",
                       "a line that imitates ours": "| | not mine", "in a file name": "| settings_[U+200B]x.json"}.items():
        check(f"visible: {what}", part in text and part in shown, text[:1500])
    check("no hidden character is left", not re.search(r"[^\n\x20-\x7e]", text), re.findall(r"[^\n\x20-\x7e]", text)[:5])
    check("nor markup of the report in the page", "<script" not in page and "<b style" not in page)
    check("what can't be shown isn't given, and is named", "IN-DATABASE" not in text and "IN-BINARY" not in text and "PAST-THE-LIMIT" not in text
          and "| track_1.db (database," in text and "| photo.bin (not text," in text and "[24 bytes more, not included]" in text, text[-600:])
    check("the page warns", all(w in page for w in ("Two files are called", "hidden or broken characters", "not in the format of the app", "long.txt is cut")))
    log = client.request("GET", f"{path}&file=bugreport.log", headers=ADMIN).body.decode()
    check("the log view hides no line either", "FREE-TEXT" in log)
    check("nor one that follows repeated lines", "[REPEATED" in log and "AFTER-REPEATS" in log, log[-600:])
    check("the list shows hidden characters", "11.0[U+200B]" in client.request("GET", "bugreport/list", headers=ADMIN).body.decode())
    check("another code is refused", [export(c).status for c in ("", "0" * 16, code[:-1])] == [409] * 3 and b"FREE-TEXT" not in export("0" * 16).body)
    check("the export needs the password", client.request("GET", f"bugreport/export?id={bad}&review={code}").status == 401)
    tell("Changed after it was read")
    check("a report changed after the review is refused", export(code).status == 409)

    heavy = io.BytesIO()
    with zipfile.ZipFile(heavy, "w", zipfile.ZIP_DEFLATED) as z:
        z.writestr("lines.txt", "\n " * 400_000 + "AFTER-LINES")
        z.writestr("bytes.txt", b"\xc3\xa9" * 500_000 + b"\xffAFTER-BYTES")
    _, _, (heavy_id, _) = upload("198.51.100.7", heavy.getvalue())
    r = client.request("GET", f"bugreport/list?id={heavy_id}", headers=ADMIN)
    check("files made to stop the check are shown to their end", r.status == 200 and b"AFTER-LINES" in r.body and b"AFTER-BYTES" in r.body, (r.status, len(r.body)))

    many = io.BytesIO()
    with zipfile.ZipFile(many, "w") as z:
        for i in range(250):
            z.writestr(f"f{i}.txt", f"content-{i}.")
    _, _, (many_id, _) = upload("198.51.100.6", many.getvalue())
    page = client.request("GET", f"bugreport/list?id={many_id}", headers=ADMIN).body.decode()
    check("a zip with too many files is cut, and says so", "content-199." in page and "content-200." not in page and "f200.txt" not in page
          and "[50 more files, not included]" in page and "50 more files in the zip" in page and "and 50 more" in page)

    # --- limits
    got = [upload("198.51.100.2", good)[0] for _ in range(11)]
    count = sql("SELECT COUNT(*) FROM gc_bugreports")[0][0]
    check("the 11th in an hour from one address is refused", got == [200] * 10 + [429] and count == 15, (got, count))
    check("not one from another", upload("198.51.100.3", good)[0] == 200)
    got = [upload(f"2001:db8:0:1::{i}", good)[0] for i in range(1, 12)]
    check("an IPv6 /64 is one address", got == [200] * 10 + [429], got)
    sql("UPDATE gc_bug_uploads SET ts = NOW() - INTERVAL 2 HOUR")
    check("and can again an hour later", upload("198.51.100.2", good)[0] == 200)
    check("no address is stored", all(re.fullmatch(r"[0-9a-f]{64}", r[0]) for r in sql("SELECT sender FROM gc_bug_uploads")))

    def not_kept(why: str) -> bool:
        status, body, (report_id, _) = upload("198.51.100.4", good)
        return status == 200 and why in (row(report_id)[0] or "") and row(report_id)[1] is None and "could not be saved" in body

    sql(f"UPDATE gc_bugreports SET filesize = {1100 * MB} WHERE id IN ({rid}, {rid + 2})")
    check("over the day's space the report is taken without its file", not_kept("24 hours"))
    sql(f"UPDATE gc_bugreports SET filesize = {2000 * MB}, updatetime = '2020-01-01' WHERE filesize IS NOT NULL")
    check("over the whole space too", not_kept("is full"))

    _retention(check, sql)
    sql("DELETE FROM gc_bugreports")
    sql("DROP TABLE gc_bug_uploads")


def _retention(check, sql) -> None:
    """bugreport/clean.php: a report goes after a year, with its file."""
    now = datetime.now()

    def clean(*options: str) -> subprocess.CompletedProcess:
        return subprocess.run(["php", "clean.php", *options], cwd=BUGREPORT_DIR, capture_output=True, text=True)

    def add(report_id: int, days: int | None, description: str | None = "text") -> Path:
        sent = now - timedelta(days=days or 4000)
        name = f"{sent:%Y/%m}/bugreport_{sent:%Y%m%d}_{report_id}.zip"
        file = BUGS_DIR / name
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_bytes(b"zip")
        sql("INSERT INTO gc_bugreports (id, filename, filesize, description, updatetime) VALUES "
            f"({report_id}, '{name}', 3, {'NULL' if description is None else repr(description)}, "
            f"{'NULL' if days is None else repr(f'{sent:%Y-%m-%d %H:%M:%S}')})")
        return file

    def ids() -> list[int]:
        return sorted(r[0] for r in sql("SELECT id FROM gc_bugreports"))

    sql("DELETE FROM gc_bugreports")
    old, undated, recent, blank = add(9001, 367), add(9002, None), add(9003, 363), add(9004, 1, None)
    orphan = old.with_name(old.name.replace("9001", "9000"))
    orphan.write_bytes(b"zip")
    extracted = BUGS_DIR / "sqlite" / "9001_old.db"
    extracted.parent.mkdir(exist_ok=True)
    extracted.write_bytes(b"db")
    os.utime(extracted, (now.timestamp() - 367 * 86400,) * 2)
    files = [old, undated, recent, blank, orphan, extracted]

    r = clean("--dry-run")
    check("the clean-up can say what it would delete", r.returncode == 0 and "Would delete older than 365 days: 2 reports, 4 files" in r.stdout
          and ids() == [9001, 9002, 9003, 9004] and all(f.exists() for f in files), r.stdout + r.stderr)
    check("an unknown option deletes nothing", clean("--dryrun").returncode == 2 and ids() == [9001, 9002, 9003, 9004])
    r = clean()
    check("a report goes after a year, with its file", r.returncode == 0 and ids() == [9003, 9004]
          and [f.exists() for f in files] == [False, False, True, False, False, False], r.stdout + r.stderr)

    sql("UPDATE gc_bugreports SET updatetime = '2020-01-01', email = 'a@example.com'")
    r = clean()
    check("the newest row stays for its id, without its content", r.returncode == 0
          and sql("SELECT id, description, email, filename FROM gc_bugreports") == [(9004, None, None, None)], r.stdout + r.stderr)
    recent.unlink(missing_ok=True)
