# Bug Reporting System

> In-app bug report submission, storage, and admin review for ConnectStats iOS app.

## Intent

Lets users submit bug reports directly from the iOS app. The app uploads a zip file containing logs and databases, then the user fills in a description and optional email. An admin dashboard lets you browse, view parsed logs, reply to users, and clean up old data.

This is a self-contained subsystem in `bugreport/` with its own database config and `BugReport` class (defined twice: once for submission in `bugreport.php`, once for admin viewing in `list.php`).

## Architecture

### Endpoints

| File | Role | Access |
|------|------|--------|
| `new.php` | Submission form + processing | Public (from iOS app) |
| `status.php` | JSON status check (enabled/disabled, min version) | Public (app polls this) |
| `list.php` | Admin dashboard for browsing/viewing reports | Admin |
| `export.php` | A report by `id`: JSON, `&zip` its zip, `&review=<code>` its reviewed text (409 if the code isn't the text's) | Admin |
| `review.php` | Library: `ReportReview`, the reviewed text and the hidden characters | No output |
| `clean.php` | Daily: delete files without description/email, and reports after a year | CLI only |

### Core Class: `BugReport` (bugreport.php)

Handles the submission side:
- Constructor auto-creates `gc_bugreports`, `gc_app_status`, and `gc_minimum_version` tables if missing
- Loads app status (disabled state, minimum version) from DB
- `process()` dispatches between `save_bugreport()` (file upload) and `update_bugreport()` (form submit)
- `status()` returns JSON for the app to check before submitting
- `send_email_if_necesssary()` emails the report to a configured address (Resend, or PHP `mail()`), once per report

### Admin Class: `BugReport` (list.php)

Separate class with the same name for the admin view:
- `run($getargs)` dispatches based on query params (`id`, `errors`, `commonid`, `all`, `needreply`, `nonblank`)
- `show_review()` is a report's page: the whole text and its code (see Review)
- `show_one_for_id()` with a `file` opens one file of the zip: `bugreport.log` with color-coded rendering
- `summary_with_errors()` scans all zips for `E ERR` lines and displays them inline
- `redirect_reply()` marks a report as replied and opens a `mailto:` link

## Submission Flow

Two-stage process driven by the iOS app:

1. **Stage 1 - File upload**: App POSTs to `new.php` with `$_FILES['file']` (zip) plus metadata fields (`version`, `platformString`, `systemName`, `systemVersion`, `applicationName`, `commonid`). Server saves zip to `bugs/YYYY/MM/bugreport_YYYYMMDD_<id>.zip` and creates a DB row.

2. **Stage 2 - Description form**: Server renders an HTML form with the `id`. User enters description + optional email, submits. Server updates the DB row, then optionally sends an email notification.

The page is shown in the app's web view, so it is styled like the app's iOS settings screens (system font, grouped background, rounded cards, the app's `#3583f3` accent, light and dark mode) with inline CSS and no external assets. Two pieces of its markup are a contract with the app: the app reads the hidden `#commonid` input with JavaScript to link follow-up reports, and the app's test target checks for `<input type="submit" class="buttonbox" value="submit" id="submit_button"/>` verbatim. Restyle through CSS, not by changing those elements.

### Upload limits

Anyone can upload, and the files are on the same disk as the database, so a full disk would stop everything. `save_bugreport()` checks, in `config_bugreport.php` keys with defaults:

| Key | Default | Past it |
|---|---|---|
| `max_uploads_per_hour` | 10 per address (an IPv6 /64 counts as one) | 429, nothing stored |
| `max_daily_mb` | 2048, files of the last 24 hours | Report taken, file not kept |
| `max_total_mb` | 20480, all files | Same |
| `min_free_mb` | 5120 free on the disk | Same |

- **A report without its file beats no report**: only the per-address limit refuses. Otherwise the form is shown with a notice, and `filename` says why (`ERROR: not kept, ...`, also in the notification and the PHP log). A file that isn't a zip is treated the same way.
- The app shows whatever page comes back, whatever the status, so a refusal is a page with a 429 (503 if the lock wasn't free in 20 s).
- Addresses aren't stored: `gc_bug_uploads` holds a keyed hash, for an hour.
- `description` and `email` are ignored at upload (the app never sends them there): `clean.php` deletes files of reports without them, so an upload alone can't escape the nightly cleanup.
- PHP has received the whole file (64 MB at most) in its temporary folder before any of this runs.
- When the total is full it stays full until old reports are deleted: a described report's file goes after a year only.

### Gatekeeping (checked before showing the form)

- **Minimum version**: `gc_minimum_version` table stores required app/system versions. Outdated apps get a "please update" message.
- **Disabled state**: `gc_app_status` table with enum `ok | disabled | message`. When disabled, form is replaced with a notice.

The `status.php` endpoint exposes this as JSON: `{"status": 1}` (ok) or `{"status": 0, "message": "..."}`.

## Data Model

### `gc_bugreports`

| Column | Type | Purpose |
|--------|------|---------|
| `id` | INT | Primary key (manually assigned as max+1) |
| `filename` | VARCHAR(256) | Relative path to zip in `bugs/` directory |
| `platformString` | VARCHAR(256) | Device model (e.g., "iPhone14,2") |
| `applicationName` | VARCHAR(256) | App name (default: "ConnectStats") |
| `systemName` | VARCHAR(256) | OS name |
| `systemVersion` | VARCHAR(256) | OS version |
| `description` | TEXT | User's bug description (filled in stage 2) |
| `version` | VARCHAR(256) | App version |
| `email` | VARCHAR(256) | Optional contact email |
| `commonid` | VARCHAR(256) | Groups related reports from same user/session |
| `filesize` | INT | Zip file size |
| `updatetime` | DATETIME | When the report was created |
| `replied` | DATETIME | When admin replied (set by `redirect_reply`) |
| `update_token` | VARCHAR(64) | In the form's address: only the uploader can fill in the report |
| `notified` | DATETIME | When the notification was claimed. Set once: sending the form again changes the report but sends no email. Cleared if the email failed |

### `gc_bug_uploads`

`upload_id`, `ts`, `sender` (keyed hash of the address): the uploads of the last hour, for the per-address limit.

### `gc_app_status`

State enum (`ok`, `disabled`, `message`) with a text message. Latest row wins.

### `gc_minimum_version`

`app_minimum_version` and `system_minimum_version` as VARCHAR, plus a text message. Latest row wins.

## Review: what the admin reads is what an agent gets (review.php)

Anyone can send a report, and the app repo's `/bugreport` skill gives it to a coding agent. The safeguard is that the admin
reads it first, so nothing may be hidden from the admin, or differ in what the agent gets.

- **One text.** `ReportReview::build()` makes one document of the fields, the description and every text file in the zip. A report's
  page (`list?id=N`) shows it, `export?id=N&review=<code>` sends it: same function, same characters.
- **The code** is a hash of that text, shown on the page as the command to copy. The form can be sent again after the admin has read a
  report: the code no longer matches, and the export answers 409.
- **Hidden characters are written out** (`visible()`): zero width, direction, tag letters, controls, odd spaces, variation selectors, blank
  letters as `[U+200B]`, broken bytes as `[byte FF]`. Emoji made of several characters are too: readable, not pretty. Long runs of
  blanks and empty lines become `[300 blanks]`: they push text out of sight. Someone who types `[U+200B]` gets the same text, highlight
  and count as a real hidden character: a false alarm, never a miss.
- **The check can't lose text.** If a regular expression fails on a text made for it (PCRE limits), the whole text is written with every non-ASCII
  byte as `[byte FF]`.
- **Lines sent with the report start with `| `**, so a report can't imitate the document's own lines.
- **Nothing is dropped silently.** Databases, binary files and what is over the size limits are named under "not included", and aren't in
  the export either. Two files of one name (the page would show one, unzipping keeps the other) are both shown, with a warning.
- **Log lines that aren't in the app's format are highlighted**, with links to them: the easiest place to hide text in a long log.
  `show_review()` finds a log's lines by what `build()` writes: a file name ending in `.log`, then `content:`. Change both together.
- The rest of the admin pages and the notification email use the same `visible()`.

What it can't do: a sentence inside an ordinary log line of a long log is only as visible as the admin's patience, and the content of databases is
never reviewed. The skill treats both as data.

## Log Parsing (list.php)

The log view (`list?id=N&file=bugreport.log`, linked from the report's page) parses `bugreport.log` from inside the zip. Each line is matched against:
```
YYYY-MM-DD HH:MM:SS.sss pid LEVEL:filename:line:method; message
```

Other lines are shown highlighted, never dropped. Parsed lines get:
- Color coding: info (black), warn (green), err (red bold), web (blue), start (bold)
- GitHub source links: `https://github.com/roznet/connectstats/blob/main/ConnectStats/src/<file>#L<line>`
- Duplicate collapsing: consecutive identical lines become `[REPEATED N]`
- Compact/full toggle: compact omits pid, shows shorter source references

The admin can also extract `.db` files from the zip into `bug_data_directory/sqlite/`; open them locally with a SQLite client.

## Key Choices

- **Two-stage submission**: The app uploads the file first, then the user fills in text. This keeps the file upload separate from user input and lets the server assign an ID before the form.
- **Manual ID assignment**: `id = max(id) + 1` rather than auto-increment, under a MySQL lock (`GET_LOCK('bugreport_upload')`) so that two uploads can't get the same id. It also makes the limits exact, without rewriting an old table. The `commonid` field links related reports.
- **Separate BugReport classes**: The submission and admin classes are in different files with different responsibilities. They share the same class name but are never loaded together.
- **CLI-only cleanup**: `clean.php` guards against web access and only runs from command line.
- **A report is deleted after a year** (`MAX_DAYS`, promised in `privacy/PRIVACY.md`): its row, its zip, and databases extracted from it. Files go by the date in their name. The newest row is emptied, not deleted, whatever its age: the next id is the highest plus 1. `php clean.php --dry-run` counts first.

## Gotchas

- The two `BugReport` classes have the same name — never include both `bugreport.php` and `list.php` in the same request.
- `mailto:` in `list.php`: the address was typed by anyone, so it's validated and encoded (`x@y.z?bcc=...` would add recipients to the reply). An invalid one leaves the recipient empty.
- File paths in `saved_file_name()` use `strftime`, which is deprecated in PHP 8.1+. Consider migrating to `date()` or `DateTime`.
- The email notification method is named `send_email_if_necesssary` (typo in the original: should be `send_email_if_necessary`).

## References

- Code: `bugreport/` directory
- Config sample: `bugreport/config_bugreport.sample.php`
- Related: [api-endpoints](api-endpoints.md), [database-schema](database-schema.md)
