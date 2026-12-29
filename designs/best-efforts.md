# Best Efforts and Sections

> Best power, heart rate, pace and climb rate per activity and over a date range, for the MCP server (issue #82, schema v19) and for the app (issue #101, schema v21), and a light track per activity, to find every pass over a point or a section (issue #86, schema v20). All **built**. The tools' common rules are in [mcp-tools](mcp-tools.md), ingestion in [health-mcp](health-mcp.md).

## Intent

Answer "is my 5 min power better than six weeks ago?" and "every time I climbed this road" without opening FIT files at query time.

- **Calculated once, at import**, where the records are already parsed. A question reads stored rows.
- **Best efforts for every user, tracks only for those who connected an AI client.** The app shows the curves too. Tracks are GPS positions that nothing else reads.
- **The past of a user who was there before only when they ask**: their files are stored, but going through all of them for everyone would be hours of work for people who may never look. See "For the app".
- **Exact, and defined here**. The app moves to this definition too, from its own calculation, which reads power too low (below): roznet/connectstats#186.

## The calculation

`fitjson` does it, while it parses the file: "One calculation, in Swift" below. The rule for standing still is the one of moving time (`ActivityMetrics`).

1. Running total at each record: value x seconds since the record before. A record stands for the time since the one before it, as in `get_interval_stats`.
2. The best average over `T` is the largest rise of the total over `T`, divided by `T`. The total is made of straight lines, so the best window starts or ends on a record. Checking only those, with two pointers, is exact and linear per duration. No resampling.
3. Pace is the same with time as a function of distance: the shortest time over a distance. Climb rate is the same as power, on the change in altitude.
4. Keep where the best starts, so that the effort can be looked at with `get_interval_stats`.

| Metric | Points |
|---|---|
| `power` | 5, 15, 30 s, 1, 2, 3, 5, 8, 10, 12, 20, 30, 45, 60, 90 min, 2, 3 h |
| `developer_power` (running) | the same as `power` |
| `hr` | the same, from 1 min |
| `pace` (on foot) | 400 m, 1 km, 1 mile, 5 km, 10 km, half marathon, 30 km, marathon |
| `climb_rate` | 10, 20, 30, 60, 90 min, 2 h |

3, 5, 8, 12 and 20 min are there for critical power and threshold estimates later. The points are the same for every sport, and the longest are there for marathons, long rides and long climbs (issue #93, version 3). One more costs a few bytes per activity, but the history has to run again: add several at once.

**Rules**
- **The main value never crosses a pause.** When joining across pauses gives a better one, it is stored too, with the paused seconds. The tool shows the unbroken one first.
- **Standing still without a pause counts**, as 0 W: many riders don't pause at a red light. Each point says how many of its seconds were standing still. So rides in traffic say more about 1 to 5 min than about 20 min.
- A hole of more than 30 s in the recording ends a window, like a pause (`MAX_WEIGHT_S` of the streams).
- **Power above 2,500 W is ignored** as a sensor error. To check on real rides.
- **The power of a foot pod has its own curve**, `developer_power`: below.
- **Heart rate is calculated for every source**, and each point says `strap`, `wrist` or `unknown`. The tool can filter: a wrist sensor can jump and set false bests.
- **A heart rate above 220 bpm is a sensor error**, and so are the readings next to it, one after the other, as long as they are above 185: a hole (version 5). A strap that reads 235 also reads 210 in the same minute, and either would be a best. On 6,253 activities of one account it changes 13, and the best minute goes from 228 to 210 bpm. What stays under 220 all along can't be told from a hard effort.
- No smoothing, no monotonic correction, no cap at the activity's maximum: an exact curve can rise slightly in places.
- **Climb rate is net**: altitude at the end minus altitude at the start, per hour. Noise then only counts at the two ends (2 m over 10 min is 12 m/h), where a sum of rises would add up all of it and need a filter with a threshold to choose. The price: a descent inside the window takes away from it, so on rolling ground it is less than the ascent per hour. Windows that don't climb give no point.
- **What the altitude does in a pause counts for nothing**: a cable car taken with the timer stopped is no climb. Not calculated for resort skiing, whose lifts run with the timer. An older watch has no mode for skiing and its file says cycling or running: the tool then leaves out the climb rate of an activity that Garmin calls resort skiing, and the pace of one that isn't on foot. That is decided at the question, as the user can correct the type at any time.
- **Standing still** is the rule of moving time for the sport, and the one for on foot when the sport has none. NULL when the file has neither speed nor distance (a trainer).
- **Pace** is for running, walking and hiking, on the device's own distance.
- **Time spent too fast to be on foot is a hole**, for pace and climb rate: below.
- A missing value is bridged for up to 30 s. **Power of 0 in every record is a device without a meter**, not an effort of 0 W.
- Of equal windows, the earliest. Values to 0.1 (W, bpm, s, m/h).

### Foot pod power

A foot pod (Stryd) and a watch that estimates running power are two measures, and don't compare: in one curve, changing from one to the other would look like fitness gained or lost. So they are two metrics (issue #109, version 6), with the same durations, limit and rules. A file with both gives both curves, each from its own field, and one never fills in for the other.

- **Any developer power field counts**, not only Stryd's (decided 2026-12-28 and 29). `fitjson` calls it `developer_power` when the field says that it is FIT's power, whatever its own name, else `developer_Power` when that is its name. The first one that has a value is read. **So a Garmin Connect IQ running power field and a Stryd share this curve**: a runner who changed between those two still has both in it. The files tell them apart (the application id), the stored curves don't.
- **Runs only**: FIT's sport `running`, trail and treadmill included. A power of another app on a ride has no curve, nor one on a walk or a hike.
- 0 W in every record is a foot pod that wasn't there, as for `power`.
- **Not in the streams**: `get_streams` and `get_interval_stats` read the field `power` only, so the numbers of a foot pod effort can't be looked at with them. The tool says so.

### Too fast to be on foot

One drive recorded with the timer running holds every best of a long period: a hike with 10 min at 45 km/h had a best 1 km of 1:12, and the best 10 min climb. So does a bike ride recorded as a hike or a run.

1. **Too fast**: more than **7 m/s** (2:23 per km) over a minute when running, **5 m/s** (3:20 per km) when walking, hiking, mountaineering or snowshoeing.
2. **And the slower parts around it**, as long as every minute there is above 4 m/s: the bends and red lights of the same trip.
3. That time is a hole: no window goes over it, not even a joined one. What is before and after counts. Power, heart rate and standing still don't change.

- Exactly: the time between two records (or a record and a pause) is too fast when any minute that overlaps it is, up to its ends. A minute is one of the timer, pauses left out, and it goes over holes in the recording with their average speed. An activity shorter than a minute has none.
- **One jump of the distance isn't a vehicle**: a step faster than 12.5 m/s, more than any sprinter, counts as 12.5 in that minute. What it counts for in the pace is below.
- About 45 s of walking on each side of a drive go with it, as they share a minute with it. Better too much than a false best.

**Why these limits**, from one account's files (2026-12-25):
- One limit of 6.5 m/s for all, the first idea, left a false 1 km in all three bike rides recorded as hikes (about 2:40 to 3:15): they roll at 6 to 8 m/s between stops. At 5 m/s nothing is left of them. In the real hikes no 1 km is under 5 min, so nothing real is near the limit.
- A run needs more room. At 6.5 m/s a 400 m under about 60 s would go. At 7 m/s, 55 s stays if what is around it is slow. Someone who holds 7 m/s for a minute (an 800 m in 1:54) loses that stretch: accepted.
- Without rule 2, the ride recorded as a run kept a 400 m in 69 s, better than any real one of that account.

**Known limits**
- **A slow lift** that climbs less than 0.6 m/s over 5 min, and a GPS altitude that drifts as slowly: two runs of that account keep a false 10 min above 1,400 m/h.
- The first minute of a drive at the end of a file, when it isn't yet above the limit over a full minute.
- An e-bike ride filed as cycling: speed can't tell.

A change to any rule of the calculation needs a new version ("One calculation, in Swift" has the steps), the cases below made again, and the history run again. The app's users come by themselves: "For the app", "A new version".

### Lifted

A cable car or a lift in another sport, and an altitude that jumps (a GPS altitude can start 380 m too low), are climbs of 1,500 to 3,000 m/h over 10 min. From version 5, for climb rate only, in every sport: time in which the altitude rises by more than **0.6 m/s** (2,160 m/h) over 5 min is a hole, with the parts around it as long as every 5 min there is above 0.5 m/s. By the same rules as "too fast": pauses are left out, and what the altitude does in one counts for nothing.

- **Why 5 min**: over one minute, 154 of 6,003 activities of one account pass 1 m/s, most by the noise of a GPS altitude. Over 5 min 19 pass 0.6. The best vertical kilometre ever is at about 0.58 m/s.
- It changes 23 of 6,253 activities, and no climb rate gets higher.

### Where the distance runs ahead

When a watch finds the GPS again, the distance catches up: a few hundred metres in a second, or 30 s at 10 m/s, while the watch's own speed still says a running pace. Each one set a false best (400 m in 0.5 s). From version 4, for pace only:

1. A step between two records that is faster than the limit above (7 m/s running, 5 m/s walking and hiking) counts for **the watch's own speed** at its end, when that is at or below the limit.
2. If no such speed explains it, it is a hole when it is faster than 12.5 m/s. Slower, it stays: the watch agrees that it was fast, or doesn't say.

- **Why not a hole each time**: that cuts the runs in pieces. On 2,288 activities on foot of one account (2011 to 2026), a hole at 12.5 m/s lost the best 5 km of 27 runs out of 409, this rule of 8.
- **Why the lower limit**: with 12.5 m/s for the first rule too, runs kept a 400 m in 70 to 80 s where the watch said 3 to 4 m/s all along.
- On those files the old rule gave 19 runs a 400 m faster than the world record, this one none. No effort got faster, and 1,416 activities have the same curve.
- It can make an effort slower than it was, never faster: distance lost without GPS and caught up later isn't given back.
- `get_interval_stats` gives the distance as recorded: over a window with such a step it is longer than the effort's.

### How it is proved

`setup/efforts_cases/*.json`: 25 invented activities, each with its input columns and the expected curves (pauses, holes, multisport, sensor errors, no power meter, a drive in a hike, the distance that jumps, runs ahead or catches up, a cable car, a jump of the altitude, a wrong heart rate, a marathon, a foot pod alone, next to the watch's power, and on a ride). `setup/efforts_reference.php` calculates the expected values second by second, trying every window, and shares nothing with the real code; `--write` makes the files again. `setup/test_activity_efforts.php` runs these and random activities through the binary (`fitjson efforts`, which takes columns instead of a FIT file), and checks some values worked out by hand. FitFileParser has a copy of the files and runs them too.

### Why not the app's algorithm

Compared with a script that ports it, at its default step of 10 s, on two sample rides of the app's repository, in W:

| Duration | Ride 1: app | exact | Ride 2: app | exact |
|---|---|---|---|---|
| 30 s | 237 | 274 | 310 | 352 |
| 5 min | 164 | 168 | 149 | 162 |
| 20 min | 124 | 132 | 114 | 125 |

It takes one instant every 10 s, averages one sample too many, and lowers later points to keep the curve falling. A steadier ride was much closer, heart rate was within about 1 bpm, and pace within a second except one 400 m (2.3 s). It also calculates every possible duration, so its work grows with the square of the length.

### One calculation, in Swift

`fitjson` calculates the curves (`fitjson activity --efforts`), with the `BestEfforts` library of [FitFileParser](https://github.com/roznet/FitFileParser) that the app uses too (issue #105). So a rule is changed once. `api/lib/ActivityEfforts.php` has the table, the version it expects and the rows it makes of the output.

- **Until December 2026 there were two**, in PHP here and in Swift for the app, held together by the same test files. The reason was that the core is about 15 lines, and a binary shared across repositories costs more than it saves. The rules that came after it (vehicles, lifts, jumps, sensor errors) made it about 500 lines on each side, and the server ran that binary anyway.
- **Compared before the switch** on 600 production files of 42 sports and 87 devices, 8,890 points: none different, two apart by 0.1 m/h. Those are halves that are not exact in binary (55.849999999999994), which PHP's `round()` rounded down and Swift, which multiplies by 10 first, rounds up. Accepted, so the version stayed 5 and nothing was calculated again: a row from before can be 0.1 off what the same file gives today.
- **The version is checked at every file.** A `fitjson` with another version than `ActivityEfforts::VERSION`, or too old for the option, is a mistake of the image: nothing is stored, the log has an error, and the history jobs try again. A NULL row would say that the file was tried with this version, and it would never be done.
- **A file that fails with its curves is parsed again without them** (`fit_import_document()`): the activity never depends on them. Its rows have `points` NULL, and the log says why. After a timeout the records are left out at once, not to wait another minute for the same.
- Moving time and tracks (`ActivityMetrics`, `ActivityTracks`) are still calculated in PHP from the records, with their own copy of the rules for pauses and standing still. A change to those is a change on both sides.

**To change a rule**: the definition above, `setup/efforts_reference.php` and its cases (`--write`) here. Then in FitFileParser: the cases copied, `BestEfforts`, its version, a release. Then here, in one commit: `fitjson` in `docker/Dockerfile` and `ActivityEfforts::VERSION`. The suite fails when the two don't match.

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
- **Index `user_ts` (`cs_user_id`, `ts`, `file_id`)**: what changed since the app's last sync. A table from before v21 gets it by hand ([database-schema](database-schema.md)). Without it a sync reads all of the user's rows: slower, same answer.
- **Every session has a row for each metric**, with `points` `[]` when it wasn't recorded, is too short, or isn't for that sport. That separates "no power meter" from "not calculated yet", and gives the number of activities with data.
- **`points` NULL: nothing is known**, because the file is damaged or its records couldn't be read. The tool counts it as not calculated. The file isn't tried again before a new version, and such a row never replaces curves from an intact copy, not even those of an older version.
- Sport and HR source come from `activity_metrics` by its key.
- **Not one row per point**: about ten times the rows, and a curve is always read whole.
- **Not a file or a database per user**: more to back up and protect for a few MB each.
- **No stored monthly or all-time bests**: calculated from the rows when asked, so a deleted or corrected activity needs no rebuild.
- It replaces the reserved `activity_metrics.best_efforts`, which stays NULL. That table is filled for every user, and has one version for all its columns.

### `activity_tracks`

One row per session (schema v20). `api/lib/ActivityTracks.php` has the columns.

| Column | |
|---|---|
| `file_id`, `session_index` | primary key |
| `cs_user_id`, `start_time` | whose, and when. Index `user_start` |
| `tracks_version` | version of the calculation |
| `min_lat`, `max_lat`, `min_lon`, `max_lon` | the box around the track, to skip it without reading it. NULL without a position |
| `points` | the compressed track. Empty: no position was recorded. NULL: nothing is known, as for `activity_efforts` |

Both tables are written by `GarminProcess::save_from_records()`, with the same rules: NULL rows, versions, and an intact copy never replaced by a damaged one. The users differ: that is where a track is refused to a user without a row in `mcp_history` (`has_ai_client()`), whoever calls it.

### Size

From sample files, before the database's overhead:

| | Per activity | 3,000 activities | Every user, per year (~580,000 activities) |
|---|---|---|---|
| Efforts | ~0.6 KB | ~2 MB | ~0.35 GB |
| Track | ~0.2 KB per km: 2 KB for a 10 km run, 8 KB for a 40 km ride | 6 to 25 MB | 1 to 4 GB (not stored) |

Everything can be rebuilt from the FIT files.

## Filling and deleting

- **New files**: at import. Best efforts for everyone, the track for users with a row in `mcp_history`, so who connected a client and didn't end it more than 30 days ago. Not only while a connection is live: somebody who comes back within that time would have a gap. Saved last, by `GarminProcess::save_activity_efforts()` and `save_activity_tracks()`, which never throw: a failure loses the best efforts or the track of one file, not its import.
- **History**: the job of a first connection (`lib/McpHistory.php`), newest files first. Each task logs its files and seconds, the last one the time since the start. `history_notice` covers the time until it ends.
- **The past, for the app**: another job, below.
- **Any other look at a stored file** (`reprocess_activity_metrics.php`) brings best efforts that are there up to date, and doesn't add them for a user without an AI client: past curves come from one place.
- **Again, by hand**: users whose history is already `done` need it once more after a new version: `mcp_history_again.php --user=N | --all`, dry run without `--execute`. It leaves a `running` history alone, whose newest files can then miss the new version: run it again for that user.
- **With the user's other data**: `cleanup_inactive_users.php` (by the index) and `delete_user.php` delete the rows. The MCP's MySQL user has SELECT on them (`create_db_user.sh`), so that script runs before the new MCP service starts. It refuses to run before the newest table is there.
- **Daily cleanup** (`efforts_history.php --cleanup`, worker's crontab; it only counts without `--execute`):
  1. **30 days after the last AI client ended** (disconnected, or expired unused): the `mcp_history` row and the tracks go. Connecting again before that is quick, and after it the history job fills them again in minutes: 608 s for 2,697 files on production, 4.4 per second.
  2. **A year without opening the app's graph**, and no AI client: back to `none`.
  3. **Best efforts older than 12 months** go for everyone without an AI client. Someone who uses the graph keeps what the app was told is complete, even as that date gets older than 12 months.
  All of it can be calculated again from the files. A row without a start time (a file without records) stays.

## For the app

The app shows the user's curves over the last 12 months. It gets them from `GET efforts` and asks for the past with `POST efforts_start`: the contract is in [api-endpoints](api-endpoints.md), "Best efforts". Code: `lib/EffortsApp.php` (the answers), `lib/EffortsHistory.php` (the job, the cleanup), `connectstats/efforts_history.php` (its command line).

One row per user in `efforts_history`. No row is `none`.

| State | |
|---|---|
| `none` | Never asked, or cleaned up. Curves of new files are there all the same. Sent as `not_offered` to who may not ask |
| `processing` | In the line, or being calculated |
| `ready` | Complete from `since_ts` on |
| `failed` | Given up. The user can ask again |

- **A new user is `ready` from the start**, complete from the first day of their first Garmin backfill: all their files are new ones.
- **A user with an AI client doesn't ask**: connecting it was asking. Their whole history is `McpHistory`'s work, as before. `mcp_history.efforts_version` says with which calculation it went through; when that is today's, the app gets `ready` with the date of the first curve. While it runs, or when the version isn't known (histories from before v21), the last 12 months are done by the app's job, which skips what is up to date.

### Who may ask

`efforts_history_allowed_users` in `config.php`: a list of `cs_user_id`, or `'all'`. Missing, empty or anything else is nobody. It is there because the app alone would decide otherwise, and taking the offer back would need an app release. The plan (issue #104): the owner's accounts first, then everybody at once.

- **It is about the past only.** New files get their curves at import for every user, and new users are `ready`, whatever it says.
- **It is an off switch**: the job passes over everybody who isn't in it, those in the line included. They keep their row, and still read `processing`. When they are allowed again, their next request or the daily cleanup starts the line, by the rule for a lost task.
- **A new version while it is off**: a `ready` user who opens the app goes in the line, and waits there. Keeping them `ready` would be the kinder answer and a wrong one, as curves of the old version aren't sent.
- **An AI client doesn't get around it**: the app's job for the last 12 months doesn't start for such a user. `McpHistory` has its own list (`mcp_allowed_users`), and when it is through, the app has everything.
- **`efforts_history.php --start=N` ignores it.** `by_hand` in the row says so to the job, which would pass over them otherwise. It lasts for that request: the next one is the app's.
- `efforts_history.php --status` shows the setting as the server reads it, and who is paused.
- The setting of the health switch is read by the same function (`GarminProcess::users_in_setting()`).

### The job

Like `McpHistory`: short tasks, newest files first, the position moved before each file is parsed, so that one that kills its task isn't met again. What differs:

- **One user at a time on the whole server, in the order they asked.** A task isn't for a user: it takes the first in line who isn't paused. A MySQL lock (`GET_LOCK`) keeps a second one from working, and whoever holds it looks at the line again after letting go, as somebody may have come whose task found it taken.
- **20 s per task**, against a minute for `McpHistory`: anybody can ask for this one, and Garmin's files wait behind it.
- **It writes `activity_efforts`, and `activity_metrics` where missing.** Never `fitsession` nor `activity_tracks`. The files it reads don't stay in the storage cache, which is for files that are asked for again.
- **A failed write** is tried again after 2, 4, 8 and 16 minutes, and the others wait, as the database is the same for them. After five the user is `failed` and the next gets their turn.
- **Five files in a row that the storage doesn't give** is a storage that is down: `failed`, not `ready` with nothing. A single missing or damaged file is passed.
- **A task that was lost**: when nobody in the line has moved for 30 minutes, the next request of any waiting user, or the daily cleanup, queues another. That is also what finishes a request made while the queue didn't answer.
- **A file that arrives meanwhile** is saved by its import, under the same key: never twice.
- Files that arrive while a user is inactive for the server are stored but not extracted (issue #51), so they have no curve unless this job reads them later.

### What the app may believe

- **`ready` and the curves come from one snapshot of the database**: never `ready` over curves that aren't all there.
- **The position of a file is the `ts` of its last written row**, in seconds. As for the health days, a row is seen only when its write commits, after its `ts`: each sync goes back 10 minutes, and a file can come twice.
- **A file without its activity isn't sent**, as the app couldn't place it. When the two are linked later, its rows get a new `ts` (`efforts_were_linked()`), else no sync would ever find them.
- **Missing is not empty**: `null` or absent is not calculated, an empty list is not recorded.

### A new version

The app must never compare curves of two definitions. So only rows of today's `ActivityEfforts::VERSION` are sent, and the cursor holds the version: after a deploy that changes it, the next sync starts again with `reset`. A user who was `ready` goes back in the line by themselves when the app asks, for as far back as before, and is `processing` meanwhile. Nothing is calculated for users who don't open it. For users with an AI client, `mcp_history_again.php` is still to be run by hand.

**Not done**: more than 12 months on request.

## Speed

A 12-hour file in the container on a Mac, parsed with its curves: 546 ms, against 1,099 ms when PHP calculated them. PHP's memory peaked at 57 MB instead of 239 on a set of 53 files. On production, 600 files: 2.2 s for all curves, against 16.3 s. The PHP numbers of before, for one curve, and the reading of stored ones:

| Step | Time |
|---|---|
| One curve, 35 min ride (2,085 records) | 2 ms |
| One curve, 12 hours (42,709 records) | 42 ms |
| Best of 60 stored curves | 0.3 ms |
| Best of 2,900 stored curves | 11 ms |

The last two are without the database's read, not measured yet.

Tracks, in the cloud: 0.16 s for a 12-hour file. A search over 3,000 tracks of 6.5 KB with the database's read, on one CPU: 0.1 s when none is near, **5 to 13 s when all of them pass the place**, such as home. About 2 to 4 ms per track near it, mostly decoding.

## Tools

### `get_best_efforts(metric, sport, start_date, end_date, activity_id, hr_source, top)` (built)

`mcp_server/connectstats_mcp/efforts.py`. Scope `activities:read`. For a date range, or for one activity.

- Per point: value, activity, date, start in the activity, seconds standing still, and for heart rate the source.
- How many activities were in the range, how many had the metric, and how many aren't calculated: weeks without the power meter must not read as lost fitness.
- A better value across pauses is next to the unbroken one, in `across_pauses`.
- Dates and sport are the activity's (`activities`), as in the other tools. Rows are found by the index, then by `file_id` for the few activities whose Garmin start time isn't the file's.
- Without a sport, power on foot and on a bike are mixed: the answer says to ask for one sport.
- `developer_power` is asked for by name, and the answer says not to compare it with `power`. An activity that Garmin's type doesn't call a run has none, as for pace.
- **`top`** (1 to 10): `next_best` adds rank 2 and on. One effort per activity, as only its best window is stored; overlapping windows of one ride would fill the list anyway. It never goes over a pause, so marathons with a stop are missing from it: `next_best_across_pauses` is the ranking that allows them, shown when it differs. Not with `activity_id`.
- Two periods are two calls.
- A higher heart rate curve isn't better fitness, only a harder effort. The tool's description says so.

### `find_section_efforts(point, to_point, stretch, sport, start_date, end_date, within_m=30, limit=50)` (built)

`mcp_server/connectstats_mcp/tracks.py`. Scope `activities:read`. One tool for the three questions, below. Positions given in a question aren't logged, and the answer doesn't repeat them. It still tells whether the user was at a place, and when: see [mcp-tools](mcp-tools.md), "The other tools".

- **`point`**: every pass over a place, newest first, with time and direction.
- **`point` and `to_point`**: every pass from one to the other, in that order only. The way back is another question.
- **`stretch`** of a known activity, by seconds or by km, 100 m at least: easier than coordinates.
- Sections are ranked by elapsed time. Each has its start and end for `get_interval_stats`, direction, distance, elapsed, moving and paused time, speed, heart rate with its source, and power.
- `has_power: false` on a bike could be an e-bike ride filed as cycling: the answer says not to present it as fitness.
- Activities in the range, with a track, without a position, and not calculated: passes are never presented as all of them when files are missing.

## Sections

It replaces the index of map cells planned before: one user's tracks, most of them skipped by their box, need no index, and reading the FIT file of every candidate would be hundreds of files on a daily route.

### The track

`api/lib/ActivityTracks.php`, pure functions from the parsed document to rows. A point about every 25 m, and more where the line needs them: **every record left out is within 5 m north and east of the line at its own time**. So corners stay, and so does the moment when someone stops, which a point every 25 m alone would lose. One look at each record, however long the stop.

- **No line over a hole**: more than 50 m after more than 30 s without a position (tunnel, train in a pause), or faster than 100 m/s (a jump). A place in the middle wasn't seen passed. The totals go on, so a section over a tunnel still counts.
- Distance is the device's, or along the line without one. Heart rate and power weigh 30 s at most per record, as in the streams. Power over 2,500 W is ignored, 0 W everywhere is no meter.
- Longitudes go on past 180 when the track crosses that meridian.

`points` is zlib over: format and flags, the first point, then column by column the differences with the point before (`encoded()` has the order). Python reads it in `Trail`. A new layout needs a new `FORMAT` read next to the old one: the service and the history don't change at the same instant.

### What is a pass

- **Within 30 m of the line between two points**, not of a recorded point: a bike at 50 km/h has one every 14 m or more.
- **A new pass only after going 1.5 times that distance away.** With the same distance for both, a GPS that wavers around the edge makes several passes of one.
- Its moment is the nearest one. **Waiting at the start or at the end isn't part of a section**: it goes from the last time near the start to the first time near the end (as near as the nearest, give or take 5 m).
- **Of several starts before an end, the last one.** When the length is known (a stretch), a pair that fits it goes first: a section can cross its own start.
- Both places within 1.5 times the distance of each other are a **loop**: from leaving the place to coming back.
- **Another way**: a length more than 10% from the reference is shown, flagged `other_way`, last and without a rank. The reference is the length of the stretch. For two points it is **the length that most passes share** within 10%, of equals the shortest. Not the median, which can fall between two ways that nobody took, and not the shortest, which one shortcut would change.
- 30 m is wide enough for a parallel path or the other side of a road: the length is what tells them apart, so a parallel road of the same length counts as the same.

### How it is proved

`setup/tracks_cases/*.json`: 11 invented activities with the questions and expected passes: hill repeats, laps, a detour, a parallel road, waits, a pause and a red light, a tunnel, multisport, the 180° meridian, irregular recording, no position. `setup/tracks_reference.py` finds them the slow way, along every record half a metre at a time, and shares nothing with the real code; `--write` makes the files again, with the stored track. `setup/test_activity_tracks.php` checks the tracks, `mcp_server/tests/test_tracks.py` asks the questions.

## Order

1. [x] `activity_efforts`, the calculation with its shared test files, import and history job, `get_best_efforts`
2. [x] Measure the history job, then set the delay after a disconnect: 30 days
   - [x] Delete the rows 30 days after a disconnect (issue #101)
3. [x] `activity_tracks` and the section tool (issue #86)
4. [ ] The app: roznet/connectstats#186
   - [x] The server's curves for the app (issue #101)
   - [ ] Its graph on them: roznet/connectstats#210
   - [x] One calculation, `fitjson`'s (issue #105)
5. [ ] Later: threshold heart rate and critical power from the curves, by the rules of the app's `training-zones.md`

## Acceptance tests

In the test suites:
- Equal to a brute-force calculation on the test files.
- `get_interval_stats` on the window of a best gives the same average.
- A file with a pause: unbroken and joined values both right.

To check on real data, after the deploy:
- Best times of a few runs close to Strava's.
- No best 1 km on foot under 2:50 (from version 2).
- A frequent climb: no pass missed, none false, with 30 m and 10%. Elapsed times against Strava's segments.
- The time of a search over a whole history, and the size of `activity_tracks`.
- The 2,500 W limit and the share of standing still, looked at on real rides.
