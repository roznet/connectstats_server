# Deleting a User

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
5. **All other rows**, `activities` and `fitfiles` last as they lead to the rest. What was calculated from the files (`activity_metrics`, `activity_efforts`, `activity_tracks`, which holds GPS tracks) goes by `file_id`, with `fitsession` and `weather`.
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

## Not covered

- **Bug reports**: another database, with no link to the user. Find them by email, by hand.
- **Logs** (`mcp.log`, task logs, the web server's): they hold the user's number, which leads nowhere once the user is gone, and expire.
- **Backups**: until they expire. After restoring one, delete again the users deleted since.
- **A download or a push being processed at that very moment** can leave a row or a file without an owner: `cleanup_inactive_users.php --include-orphans --orphan-assets` removes them.
- What the user already sent to an AI provider through an MCP client.
