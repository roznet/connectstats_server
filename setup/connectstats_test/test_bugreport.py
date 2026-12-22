"""Bug report uploads (bugreport/new.php): what is kept, the limits, one email per report."""

import io
import re
import zipfile

from .client import ConnectStatsClient
from .config import Config
from .runner import TestSuite

DATABASE = "connectstats_bugs"  # docker/dev/config_bugreport.php
MB = 1024 * 1024


def _zip() -> bytes:
    data = io.BytesIO()
    with zipfile.ZipFile(data, "w") as z:
        z.writestr("bugreport.log", "test")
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

    # --- limits
    got = [upload("198.51.100.2", good)[0] for _ in range(11)]
    count = sql("SELECT COUNT(*) FROM gc_bugreports")[0][0]
    check("the 11th in an hour from one address is refused", got == [200] * 10 + [429] and count == 12, (got, count))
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

    sql("DELETE FROM gc_bugreports")
    sql("DROP TABLE gc_bug_uploads")
