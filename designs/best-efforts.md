# Best Efforts and Sections

> Best power, heart rate, pace and climb rate per activity and over a date range, for the MCP server: **built** (issue #82, schema v19). Then a light track per activity, to find every pass over a point or a section: **built** (issue #86, schema v20). The tools' common rules are in [mcp-tools](mcp-tools.md), ingestion in [health-mcp](health-mcp.md).

## Intent

Answer "is my 5 min power better than six weeks ago?" and "every time I climbed this road" without opening FIT files at query time.

- **Calculated once, at import**, where the records are already parsed. A question reads stored rows.
- **Only for users who connected an AI client**: nothing else reads these rows.
- **Exact, and defined here**. The app has its own calculation today, which reads power too low (below). It moves to this definition later: roznet/connectstats#186.

## The calculation

`api/lib/ActivityEfforts.php`: pure functions, from a parsed document to rows. They take the session's records, its pauses and the rule for standing still from `ActivityMetrics`, so moving time and best efforts agree on them.

1. Running total at each record: value x seconds since the record before. A record stands for the time since the one before it, as in `get_interval_stats`.
2. The best average over `T` is the largest rise of the total over `T`, divided by `T`. The total is made of straight lines, so the best window starts or ends on a record. Checking only those, with two pointers, is exact and linear per duration. No resampling.
3. Pace is the same with time as a function of distance: the shortest time over a distance. Climb rate is the same as power, on the change in altitude.
4. Keep where the best starts, so that the effort can be looked at with `get_interval_stats`.

| Metric | Points |
|---|---|
| `power` | 5, 15, 30 s, 1, 2, 3, 5, 8, 10, 12, 20, 30, 45, 60, 90 min |
| `hr` | the same, from 1 min |
| `pace` (on foot) | 400 m, 1 km, 1 mile, 5 km, 10 km, half marathon |
| `climb_rate` | 10, 20, 30, 60 min |

3, 5, 8, 12 and 20 min are there for critical power and threshold estimates later.

**Rules**
- **The main value never crosses a pause.** When joining across pauses gives a better one, it is stored too, with the paused seconds. The tool shows the unbroken one first.
- **Standing still without a pause counts**, as 0 W: many riders don't pause at a red light. Each point says how many of its seconds were standing still. So rides in traffic say more about 1 to 5 min than about 20 min.
- A hole of more than 30 s in the recording ends a window, like a pause (`MAX_WEIGHT_S` of the streams).
- **Power above 2,500 W is ignored** as a sensor error. To check on real rides.
- **Heart rate is calculated for every source**, and each point says `strap`, `wrist` or `unknown`. The tool can filter: a wrist sensor can jump and set false bests.
- No smoothing, no monotonic correction, no cap at the activity's maximum: an exact curve can rise slightly in places.
- **Climb rate is net**: altitude at the end minus altitude at the start, per hour. Noise then only counts at the two ends (2 m over 10 min is 12 m/h), where a sum of rises would add up all of it and need a filter with a threshold to choose. The price: a descent inside the window takes away from it, so on rolling ground it is less than the ascent per hour. Windows that don't climb give no point.
- **What the altitude does in a pause counts for nothing**: a cable car taken with the timer stopped is no climb. Not calculated for resort skiing, whose lifts run with the timer. A lift, a drive or a flight recorded in another sport does give a false best.
- **Standing still** is the rule of moving time for the sport, and the one for on foot when the sport has none. NULL when the file has neither speed nor distance (a trainer).
- **Pace** is for running, walking and hiking, on the device's own distance. No limit on speed: a GPS jump can give a false best.
- A missing value is bridged for up to 30 s. **Power of 0 in every record is a device without a meter**, not an effort of 0 W.
- Of equal windows, the earliest. Values to 0.1 (W, bpm, s, m/h).

A change to any of this needs a new `ActivityEfforts::VERSION`, the cases below made again, and the history run again.

### How it is proved

`setup/efforts_cases/*.json`: 12 invented activities, each with its input columns and the expected curves (pauses, holes, multisport, sensor errors, no power meter). `setup/efforts_reference.php` calculates the expected values second by second, trying every window, and shares nothing with the real code; `--write` makes the files again. `setup/test_activity_efforts.php` compares both on these and on random activities, and checks some values worked out by hand. The app is to run the same files.

### Why not the app's algorithm

Compared with a script that ports it, at its default step of 10 s, on two sample rides of the app's repository, in W:

| Duration | Ride 1: app | exact | Ride 2: app | exact |
|---|---|---|---|---|
| 30 s | 237 | 274 | 310 | 352 |
| 5 min | 164 | 168 | 149 | 162 |
| 20 min | 124 | 132 | 114 | 125 |

It takes one instant every 10 s, averages one sample too many, and lowers later points to keep the curve falling. A steadier ride was much closer, heart rate was within about 1 bpm, and pace within a second except one 400 m (2.3 s). It also calculates every possible duration, so its work grows with the square of the length.

**PHP here, Swift in the app, the same test files.** The app's plan (`stats-graphs-modernization.md`, 7.1) was one Swift package running on both sides. The core is about 15 lines, and a binary shared across repositories costs more than it saves. What must be shared is the definition above and the files that prove it: input columns and expected results as JSON, invented or anonymised, run by both test suites.

## Storage

### `activity_efforts`

One row per session of a file (multisport: one per leg) and metric: a curve is one row.

| Column | |
|---|---|
| `file_id`, `session_index`, `metric` | primary key |
| `cs_user_id`, `start_time` | whose, and when (UTC epoch seconds) |
| `efforts_version` | version of the definition: the history job refills older rows |
| `points` | JSON, `[[300,168,802,0], ...]`: duration in s (distance in m for pace), value (seconds for pace), start in the session in s, pauses included, seconds standing still (NULL: unknown) |
| `joined` | JSON, NULL when no better: the same, with the paused seconds |

- **Index (`cs_user_id`, `metric`, `start_time`)**, created with the table: `ensure_schema()` doesn't add one later. A query then reads one user's rows, whatever the size of the table.
- **Every session has a row for each metric**, with `points` `[]` when it wasn't recorded, is too short, or isn't for that sport. That separates "no power meter" from "not calculated yet", and gives the number of activities with data.
- **`points` NULL: nothing is known**, because the file is damaged or its records couldn't be read. The tool counts it as not calculated. The file isn't tried again before a new version, and such a row never replaces curves from an intact copy, not even those of an older version.
- Sport and HR source come from `activity_metrics` by its key.
- **Not one row per point**: about ten times the rows, and a curve is always read whole.
- **Not a file or a database per user**: more to back up and protect for a few MB each.
- **No stored monthly or all-time bests**: calculated from the rows when asked, so a deleted or corrected activity needs no rebuild.
- It replaces the reserved `activity_metrics.best_efforts`, which stays NULL. That table is filled for every user, and has one version for all its columns.

### `activity_tracks` (built, issue #86)

One row per session: `file_id`, `session_index` (primary key), `cs_user_id`, `start_time` (index `user_start` with `cs_user_id`, created with the table), `track_version`, `point_count`, the box around the track (`min_lat`, `max_lat`, `min_lon`, `max_lon`), and `points`.

It puts GPS tracks in the database, hence MCP users only, and the user's deletion removes it.

- **`api/lib/ActivityTrack.php`**, pure like `ActivityEfforts`, from the same parsed document and `ActivityMetrics::session_records()`.
- **A point** once 25 m from the one kept before, and where the track turns back by more than 10 m before that (the end of a U-turn would be cut off, and the way up and the way down past it would merge). Each holds: time since the start of the session (pauses included, as `get_interval_stats`), position, distance (the device's, else along the positions), and running totals of moving seconds, heart rate x seconds and seconds with a heart rate, power x seconds and seconds with a power.
- **Averages are differences of the totals**, weighted as in `get_interval_stats`: a record stands for the timer's time since the one before, up to 30 s. A missing value adds nothing, so the seconds that had one are a total of their own. Exact over the records between two stored points; a pass's ends are interpolated.
- **Moving** is the rule of `moving_s` (`ActivityMetrics::moving_time()`): the timer for a run, a speed per sport otherwise, the timer when nothing says.
- **Holes**: two positions more than 30 s apart start a new piece, and no line joins two pieces. A tunnel or a lost signal gives no false pass; a pause where the watch records nothing is a hole too, which costs nothing.
- **`points`**: zlib of the count, then each field in turn as 32-bit differences in a fixed step (1 s, 1e-5° = 1.1 m, 1 m, 10 bpm x s...). Values are rounded once, so decoding gives them back exactly. Smaller codes (varints) save 17% more, but the MCP decodes hundreds of tracks a question and `struct` does 32-bit in C.
- **`point_count` 0 and `points` empty**: no position (indoor, trainer), a row so that "no GPS" and "not calculated" stay apart. **NULL**: the records couldn't be read (damaged, too large to parse with records). As for the efforts, such a row never replaces a track from an intact copy, of any version, and isn't tried again before a new version.
- `fit_file_is_current()` checks `track_version` too, for these users: after a new `ActivityTrack::VERSION` (or the first deploy) `mcp_history_again.php` fills the past.
- Shared cases: `setup/track_cases/*.json` (`php setup/track_cases.php --write`), invented activities in invented places with the stored track and questions whose number of passes was worked out by hand. `setup/test_activity_track.php` checks every point against a plain sum over every record, and 40 random activities; `mcp_server/tests/test_sections.py` checks the passes against a slow search on every record.

### Size

Estimated from sample files, before the database's overhead:

| | Per activity | 3,000 activities | If it were every user, per year (~580,000 activities) |
|---|---|---|---|
| Efforts | ~0.6 KB | ~2 MB | ~0.35 GB |
| Track | 1 to 2.5 KB | 3 to 7 MB | ~1 GB |

Everything can be rebuilt from the FIT files. Measured for the track: the sample ride of the tests (16.9 km, 3,666 records) gives 606 points in 2.9 KB, 14 ms to calculate. With the first steps tried (0.1 s, 1e-6°) it was 4.5 KB.

## Filling and deleting

- **New files**: at import, for users with a row in `mcp_history`, so who connected a client once. Not only while a connection is live: the history of a user who comes back doesn't run again, and would have a gap. Saved last, by `GarminProcess::save_activity_efforts()`, which never throws: a failure loses the best efforts of one file, not its import.
- **History**: the job of a first connection (`lib/McpHistory.php`), newest files first. Each task logs its files and seconds, the last one the time since the start. `history_notice` covers the time until it ends.
- **Again, by hand**: users whose history is already `done` need it once more after a new version: `mcp_history_again.php --user=N | --all`, dry run without `--execute`. It leaves a `running` history alone, whose newest files can then miss the new version: run it again for that user.
- **With the user's other data**: `cleanup_inactive_users.php` (by the index) and `delete_user.php` delete the rows. The MCP's MySQL user has SELECT on them (`create_db_user.sh`), so that script runs before the new MCP service starts.
- **After a disconnect**: rows are kept for a while, so that connecting again is quick. How long is **open, to be measured**: how long the history job takes to fill them again. Fast: 30 days. Slow: much longer. Known so far: 4.6 files/s in the reprocessing of 2,550 files, about 10 min, but not with the queue's own job.

## Speed

Measured on a Mac, so slower on the server:

| Step | Time |
|---|---|
| One curve, 35 min ride (2,085 records) | 2 ms |
| One curve, 12 hours (42,709 records) | 42 ms |
| Best of 60 stored curves | 0.3 ms |
| Best of 2,900 stored curves | 11 ms |

The last two are without the database's read, not measured yet. All four metrics of a 12-hour file with pauses, in the cloud: 0.38 s and 19 MB of memory; a 1-hour ride: 9 ms.

## Tools

### `get_best_efforts(metric, sport, start_date, end_date, activity_id, hr_source)` (built)

`mcp_server/connectstats_mcp/efforts.py`. Scope `activities:read`. For a date range, or for one activity.

- Per point: value, activity, date, start in the activity, seconds standing still, and for heart rate the source.
- How many activities were in the range, how many had the metric, and how many aren't calculated: weeks without the power meter must not read as lost fitness.
- A better value across pauses is next to the unbroken one, in `across_pauses`.
- Dates and sport are the activity's (`activities`), as in the other tools. Rows are found by the index, then by `file_id` for the few activities whose Garmin start time isn't the file's.
- Without a sport, power on foot and on a bike are mixed: the answer says to ask for one sport.
- Two periods are two calls.
- A higher heart rate curve isn't better fitness, only a harder effort. The tool's description says so.

### `find_section_efforts(points | stretch, radius_m, sport, start_date, end_date, limit)` (built, issue #86)

`mcp_server/connectstats_mcp/sections.py`. Scope `activities:read`. Replaces the index of map cells planned before (#66): searching one user's tracks, most of them skipped by their box, needs no index, and reading the FIT file of every candidate would be hundreds of files on a daily route.

- **A point**: every pass of every activity, with when in it (`at_s`), the direction (compass and degrees) and how close. Newest first.
- **Two points, in order**: every pass from the first to the second, with start and end in the activity (for `get_interval_stats`), distance, elapsed and moving time, heart rate with its source, power. Ranked by elapsed time.
- **Or a stretch of a known activity** (`activity_id` and `start_s`/`end_s` or `start_km`/`end_km`, as `get_interval_stats`): its two ends are taken from its stored track.

Decided 2026-12-25 (in the issue), and how it is built:
1. **Passing is 30 m by default** (`radius_m`, 5 to 200), measured to the line between two track points, not to the points.
2. **Every pass is returned**, so hill repeats work. A new pass starts only once a point of the track has been further than the radius. Of a pass, the closest moment, interpolated along its line. No margin beyond the radius: with one, the way up and the way down past a point near the end of a U-turn merged into one pass, whose closest moment could be on the way down.
3. **One tool.** A section is the latest pass at the first point before each pass at the second: only in the order asked. Two points that are the same are a loop, lap after lap.
4. **Another way**: a pass whose length differs by more than 10% from the reference is shown with `other_way`. The reference is the stretch's own length, or **with two points the median of the passes found**: most passes of a section take the usual way.
5. **Direction** is always given: compass at the start of the pass.
6. **Pauses**: elapsed and moving time are both given, ranked by elapsed.

- **`has_power`** on every pass, and a note when one has none: Garmin can file an e-bike ride as plain cycling, and it then ranks among the others. The answer must not present such a pass as fitness.
- **Counts**: activities in the range, with a track, without a position, not calculated (no row, NULL, a newer version or unreadable), and searched (box near enough). `passes_found` with a `limit` on those returned.
- **Rows**: by the user's index and time, as `get_best_efforts`, without `points`; boxes are tested in Python with the radius as margin (a box across the 180° meridian, 360° wide, is always searched); then `points` of the candidates by primary key. Sport and dates are the activities'.
- **Positions asked about are not logged** (only the tool's name and size are), and the answer gives no coordinates, of the question or of tracks.
- Speed: a section over 1,000 candidate tracks of 600 points is about 0.7 s in Python (decode 0.3 s).

## Order

1. [x] `activity_efforts`, the calculation with its shared test files, import and history job, `get_best_efforts`
2. [ ] Measure the history job, then set the delay after a disconnect
3. [x] `activity_tracks` and the section tool (issue #86)
4. [ ] The app: roznet/connectstats#186
5. [ ] Later: threshold heart rate and critical power from the curves, by the rules of the app's `training-zones.md`

## Acceptance tests

In the test suites:
- Equal to a brute-force calculation on the test files.
- `get_interval_stats` on the window of a best gives the same average.
- A file with a pause: unbroken and joined values both right.

To check on real data, after the deploy:
- Best times of a few runs close to Strava's.
- The 2,500 W limit and the share of standing still, looked at on real rides.
- Sections: on a climb done often, no pass missed and none false with 30 m and 10%, else change them; some elapsed times against Strava's segment efforts; the time of a search over a whole history, and the table's size against the estimate.
