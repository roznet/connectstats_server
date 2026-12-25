# Best Efforts and Sections

> **Plan, nothing built** (decided 2026-12-25). Best power, heart rate, pace and climb rate per activity and over a date range, for the MCP server. Then a light track per activity, to find every pass over a point or a section. The tools' common rules are in [mcp-tools](mcp-tools.md), ingestion in [health-mcp](health-mcp.md).

## Intent

Answer "is my 5 min power better than six weeks ago?" and "every time I climbed this road" without opening FIT files at query time.

- **Calculated once, at import**, where the records are already parsed. A question reads stored rows.
- **Only for users who connected an AI client**: nothing else reads these rows.
- **Exact, and defined here**. The app has its own calculation today, which reads power too low (below). It moves to this definition later: roznet/connectstats#186.

## The calculation

A pure function, next to `ActivityMetrics::moving_time()`:

1. Running total at each record: value x seconds since the record before. A record stands for the time since the one before it, as in `get_interval_stats`.
2. The best average over `T` is the largest rise of the total over `T`, divided by `T`. The total is made of straight lines, so the best window starts or ends on a record. Checking only those, with two pointers, is exact and linear per duration. No resampling.
3. Pace is the same with time as a function of distance: the shortest time over a distance. Climb rate uses altitude, whose noise needs care: not designed.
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
| `points` | JSON, `[[300,168,802,0], ...]`: duration in s (distance in m for pace), value, start in the activity, seconds standing still |
| `joined` | JSON, NULL when no better: the same, with the paused seconds |

- **Index (`cs_user_id`, `metric`, `start_time`)**, created with the table: `ensure_schema()` doesn't add one later. A query then reads one user's rows, whatever the size of the table.
- **A metric that wasn't recorded has a row with empty `points`**. That separates "no power meter" from "not calculated yet", and gives the number of activities with data.
- Sport and HR source come from `activity_metrics` by its key.
- **Not one row per point**: about ten times the rows, and a curve is always read whole.
- **Not a file or a database per user**: more to back up and protect for a few MB each.
- **No stored monthly or all-time bests**: calculated from the rows when asked, so a deleted or corrected activity needs no rebuild.
- It replaces the reserved `activity_metrics.best_efforts`, which stays NULL. That table is filled for every user, and has one version for all its columns.

### `activity_tracks` (with the section tool)

One row per session: `file_id`, `session_index` (primary key), `cs_user_id`, `start_time` (indexed), version, the box around the track (`min_lat`, `max_lat`, `min_lon`, `max_lon`), and `points`: compressed binary, about one every 25 m, with time, position, distance, and running totals of heart rate and power.

It puts GPS tracks in the database, hence MCP users only.

### Size

Estimated from sample files, before the database's overhead:

| | Per activity | 3,000 activities | If it were every user, per year (~580,000 activities) |
|---|---|---|---|
| Efforts | ~0.6 KB | ~2 MB | ~0.35 GB |
| Track | 1 to 2.5 KB | 3 to 7 MB | ~1 GB |

Everything can be rebuilt from the FIT files.

## Filling and deleting

- **New files**: at import, for users with a connection.
- **History**: the job of a first connection (`lib/McpHistory.php`), newest files first. Users whose history is already `done` need it once more. `history_notice` covers the time until it ends.
- **Also with the user's other data**: `cleanup_inactive_users.php` must delete from both tables, and the MCP's MySQL user needs SELECT on them (`create_db_user.sh`).
- **After a disconnect**: rows are kept for a while, so that connecting again is quick. How long is **open, to be measured**: how long the history job takes to fill them again. Fast: 30 days. Slow: much longer. Known so far: 4.6 files/s in the reprocessing of 2,550 files, about 10 min, but not with the queue's own job.

## Speed

Measured on a Mac, so slower on the server:

| Step | Time |
|---|---|
| One curve, 35 min ride (2,085 records) | 2 ms |
| One curve, 12 hours (42,709 records) | 42 ms |
| Best of 60 stored curves | 0.3 ms |
| Best of 2,900 stored curves | 11 ms |

The last two are without the database's read, not measured yet.

## Tools

### `get_best_efforts(metric, sport, start_date, end_date, activity_id, hr_source)`

Scope `activities:read`. For a date range, or for one activity.

- Per point: value, activity, date, start in the activity, seconds standing still, and for heart rate the source.
- How many activities were in the range, and how many had the metric: weeks without the power meter must not read as lost fitness.
- Two periods are two calls.
- A higher heart rate curve isn't better fitness, only a harder effort. The tool's description says so.

### Sections

Replaces the index of map cells planned before: searching one user's tracks, most of them skipped by their box, needs no index, and reading the FIT file of every candidate would be hundreds of files on a daily route.

- **A point**: every activity that passed it, with time and direction.
- **Two points**: every pass in that order, with time, distance, heart rate and power. A pass of another length is flagged: it probably took another way.
- **Or a stretch of a known activity** (activity, start and end), easier than coordinates.
- Open: how close counts as passing, several passes in one activity, one tool or two.

## Order

1. [ ] `activity_efforts`, the calculation with its shared test files, import and history job, `get_best_efforts`
2. [ ] Measure the history job, then set the delay after a disconnect
3. [ ] `activity_tracks` and the section tool
4. [ ] The app: roznet/connectstats#186
5. [ ] Later: threshold heart rate and critical power from the curves, by the rules of the app's `training-zones.md`

## Acceptance tests

- Equal to a brute-force calculation on the test files.
- `get_interval_stats` on the window of a best gives the same average.
- A file with a pause: unbroken and joined values both right.
- Best times of a few runs close to Strava's.
- The 2,500 W limit and the share of standing still, looked at on real rides.
