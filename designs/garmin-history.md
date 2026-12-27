# Garmin history of one's own account

## Overview

Garmin's Health API only pushes what is uploaded after connecting, and its backfill may not reach
further back than 5 years (`backfill.md`). A Garmin Connect **personal API key** gives access to one's
own account, with the original files. `setup/garmin_history/` uses it to get years of history.

Three steps, the first two on the owner's own computer:

1. `fetch.py` downloads the activity list and the original files, as they are.
2. `clean.py` turns them into what the server stores, corrected where needed. No network, and it can
   be run again at any time without asking Garmin again.

3. `api/connectstats/import_history.php` adds what the server lacks (below).

For the server's owner only for now. A way for other users to
send their old files needs its own design first (abuse, trust in files the server didn't get from Garmin).

```bash
withsecrets -k GARMIN_PERSONAL_API_KEY -- python3 setup/garmin_history/fetch.py ~/garmin-history \
    --start 2011-01-01 --end 2019-12-31
python3 setup/garmin_history/clean.py ~/garmin-history --fitjson PATH
python3 setup/garmin_history/test_garmin_history.py    # no network, no fitjson
```

Python 3.11 or later. `clean.py` needs Garmin's SDK to convert TCX files (`requirements.txt`): without it they are
exported as they are, with a doubt. `fitjson` is built from github.com/roznet/FitFileParser.

## Rules

- **The key never goes on the server.** It opens a whole Garmin account, is for personal use only by
  Garmin's terms, and is read from the environment, never from an argument.
- **The archive is never in a repository**: GPS tracks and health data. `fetch.py` refuses a folder inside
  one, and makes it readable by its owner only.
- **`raw/` is never changed.** Every correction is made in `export/`, which is rebuilt from scratch, and is
  listed in `export/report.json`.

## The personal API

Seen in December 2026, on `https://personal.connectapi.garmin.com`:

- `POST /personalapitoken-service/personal-api/personal-api-key/token` with `Authorization: ApiKey KEY`
  answers the bare token, not JSON. It lasts 24 hours.
- `GET /activitylist-service/activities/search/activities` lists activities by date, in pages.
- `GET /download-service/files/activity/ID` answers a zip with the original file: FIT, or TCX for the oldest.
  An activity without a file (typed in by hand) can answer 500, always: `fetch.py` notes it in
  `raw/failed.json` and goes on, and stops when 5 fail in a row. The next run asks for them again.
- Garmin publishes no rate limit. `fetch.py` asks one thing at a time with a pause, waits on 429
  (3 times, or as long as `Retry-After` says), then stops. Running it again resumes.

The list is not resumed half way, as its pages are by offset: an interrupted list starts again.

## The export

- `activities.jsonl`: an activity per line, as an entry of Garmin's `activities` push, without `userId`.
  `summaryId` is the Garmin Connect activity id in both APIs, so an activity the server has is recognised.
- `files.jsonl`: `summaryId`, `startTimeInSeconds`, `fileType`, `path`, `bytes`, `sha256`.
- `report.json`: by activity, `fixes` (corrected), `doubts` (kept as it is, worth knowing), `duplicate_of`
  (left out).

## Corrections

| What | Why |
|---|---|
| **Dates in the file** more than a day away from Garmin's start are all moved by the difference (`fitdates.py`) | A watch whose clock was never set counts from when it was switched on, which reads as 31 Dec 1989. `activity_metrics` and the app take dates from the file. Garmin's summary has the right start. The result is parsed again to check it. A file whose clock was set on the way is left alone, with a doubt |
| **`deviceName`** from the file's `creator` device | The personal API doesn't give it |
| **Same recording uploaded twice** (same start, duration and distance): one is kept | It would count twice in every total. The one kept has a file and a real type, then the lowest id |
| **`_V2` types** get their former name | The app doesn't know them and drops the activity |
| **TCX files** are converted to FIT (`tcx.py`) | The server extracts nothing from TCX, and the app reads only running and cycling. Laps and points come from the TCX, the sport, climb, steps and averages from Garmin's summary: a TCX has no climb, and calls a hike "Running". The new file is parsed and compared with the TCX point by point, and dropped if it differs |
| **Heart rate under 30** is left out | A sensor that reads nothing |
| **Maximum speed** that isn't possible for the sport is left out, with its pace | A GPS jump. Missing is better than wrong |
| **Zeros** that mean "not measured" are left out (distance, speed, heart rate...) | As in Garmin's pushes |

Activities that overlap without being the same are both kept, with a doubt.

## Import

```bash
# from api/connectstats in the container, as the user that writes data (-u 2000)
php import_history.php --user=ID --from=FOLDER [--before=2020-01-01]                   # counts only
php import_history.php --user=ID --from=FOLDER --execute --log=FILE [--limit=10]
php import_history.php --user=ID --undo=FILE [--execute]
```

`HistoryImport` (`api/lib/HistoryImport.php`) adds an activity the server doesn't have (by `summaryId`, then by
start time), and gives its file to one that has none. **It changes nothing else.**

- **The app gets them by its sync cursor**: new rows have ids above the ones it has seen, whatever their date
  (`api-endpoints.md`).
- **The activity is inserted last**, in one statement, its file already stored, linked and parsed. Otherwise the app
  could sync it before its file. Each one is committed on its own: rows of a long transaction would show up below the
  cursor of an app that synced meanwhile, and never reach it.
- **The file is linked by `summaryId`**, not by start time.
- Files are parsed by `reprocess_fit_file()`: session, metrics, best efforts and track, never the weather. No push.
- **It refuses a user with no activity in common with the export**, so that it can't go to the wrong account.
- It stops at the first failure, and running it again goes on. The log lists the new ids, for `--undo`, which removes only
  those. A phone that has synced them keeps its copy. A file row Garmin had pushed without its user gets the user, and
  keeps it after an undo.
- It also stops when Garmin has pushed the activity, or its file, since the counting: running it again skips it.

### Repair

```bash
php import_history.php --user=ID --from=FOLDER --repair                                  # counts only
php import_history.php --user=ID --from=FOLDER --repair --execute --log=FILE --keep=FOLDER2
```

Corrects what the server has wrong in the activities it already holds, by two narrow rules:

- **Summaries** (`wrong_values()`): Garmin's pushes until about October 2019 had elevation gain and loss 100 times too small, and
  some run cadences halved. A value is replaced only when it is too small by exactly that factor, in a recording with the
  same start, duration and distance. Everything else in the summary stays, also where it differs from the export.
- **Files** (`needs_file()`): damaged ones (`storage.md`) and those announced by Garmin and never stored. Then the session,
  metrics, best efforts and track are computed as for an import. An intact file is never replaced, even if it isn't the
  exported one: since 23 January 2026 Garmin's pushes leave its undocumented messages out of the file, the download has them.

After a stop, run it again: a file that was stored but not yet computed from is counted in `files to compute from`, and
only that part is done. A file without a session stays in that count, as nothing can be computed from it. Stored TCX and
GPX files are left alone.

The old values are in the log, and the damaged files are copied to `--keep`. `--undo` doesn't take repairs back.
Ids don't change, so **the app sees corrected summaries only by reloading all**, and a track it already has only by pulling
down on the activity.

Tests: `setup/test_import_history_db.php` (run by `test.py full`).
