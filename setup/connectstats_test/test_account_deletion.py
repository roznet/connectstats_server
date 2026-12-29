"""A user deletes their account from the app: connectstats/delete_account.php, then delete_requested.php, which the worker's
crontab runs. Called by test_delete_user.py, whose own users and seeds it shares. Own Garmin userIds "erase-*" and
"busy-erase-*": Garmin's mock never confirms the second ones."""

import base64
import json
import os
import subprocess
import tempfile
from concurrent.futures import ThreadPoolExecutor
from typing import Callable

from .client import ConnectStatsClient, Response
from .config import Config
from .runner import TestSuite

ENDPOINT = "api/connectstats/delete_account"


def run(client: ConnectStatsClient, config: Config, suite: TestSuite, api_dir: str, sql: Callable, seed: Callable, rows_of: Callable) -> None:
    def check(name: str, ok: bool, details: object = "") -> None:
        suite.start_test(f"account deletion: {name}")
        suite.check(bool(ok), f"account deletion: {name}", str(details)[-1500:])

    def php(*args: str, folder: str = "connectstats") -> tuple[int, str]:
        r = subprocess.run(["php", *args], cwd=os.path.join(api_dir, folder), capture_output=True, text=True, timeout=120)
        return r.returncode, r.stdout + r.stderr

    def job(user: int, *options: str, php_options: tuple = ()) -> tuple[int, str]:
        return php(*php_options, "delete_requested.php", "--run", "--now", f"--user={user}", *options)

    def b64(text: str) -> str:
        return base64.urlsafe_b64encode(text.encode()).decode().rstrip("=")

    def login(garmin_id: str) -> Response:
        return client.request("POST", "api/connectstats/user_register_oauth2", fields={
            "code": f"code.{b64(garmin_id)}", "code_verifier": "v" * 64, "redirect_uri": "connectstats://oauth"})

    def bearer(who: dict) -> dict:
        return {"Authorization": f"Bearer {who['server_token']}"}

    def delete(who: dict, **fields: str) -> Response:
        return client.request("POST", ENDPOINT, headers=bearer(who), fields={"token_id": str(who["token_id"]), "confirm": "delete", **fields})

    def signed_in(who: dict) -> int:
        return client.request("GET", f"api/connectstats/validateuser?token_id={who['token_id']}", headers=bearer(who)).status

    def said(r: Response) -> tuple:
        try:
            return r.status, json.loads(r.body)
        except ValueError:
            return r.status, r.body

    def request_of(user: int) -> tuple:
        rows = sql("SELECT deletion_state, attempts, last_error FROM user_deletions WHERE cs_user_id = %s", (user,))
        return rows[0] if rows else ()

    def garmin_agrees(garmin_id: str) -> None:
        """The mock answers by the user in the token"""
        sql("UPDATE garmin_oauth2 SET access_token = %s WHERE userId = %s", (f"at.{b64('erase-agrees')}.0", garmin_id))

    def push(*garmin_ids: str, summary: str) -> tuple[int, int]:
        """HTTP status, and how many of these notifications were stored"""
        r = client.post_json("api/garmin/activities", {"activities": [{"userId": g, "summaryId": summary, "startTimeInSeconds": 1600000000} for g in garmin_ids]})
        return r.status, sql("SELECT COUNT(*) FROM cache_activities WHERE json LIKE %s", (f'%"{summary}"%',))[0][0]

    accepted = (200, {"state": "deleting", "garmin": "automatic"})
    sql("DELETE FROM user_deletions")

    # Who may, and how
    busy, phone, tablet, other = "busy-erase-1", login("busy-erase-1").json_data, login("busy-erase-1").json_data, login("erase-other").json_data
    user, bystander = phone["cs_user_id"], other["cs_user_id"]
    sql("DELETE FROM backfills WHERE cs_user_id IN (%s, %s)", (user, bystander))
    files = seed(user, busy), seed(bystander, "erase-other")
    before, others = rows_of(user, busy), rows_of(bystander, "erase-other")
    r = client.request("GET", f"api/connectstats/validateuser?token_id={phone['token_id']}", headers=bearer(phone))
    check("validateuser says that it's available", (r.json_data or {}).get("account_deletion") == "available", r.body)
    refusals = {
        "GET": (client.request("GET", f"{ENDPOINT}?token_id={phone['token_id']}&confirm=delete", headers=bearer(phone)), 405),
        "no confirmation": (delete(phone, confirm=""), 400), "wrong confirmation": (delete(phone, confirm="yes"), 400),
        "another user's login": (client.request("POST", ENDPOINT, headers=bearer(other), fields={"token_id": str(phone["token_id"]), "confirm": "delete"}), 401),
        "no login": (client.request("POST", ENDPOINT, fields={"token_id": str(phone["token_id"]), "confirm": "delete"}), 401),
    }
    check("refused: wrong method, not confirmed, another login", all(r.status == s for r, s in refusals.values())
          and said(refusals["no confirmation"][0]) == (400, {"error": "confirmation_needed"}) and signed_in(phone) == 200 and not request_of(user),
          {k: said(r) for k, (r, _) in refusals.items()})
    off = ('$_SERVER["argv"] = []; include("../shared.php"); $p = new GarminProcess(); foreach([NULL, [], [%d], "all", "*"] as $v){'
           ' $p->api_config["account_deletion_allowed_users"] = $v; echo json_encode($p->account_deletion_for_app(["cs_user_id" => %d, "userId" => "x"])); }'
           ' echo json_encode($p->account_deletion_for_app(["cs_user_id" => 1, "userId" => GarminProcess::SMOKE_USER_ID]));'
           ' $p->api_config["account_deletion_allowed_users"] = "all"; echo json_encode($p->account_deletion_for_app(["cs_user_id" => 1, "userId" => GarminProcess::SMOKE_USER_ID]));') % (user, user)
    yes = '{"account_deletion":"available"}'
    check("offered to those in the setting only, never to the smoke account", php("-r", off)[1] == f"[][]{yes}{yes}[][][]", php("-r", off))

    # Our database fails: nothing has changed
    sql("RENAME TABLE user_deletions TO user_deletions_away")
    try:
        r, kept = delete(phone), push(busy, summary="erase-nodb")
        again = login("erase-nodb")
    finally:
        sql("RENAME TABLE user_deletions_away TO user_deletions")
    check("a request that can't be stored is a 503, and the login still works", said(r) == (503, {"error": "database"}) and signed_in(phone) == 200, said(r))
    check("Garmin's notifications are kept when we can't tell", kept == (200, 1), kept)
    check("and a login has to try again", said(again) == (503, {"error": "try again"}), said(again))
    sql("DELETE FROM cache_activities WHERE json LIKE '%erase-nodb%'")

    # Asked. An earlier notification still waits in the queue
    waiting = sql("INSERT INTO cache_activities (json) VALUES (%s)", (json.dumps({"activities": [{"userId": busy, "summaryId": "erase-waiting"}]}, separators=(",", ":")),))[0][0]
    r = delete(phone)
    check("accepted", said(r) == accepted and request_of(user) == ("deleting", 0, None), (said(r), request_of(user)))
    live = sql("SELECT COUNT(*) FROM mcp_connections WHERE cs_user_id = %s AND revoked_at IS NULL", (user,))[0][0]
    check("every login and connection has ended", (signed_in(phone), signed_in(tablet), live) == (401, 401, 0) and signed_in(other) == 200, live)
    check("asked again: signed out, and still one request", delete(phone).status == 401 and delete(tablet).status == 401
          and sql("SELECT COUNT(*) FROM user_deletions")[0][0] == 1)
    rc, out = php("delete_user.php", str(user))
    check("delete_user.php leaves it to the job", rc == 1 and "in the app" in out, out)
    r = login(busy)
    check("signing in is refused", said(r) == (409, {"error": "deletion_in_progress"}) and signed_in(phone) == 401
          and sql("SELECT COUNT(*) FROM users WHERE userId = %s", (busy,))[0][0] == 1, said(r))
    mixed = push(busy, "erase-other", summary="erase-mixed")
    kept = sql("SELECT json FROM cache_activities WHERE json LIKE '%erase-mixed%'")
    check("what Garmin still sends is dropped, the other users' isn't", push(busy, summary="erase-dropped") == (200, 0) and mixed == (200, 1)
          and busy not in kept[0][0] and "erase-other" in kept[0][0], (mixed, kept))
    php("runactivities.php", str(waiting), folder="garmin")
    check("nor is what was waiting in the queue stored", sql("SELECT COUNT(*) FROM activities WHERE summaryId = 'erase-waiting'")[0][0] == 0)

    # The job
    rc, out = php("delete_requested.php", "--run", f"--user={user}")
    check("not before the tasks that had begun are over", (rc, out) == (0, "") and request_of(user) == ("deleting", 0, None), out)
    include_path = subprocess.run(["php", "-r", "echo get_include_path();"], capture_output=True, text=True).stdout
    with tempfile.TemporaryDirectory() as folder:
        with open(f"{folder}/config.php", "w") as f:
            f.write("<?php include('/etc/connectstats/config.php'); unset($api_config['save_to_s3_bucket']);")
        rc, out = job(user, php_options=("-d", f"include_path={folder}:{include_path}"))
    state = request_of(user)
    check("stopped halfway: noted, and the user can still not sign in", rc == 1 and state[:2] == ("deleting", 1) and "could not be deleted" in state[2]
          and os.path.exists(files[0]) and login(busy).status == 409, (out, state))
    rc, out = job(user)
    left = rows_of(user, busy)
    check("then goes on: our data is gone, though Garmin hasn't confirmed", rc == 1 and set(left) == {"user_deletions", "garmin_oauth2"} and not os.path.exists(files[0])
          and request_of(user)[0] == "garmin" and "429" in request_of(user)[2], (out, sorted(left), request_of(user)))
    check("the test had a row in every table", len(before) >= 20, sorted(before))
    check("Garmin's notifications are still dropped", push(busy, summary="erase-later") == (200, 0))
    checks = [php("delete_requested.php", "--check")]
    sql("UPDATE user_deletions SET requested_at = requested_at - 4 * 86400 WHERE cs_user_id = %s", (user,))
    checks.append(php("delete_requested.php", "--check"))
    check("the status check fails when it takes days", checks[0] == (0, "") and checks[1][0] == 1 and f"user {user}" in checks[1][1], checks)
    garmin_agrees(busy)
    rc, out = job(user)
    check("Garmin confirms: nothing is left", rc == 0 and rows_of(user, busy) == {} and "http 204" in out, (out, sorted(rows_of(user, busy))))
    check("the other user has every row as before, and their file", all(set(r) <= set(rows_of(bystander, "erase-other").get(t, [])) for t, r in others.items())
          and os.path.exists(files[1]) and signed_in(other) == 200, [t for t, r in others.items() if not set(r) <= set(rows_of(bystander, "erase-other").get(t, []))])
    check("and may sign in as a new user", login(busy).json_data.get("cs_user_id", user) != user)

    # Back before Garmin has confirmed
    who = login("busy-erase-2").json_data
    delete(who)
    job(who["cs_user_id"])
    pending = request_of(who["cs_user_id"])
    back = login("busy-erase-2").json_data
    garmin_agrees("busy-erase-2")
    rc, out = job(who["cs_user_id"])
    check("signing in again calls Garmin's retry off", pending[0] == "garmin" and back["cs_user_id"] != who["cs_user_id"] and (rc, out) == (0, "")
          and signed_in(back) == 200 and sql("SELECT COUNT(*) FROM garmin_oauth2 WHERE userId = 'busy-erase-2'")[0][0] == 1, (pending, out))
    check("and their notifications are stored", push("busy-erase-2", summary="erase-back") == (200, 1))

    # Garmin never confirms: the operator stops it
    who = login("busy-erase-3").json_data
    delete(who)
    early = php("delete_requested.php", f"--give-up-garmin={who['cs_user_id']}")
    job(who["cs_user_id"])
    rc, out = php("delete_requested.php", f"--give-up-garmin={who['cs_user_id']}")
    check("giving up on Garmin, only once our data is gone", early[0] == 1 and rc == 0 and rows_of(who["cs_user_id"], "busy-erase-3") == {}, (early, out))

    # Garmin refuses the refresh: the credentials are gone, nobody is left to tell
    who = login("revoked-erase").json_data
    sql("UPDATE garmin_oauth2 SET access_expires_ts = 0 WHERE userId = 'revoked-erase'")
    delete(who)
    first = job(who["cs_user_id"])
    check("credentials that Garmin refuses end it too", request_of(who["cs_user_id"]) == () and rows_of(who["cs_user_id"], "revoked-erase") == {}, (first, sorted(rows_of(who["cs_user_id"], "revoked-erase"))))
    who = login("erase-nocredentials").json_data
    sql("DELETE FROM garmin_oauth2 WHERE userId = 'erase-nocredentials'")
    r = delete(who)
    rc, out = job(who["cs_user_id"])
    check("without credentials the app is told, and our data goes", said(r) == (200, {"state": "deleting", "garmin": "by_user"}) and rc == 0
          and rows_of(who["cs_user_id"], "erase-nocredentials") == {}, (said(r), out))

    # Twice at the same moment, from two devices
    pair = [login("erase-twice").json_data for _ in range(2)]
    with ThreadPoolExecutor(2) as pool:
        answers = [said(r) for r in pool.map(delete, pair)]
    check("two devices at once: one deletion", accepted in answers and all(a == accepted or a[0] == 401 for a in answers)
          and sql("SELECT COUNT(*) FROM user_deletions WHERE userId = 'erase-twice'")[0][0] == 1 and job(pair[0]["cs_user_id"])[0] == 0, answers)

    # OAuth 1.0. The mock's userId is "user-" + token, and it checks the signature with "secret-" + token
    old = sql("INSERT INTO users (userId) VALUES ('user-erase-old')")[0][0]
    tokens = [sql("INSERT INTO tokens (cs_user_id, userId, userAccessToken, userAccessTokenSecret) VALUES (%s, 'user-erase-old', %s, %s)", (old, t, f"secret-{t}"))[0][0]
              for t in ("erase-old", "erase-old-2")]
    url = f"{client.base_url}/{ENDPOINT}"
    r = client.request("POST", ENDPOINT, headers=client._oauth_header(url, "erase-old", "secret-erase-old"), fields={"token_id": str(tokens[0]), "confirm": "delete"})
    client.clear_token_cache()
    after = client.request("GET", f"api/connectstats/validateuser?token_id={tokens[1]}",
                           headers=client._oauth_header(f"{client.base_url}/api/connectstats/validateuser?token_id={tokens[1]}", "erase-old-2", "secret-erase-old-2"))
    check("an OAuth 1.0 login has the same right, and all of them end", said(r) == accepted and after.status == 401, (said(r), after.status))
    r = client.request("GET", "api/connectstats/user_register?userAccessToken=erase-old&userAccessTokenSecret=secret-erase-old")
    check("an OAuth 1.0 login is refused too", said(r) == (409, {"error": "deletion_in_progress"}), said(r))
    rc, out = job(old)
    check("Garmin is told of each of its logins", rc == 0 and out.count("http 204") == 2 and rows_of(old, "user-erase-old") == {}, out)

    usage = [php("delete_requested.php", a) for a in ("--force", "--now", "--user=1")]
    r = client.request("GET", "api/connectstats/delete_requested?--run")
    check("the script: known options only, never over the web", all(rc == 2 for rc, _ in usage) and r.status == 403, (usage, r.status))

    sql("DELETE FROM cache_activities WHERE json LIKE '%erase-%'")
    for (garmin_id,) in sql("SELECT userId FROM users WHERE userId LIKE 'busy-erase-%' OR userId = 'erase-other'"):
        garmin_agrees(garmin_id)
        (user,), = sql("SELECT MAX(cs_user_id) FROM users WHERE userId = %s", (garmin_id,))
        php("-r", f'include("../shared.php"); (new GarminProcess())->account_deletion()->request({user});')
        job(user)
    check("all of this test's users are gone", sql("SELECT COUNT(*) FROM users WHERE userId LIKE '%erase-%' AND userId NOT IN ('erase-stays', 'erase-gone', 'limited-erase')")[0][0] == 0
          and sql("SELECT COUNT(*) FROM user_deletions")[0][0] == 0)
