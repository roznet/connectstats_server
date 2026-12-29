# Deleting a User

Two ways in, one deletion (`UserDeletion`): the operator's command below, and [from the app](#from-the-app).

> `php delete_user.php <cs_user_id>` deletes everything we hold about one user and disconnects them from Garmin, when they ask for it (GDPR, issue #6). Command line only, for the operator. It can't be undone.

The other cleanups aren't enough for this: `cleanup_inactive_users.php` keeps the account and its logins, and `user_disconnect` keeps the data.

## Use

From `api/connectstats`, in the app or worker container:

```bash
php delete_user.php 123                               # report and code, changes nothing
php delete_user.php 123 --execute --confirm=<code>    # deletes
```

Before it: be sure that the person asking owns the account. The report shows the dates of the account, the last use and the activities, to compare with what they say.

## What protects against a mistake

- **A report first.** `--execute` needs the code printed by the report. The code belongs to that user and works for one to two hours, so a wrong number, or an old line of the shell's history, deletes nobody. It isn't a secret: it proves that the report was just made.
- **One user per run.** No list, no "all". An unknown option is an error.
- **Command line only**, as this folder is served.
- Refused: the smoke test account, a user whose logins point to another user, and a copy of real data (`sandbox` without the `dev` table), whose Garmin credentials may be live.

## Order, and why

1. **Garmin** (`DELETE user/registration`), while we have the credentials. If Garmin doesn't confirm, it stops and nothing is deleted.
2. **Logins, Garmin tokens and MCP connections**, in one transaction (`McpPairing::sign_out()`): nothing new comes in, and Claude or Antigravity lose access at once.
3. **Garmin's raw notifications** (`cache_*`, `error_*`). One notification can hold several users: only this user's entries are taken out of `cache_*`, as the rest may not be processed yet. In `error_*` the whole row goes.
4. **Stored FIT files, then their `assets` rows.** A file that can't be deleted keeps its row and stops the run: without the row nobody would find the file.
5. **All other rows**, `activities` and `fitfiles` last as they lead to the rest.
6. **`tokens` and `users`**, unless the user logged in again meanwhile. As `users` goes last, a run that failed is simply run again.
7. **Check**: every table with a `cs_user_id` or `userId` column is searched again, whatever it is. Rows left are listed and the exit code is 1. Running the command again doesn't clear them, as the `users` row is gone by then ("no such user"): they have to be deleted by hand. This is also how a table added later, and forgotten in `UserDeletion::TABLES`, is noticed.

- **Rows are read first, then deleted by their key.** `fitfiles`, `fitsession` and `weather` have no index on the user: a `DELETE` by user would lock the whole table for the time of the scan, and Garmin's pushes with it. The reads lock nothing, but take minutes on production.
- **A failed query throws.** `sql_helper`'s reads return an empty list on an error, which here would mean "no files to delete".

## `--without-garmin`

Garmin isn't called. Needed when:
- an earlier run was confirmed by Garmin, then failed (the message says so);
- we have no credentials left: the user was already deregistered, or their refresh token was refused. In the second case the consent can still exist at Garmin: ask the user to remove ConnectStats in Garmin Connect. Pushes that still come aren't linked to a user, and `cleanup_inactive_users.php --include-orphans` removes them.

## Afterwards

- Garmin sends its deregistration webhook a few seconds later: it finds nothing and is answered 200.
- If they come back they are a new user, with a new `cs_user_id` and the initial backfill.
- The app gets a 401 and asks for a login. What it stored on the phone stays there.

## From the app

`POST /api/connectstats/delete_account` ([api-endpoints](api-endpoints.md), "Delete account") stores the request and signs the user out everywhere. The work is `connectstats/delete_requested.php --run`, every 5 minutes from the worker's crontab. All the rules are in `api/lib/AccountDeletion.php`.

A row of `user_deletions` is a request that isn't finished:

| State | Our data | Signing in | Goes on until |
|---|---|---|---|
| `deleting` | not all gone | refused, 409 `deletion_in_progress` | every table is empty of the user |
| `garmin` | gone | allowed, and calls the rest off | Garmin has confirmed, or there are no credentials left |
| no row | - | - | - |

- **The crontab, not the queue**: the deletion reads the largest tables for minutes, and the queue stops a task after 60 seconds. The same line picks up a run that was stopped, and tries again after a failure, with pauses from 5 minutes to 6 hours.
- **Our data goes whatever Garmin answers**, unlike in the command above. An operator can wait for Garmin; a user who asked shouldn't.
- **The credentials for Garmin outlive the login.** `garmin_oauth2` stays until Garmin has confirmed. The secret of an OAuth 1.0 login *is* the app's login, so it moves to `user_deletions.oauth1_logins`.
- **Every table is checked before the `users` row goes**, not after: rows that are left make the next run try again. A table that `UserDeletion::TABLES` doesn't know keeps the request open, and the status check reports it.
- **The first run waits 5 minutes** (`QUIET_SECONDS`), so that a download that had begun is over. Tasks that start later skip the user.
- **What Garmin still sends is dropped** at the webhook and in the queue (`without_deleted_users`), in both states. If the database can't tell who that is, everything is kept: losing everybody's activities would be worse.
- **One lock per Garmin user** (`cs_login_*`) for a login being stored, a request, and the job talking to Garmin. Without it, a late retry could read the credentials of a new login and disconnect it. A login that can't get it in 5 seconds is a 503.
- **A refused sign-in leaves Garmin's new credentials** with the request, as the user has just given their consent again: the job removes that one.
- **Who is offered it**: config `account_deletion_allowed_users` (a list, or `'all'`; nobody by default). Set it once the line is in the crontab the worker runs: `docker/worker/crontab` has it, but a deployment that sets `CRONTAB` to its own file needs it there, and the worker restarted. Without the job a request is stored and nothing is deleted.
- **Before the first real deletion**, look at the size of `error_garmin_oauth2` (`SELECT COUNT(*)`), if it exists: the user's rows there are found by reading the whole table, once per user, while the lock is held. Clean up a very large one first.

When something is wrong, the status check (`check_status.sh`) fails: our data still there after 6 hours, or no confirmation from Garmin after 3 days. In the worker, from `api/connectstats`:

```bash
php delete_requested.php                       # who is waiting, since when, the last error
php delete_requested.php --run --now --user=N  # try again at once
php delete_requested.php --give-up-garmin=N    # our data is gone and Garmin never confirms: stop asking
```

Known and accepted: a user who signs in at the very moment Garmin confirms an earlier retry can be disconnected by Garmin's deregistration webhook. They sign in again.

## Not covered

- **Bug reports**: another database, with no link to the user. Find them by email, by hand.
- **Logs** (`mcp.log`, task logs, the web server's): they hold the user's number, which leads nowhere once the user is gone, and expire.
- **Backups**: until they expire. After restoring one, delete again the users deleted since.
- **A download or a push being processed at that very moment** can leave a row or a file without an owner: `cleanup_inactive_users.php --include-orphans --orphan-assets` removes them.
- What the user already sent to an AI provider through an MCP client.
