# Health Data + MCP Server Plan

> Plan; the MCP proof of concept (step 3) is built in `mcp_server/`. Started 2026-11-29. Goal: let Claude (any MCP client) read a user's ConnectStats data, meaning activities, the detail of their FIT files, and Garmin health data (sleep, HRV, resting HR...), with each user signing in themselves. **Starts after the [OAuth 2.0 migration](oauth2-migration.md) is complete** (deadline 31 Dec 2026). Update the checklists as work lands.

## Why

The Strava connector only gives Claude activities, and Strava's data is weak on what matters for mountain days. A fitness agent (Claude) listed what it's missing, in priority order:

1. **Daily wellness**: overnight HRV (and Garmin's 7-day baseline band), resting HR, respiration, skin temperature, Body Battery, sleep stages and wake times. Today this goes through manual CSV uploads.
2. **Raw HR with its sensor** (wrist or strap), to flag artifacts such as the ~30 bpm jumps.
3. **Garmin load metrics**: training status, acute/chronic load, load focus, training effect, recovery time. Ski touring, hikes and snowshoeing barely register in Strava.
4. **Barometric elevation and climb rate** (m/h) for touring.
5. **Laps and workout structure**, plus running dynamics.
6. **Strength sets and reps**.

## What is available, and from where

| Need | Available | Source |
|---|---|---|
| HRV nightly avg, 5-min high, overnight values | ✅ | Health API `hrv` |
| HRV 7-day baseline band / status | ❌ | Not in the Health API spec. Could be computed from the nightly values, but it wouldn't be Garmin's band |
| Resting HR, stress, Body Battery | ✅ | Health API `dailies`, `stressDetails` |
| Sleep stages, score, wake times, naps, overnight SpO2 and respiration | ✅ | Health API `sleeps` |
| Respiration, skin temperature, Pulse Ox | ✅ | `allDayRespiration`, `skinTemp`, `pulseox` |
| VO2max, fitness age | ✅ | `userMetrics` |
| Body composition, blood pressure | ✅ | `bodyComps`, `bloodPressures` |
| HR series and its sensor | ✅ | FIT `record` + `device_info` (see sample below) |
| Training effect (aerobic/anaerobic), per-activity load | ✅ | FIT `session` |
| Recovery time | ⚠️ | Not found in the sample file. Possibly in undocumented messages |
| Training status, acute/chronic load, load focus | ❌ | Computed by Garmin and in neither source. We could compute our own acute/chronic load from per-activity load |
| Barometric elevation, climb/descent segments | ✅ | FIT `record.enhanced_altitude` (barometer listed in `device_info`), FIT `split` |
| Laps, splits, time in HR zones | ✅ | FIT `lap`, `split`, `split_summary`, `time_in_zone` |
| Running dynamics, strength sets, workout steps | ✅ if recorded | FIT `record` fields, `set`, `workout_step` |

Activity details need **no new Garmin work**: the server already downloads and stores the FIT file of every activity, but today only the `session` message is extracted (into `fitsession`).

## Garmin side

Health API spec: *Health API 2.1* (PDF, 10/30/2026, kept outside the repo). Status in the Developer Portal on 2026-11-29: **Daily Health Stats approved but not enabled**, Activity enabled, Historical Data Export (backfill) approved and enabled, Women's Health not approved.

- **Don't enable health until our endpoints exist.** The portal says the APIs selected correlate with the sharing permissions users control in Garmin Connect, so enabling probably changes the consent screen. Doing that during the OAuth 2.0 rollout would ask users to share data the app doesn't use yet.
- **Permissions**: today our own `/user/permissions` answer is `["ACTIVITY_EXPORT"]`. After enabling, check on our own account whether a health permission appears without logging in again. That decides whether existing users must log in again to share health data.
- **Open question for Garmin**: whether the license allows exposing users' data to an AI assistant or third-party client (MCP) at their request. The spec says nothing about retention, sharing or AI. Ask before opening it to users.
- **Spec rule**: sleep qualifiers must keep Garmin's descriptors (EXCELLENT/GOOD/FAIR/POOR) (p.16).

### Health API mechanics (from the spec)

- **Push**: Garmin POSTs the full summaries to one URL per type: `{"<type>": [{userId, ...}]}`. Answer 200 within 30 s, before processing (p.5). Retries go on for up to 7 days.
- **Ping/pull exists, but use push.** With push, data arrives in the POST like activities do, and "ad-hoc requests for data are not permitted" (p.45). The MCP server never calls Garmin: it only reads our database.
- **Updates**: Garmin re-sends a summary with the same start time and type and an equal or longer duration, and we must replace the old one (p.7). Sleep goes from TENTATIVE to FINAL, and dailies grow during the day. The spec doesn't promise `summaryId` is stable across updates, so **key on (`userId`, type, `startTimeInSeconds`)**.
- **Backfill**: `GET /wellness-api/rest/backfill/{type}?summaryStartTimeInSeconds=&summaryEndTimeInSeconds=`, at most **1 month per request**. It returns 202 and the data arrives later as ordinary pushes. Requesting the same period again returns 409. Client limit: 10,000 days/minute (p.43-44).
- **Errors**: 412 means the user hasn't allowed that summary type. Treat it as no access, not as a failure.
- **Spec inconsistencies to code around**:
  - `breathingVariations` is in the push list but not the ping list.
  - Health snapshot uses `offsetStartTimeInSeconds`.
  - Stress details name the event list both `bodyBatteryActivityEventList` and `bodyBatteryActivityEvents`.
- **Garmin source IPs** are listed (p.6). They could be allow-listed on the new endpoints.

## FIT file: findings from a sample

The sample is a backcountry ski tour (27 Nov 2026, 93 min, `sport=alpine_skiing`, `sub_sport=backcountry`), parsed with FitFileParser `.generic`:

- **Parse time 8 ms** for 45 KB and 1,664 records.
- **Smart recording**: the gap between records ranges from 1 to 11 s (408 at 1 s). Per-second HR needs the watch set to record every second. The MCP tool must report the real timestamps, never assume 1 Hz.
- **Record fields**: `timestamp`, `position`, `distance`, `enhanced_speed`, `enhanced_altitude`, `heart_rate`. No cadence, no `vertical_speed`, no temperature, so climb rate is computed from altitude over time.
- **HR source**: `device_info` lists `whr` (wrist HR) and no external sensor, so this activity used wrist HR. A strap shows up as an extra `device_info` with an ANT+/BLE `source_type`. That's how to flag wrist vs strap per activity. Check against a strap activity.
- **Barometer**: `device_info` lists `local_device_type=barometer`. Raw summed gain is 291 m vs `total_ascent` 258 m (the watch filters), so report the watch's totals and expose the raw series.
- **Splits are the touring structure**: `split` messages with `split_type`:
  - `ascent_split`: 250 m up, avg vertical speed 0.057 m/s ≈ 205 m/h
  - `transition`: 7 min
  - `descent_split`: 251 m down

  Each has its own `split_summary` and `time_in_zone`. This is the climb rate the agent asked for, computed by the watch.
- **Laps**: 2 (manual lap at the top, then end of session), with ascent/descent and HR.
- **Session**:
  - `total_training_effect` 3.6, `total_anaerobic_training_effect` 1.3
  - `training_load_peak` raw 9616195. The profile scale is 65536, which gives **146.7**. The `.generic` path did not apply the scale; check this in the library
  - HR zones are in `time_in_zone`, values in ms
- **Not identified**: recovery time. Unnamed fields are `session_field_num_106/196`, `lap_field_num_27..30/155`, `split_field_num_*`, plus unknown messages 13 and 104. The FIT profile in the library has no name for this watch (`garmin_product_5134`): update the SDK profile.

Checked on more of our own files (2026-11-29):
- **Runs**: recorded every second, with wrist running dynamics (cadence, power, step length, vertical oscillation, stance time). The sensors are the watch's own accelerometer and wrist HR. The recording interval depends on the activity profile: smart for the ski tour, every second for runs and rides.
- **External sensors**: a ride's ANT+ power meter appears in `device_info` with `ant_network=antplus`, `antplus_device_type=bike_power`, manufacturer and battery status, and **no `source_type`**, unlike the watch's own sensors (`source_type=local`). Detect a chest strap the same way, by its heart-rate device type. Still to confirm on a strap file.
- **Strength**: `set` messages carry the exercise category, reps, weight, active/rest type and `wkt_step_index`, but **activity files have no `workout`/`workout_step` messages**: the workout definition isn't included, only step indexes. Some categories are unknown to the current profile (`exercise_category_37`).

Still to check: a chest-strap activity.

## Parser choice

Today the server uses phpFITFileAnalysis and keeps only `session`. We need the whole file, as compact JSON.

| Option | For | Against |
|---|---|---|
| **FitFileParser** (our Swift/C library, also used in the app) | Parses everything (`.generic`), handles developer fields, fast (benchmarks below), already used from the command line, one parser for the app and the server | Not Linux-ready: the parsing layer is Objective-C classes using Foundation (`FitInterpretMesg.m`, `FitDevDataParser.m`, `rzfit_objc_map.m` use `NSString`/`NSDictionary`), and the Swift layer exposes `CLLocationCoordinate2D` (CoreLocation). CI is macOS only |
| Go (`muktihari/fit`, `tormoder/fit`) or Rust (`rustyfit`) CLI | Fastest in the benchmarks, static binaries, Linux native | A second parser to keep in sync with the app, and new code in a new language |
| phpFITFileAnalysis (current) | Already in the server | **Upstream archived**; our copy is a vendored fork with our own PHP 8 fixes. Hand-written old profile: 24 message types, about 380 fields, no `split`/`split_summary`/`time_in_zone`, no `total_anaerobic_training_effect`/`training_load_peak`, unknown fields dropped. Slow on large files (3.1 s on the 12 h benchmark file) |

Benchmarks (`fit-benchmarks`, M2 Max, 2026), sample run / 12 h ultra:
- Go: 0.004 / 0.044 s
- Rust: 0.004 / 0.035 s
- FitFileParser `.fast`: 0.016 / 0.268 s
- FitFileParser `.generic`: 0.059 / 0.449 s
- PHP: 0.057 / 3.110 s

**Decision (2026-11-29): port FitFileParser to Linux**, keeping the iOS/macOS API, and ship a command-line tool `fitjson <file> → JSON`. Why ours over an external library: besides speed, it parses generically and **we control importing the FIT profile** (`python/fitsdkparser.py` reads `Profile.xlsx`), so new fields and products are ours to add.

Where the Apple-only code is (measured):
- **Generated, the bulk of it**: `rzfit_objc_map.m` (10.4k lines) and `rzfit_objc_reference_mesg.m` (1.9k) are C switch tables that return `NSString *` (`@"..."` literals). Make the generator emit `const char *` and they become pure C. A few template lines in `fitsdkparser.py`, never hand edits.
- **SDK core**: `fit_convert`, `fit` and `fit_crc` are C in `.m` files (only an `@import Foundation` in `fit_convert`). Rename to `.c`.
- **Hand-written Objective-C, about 560 lines**: `FitInterpretMesg` (289; `NSObject` around a C struct, `NSArray` of strings) and `FitDevDataParser` (268; returns `NSDictionary`). Rewrite in C, or move into the Swift layer, which has Foundation on Linux.
- **CoreLocation**: one use, `FitValue.coordinate(CLLocationCoordinate2D)`. Keep it under `#if canImport(CoreLocation)` and define a struct with the same name and fields on Linux, so the source API is the same.

The ConnectStats app only uses the Swift API (`FitFile`, `FitMessage`, `FitFieldValue`); nothing outside the package references the Objective-C target. If that API is unchanged, the app doesn't change.

- [x] **Golden tests first**: dump every message and field (as `fitjson` would) for a set of files with today's macOS build: the app's test samples, the benchmark files, and a ski tour. The port must give identical output on macOS and Linux
- [x] Generator emits C (`const char *`) instead of Objective-C; regenerate
- [x] `.m` → `.c` for the SDK core; `FitInterpretMesg` / `FitDevDataParser` in C or Swift
- [x] Coordinate type under `#if canImport(CoreLocation)`
- [x] Linux job in CI (Docker `swift:` image) next to macOS; check the benchmarks hold up
- [x] Build a static binary (`swift build --swift-sdk` for static Linux / musl) and copy it into the PHP image, so no Swift runtime is needed in prod. Built by CI; the image downloads the release asset (`docker/Dockerfile`)
- [x] Update the FIT SDK profile (unknown product 5134, now `fenix9`). The unnamed fields above (`session_field_num_106/196`...) are still unnamed
- [x] Fix the scale on `training_load_peak` in `.generic`

Fallback if the port turns out too large: a Go CLI with the same JSON output.

Done: FitFileParser 2.0.0 (Linux port, 2 Dec), 2.1.0 (`fitjson activity`, 6 Dec) and 2.1.1 (`--no-records` keeps one `device_info` per device, 6 Dec; the image pins this release). Details in FitFileParser `designs/linux-port.md`.

**Droplet benchmark (6 Dec 2026)**: connectstats-lon1 (2 AMD vCPU), static x86_64 binary in a container from the prod image, 300 random files from the S3 cache plus the 5 largest (sizes p50 48 KB, max 3.7 MB). Times per file, `fitjson` including process start (2-4 ms) through `shell_exec`:

| | p50 | p90 | p99 | max | total |
|---|---:|---:|---:|---:|---:|
| phpFITFileAnalysis (as `runfitextract`) | 15.9 ms | 100 ms | 648 ms | 1226 ms | 15.1 s |
| `fitjson activity --no-records` | 14.2 ms | 66 ms | 340 ms | 1024 ms | 11.6 s |
| `json_decode` of that | 0.4 ms | 1.6 ms | 16 ms | 54 ms | 0.4 s |
| `fitjson activity` (full) | 34 ms | 179 ms | 1050 ms | 1816 ms | 27.4 s |

- Every file parsed with both, every one has a session.
- Under 100 KB (193 files) PHP is a little faster (8 vs 10 ms median); above, `fitjson` is 1.7 to 2.5 times faster (100-500 KB: 61 vs 36 ms; over 500 KB: 360 vs 145 ms).
- Output without records: p50 18 KB, p90 89 KB, but 28 of 305 files are over 100 KB and up to 6 MB. Almost all of it is `device_info`: Edge 840/850/1040/1050, fenix 8 and FR570 repeat every sensor's status every few seconds (up to 17,443 messages). That file is also the one where `fitjson` is slower than PHP (1024 vs 746 ms). Long `split` lists (900 climb splits) are the other large case, and legitimate.
- Full output: p50 196 KB, p90 1 MB, max 10 MB.

**Decision (2026-11-29): `fitjson` replaces phpFITFileAnalysis in `runfitextract`** once the Linux binary exists. Today it's only used to fill `fitsession` (session plus weather), and nothing serves `fitsession` to the app, so its JSON field names can change without breaking a client. The JSON round trip costs little:
- Import uses `fitjson activity --no-records`: a few KB of summaries, a few ms to start the process, microseconds for `json_decode`, all far below the PHP parser's cost.
- MCP can pass the document without records almost as is. Streams always need choosing and downsampling in the MCP server, because full records (about 150 KB for a 93 min tour, MB for 12 h) are too large for a tool answer. Cache the `fitjson` output per file, compressed.

- [x] Run both parsers side by side on a sample of stored files and compare the `session` values (expect differences in names and scale). Done 6 Dec on the droplet, 300 random files from the S3 cache, fitjson 2.1.1:
  - No failure on either side, and **no value disagreement**: every difference is a convention or a field PHP doesn't know.
  - Weather inputs identical: `start_position_lat`/`_long` on all 195 files that have one, `timestamp` and `start_time` on all 300. Same field names, so the weather code doesn't change.
  - 50 numeric fields present in both are equal on every file (distance, times, HR, power, calories, training effect, ascent, positions...).
  - Conventions in `fitjson` (what reads `fitsession` must expect):
    - units are FIT's: `total_distance` in m and speeds in m/s, where PHP's metric mode gives km and km/h; positions unrounded (PHP: 5 decimals);
    - enums are names (`sport: "running"`), PHP gives numbers (`1`);
    - array fields are whole arrays (`time_in_hr_zone`, power phase and position), where PHP keeps the first element or a partial array;
    - sub-fields take the sport's name, as in Garmin's SDK: `total_cycles` is `total_strides` (running, walking), `total_strokes` (cycling, swimming, rowing) or `total_reps` (training, HIIT); `avg_cadence`/`max_cadence` is `avg_running_cadence`, `avg_swimming_cadence` or `avg_paddlesport_cadence` (rowing). Values equal in every case.
  - 101 session fields only in `fitjson`, among them `training_load_peak`, `total_anaerobic_training_effect`, `enhanced_avg_speed`, `end_position_*`, temperatures, `avg_step_length`, respiration rate, `workout_feel`/`workout_rpe`, `min_heart_rate`.
  - Scripts used (run in a throwaway container from the prod image, cache mounted read-only): bench, compare and sub-field follow-up, kept outside the repo.
- [x] Switch `runfitextract` to `fitjson` (`GarminProcess::fit_activity_summary`: `fitjson activity --no-records -`, data on stdin, no shell, 60 s timeout; the first session goes to `fit_extract`, weather unchanged). Tested in `full` with a real FIT file (7b in testing.md)
- [ ] Remove `api/phpFITFileAnalysis.php` one release after the switch, once prod imports look right
- [ ] Reprocess the stored files once: `reprocess_activity_metrics.php --execute` fills `activity_metrics`, and `--fitsession` also rewrites `fitsession` in the `fitjson` format (one format for the MCP server). Written and tested locally (6 Dec), not run on prod

## Server design

### Health ingestion

```
Garmin push POST /api/garmin/health/{type}   (one URL per type in the endpoint tool)
   → save raw JSON to cache_health (answer 200 immediately)
   → queue task → parse → upsert into health tables
```

- [ ] Endpoints and cache table, following `activities.php` / `cache_activities`
- [ ] **Allow-list**: once Daily Health Stats is enabled on the prod key, Garmin may push health data for every user who grants the permission, not only us. The endpoint answers 200 to every push, but only stores data for users on a config list (`health_users`, a list of `cs_user_id`, at first only ours), and later for users who opted in. Other pushes are dropped before the cache table, and only counted. This limits load and storage, and keeps health data of users who never opted in off the server (GDPR)
- [ ] Table `health_summaries`: `userId`, `cs_user_id`, `type`, `startTimeInSeconds`, `calendarDate`, `durationInSeconds`, `summaryId`, `json`, timestamps. Unique on (`userId`, `type`, `startTimeInSeconds`); an update replaces the row
- [ ] Extracted columns, or a `health_daily` table per user and date, for trend queries without JSON parsing: resting HR, sleep duration and score, HRV avg, Body Battery high/low, stress avg, VO2max, weight
- [ ] Types to enable first: `dailies`, `sleeps`, `hrv`, `stressDetails`, `userMetrics`, `skinTemp`, `allDayRespiration`, `bodyComps`. Leave `epochs` and `healthSnapshot` off: they're high volume and of little use to Claude
- [ ] Backfill: extend [backfill](backfill.md) to the health types, at most 1 month per request, and handle the 409
- [ ] Permissions: handle the `userPermissionsChange` webhook (open item in the OAuth 2.0 plan), refresh `garmin_oauth2.permissions`, and treat 412 as no access
- [ ] Deregistration and cleanup also delete health rows
- [ ] Storage estimate per user per year before enabling for everyone

### FIT detail: the `fitjson` contract

The server needs exactly one thing from FitFileParser: a command-line tool that turns a FIT file into a stable JSON document. Everything specific to MCP stays in the MCP server, so the library stays generic.

| `fitjson` (FitFileParser repo) | MCP server (this repo) |
|---|---|
| FIT decoding: message and field names, units, scale, enum names, developer fields, timestamps | Choosing the fields, time range and resolution per request |
| Faithful output of every known message, unknown and unnamed fields on request | Derived metrics: climb rate over time, HR artifact flags, our own load model |
| Versioned schema (`"schema": 1`) | Caching, auth, response size |

Modes:
- `fitjson activity <file>`: the contract below.
- `fitjson dump <file>`: the raw generic output of every message and field, for debugging and the before/after tests.
- `--include-unknown` adds unnamed fields and messages.
- `--no-records` leaves out `records`: only summaries, for the import step.

The file can come from a path or stdin. Errors go to stderr with a non-zero exit code.

```json
{
  "schema": 1,
  "file":    {"manufacturer": "garmin", "product": "...", "time_created": 1795000000},
  "sport":   {"sport": "alpine_skiing", "sub_sport": "backcountry", "name": "Backcountry Ski"},
  "devices": [{"index": 4, "type": "whr", "source_type": "local", "manufacturer": "garmin"}],
  "session": {"total_ascent": 258, "total_training_effect": 3.6, "training_load_peak": 146.7},
  "laps": [], "splits": [{"split_type": "ascent_split", "total_ascent": 250, "avg_vert_speed": 0.057}],
  "time_in_zone": [{"ref": "session", "index": 0, "bounds": [119,143,161,183,201], "seconds": []}],
  "events": [], "sets": [], "workout_steps": [],
  "units": {"session": {"total_ascent": "m"}, "records": {"heart_rate": "bpm", "enhanced_altitude": "m"}},
  "records": {"columns": {"timestamp": [], "heart_rate": [], "enhanced_altitude": [], "position_lat": [], "position_long": []}}
}
```

- Records go column by column: one array per field, with `null` where a record lacks the field. That's compact, and Python can downsample it in one line. The real timestamps are always kept (smart recording means irregular gaps).
- Timestamps are UTC epoch seconds. Values have scale and offset applied, and units are stated once in `units`, not on every value.
- Each field is passed through as FIT names it: no renaming, no derived values.

Callers:
- **At import, for stats**: `runfitextract` runs `fitjson`, then a step computes one compact row per activity into `activity_metrics`. It can also fill `fitsession` and retire phpFITFileAnalysis.
- **The MCP server, on demand**, for detail, cached per file. `get_activity` gets the document without `records`, and `get_activity_streams` gets selected columns.

### Stats over time

The app computes its stats on the device. For MCP, stats over time (monthly totals, trends, bands, best efforts) move to the server. They are **aggregates over stored per-activity and per-day rows**, in SQL or Python (pandas). They never parse FIT files at query time, and they don't need the Swift tool.

| Stat | Input |
|---|---|
| Weekly/monthly distance, time, ascent, count by sport | `activities` (Garmin summaries) |
| Resting HR, HRV, sleep trends; HRV baseline band (rolling mean ± SD, our own, not Garmin's) | `health_daily` |
| Training effect and load over time, own acute/chronic load | `fitsession` / `activity_metrics` |
| Climb rate per tour, split totals, time in HR zones per period, HR sensor per activity | `activity_metrics` (from FIT at import) |
| Best efforts / rolling bests (e.g. best 10 min climb rate, best 20 min HR or pace) | Per-activity best-effort curve, computed at import from the streams and stored in `activity_metrics` |

- [x] `activity_metrics` table (schema v13, 6 Dec): one row per **session** of a FIT file (multisport legs get one each), key (`file_id`, `session_index`), index (`cs_user_id`, `start_time`). Filled at import by `runfitextract` from the `fitjson activity --no-records` document it already parses; definitions in `api/lib/ActivityMetrics.php` (pure, unit tested in `setup/test_activity_metrics.php`):
  - sport, sub-sport, profile name, device (creator), local time offset
  - HR source: `strap` (external ANT+/BLE heart rate device), `wrist` (`whr` listed), `unknown` (HR but neither listed, older devices); external sensors as JSON
  - totals (time, distance, ascent, HR, power, NP, IF, TSS), so stats don't need to join `activities`
  - training effect (aerobic, anaerobic), training load (`training_load_peak`)
  - climb and descent split totals (`ascent_split` / `descent_split`): time, metres, the watch's vertical speed in m/h (time-weighted), plus a summary per `split_type`
  - session time in HR and power zones (bounds, seconds). Lap, split and set zones are left out: split zones are not in seconds on the fenix 9
  - strength: active sets and total reps
  - `metrics_version` (1): bump it when a definition changes, the reprocessing refills older rows
  - [ ] best-effort curve (JSON): column reserved, NULL in version 1. It needs the records, and import parses without them; compute it in the reprocessing or on first MCP access (full `fitjson` is about 2.5x the cost, output p50 196 KB)
- [x] One-time reprocessing script, `api/connectstats/reprocess_activity_metrics.php` (dry run by default; `--user`, `--all-users`, default users active in the last 180 days; `--limit`, `--sleep-ms`, `--force`, `--fitsession`). Reaches files through `activities` (indexed on `cs_user_id`), then `fitfiles`/`assets` by key, never filtering `fitfiles`/`fitsession` by user. Resumable: files at the current version are skipped, except with `--fitsession` while their `fitsession` is missing or in the old format. Files that give no row don't count in `--limit`. Never fetches weather
- [ ] Run it on prod: dry run first for the counts, then our own account, then active users with `--sleep-ms`. Cost is mostly the S3 reads (parse p50 14 ms on the droplet)
- [ ] Stats tools: `get_trends(metric, period, group_by)`, `get_bands(metric, window)`, `get_best_efforts(metric, sport, range)`
- [ ] Don't port the app's stats code (tied to its Objective-C/Swift frameworks). Where results should match the app (best-effort definitions, band widths), write the definitions here and reimplement them

- [ ] `fitjson` executable target in FitFileParser (`activity` and `dump` modes), built as a static Linux binary
- [ ] Freeze schema 1 against the ski-touring sample, plus a run, a strength workout and a strap activity
- [ ] Ship the binary in the app image; the MCP container calls it, or shares the image

### MCP server

- Separate service (Python, official MCP SDK / FastMCP) in its own container. It reads the database and FIT assets and never calls Garmin
- **Auth**: OAuth 2.1 as the MCP spec requires. Our own authorization server: protected-resource and AS metadata, dynamic client registration (or client ID metadata documents), `/authorize` + `/token` with PKCE, refresh tokens
  - `/authorize` signs the user in **with Garmin OAuth 2.0 only to learn `userId`**, which maps to `cs_user_id`. A `userId` without a ConnectStats account is refused
  - We issue our own short-lived, read-only tokens; Garmin tokens are never passed to Claude
  - Check that this second Garmin authorization doesn't invalidate the user's `garmin_oauth2` refresh token used for downloads. If it does, throw the new tokens away, and **never call DELETE `/user/registration`** on this path, which would deregister the user
  - Alternative that skips Garmin: a pairing code shown in the app
- **Tools** (read only):
  - `list_activities(range, sport)`
  - `get_activity(id)`: session, laps, splits, zones, sensors
  - `get_activity_streams(id, fields, resolution)`
  - `get_strength_sets(id)`
  - `get_daily_summary(range)`
  - `get_sleep(range)`
  - `get_hrv(range)`
  - `get_trends(metric, range)`
- Responses say where each number comes from (Garmin field vs computed) and keep Garmin's sleep descriptors

### Testing and environments

There's no remote dev instance, and no `garmin_dev` route: health data only comes from a real watch, and the watch feeds the prod account.
- **Local stack**: all the code, with pushes replayed from the spec's payload examples (plus variants: an update with a longer duration, a TENTATIVE sleep then FINAL, a 412, a user not on the allow-list). Tests in `connectstats_test`.
- **Prod, own account only**: real pushes through the allow-list, then a backfill of our own account. This is the first contact with real Garmin health data.
- **MCP**: first in Claude Code with a fixed token (custom header), locally then on prod. The fitness agent runs on claude.ai, and claude.ai connectors need OAuth, so the OAuth server is the milestone that makes it useful there.

## Order

The server work runs in parallel with the [FitFileParser](https://github.com/roznet/FitFileParser) port (separate repo: Linux port and the `fitjson` tool, safety-net tests first). Nothing reaches prod until the OAuth 2.0 migration is done. As of 29 Nov the app is released and our own OAuth 2.0 login works; what's left is turning `garmin_login` on, the exchange re-runs and telling Garmin.

**Now, local only (no deploy)**
1. [ ] Ask Garmin about license terms for AI / third-party (MCP) access
2. [ ] Health ingestion, built and tested on the local compose stack:
   - schema bump: `cache_health`, `health_summaries`, `health_daily`
   - `POST /api/garmin/health/{type}`: save raw JSON, answer 200, queue the processing
   - upsert keyed by (`userId`, type, `startTimeInSeconds`), and fill `health_daily`
   - deregistration and cleanup delete health rows
   - the `health_users` allow-list
   - tests in `connectstats_test` from the spec's payload examples
   - first types: `sleeps`, `dailies`, `hrv`, `userMetrics`; then `stressDetails`, `skinTemp`, `allDayRespiration`, `bodyComps` on the same code
3. [ ] MCP service skeleton (proof of concept in [`mcp_server/`](../mcp_server/README.md), local only):
   - [x] Python container in the compose stack (`docker-compose.mcp.yml` overlay), with a read-only MySQL user (`create_db_user.sh`: SELECT on `activities` and `fitsession` only)
   - [x] `get_data_overview`, `list_activities`, `get_activity` (from `activities` + `fitsession`) and a first trends tool, `get_training_summary`
   - [x] a fixed dev token for Claude Code (hashes in `CS_MCP_TOKENS`), plus stdio for one user; no OAuth yet
   - [x] one `fitsession` format: the service only serves `fitjson` rows; older ones count as no FIT session until the account is reprocessed with `--fitsession`
   - [ ] own account reprocessed on prod, then tried in Claude Code on real data
   - [ ] next: `activity_metrics` for lists, trends and comparisons; `fitsession` only for one activity's full detail

**After the OAuth 2.0 migration is complete**
4. [ ] Deploy health ingestion (allow-list: our account only), enable Daily Health Stats and set the endpoint URLs:
   - permission check on our own account: does health appear, or is a new login needed?
   - backfill our own account (1 month per request)
   - storage estimate per user per year
5. [ ] MCP auth:
   - authorization server in the Python service (metadata, client registration, `/authorize`, `/token` with PKCE, refresh)
   - Garmin login used only to learn `userId`
   - check the second Garmin authorization doesn't break the download refresh token
   - test as a claude.ai custom connector on our own account: this is what the fitness agent (on claude.ai) needs
   - domain, e.g. `mcp.connectstats.app`
6. [ ] Health tools: `get_daily_summary`, `get_sleep`, `get_hrv`, HRV / resting HR bands. Usable in Claude Code with the fixed token before step 5 is done

**When `fitjson` schema 1 lands**
7. [x] Binary in the image. Run it side by side with phpFITFileAnalysis, then switch `runfitextract` (PR 10, 6 Dec). Left: remove the PHP parser one release later
8. [ ] `activity_metrics` and a one-time reprocessing of stored files; then `get_activity_streams`, `get_best_efforts`, split and zone stats
   - [x] table filled at import, reprocessing script (6 Dec, local; `full` 151/151)
   - [ ] deploy, run the reprocessing on prod (see "Stats over time")
   - [ ] MCP tools on it (`mcp_server/` reads `activities` + `fitsession` today): trends of load and training effect, climb rate, zones per period
   - [ ] best-effort curve

**Before opening to users**
9. [ ] GDPR: health data is a special category, so it needs explicit opt-in consent. Also a privacy policy update, deletion on deregistration, and a statement of what is shared with the MCP client
10. [ ] Opt-in (app or MCP login). Per-user rate limits and usage logging on MCP tools (`usage` pattern)
11. [ ] Garmin's answer, then a gradual rollout

**Decisions to settle early**
- [ ] MCP service: Python in the same compose stack (recommended) or separate
- [ ] How the MCP service reads FIT files: the S3 cache directly, or a small PHP endpoint
- [ ] Opt-in per user, or on by default
- [ ] `health_daily` columns (before writing the ingestion code)
- [x] No `garmin_dev` route for health: local replay of spec samples, then prod with the allow-list (2026-11-29)
- [x] MCP testing in Claude Code with a fixed token first; OAuth before claude.ai (2026-11-29)

## Progress log

- 2026-11-29: Plan written. Health API spec read. Portal: health approved, not enabled. A sample ski-touring FIT file was parsed with FitFileParser (findings above). Decided to port FitFileParser to Linux (Apple-only code measured: mostly generated, about 560 hand-written lines).
- 2026-11-29: `fitjson` stays in the FitFileParser repo as a dependency-free executable target. phpFITFileAnalysis is to be retired. The order was rewritten as local work now, deploys after the migration, and `fitjson`-dependent work later.
- 2026-11-29: Decided on no `garmin_dev` route (health data only exists on the prod account) and a `health_users` allow-list on the prod endpoints. MCP is tested in Claude Code with a fixed token; the OAuth server comes before claude.ai.
- 2026-12-01: MCP proof of concept (step 3) in `mcp_server/`: Python, MCP SDK 2.x, stdio and Streamable HTTP with dev tokens, four read-only tools on `activities` + `fitsession`. Tested with SQLite fixtures and once against MariaDB filled by `test.py full`. Review on prod: FIT session coverage is good for a long-standing account (2,781 of 2,891 activities, 93-100% per year since 2019), even though today's import skips activities recorded more than 5 days ago, so new backfills get none. `fitsession` (2.4 M rows) has no `cs_user_id` index: looking it up by user alone took 72 s, so the service goes through `file_id`. Laps, splits and streams still need `fitjson` and the reprocessing (steps 7-8).
- 2026-12-06: `fitjson` in the image and `runfitextract` switched (PR 10). Then step 8 started: `activity_metrics` (schema v13) filled at import, `reprocess_activity_metrics.php` for stored files. Checked on the private samples (ski tour: 250 m climbed at the watch's 205 m/h, wrist HR, load 146.7; ride: power meter as sensor, TSS 24.8; strength: 12 sets, 136 reps) and gearstest.fit (strap). Best-effort curve deferred (needs records). Not deployed.
- 2026-12-19: `activity_metrics` landed on `main` (PR 11), after a review: keys created with the table, profile names that utf8 refuses, `--fitsession` without weather calls. Not deployed yet; then the reprocessing of stored files on prod.
- 2026-12-20: MCP service (PR 8) rebased and cut to one FIT session format. **Decision: `fitjson` is the only `fitsession` format readers support.** An account is converted (`reprocess_activity_metrics.php --fitsession`) before it gets MCP access, rather than having every reader translate km / km/h rows; the whole table (2.4 M rows, many of inactive users) isn't converted. Landed on `main` the same day, not running on prod. Before building the image on the droplet: pin its Python base by digest.
