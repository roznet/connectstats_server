# MCP Tools: Health, Session Detail, Comparisons

> Step 1 (daily health, fixes to the first tools) and step 2 (the FIT reader; laps, splits, sets, streams, interval stats, moving time) are built, and so is step 3 (best efforts, sections). What the MCP server's tools return, checked against real data. Signing in is in [mcp-auth](mcp-auth.md), how the data gets here in [health-mcp](health-mcp.md).

## Intent

An AI coach should be able to check recovery before a hard session, analyse a session in detail, and compare sessions over months. Rules for every tool:

- Facts, not advice: no readiness score of our own.
- Few tools, compact answers. Units in field names. Local time plus UTC offset.
- **NULL for a missing value, never 0** or a sensor's "not set" code.
- Each value is `measured`, `garmin_estimate` or `computed`, stated **once per answer** in a `sources` map by field name, not on every row.
- Read only, the signed-in user only.

## Tools

| Tool | Scope | Status |
|---|---|---|
| `get_data_overview`, `list_activities`, `get_activity`, `get_training_summary` | `activities:read` | Built |
| `get_daily_health(start_date, end_date)` | `health:read` | Built |
| `get_activity(activity_id, include=[laps, splits, sets, raw, location])` | `activities:read` | Built |
| `get_streams(activity_id, metrics, resolution_s=10, start_s, end_s)` | `activities:read` | Built |
| `get_interval_stats(activity_id, intervals)` | `activities:read` | Built |
| `get_best_efforts(metric, sport, start_date, end_date, activity_id, hr_source, top)` | `activities:read` | Built |
| `find_section_efforts(point, to_point, stretch, sport, start_date, end_date, within_m, limit)` | `activities:read` | Built |

**Laps, splits and sets are part of `get_activity`, not tools of their own** (decided 2026-12-22): they are read together with the activity, and each extra tool costs context in every conversation. Streams are separate: large, with their own parameters.

## Step 1: daily health and fixes (built, issue #64)

### `get_daily_health`

`mcp_server/connectstats_mcp/health.py`. One flat row per date from `health_daily`, 28 days by default, 184 at most. A sleep belongs to the date of waking up, as Garmin dates it.

- Sleep: start, end, total, deep, light, REM and awake minutes, naps, score, Garmin's own descriptor
- Overnight: HRV average, respiration (computed: mean of Garmin's curve), skin temperature deviation, SpO2
- Day: resting HR, steps, average stress, Body Battery high, low and at wake
- 7 and 28-day averages of HRV and resting HR (computed), each with the number of values used. Our own definition: the mean of the values in the 7 or 28 days ending with that day. It isn't Garmin's "HRV Status" (see "Checked against real data"), and the tool says so
- `night` (`recorded`, `not_synced`, `no_data`), `day_complete`, and per answer how far the watch's data goes and when it last came

**Choices**
- **Every date has a row**, also without data: a gap must show. But none before the first day we have, nor after today where the user is (the offset of their last sleep): these would read as gaps of the user.
- **`not_synced` or `no_data`** comes from the `dailies` records, which cover a day from midnight until the watch's last sync. A missing night is `not_synced` until its day is complete: one that ended this morning may still come. A night after it, or a complete day, makes it `no_data`. A weight or a blood pressure doesn't count: they say nothing about the watch.
- **A day is complete when the next one starts where it ends**, or after 24 h when there is no next one. Days of 23 h and 33 h exist.
- **`night` and `day_complete` have a second copy** in the app's API (`api/lib/HealthApp.php`), and the averages one in the app. All run the cases of `setup/health_cases/`: change a rule there first.
- Times carry the offset of the start of the sleep. In the night of a clock change the end is the right moment, but an hour off the clock on the wall.
- **Body Battery at wake** (`health_daily.bb_wake`) is the `stressDetails` sample nearest to the end of the sleep, at most 15 minutes away. Without that limit, a curve that hasn't fully arrived would give an evening value as the one at wake.
- It depends on two types that a sync sends at the same moment. Pushes of one user therefore wait for each other (the `health_settings` row, `FOR UPDATE`): side by side, neither would see the other's record and the value would stay empty.
- `day_duration_s` allows up to 50 h: the day of a flight west is longer than 24 h.
- **The user's flag is checked at every call**, in `ToolAccess`, on top of the scope. Both refusals say what the user can do.
- **No scope is required of every token any more** (`required_scopes` is empty): each tool checks its own, so a connection with activities only keeps working. The service announces both scopes itself, as the SDK announces the required ones. Existing connections need a new approval to get health.
- `history_notice` is about FIT files, so it isn't added to health answers.

**History**: a health backfill reaches back a month, no more ([backfill](backfill.md), "Health backfill"). What came before only builds up from the day a user turns health on, so averages say how many nights they use.

### The other tools

- `list_activities` and `get_activity`: `hr_source`, sensors, training effect and load from `activity_metrics`, and the device from the FIT file when Garmin's summary says `unknown`. A product that `fitjson` only knows by number is left out.
- A multisport file has one row per session: a leg gets the one that starts with it (5 s), the parent none.
- "Not set" is NULL: a heart rate of 0 (measured, resting or threshold) and an altitude of -500 m, FIT's zero. Done when reading, so stored rows need no rewrite. An ascent or a power of 0 is a value.
- `get_activity` leaves out Garmin's raw summary and every coordinate unless `include` asks for `raw` or `location`. `raw` alone has no coordinates.
- **`activities:read` includes where the user has been.** `find_section_efforts` returns no coordinates, but a client can ask about any place and learn whether the user passed it, and when. Accepted on purpose: the same scope already gives positions through `location`. That option keeps coordinates out of answers that don't need them, it is not a permission.
- HR zones, maximum and threshold HR are presented as in force for that activity.
- `sources` replaces the single `source` of a list.

**Moving time** isn't in the files, and Garmin's average speed is distance over *timer* time: pauses are out, standing still isn't. Computed from the records and stored in `activity_metrics.moving_s` (`ActivityMetrics::moving_time()`, since version 2, issue #65), shown as `moving_time_s`. One threshold doesn't fit all:
- Running: timer time, treadmill and files without records included.
- Trail running (version 3): 0.5 m/s. People stop on the way without stopping the watch: timer time was 5 to 13% above Strava. At 0.5 m/s, four runs without a pause are within 2%. (With a pause, Strava gives the timer's time, so those runs can't be compared.) The vertical rule below isn't used: it hid short stops in a climb, 3 to 9% above Strava. The step cadence agrees: below 0.3 m/s there were almost no steps, and on 12 runs less than a minute each had steps below 0.5 m/s. No records: no value.
- Cycling: 0.5 m/s, 0.3 to 5% below Strava on 26 rides (2.4% on average).
- Neither speed nor distance measured (version 4): no value. On an indoor ride without a sensor the watch writes a distance of 0 in every record, and the distance typed in at the end is only in the session, so version 3 gave 0. Not the timer's time either: whether the rider stopped isn't known. The same for a hike or a ski tour recorded without GPS, even when its altitude changes: the vertical rule below would only count the climbs and descents.
- Hiking and ski touring: vertical movement must count too. At 1 m/s, a steady climb of 100 min counts as 14 min. So: 0.3 m/s, or 3 m up or down in a minute. Also walking, mountaineering, snowshoeing and cross-country skiing. Two ski tours were 0.1% below and 4.6% above Strava. The vertical rule may hide short stops there too, as on trail runs: not checked.
- Other sports have no rule and no value: on a downhill ski day, lifts would count as moving.
- Import parses the records for it, for every user: about 2.5 times the parsing (p50 34 ms instead of 14 ms, "Droplet benchmark" in [health-mcp](health-mcp.md)), and 50 MB of PHP memory for a 12-hour file. A file over 8 MB, or one that fails with its records, is imported without them: no moving time (running keeps it, except on trails), everything else as before. The other values stay the same, checked on 9 files.
- **Activities from before have none until they are parsed again**: `reprocess_activity_metrics.php --user=N --execute`. A user who connects for the first time gets it with the conversion of their history; one whose history is done doesn't. The tools leave it out and tell Claude not to take the duration instead.

## Step 2: inside a session

### Reading FIT files: an internal reader (built, issue #65)

**Decided 2026-12-22: read the FIT files on demand, don't copy streams into the database.** The files are the source, and a better `fitjson` applies at once to the whole history.

The MCP service is on the internet, and reaches only MySQL and Caddy ([mcp-auth](mcp-auth.md), "Network and container"). It must not get the S3 keys. So:

```
mcp ──(internal network mcp-fit)──> fit-reader ──> MySQL (whose file, where), S3 cache, S3
      GET file_id + cs_user_id        runs fitjson, answers part of the JSON
```

- `fit-reader`: a small service from the app image that serves one route and nothing else. On `mcp-fit` with `mcp`, and on the default network. A new network between these two doesn't recreate `db`.
- **Not public**: no published port, no route in Caddy, and `mcp-fit` is `internal` like the other MCP networks.
- **Asks who is calling**: `app`, `worker` and Caddy share the default network with it, so it answers only requests with a secret that it shares with `mcp`.
- It checks that the file belongs to `cs_user_id`, which the MCP service takes from the token, never from a tool's parameter. This guards against mistakes, not against an MCP service that was taken over: that one could name any user, as its MySQL user can already read every user's activities.
- Read only, with its own MySQL user: SELECT on the columns of `fitfiles` and `assets` that it needs (`fitfiles.cs_user_id` says whose file it is, so it doesn't need `activities`). MySQL's init scripts run only on an empty data folder, so on production this user is created by hand, like the MCP ones (`create_db_user.sh`), before the reader starts.
- Reuses `data_from_asset_row()` (S3 cache kept 3 days), `fit_missing_bytes()` and the `fitjson` call, with records only for `records=1`. Limits: 10 s for S3, 10 s for `fitjson`, 10 MB for the answer, 4 requests at once, memory and CPU of the container.
- Measured before: S3 read about 80 ms, full `fitjson` p50 34 ms, p99 about 1 s.
- Stopped or failing: the tools say detail isn't available right now, never that the activity has none. An answer over 10 MB (about 29 hours of records, one per second): they say it is too long, as asking again wouldn't help.

| Part | Where |
|---|---|
| The route, its Apache configuration | `docker/fit-reader/` |
| Finds, checks and parses the file | `api/lib/FitReader.php` |
| Its client in the MCP service | `mcp_server/connectstats_mcp/fit_reader.py` |
| Service, network, MySQL user | `docker-compose.mcp.yml`, `docker-compose.mcp-public.yml`, `mcp_server/create_db_user.sh` |

- **It passes on only the `session`, `lap`, `split` and `set` messages**, and for streams a fixed list of columns and the timer's events. Positions need `location=1`. The rest of a file includes the user's profile (weight, age), which nothing asked for.
- **What it found is a `status` in a 200 answer** (`ok`, `not_found`, `no_fit_file`, `damaged`, `unreadable`, `no_session`); 403, 400 and 503 are for a request it refuses or can't serve. So a broken storage or database can never read like a file without laps.
- Another user's file is `not_found`, like one that doesn't exist.
- It runs on the image of `app` and mounts the same `config.php`, for the storage's keys. That file also holds the app's MySQL password: the reader doesn't use it, but whoever took the reader over could read it. Accepted because the reader isn't public, refuses any request without the secret before it reads anything else (the containers on the default network can reach it, but don't have it), and takes two numbers. A config with only the storage's keys would be tighter: not done, as it needs a second file on the server to keep up to date.

### `get_activity(include=...)` (built, issue #65)

`mcp_server/connectstats_mcp/detail.py`.

- **laps**: start offset, timer and elapsed time, distance, pace or speed, average and maximum HR, power, cadence, ascent, descent, trigger. FIT's `distance` trigger is an auto lap.
- **splits**: the watch's own segments, such as climb, transition and descent of a ski tour, with vertical speed.
- **sets**: exercise, reps, weight, duration, rest. FIT gives a category and a number per exercise: add Garmin's name table from the FIT profile, and show `category (number)` for one it doesn't have. Weight 0 on a band exercise means no weight was entered: NULL.

**Choices**
- **Three answers that must not be confused**: a list, an empty list (the file has none), and null with `detail_missing`, which says why the file couldn't be read. Many files from 2018 and 2019 are damaged ([storage](storage.md)): the answer says that this tells nothing about whether the activity had laps.
- **Exercise names** are a table generated from the FIT profile (`mcp_server/make_exercise_names.py`, run again on a new profile). In a set-up workout, category and number give the exact exercise.
- **In a free session the watch can hesitate**: several categories, `unknown` among them, or fewer numbers than categories. Then `exercise` is null and `exercise_candidates` lists them. We never pick one.
- **HR of a set comes from the split message around it**, matched by start time, not by position: one split can cover two sets. Then `hr_covers_sets` says so.
- Rest is on the set before it (`rest_after_s`).
- **Multisport**: a leg gets what starts during its own session (5 s), the parent everything, with the sport of each lap. No session at that time: null, with the reason.
- Cadence on foot is doubled, as FIT counts strides. `avg_cadence` is given on foot and on a bike only, where we know its meaning.
- Speed is over timer time, like Garmin's.
- At most 300 of each, and the answer says how many there are: a ski tour can have 900 climb splits.

**Not verified yet, needs real files**
- Weights: the unit and scale `fitjson` gives, on a set with a known weight.
- An exercise corrected on the watch after the set: whether the file has the correction.
- Sets edited later in Garmin Connect: the stored file is the original, so we expect the edit to be missing. The answer says so.
- Steps per minute of walks and hikes: assumed to be strides in the file, as for runs.

### `get_streams` and `get_interval_stats` (built, issue #65)

`mcp_server/connectstats_mcp/streams.py`.

- Columnar arrays with the real time offsets. Coordinates only when asked for. A point limit, and a `truncated` flag.
- **Averages are weighted by time.** Runs are recorded every second; rides, hikes and tours every 1 to 6 s, more densely when something changes. The plain mean of the points was 3 to 4 bpm off the watch's own average on a ski tour.
- Gaps: a pause (timer events) isn't filled or averaged over.
- Intervals by time or distance, always from full resolution: average and maximum HR, pace, power, ascent, vertical m/h, HR drift between halves.

**Choices**
- **A record stands for the time since the one before**, pauses left out, 30 s at most: a value says nothing about a longer hole in the recording. An interval where HR covers less than 90% of the time says how many seconds it covers.
- A point of a stream is at the real time of its last record. Distance, altitude and position are those of that moment, the rest averages since the point before.
- 1000 points at most, then `truncated` and `next_start_s`. At the default 10 s that is almost 3 hours.
- Speed of an interval is distance over timer time, as for a lap. Its ends fall between two records in proportion.
- **Ascent** counts a change of direction from 3 m. Of 1 to 5 m, that came closest to the watches' own totals on eight sample files: 344 (watch 344), 481 (470), 231 (238), 27 (25), 28 (28), 28 (27), 24 (25). One older file was far off at any value (326, watch 254).
- Recomputed laps of those files are within 1 bpm (maximum HR: 2) and 7 m of the watch's own, over 102 laps.
- A multisport parent has no pace or cadence: they differ per leg. Ask for the leg.
- Power is the watch's own field. A Stryd's, which is a developer field, isn't read.
- No cache of the parsed file: each call parses it again.

**Checked against Strava** (2026-12-24, one run with three pauses): laps have the same distance, times within 1 s, average HR within 1 bpm; stream samples are equal, around the pauses too.

**Not verified yet**: a file recorded at irregular intervals (only invented ones in the tests).

## Step 3: best efforts and sections (built)

[best-efforts](best-efforts.md). `get_best_efforts` (issue #82), and `find_section_efforts` (issue #86): every pass over a point or a section, from a light track per activity rather than the index of map cells planned before.

## Checked against real data (2026-12-22)

| Asked for | Found |
|---|---|
| Health values | 29 nights equal to Garmin Connect's CSV export: score, quality, resting HR, respiration, skin temperature, duration, bed and wake times |
| HRV 7-day average | Close to the export's "HRV Status", within about 1 ms on every night with a full window, but not the same calculation: rounding our mean down gives Garmin's number on most nights, not all. So ours is labelled as computed, and nothing should expect the two to be equal |
| Time zone change | A return trip (+1 h) gave days of 23 h and 25 h that follow each other exactly, and the right date for each night |
| Sleep need | Only in Garmin's export, not in the Health API |
| SpO2 | Empty when overnight Pulse Ox is off |
| HR source | Right on one ride with a strap and one without, the same day |
| Laps | Equal to Strava within 1 s and 1 bpm. Ascent and power aren't comparable: Strava recalculates them |

## Acceptance tests

The first and the third need real data on the server: to check there after the deploy and `health.php N --rebuild`.

- Every night equal to the Garmin CSV export, on the values in "Health values" above. Not the HRV average, which is our own calculation.
- Laps and streams equal to Strava for one run: time, distance and HR. Done 2026-12-24.
- A long flight west: one row per date, no night missing or twice.
- An activity-only connection still works after `health:read` exists, and gets no health.

## References

- Ingestion, `health_daily`, `activity_metrics`: [health-mcp](health-mcp.md), [database-schema](database-schema.md)
- Permissions, network: [mcp-auth](mcp-auth.md)
- Issues that build this plan: #64 (step 1), #65 (step 2). Step 3 gets one once designed. Related: #4 (stats)
