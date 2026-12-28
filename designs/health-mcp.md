# Health Data + MCP Server + App Plan

> Plan. Built so far: FIT detail (`fitjson`, `activity_metrics`) and an MCP proof of concept in `mcp_server/` (PR #8, not running on prod). Health data: server ingestion built (issue #40, not deployed). Started 2026-11-29. Goal: let Claude (any MCP client) read a user's ConnectStats data, meaning activities, the detail of their FIT files, and Garmin health data (sleep, HRV, resting HR...), with each user signing in themselves. The [OAuth 2.0 migration](oauth2-migration.md) it waited for is nearly done (Garmin told on 14 Dec 2026). Update the checklists as work lands.

## Why

The Strava connector only gives Claude activities, and Strava's data is weak on what matters for mountain days. A fitness agent (Claude) listed what it's missing, in priority order:

1. **Daily wellness**: overnight HRV (and Garmin's 7-day baseline band), resting HR, respiration, skin temperature, Body Battery, sleep stages and wake times. Today this goes through manual CSV uploads.
2. **Raw HR with its sensor** (wrist or strap), to flag artifacts such as the ~30 bpm jumps.
3. **Garmin load metrics**: training status, acute/chronic load, load focus, training effect, recovery time. Ski touring, hikes and snowshoeing barely register in Strava.
4. **Barometric elevation and climb rate** (m/h) for touring.
5. **Laps and workout structure**, plus running dynamics.
6. **Strength sets and reps**.

## What is available, and from where

Health data comes as **JSON summaries, not FIT files**: the numbers and the detailed curves (maps of seconds since the start to a value) in one record. The watch's own monitoring FIT files are not in the API. What a user gets depends on their watch.

| Need | Available | Source |
|---|---|---|
| HRV nightly avg, 5-min high, overnight values | ✅ | Health API `hrv` |
| HRV 7-day baseline band / status | ❌ | Not in the Health API spec. Could be computed from the nightly values, but it wouldn't be Garmin's band |
| Resting HR, HR through the day, stress, Body Battery charged and drained | ✅ | Health API `dailies` |
| Body Battery level (high, low, curve), stress curve | ✅ | Health API `stressDetails` only |
| Sleep stages, score, wake times, naps, overnight SpO2 and respiration | ✅ | Health API `sleeps` |
| Respiration, skin temperature, Pulse Ox | ✅ | `allDayRespiration`, `skinTemp`, `pulseox` |
| VO2max, fitness age | ✅ | `userMetrics` |
| Body composition, blood pressure | ✅ | `bodyComps`, `bloodPressures` |
| Breathing variations, nutrition, hydration | ✅ | `breathingVariations`, `nutrition`, `hydration` |
| Training readiness | ❌ | Not in the Health API spec |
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

- **Don't enable health until our endpoint is deployed**, but enable it before our own new login, or Garmin can't offer the permission. The portal says the APIs selected correlate with the sharing permissions users control in Garmin Connect, so enabling probably changes the consent screen. Doing that during the OAuth 2.0 rollout would ask users to share data the app doesn't use yet.
- **Permissions**: today our own `/user/permissions` answer is `["ACTIVITY_EXPORT"]`. After enabling, check on our own account whether a health permission appears without logging in again. Expect not: the historical data permission needed a new login (17 Dec 2026, [backfill](backfill.md)).
- **Open question for Garmin**: whether the license allows exposing users' data to an AI assistant or third-party client (MCP) at their request. The spec says nothing about retention, sharing or AI. Ask before opening it to users.
- **Spec rule**: sleep qualifiers must keep Garmin's descriptors (EXCELLENT/GOOD/FAIR/POOR) (p.16).

### Health API mechanics (from the spec)

- **Push**: Garmin POSTs the full summaries to one URL per type: `{"<type>": [{userId, ...}]}`. Answer within 30 s (p.5; the spec says before processing, our storing takes milliseconds). Anything but a 200 is retried hourly for up to 7 days.
- **Ping/pull exists, but use push.** With push, data arrives in the POST like activities do, and "ad-hoc requests for data are not permitted" (p.45). The MCP server never calls Garmin: it only reads our database.
- **Updates**: Garmin re-sends a summary with the same start time and type and an equal or longer duration, and we must replace the old one (p.7). Sleep goes from TENTATIVE to FINAL, and dailies grow during the day. The spec doesn't promise `summaryId` is stable across updates, so **don't key on it**. Not every type has a `startTimeInSeconds`: see the keys per type in "Health ingestion".
- **Backfill**: `GET /wellness-api/rest/backfill/{type}?summaryStartTimeInSeconds=&summaryEndTimeInSeconds=`, at most **1 month per request**. It returns 202 and the data arrives later as ordinary pushes. Requesting the same period again returns 409. Client limit: 10,000 days/minute (p.43-44).
- **Errors**: 412 means the user hasn't allowed that summary type. Treat it as no access, not as a failure.
- **Spec inconsistencies to code around**:
  - `breathingVariations` is in the push list but not the ping list, and has no start time of its own. Its offset is `startTimeOffsetInSeconds` in the table, `timeOffsetInSeconds` in the examples.
  - Sleep's unmeasurable time is `unmeasurableSleepInSeconds` or `unmeasurableSleepDurationInSeconds`.
  - Field names in the `bodyComps` examples start with a space, probably a typo.
  - Health snapshot uses `offsetStartTimeInSeconds`.
  - Stress details name the event list both `bodyBatteryActivityEventList` and `bodyBatteryActivityEvents`.
- **Garmin source IPs** are listed (p.6). They could be allow-listed on the new endpoint.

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

Done: FitFileParser 2.0.0 (Linux port, 2 Dec), 2.1.0 (`fitjson activity`, 6 Dec) and 2.1.1 (`--no-records` keeps one `device_info` per device, 6 Dec), 2.1.2 (no hang or crash on damaged files, 20 Dec; output the same as 2.1.1 on 17 valid samples), 2.2.0 (`incomplete` marker on files not fully decoded, 27 Dec; the image pins this release). Details in FitFileParser `designs/linux-port.md`.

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
- [ ] Reprocess the stored files, per user when they enable MCP (see "Stats over time"): `reprocess_activity_metrics.php --execute` fills `activity_metrics`, and `--fitsession` also rewrites `fitsession` in the `fitjson` format (one format for the MCP server). Own account done except its 2018-2019 files (20 Dec)

## Server design

### Health ingestion

Decided 2026-12-20, after checking the plan against the spec and the code. Built in server step 1 (see "Order").

```
Garmin push POST /api/garmin/health/<webhook key>   (one endpoint, the same URL for every type)
   → drop the records of users without our flag
   → health_summaries (Garmin's record, compressed) + health_daily (the day's numbers), one transaction
   → 200 once stored, 503 if the database failed
```

**One endpoint, no cache table, no queue.** Unlike activities there's no file to download: storing a record takes milliseconds, well inside Garmin's 30 s. The payload names its own types (`{"sleeps": [...]}`), so one URL serves all. Writing straight to the final table also avoids keeping every version of a day, which Garmin re-sends as it grows. Add `health` to the webhook key rule in `.htaccess`.

- Invalid JSON: 400. A record we can't key (no date or time): skip it, note it in `error_health`, still 200, or Garmin would re-send the whole push for 7 days. A database failure: 503, and Garmin retries hourly for up to 7 days. Storing is idempotent, so a partly stored push can be sent again.
- **Never copy health values into `error_*` tables or logs**: type, date and message only.
- A type we don't store: 200, dropped.

#### The flag

Table `health_settings`: `cs_user_id` (primary key), `userId` (unique, the webhook looks users up by it), `enabled`, `source` (`admin` or `app`), `enabled_ts`, `disabled_ts`, `disconnected_ts`. In the database rather than the config, so that the app can later switch the same flag. `enabled_ts` and `source` are also the record of consent. Set by hand for our own account first.

Our flag and Garmin's permission are separate, and both are needed:

| Our flag | Garmin permission | Result |
|---|---|---|
| Off | Either | What Garmin sends is dropped before anything is stored |
| On | Missing | Nothing arrives. The app is told `"health": "needs_permission"` |
| On | Granted | Stored |

- Off + granted will happen: once health is enabled in the portal, anyone logging in may be offered the permission and accept it.
- **Nobody has the permission today.** A user gets it only by logging out and in again **after** health is enabled in the portal, ticking health (and historical data for the backfill). Same flow as [the historical data permission](backfill.md).
- The permission's real name is `HEALTH_EXPORT`, as our mock guessed (seen in real logins, 2026-12-28). It stays a config key with that default. Storing a push depends only on the flag: data arriving proves the permission.
- **Turning the flag off keeps the user's health rows** (Brice, 2026-12-26): Garmin gives a month back at most, so what is deleted is lost. While off nothing is stored, and neither the app nor Claude can read what is there. Health backfill windows go, so that turning it on asks for the last month again and the days it was off can come back.
- **Deleting is its own choice**, in the app or with `health.php --delete`. It also turns the flag off. Take the settings row's lock when storing, turning off and deleting, so a push in flight can't store after either.

#### Logout and deregistration don't delete at once

Granting the permission **is** a logout and a login, and a logout makes Garmin send a deregistration. Deleting then would lose the setting and the history in the middle of the flow, and Garmin may refuse (409) to send the same period again. So:

- Logout, deregistration and a rejected refresh token leave the health rows alone.
- A daily cleanup marks `disconnected_ts` for users with no `garmin_oauth2` row, clears it when they're back, and after 30 days disconnected deletes their health data and turns the flag off. The same for data kept with the flag off: off isn't a reason to delete, and not one to keep for ever.
- `cleanup_inactive_users.php` also deletes health rows of inactive users and turns the flag off. MCP calls don't count as use of the app: a connection pauses after 90 days without the app, well before this cleanup ([mcp-auth](mcp-auth.md))

#### Tables

Two tables, because the two kinds of data are read differently. Create their keys with the tables: `ensure_schema()` doesn't manage indexes later (pattern: `ActivityMetrics::COLUMNS` / `KEYS`).

`health_summaries`: Garmin's record, the latest version only, for one day's or night's detail, and to refill `health_daily` when a column is added.
- `cs_user_id`, `type`, `start_ts`, `calendar_date`, `duration_s`, `summary_id`, `data` (`MEDIUMBLOB`, gzip of the JSON), `received_ts` (milliseconds)
- Primary key (`cs_user_id`, `type`, `start_ts`), index (`cs_user_id`, `calendar_date`, `type`)
- **Keep Garmin's JSON intact.** Decoding to PHP arrays and encoding again turns `{}` and `{"0": 55}` into lists (`[]`, `[55]`): decode to objects. Leave out `userId` and `userAccessToken`.

`health_daily`: one row per user and day with typed columns, for trends, the app and most MCP questions.
- Primary key (`cs_user_id`, `calendar_date`), index (`cs_user_id`, `ts`) for "days changed since" (app sync). `ts` changes only when a value does.
- NULL means not measured. Values outside a plausible range, and Garmin's negative stress codes, become NULL.
- When a record is stored, the columns of its type are recomputed from the stored records of that user, type and day, so a rebuild from `health_summaries` gives the same row.

| Type (push name) | Key (`start_ts`) | `health_daily` columns, from these fields |
|---|---|---|
| `dailies` | `startTimeInSeconds` | `durationInSeconds` (how complete the day is), `steps`, `distanceInMeters`, `activeKilocalories`, `bmrKilocalories`, `floorsClimbed`, `moderateIntensityDurationInSeconds`, `vigorousIntensityDurationInSeconds`, `minHeartRateInBeatsPerMinute`, `maxHeartRateInBeatsPerMinute`, `restingHeartRateInBeatsPerMinute`, `averageStressLevel`, `maxStressLevel`, `stressQualifier`, `bodyBatteryChargedValue`, `bodyBatteryDrainedValue` |
| `sleeps` | `startTimeInSeconds` | start, end (last `endTimeInSeconds` of `sleepLevelsMap`), `durationInSeconds` (excludes awake time), `deepSleepDurationInSeconds`, `lightSleepDurationInSeconds`, `remSleepInSeconds`, `awakeDurationInSeconds`, `totalNapDurationInSeconds`, `overallSleepScore.value` and `.qualifierKey`, `validation`, averages of `timeOffsetSleepRespiration` and `timeOffsetSleepSpo2`, lowest SpO2 |
| `hrv` | `startTimeInSeconds` | `lastNightAvg`, `lastNight5MinHigh` |
| `stressDetails` | `startTimeInSeconds` | Body Battery high and low, from `timeOffsetBodyBatteryValues`. With the day's sleep: Body Battery at wake (`bb_wake`, [mcp-tools](mcp-tools.md)) |
| `userMetrics` | none: calendar date | `vo2Max`, `vo2MaxCycling`, `fitnessAge` |
| `skinTemp` | `startTimeInSeconds` | `avgDeviationCelsius` |
| `breathingVariations` | none: calendar date | `variation` (trim it: the spec's examples have spaces) |
| `bodyComps` | `measurementTimeInSeconds` | `weightInGrams`, `bodyFatInPercent`, `muscleMassInGrams` |
| `bloodPressures` | `measurementTimeInSeconds` | `systolic`, `diastolic`, `pulse` |

- **Types without a time** use midnight UTC of `calendarDate` as `start_ts`. **Types without `calendarDate`** (`bodyComps`, `bloodPressures`) use the local date of the measurement: time plus `measurementTimeOffsetInSeconds`.
- **Several records on one day**: the latest measurement for `bodyComps` and `bloodPressures`, the last one received for the others. A sleep's start can move between its tentative and final version, which leaves two records for one night.
- **Two types in one column** (`HealthSummary::derived()`): recomputed when either arrives. A sync sends both at the same moment, so the pushes of one user wait for each other.
- **Late retries**: `dailies` and `stressDetails` only grow, so a shorter one than the stored record is an old push being retried: ignore it. Any other type always replaces.
- `averageHeartRateInBeatsPerMinute` in `dailies` is a **7-day** average, not the day's: leave it out of `health_daily`.
- **Not stored**: `epochs` and `allDayRespiration` (15-minute records, high volume; `sleeps` has the overnight respiration), `healthSnapshot`, `pulseox` (`sleeps` has the overnight values), `nutrition`, `hydration`. Easy to add later, but what's dropped meanwhile needs a backfill.

#### Size (estimates, to measure on our own account)

Per user and day, raw JSON: `dailies` up to ~60 KB (HR every 15 s, up to 5,760 values), `sleeps` ~13 KB, `stressDetails` ~10 KB, `hrv` ~1 KB. About 30 MB a year raw, perhaps 5 MB compressed. `health_daily` is 365 small rows. MySQL is fine for this. Never one row per sample: that's over 7,000 rows per user and day. If it grows with many users, move `data` to S3 as FIT files do, or keep one HR value per minute; `health_daily` stays in MySQL.

#### Backfill

Reuse `Backfill` ([backfill](backfill.md)) with one `kind` per health type. By hand with a command for one user, and by itself at the login that grants the permission or when health is turned on ("App").

- URL `https://apis.garmin.com/wellness-api/rest/backfill/<name>`. The name is the push name for all the types we store. (It differs for two we don't: `pulseOx`, `respiration`.)
- **A month back at most**: Garmin refuses (400) a window that starts more than 31 days ago (seen on 2026-12-22). See [backfill](backfill.md), "Health backfill". A second run must add the older windows, not skip because the kind exists.
- `kind` is `VARCHAR(16)`: use short names.
- **Side effects on activities to avoid**: `backfill_end_for_users()` takes the latest end over every kind, so a health backfill would silence activity notifications: count activity kinds only. A 412 on a health type must not remove `HISTORICAL_DATA_EXPORT` from the stored permissions unless Garmin's message names it ("... required HISTORICAL_DATA_EXPORT").
- Pace the types too, not only the windows of one type.

#### Checklist

- [x] Endpoint (`api/garmin/health.php`, `lib/Health.php`), rewrite rule, the three tables (schema v14), `reset_schema()` and schema tests
- [x] Extraction as pure functions (`lib/HealthSummary.php`): keys per type, `health_daily` columns, ranges
- [x] Command line tool `api/connectstats/health.php`: show a user's state (flag, permission, rows per type, size, backfills), `--enable`, `--disable`, `--delete`, `--backfill=N`, `--rebuild`, `--cleanup`. Like `backfill.php`, it only shows unless given `--execute`. Daily cleanup in `docker/worker/crontab` (03:47 UTC; the deployment's own crontab needs the line too)
- [x] Backfill kinds (`h_dailies`...) and the two side effects above, mock included (see [backfill](backfill.md), "Health backfill")
- [x] Cleanup of inactive users
- [ ] `userPermissionsChange` webhook: still open in the OAuth 2.0 plan, not in step 1

As built, beyond the table above: `health_daily` also has `sleep_offset_s` (the sleep's local offset, so wake times can be shown in local time). Column names are short (`resting_hr`, `hrv_avg`, `bb_high`...): the full list is in [database-schema](database-schema.md), "Health Tables". A day left with no record at all loses its `health_daily` row rather than keeping a row of NULLs. The daily cleanup also deletes health rows of users whose flag is off (there should be none).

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
| Best efforts / rolling bests (e.g. best 10 min climb rate, best 20 min HR or pace) | Per-activity best-effort curve, computed at import, stored in `activity_efforts` ([best-efforts](best-efforts.md)) |

- [x] `activity_metrics` table (schema v13, 6 Dec): one row per **session** of a FIT file (multisport legs get one each), key (`file_id`, `session_index`), index (`cs_user_id`, `start_time`). Filled at import by `runfitextract` from the `fitjson activity` document it already parses (with its records since version 2, for `moving_s`); definitions in `api/lib/ActivityMetrics.php` (pure, unit tested in `setup/test_activity_metrics.php`):
  - sport, sub-sport, profile name, device (creator), local time offset
  - HR source: `strap` (external ANT+/BLE heart rate device), `wrist` (`whr` listed), `unknown` (HR but neither listed, older devices); external sensors as JSON
  - totals (time, distance, ascent, HR, power, NP, IF, TSS), so stats don't need to join `activities`
  - training effect (aerobic, anaerobic), training load (`training_load_peak`)
  - climb and descent split totals (`ascent_split` / `descent_split`): time, metres, the watch's vertical speed in m/h (time-weighted), plus a summary per `split_type`
  - session time in HR and power zones (bounds, seconds). Lap, split and set zones are left out: split zones are not in seconds on the fenix 9
  - strength: active sets and total reps
  - `metrics_version` (4): bump it when a definition changes, the reprocessing refills older rows. Version 2 added `moving_s`: activities imported before have none until `reprocess_activity_metrics.php --user=N --execute` ran for that user. Version 3 leaves stops out of the `moving_s` of trail runs: older rows keep the timer's time until the same command ran. Version 4 gives NULL instead of a `moving_s` of 0 when neither speed nor distance was measured (an indoor ride without a sensor): same command
  - `best_efforts`: reserved, stays NULL. The curves get their own table, for MCP users only ([best-efforts](best-efforts.md), 2026-12-25)
- [x] One-time reprocessing script, `api/connectstats/reprocess_activity_metrics.php` (dry run by default; `--user`, `--all-users`, default users active in the last 180 days; `--limit`, `--sleep-ms`, `--force`, `--fitsession`). Reaches files through `activities` (indexed on `cs_user_id`), then `fitfiles`/`assets` by key, never filtering `fitfiles`/`fitsession` by user. Resumable: files at the current version are skipped, except with `--fitsession` while their `fitsession` is missing or in the old format. Files that give no row don't count in `--limit`. Files shorter than their header says are skipped ([storage](storage.md), "Damaged FIT files"). Never fetches weather
- [x] Run it **per user, when they enable MCP**: by hand for our own account (`--user=N --fitsession --execute`), by the first connection for everyone else (below). Only MCP reads the table, and new files are filled at import for everyone. Not for all active users: about 2.2 M files (estimated from 100 random users), several days, and the S3 read cache (`s3_cache_local`, kept 3 days) would grow to about 200 GB and fill the disk
- [x] With the MCP sign-in ([mcp-auth](mcp-auth.md), issue #57): a user's first connection queues that run (`api/lib/McpHistory.php`, newest files first, in tasks of a minute), and every tool's answer has a `history_notice` until it ends, so partial data isn't read as complete
- [ ] Stats tools: `get_trends(metric, period, group_by)`, `get_bands(metric, window)`. Built: `get_best_efforts` ([best-efforts](best-efforts.md))
- [ ] Don't port the app's stats code (tied to its Objective-C/Swift frameworks). Where results should match the app (best-effort definitions, band widths), write the definitions here and reimplement them

- [ ] `fitjson` executable target in FitFileParser (`activity` and `dump` modes), built as a static Linux binary
- [ ] Freeze schema 1 against the ski-touring sample, plus a run, a strength workout and a strap activity
- [ ] Ship the binary in the app image; the MCP container calls it, or shares the image

### MCP server

- Separate service (Python, official MCP SDK / FastMCP) in its own container. It reads the database and FIT assets and never calls Garmin
- **Auth and security: [mcp-auth](mcp-auth.md)** (built on the local stack, issue #55). `https://mcp.connectstats.app/mcp`, OAuth 2.1 with our own authorization server, only the published clients of Claude and Google Antigravity, permissions per connection (`activities:read`, `health:read`). The user pairs with a code shown in the ConnectStats app and allows the connection there: no app, no access. Garmin isn't involved
- **Tools** (read only): [mcp-tools](mcp-tools.md), which replaces the list that was here (2026-12-22)
- Responses say where each number comes from (Garmin field vs computed) and keep Garmin's sleep descriptors

### App

Server half built (issue #85): `connectstats/health_days`, `health_day`, `health_switch`, `lib/HealthApp.php`. The calls are in [api-endpoints](api-endpoints.md), "Garmin health"; the app half is connectstats#188.

- **The cursor reads `(ts, calendar_date)`, through the `user_ts` key.** `ts` alone isn't enough: a rebuild gives a year of rows the same second.
- **It never passes a push that hasn't committed.** A row's `ts` is the time of its statement, not of its commit. So the last page's cursor goes back to 10 minutes (`OVERLAP_S`) before the *first* page was read, however long the paging took. A row may come twice, and replaces itself. Nothing is sent again once it is older than that.
- **The cursor holds the consent's time (`enabled_ts`) and a version.** Off and on again, on any device, gives another consent: every phone is told `reset` and starts again, whether the data was deleted or kept. Change `CURSOR_VERSION` when a field is added to the days, and the apps read them all again.
- **`night` and `day_complete` go with every answer for the last 35 days** (`recent`), as they change while the row doesn't: when a later day arrives, or a night doesn't. 35 covers the month of a backfill, whose days arrive in any order. Leaving them to the app would have meant a third copy of the rules, and sending it Garmin's `dailies` records.
- **One definition, two copies** (PHP here, Python in the MCP service), held together by the same cases, `setup/health_cases/`.
- The flag and the days are read in one snapshot. A request that crosses "turn off" says off, never "on, and nothing stored", which a phone would take for a finished sync.
- The app gets the fields of the MCP tool, not all of `health_daily`: what it doesn't show isn't sent.
- **The switch** is offered to `health_allowed_users` only (a list, or `'all'` for the general release), until the checks before opening (below) are done. A user whose flag is on, or who has data kept, sees it whatever the list says, so that off and delete always work.
- A change needs a login with a `server_token`: an OAuth 1.0 signature doesn't cover the fields of a POST. Granting health takes a new login anyway.
- `needs_permission` trusts the permissions last read, under the name in `health_permission`: at the login, and again when the switch is turned on (`GarminOAuth2::read_permissions`), as the user may have changed them in Garmin Connect. Not at each sync: a user who allows health in Garmin Connect later sees *needs_permission* until they log in, or turn the switch off and on.
- **Unknown permissions mean `needs_permission`, not `on`** (2026-12-28). They are unknown for every login exchanged from OAuth 1.0, which is most users. Saying `on` promised them data that Garmin was never allowed to send, without a way out. Data that arrives after the consent proves the permission, and says `on`.
- **Historical data is a permission of its own**, and a user can allow health without it: `health_history` tells the app (`HealthApp::answer`). It isn't a value of `health`, which older builds would take for unknown.
- **The history starts by itself** (`Backfill::maybe_start_health`) at a login that grants health and historical data, or when the switch is turned on with both granted. Each login tries again what failed.
- **Off and on again, Claude has to be allowed health again** (Brice, 2026-12-25). While off it reads nothing. Turning it on takes `health:read` out of the user's connections and codes in progress, in the same transaction (`McpPairing::forget_health`): a yes given before isn't one for what comes after, also now that turning off keeps the data. Activities stay. A connection that had health only is ended. To get health back the user connects Claude again. Done when turning on, not off, so that no way of turning off can miss it.
- **Apple Health** stays a separate source (the app reads steps, HR, distance and weight from it): don't count a day twice.
- Resting HR can then feed the app's training zones (`designs/training-zones.md` in the app repository).

**Who computes the 7 and 28-day averages of HRV and resting HR** (issue #85, 2026-12-25): the app for itself, the MCP service for Claude. The server was proposed first, so that both show the same. But when Garmin corrects one day, the averages of the next 27 change while their rows don't, so averages sent with the rows would go stale on the phone. It's a plain mean: the values present in the 7 or 28 days ending that day, with their number. `setup/health_cases/averages.json` is for both sides' tests. Labelled as ours, not as Garmin's HRV status.

### Testing and environments

There's no remote dev instance, and no `garmin_dev` route: health data only comes from a real watch, and the watch feeds the prod account.
- **Local stack**: all the code, with pushes replayed from the spec's payload examples (plus variants: an update with a longer duration, an old shorter one arriving late, a TENTATIVE sleep then FINAL, a 412, a user without the flag). Tests in `connectstats_test`.
- **Prod, own account only**: real pushes with only our flag on, then a backfill of our own account. This is the first contact with real Garmin health data.
- **MCP**: first in Claude Code with a fixed token (custom header), locally then on prod. The fitness agent runs on claude.ai, and claude.ai connectors need OAuth, so the OAuth server is the milestone that makes it useful there.

## Order

Server, then MCP, then app (2026-12-20). MCP comes before the app because it needs no App Store release.

**Health data**
1. [x] **Server**: "Health ingestion" above, on the local stack. Issue #40, one PR. No health tools, app endpoint or automatic backfill yet
2. [ ] **Deploy.** Nothing changes for users: Garmin sends no health data yet
3. [ ] **Portal**: enable Daily Health Stats and Historical Data for the stored types, all with the one keyed URL. Check the URLs stay saved, and leave the types we don't store disabled. New users may then see a health option on Garmin's consent screen before the app uses it, so don't leave a long gap before step 6
4. [ ] **Our account**: turn on the flag, log out and in, tick health and historical data. Check the permission's real name, then backfill 30 days, as far as Garmin goes
5. [ ] **Watch it for a week or two**: compare with Garmin Connect, measure rows and bytes per day and how often a day is re-sent. Meanwhile the MCP health tools: `get_daily_summary`, `get_sleep`, `get_hrv`, HRV and resting HR baselines. Usable in Claude Code with the fixed token. The MCP's MySQL user needs SELECT on the health tables
6. [ ] **App**: see "App". Server half built (issue #85), app half in connectstats#188

**MCP, in parallel**
7. [ ] MCP service skeleton (proof of concept in [`mcp_server/`](../mcp_server/README.md), local only; issue #1):
   - [x] Python container in the compose stack (`docker-compose.mcp.yml` overlay), with a read-only MySQL user (`create_db_user.sh`: SELECT on `activities`, `fitsession` and `activity_metrics` only)
   - [x] `get_data_overview`, `list_activities`, `get_activity` (from `activities` + `fitsession`, time in HR zones from `activity_metrics`) and a first trends tool, `get_training_summary`
   - [x] a fixed dev token for Claude Code (hashes in `CS_MCP_TOKENS`), plus stdio for one user
   - [x] one `fitsession` format: the service only serves `fitjson` rows; older ones count as no FIT session until the account is reprocessed with `--fitsession`
   - [ ] own account reprocessed on prod, then tried in Claude Code on real data
   - [ ] next: `activity_metrics` for lists, trends and comparisons; `fitsession` only for one activity's full detail
   - [ ] on the droplet for our own account (issue #2)
8. [ ] MCP auth (issue #5):
   - design and checklist in [mcp-auth](mcp-auth.md); built before the next tools (2026-12-22), so that they are tested through the real connection
   - [x] the service, its tables and the command line pairing, on the local stack (issue #55)
   - [ ] network, Caddy and deploy (issue #56), then the app (issue #57; its server half is built)
   - test as a claude.ai custom connector on our own account: this is what the fitness agent (on claude.ai) needs

**FIT detail**
9. [x] Binary in the image. Run it side by side with phpFITFileAnalysis, then switch `runfitextract` (PR 10, 6 Dec). Left: remove the PHP parser one release later
10. [ ] `activity_metrics` and a one-time reprocessing of stored files; then `get_activity_streams`, `get_best_efforts`, split and zone stats
   - [x] table filled at import, reprocessing script (6 Dec, local; `full` 151/151)
   - [ ] deploy, run the reprocessing on prod (see "Stats over time")
   - [ ] MCP tools on it (`mcp_server/` only reads `hr_zones` from it today, for one activity): trends of load and training effect, climb rate, zones per period
   - [x] best-effort curves and `get_best_efforts` ([best-efforts](best-efforts.md), issue #82)

**Before opening to users**
11. [ ] Ask Garmin about license terms for AI / third-party (MCP) access. **Not sent yet, can go now**
12. [ ] GDPR: health data is a special category, so it needs explicit opt-in consent. Also a privacy policy and App Store privacy label update, deletion (see "Logout and deregistration"), and a statement of what is shared with the MCP client
13. [ ] Opt-in through the app's switch. Per-user rate limits and usage logging on MCP tools (`usage` pattern)
14. [ ] Garmin's answer, then a gradual rollout

**Decisions to settle early**
- [ ] MCP service: Python in the same compose stack (recommended) or separate
- [x] How the MCP service reads FIT files: an internal reader service, so it never holds the S3 keys ([mcp-tools](mcp-tools.md), 2026-12-22)
- [x] Opt-in per user, with a flag in `health_settings` (2026-12-20)
- [x] `health_daily` columns: in "Health ingestion" (2026-12-20)
- [x] Who computes the HRV and resting HR baselines: the app for itself, the MCP service for Claude, see "App" (2026-12-25)
- [x] No `garmin_dev` route for health: local replay of spec samples, then prod with only our own flag on (2026-11-29)
- [x] MCP testing in Claude Code with a fixed token first; OAuth before claude.ai (2026-11-29)

## Progress log

- 2026-11-29: Plan written. Health API spec read. Portal: health approved, not enabled. A sample ski-touring FIT file was parsed with FitFileParser (findings above). Decided to port FitFileParser to Linux (Apple-only code measured: mostly generated, about 560 hand-written lines).
- 2026-11-29: `fitjson` stays in the FitFileParser repo as a dependency-free executable target. phpFITFileAnalysis is to be retired. The order was rewritten as local work now, deploys after the migration, and `fitjson`-dependent work later.
- 2026-11-29: Decided on no `garmin_dev` route (health data only exists on the prod account) and a `health_users` allow-list on the prod endpoints. MCP is tested in Claude Code with a fixed token; the OAuth server comes before claude.ai.
- 2026-12-01: MCP proof of concept (step 3) in `mcp_server/`: Python, MCP SDK 2.x, stdio and Streamable HTTP with dev tokens, four read-only tools on `activities` + `fitsession`. Tested with SQLite fixtures and once against MariaDB filled by `test.py full`. Review on prod: FIT session coverage is good for a long-standing account (2,781 of 2,891 activities, 93-100% per year since 2019), even though today's import skips activities recorded more than 5 days ago, so new backfills get none. `fitsession` (2.4 M rows) has no `cs_user_id` index: looking it up by user alone took 72 s, so the service goes through `file_id`. Laps, splits and streams still need `fitjson` and the reprocessing (steps 7-8).
- 2026-12-06: `fitjson` in the image and `runfitextract` switched (PR 10). Then step 8 started: `activity_metrics` (schema v13) filled at import, `reprocess_activity_metrics.php` for stored files. Checked on the private samples (ski tour: 250 m climbed at the watch's 205 m/h, wrist HR, load 146.7; ride: power meter as sensor, TSS 24.8; strength: 12 sets, 136 reps) and gearstest.fit (strap). Best-effort curve deferred (needs records). Not deployed.
- 2026-12-19: `activity_metrics` landed on `main` (PR 11), after a review: keys created with the table, profile names that utf8 refuses, `--fitsession` without weather calls. Not deployed yet; then the reprocessing of stored files on prod.
- 2026-12-20: MCP service (PR 8) rebased and cut to one FIT session format. **Decision: `fitjson` is the only `fitsession` format readers support.** An account is converted (`reprocess_activity_metrics.php --fitsession`) before it gets MCP access, rather than having every reader translate km / km/h rows; the whole table (2.4 M rows, many of inactive users) isn't converted. Landed on `main` the same day, not running on prod. Before building the image on the droplet: pin its Python base by digest.
- 2026-12-20: Plan reviewed against the Health API 2.1 spec and today's code. Health ingestion redesigned: per-user flag in the database instead of a config allow-list, one endpoint writing straight to two tables (no cache, no queue), a key per type, delayed deletion after a logout. App section added. Order: server, MCP, app. Steps renumbered: earlier entries in this log use the old numbers.
- 2026-12-20: Server step 1 built (issue #40): endpoint, three tables (schema v14), `health.php`, health backfill kinds, cleanups. Tested on the local stack with the issue's invented payloads; nothing deployed, the portal and our own flag are next.
- 2026-12-20: Server step 1 landed on `main` (PR 41). Checked before landing on the local stack: five types pushed at the same instant for one user, as a watch sync may do, sometimes deadlock in MySQL (7 of 600 pushes in a forced worst case). Those answer 503 and nothing is lost, but Garmin's retry comes an hour later, and a retried old sleep could then replace a newer one. Fixed in a follow-up: a deadlock is retried at once, inside the request.
- 2026-12-20: `activity_metrics` and the reprocessing deployed. Own account converted with `--fitsession`: 2,550 files, no error, every rewritten row compared with the old one (distance, time, HR, ascent, calories) and equal. 4.6 files/s with `--sleep-ms=100`, S3 read about 80 ms and parse about 35 ms per file. Stopped before the 2018-2019 files, some of which are damaged ([storage](storage.md)): the rest runs once the skip (PR 44) is deployed.
- 2026-12-20: **Decision: stored files are reprocessed per user, when they enable MCP**, not for all active users ("Stats over time").
- 2026-12-20: MCP service hardened before its first use on real data: image and packages pinned, locked-down container that never starts by itself, texts cleaned, dev tokens on localhost only.
- 2026-12-20: First use on real data in Claude Code, compared with Strava for the same run: distance, times, HR and calories equal. Fixed after it: the end time (the session's `timestamp` held the start), time in HR zones (now from `activity_metrics`), `manual` and device `unknown` on recorded activities, pace on rides. Laps are the biggest gap left.
- 2026-12-22: **Decision: MCP sign-in (issue #5) comes before the health, trends and laps tools**, and users connect by pairing with the ConnectStats app instead of a Garmin login (Garmin's client takes one redirect address). SSH leaves containers behind and needs a new session after each build. [mcp-auth](mcp-auth.md) rewritten.
- 2026-12-22: MCP sign-in built on the local stack (issue #55): OAuth service in `mcp_server/`, pairing in PHP, access ending with every sign-out. Not deployed.
- 2026-12-22: Server half of the app's *Connect Claude* built on the local stack (issue #57): endpoints, logout call, pushes, conversion of the history at the first connection. Not deployed.
- 2026-12-22: Next MCP tools designed and checked against real data ([mcp-tools](mcp-tools.md)). Laps, splits and sets go into `get_activity`; FIT files are read on demand, not copied into the database.
- 2026-12-23: `fit-reader` and `get_activity(include=[laps, splits, sets])` built on the local stack (first half of issue #65). Streams, interval stats and moving time (schema v18, `activity_metrics` version 2) built the same day. Not deployed.
- 2026-12-25: Server half of health in the app built on the local stack (issue #85): sync, day detail, switch, history at the login that grants it. Averages stay with the app. Not deployed.
