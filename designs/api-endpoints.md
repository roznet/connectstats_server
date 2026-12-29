# API Endpoints

## Overview

The server exposes three categories of endpoints:
1. **ConnectStats App API** - Authenticated endpoints for the iOS app
2. **Garmin Webhooks** - Receivers for Garmin Health API callbacks
3. **Status/Admin** - Health checks and management endpoints

All endpoints use URL rewriting: `/api/connectstats/search` → `/api/connectstats/search.php`

## ConnectStats App API

### User Registration

**Endpoint:** `GET /api/connectstats/user_register`

Registers a user with their Garmin OAuth tokens. Called after the app completes OAuth flow with Garmin.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| userAccessToken | string | Yes | Garmin OAuth access token |
| userAccessTokenSecret | string | Yes | Garmin OAuth access token secret |

**Response:**
```json
{
  "token_id": 456,
  "cs_user_id": 789,
  "userId": "garmin_user_id_string",
  "userAccessToken": "abc123..."
}
```

**Notes:**
- Validates token with Garmin API to get userId. 401, and nothing stored, when Garmin doesn't confirm a new token or can't be reached
- Creates/updates user in database
- Returns token_id for subsequent authenticated calls

---

### User Registration, OAuth 2.0

**Endpoint:** `POST /api/connectstats/user_register_oauth2`

Login with Garmin OAuth 2.0 (PKCE). The app gets the authorization code from Garmin and sends it here; the server exchanges it with the client secret and keeps Garmin's tokens. Returns 503 until `oauth2ClientId` and `oauth2ClientSecret` are configured.

**Form fields:** `code`, `code_verifier` (43–128 chars), `redirect_uri`

**Response:**
```json
{
  "token_id": 456,
  "cs_user_id": 789,
  "userId": "garmin_user_id_string",
  "server_token": "random, shown only once",
  "permissions": ["ACTIVITY_EXPORT", "HEALTH_EXPORT"],
  "activity_export": true
}
```

`"backfill": "needs_permission"` is added when the user's past activities can't be loaded because they didn't allow historical data (`HISTORICAL_DATA_EXPORT`) at Garmin; absent otherwise. Logging in again and allowing it starts the backfill ([backfill](backfill.md)).

`"health"` is added for a user who is offered Garmin health: see "Garmin health" below. This login starts the health history if it grants it.

Errors: 400 bad fields, 401 Garmin refused the code, 405 not POST, 502 no Garmin user id, 503 try again. 409 `{"error": "deletion_in_progress"}`: this user deleted their account and it isn't finished, minutes as a rule ("Delete account" below). `user_register` answers the same.

Afterwards the app authenticates with `Authorization: Bearer <server_token>` and `token_id`, on every endpoint that takes `token_id`.

---

### Disconnect

**Endpoint:** `GET|POST /api/connectstats/user_disconnect?token_id=N` (authenticated, OAuth 1.0 or Bearer)

**Not called by the app** (its logout leaves Garmin alone; decided 22 Nov. `mcp_logout` below is the call for a logout). Kept for a possible explicit "disconnect from Garmin" action. Removes the user's consent at Garmin (DELETE user/registration: Bearer for OAuth 2.0 users, which disconnects the whole Garmin user, OAuth 1.0 otherwise) and clears the credentials, so `token_id` stops working. Local credentials are cleared even if Garmin's call fails.

**Response:** `{"status": 1, "garmin": "oauth2"|"oauth1"|"none", "garmin_http": 204}`. All the user's MCP connections end too, even when they are still signed in on another device. If our database fails: 503 with `"status": 0` and `error`. The login may still work, so the app must ask again and not treat it as logged out.

---

### Delete Account

**Endpoint:** `POST /api/connectstats/delete_account` (authenticated, OAuth 1.0 or Bearer)

The user deletes their account: everything we hold about them, and the connection with Garmin. It can't be undone. Offer it only when `validateuser` has `"account_deletion": "available"`. How it works: [user-deletion](user-deletion.md), "From the app".

**Form fields:** `token_id`, `confirm=delete`. For the caller's own user only.

An OAuth 1.0 login signs the address without a query, as for a `GET`: the signature covers neither the method nor the form (as for every app `POST`).

**Response:** `{"state": "deleting", "garmin": "automatic"}`. The request is stored and will be carried out, without the app. Every login of the user has ended, on all devices and this one included, and so have their AI connections: no `mcp_logout` needed.
- `garmin`: `automatic`, we disconnect them at Garmin. `by_user`, we can't: tell the user to remove ConnectStats in Garmin Connect.

**Errors**, `{"error": "<value>"}`. After any of these but 401, nothing has changed:
- 400 `bad_request`, 400 `confirmation_needed`, 403 `not_allowed`, 405 `method_not_allowed`.
- 503 `database`: ask again.
- 401, empty body: this login has ended. When an earlier answer was lost, that is what a deletion that was accepted looks like, on this device or another one.

Signing in again is refused (409, above) until our data is gone, then makes a new user, with a new `cs_user_id`.

---

### Validate User

**Endpoint:** `GET /api/connectstats/validateuser`

Validates a token and returns user information.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| token_id | int | Yes | Token ID from registration |

**Headers:**
```
Authorization: OAuth oauth_consumer_key="...", oauth_token="...",
               oauth_signature="...", oauth_timestamp="...",
               oauth_nonce="...", oauth_version="1.0"
```

**Response:**
```json
{
  "token_id": 456,
  "cs_user_id": 789,
  "userId": "garmin_user_id",
  "status": "valid",
  "mcp": { "status": "available", "scopes": ["activities:read"], "connections": 1 }
}
```

`mcp` says whether the app can offer *Connect Claude*. It's added to the answer, the other fields are unchanged:
- `"status": "available"`: `scopes` are the permissions this user can choose, in this order (`health:read` only with the user's health flag on), `connections` the number of connections that aren't ended.
- `{"status": "login_needed"}` alone: the user may, but this login is an OAuth 1.0 one. Offer a new login.
- Absent: not available for this user, or the database failed. Show nothing, or what was last known. A user taken off the allow-list has no field but may still have connections, so **always call `mcp_logout` at logout**, whatever this says.

`"account_deletion": "available"` is there when the app can offer to delete the account ("Delete account" above). Treat any other value as absent.

`health` is there for a user who is offered Garmin health: see "Garmin health" below.

---

### Search Activities

**Endpoint:** `GET /api/connectstats/search`

Returns the authenticated user's activities. Two paging styles: offset paging (all app versions) and the sync cursor `after_activity_id` (from the cursor sync app, connectstats#147).

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| token_id | int | Yes | Token ID |
| start | int | No | Offset from the most recent activity (by `startTimeInSeconds`) |
| limit | int | No | Results per page. Default 1 for offset paging; default and max 100 with `after_activity_id` |
| activity_id | int | No | Only that activity |
| from_activity_id | int | No | Activities with `activity_id >= from_activity_id` (legacy, unchanged) |
| summaryStartTimeInSeconds, summaryEndTimeInSeconds | int | No | Activities starting in that window (when `limit` is not given) |
| after_activity_id | int | No | Sync cursor, see below. When present, the other paging parameters are ignored |

**Headers:** OAuth 1.0 or Bearer Authorization header required

**Response (offset paging):**
```json
{
  "activityList": [
    {
      "cs_activity_id": "123",
      "cs_parent_activity_id": "120",
      "summaryId": "unique_summary_id",
      "startTimeInSeconds": 1234567890,
      "durationInSeconds": 3600,
      "activityType": "RUNNING"
    }
  ],
  "paging": {
    "total": 250,
    "start": 0,
    "limit": 20,
    "max_activity_id": 980
  }
}
```

Entries are the stored Garmin summary JSON plus `cs_activity_id` and, for a linked multisport child, `cs_parent_activity_id` (both JSON strings). Ordered by `startTimeInSeconds` descending. `paging.max_activity_id` is the user's highest `activity_id` (all rows, 0 if none): it tells the app the server supports the cursor and seeds it.

`"backfill": "needs_permission"` is added at the top level, in both paging modes, while the user's history is waiting for Garmin's historical data permission (same as in the OAuth 2.0 login answer). Absent otherwise.

`"health"` is added in the same place for a user who is offered Garmin health: see "Garmin health" below.

#### Sync cursor (`after_activity_id`)

`activities.activity_id` is AUTO_INCREMENT, so it is insertion order: an old activity that arrives late (backfill, late upload) still gets a higher id than everything synced before. The app stores the last cursor and asks for what arrived since, whatever the activities' dates.

- Returns the user's activities with `activity_id > after_activity_id`, ordered by `activity_id` ascending, at most `limit` (default and max 100, out of range values become 100). `after_activity_id=0` is the whole history.
- `paging` is `{ "total", "after_activity_id", "limit", "max_activity_id", "more" }`. `max_activity_id` (int) is the next cursor: the highest `activity_id` matched in SQL, so rows with NULL json (left out of `activityList`) still move it; it echoes `after_activity_id` on an empty page. `more` is true while rows exist after it: keep calling until it is false.
- Re-sent children: a multisport child stored before its parent gets `parent_activity_id` by UPDATE when the parent arrives, after it may have been synced unlinked. When a page holds a parent (`isParent`), its children with `activity_id <= after_activity_id` are included again, now with `cs_parent_activity_id`. So `activityList` can hold ids at or below the cursor: store `paging.max_activity_id`, not the list's max, and upsert.
- Not covered (as with offset sync): an update to a stored activity keeps its `activity_id` and is not re-sent; deletions are not signalled.
- Query: `WHERE cs_user_id = ? AND activity_id > ? ORDER BY activity_id LIMIT n+1`. `ensure_schema()` creates no index on `activities.cs_user_id`. With an index on `cs_user_id` (by hand: `CREATE INDEX idx_activities_cs_user_id ON activities (cs_user_id)`), this is a range on `(cs_user_id, activity_id)` since InnoDB secondary indexes carry the primary key, and the `MAX(activity_id)` for offset calls is read from the index. Without it, the cursor walks the primary key from the cursor: cheap for a routine sync (only rows inserted since), a full scan for `after_activity_id=0`, like the offset query today.

---

### Download FIT File

**Endpoint:** `GET /api/connectstats/file`

Downloads the FIT file for a specific activity.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| token_id | int | Yes | Token ID |
| activity_id | int | One of | Activity ID to get file for |
| file_id | int | One of | `fitfiles.file_id` |
| summary_id | int | One of | Garmin summaryId of the file |

**Headers:** OAuth 1.0 or Bearer Authorization header required

Every form returns only the caller's own files (`fitfiles.cs_user_id` / `activities.cs_user_id`); a `file_id` or `summary_id` of another user returns an empty body.

**Response:**
- Content-Type: `application/octet-stream`
- Body: Raw FIT file binary data

---

### Get JSON Data

**Endpoint:** `GET /api/connectstats/json`

Retrieves JSON data (weather or FIT session info) for an activity.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| token_id | int | Yes | Token ID |
| activity_id | int | Yes | Activity ID |
| table | string | Yes | Data type: "weather", "fitsession" or "all" |

`file_id` instead of `activity_id` reads the rows of that file, only if they belong to the caller.

**Headers:** OAuth 1.0 or Bearer Authorization header required

**Response (weather):**
```json
{
  "weather": {
    "visualCrossing": {
      "source": "visualCrossing",
      "location": {
        "latitude": 37.7749,
        "longitude": -122.4194,
        "tz": "America/Los_Angeles",
        "values": [{
          "datetime": 1765537200000,
          "temp": 18.5,
          "wspd": 12.3,
          "wdir": 270,
          "humidity": 62.4,
          "conditions": "Clear"
        }]
      }
    }
  }
}
```

The name is `visualCrossing` whatever the source, because app builds only read that one; `source` says which
(`visualCrossing` or `openMeteo`). Old rows have no `source` and can have `darkSky`. See
[weather-integration](weather-integration.md).

**Response (fitsession):**
```json
{
  "fitsession": {
    "sport": "running",
    "total_elapsed_time": 3600,
    "total_distance": 10000,
    "avg_heart_rate": 145
  }
}
```

---

### Connect Claude (MCP)

Six endpoints for pairing Claude with the app and managing the connections. Why it works this way: [mcp-auth](mcp-auth.md). Code: `api/lib/AppEndpoint.php` and `McpEndpoint.php` (common part), `McpPairing.php` (rules).

**All of them**
- `Authorization: Bearer <server_token>` and `token_id`, as a form field for POST and in the query for GET. POST fields are `application/x-www-form-urlencoded`, and their query is ignored.
- Everything is about the caller's own pairings and connections. Times are epoch seconds, ids are ints.
- Errors are `{"error": "<value>"}` with this status:

| Status | `error` | Meaning for the app |
|---|---|---|
| 400 | `bad_request` | A field is missing or malformed |
| 400 | `bad_scopes` | `mcp_start`: no permission, or one this user can't choose now. Read `validateuser` again |
| 401 | (another body) | The login isn't valid any more, as on every endpoint |
| 403 | `login_needed` | The request is signed with OAuth 1.0: offer a new login. **Not a sign-out**: the login still works elsewhere |
| 403 | `not_allowed` | `mcp_start`: not available for this user |
| 404 | `not_found` | Not there, or not the caller's: the answer is the same |
| 405 | `method_not_allowed` | |
| 409 | `too_late` | `mcp_answer`: expired, already answered, no code typed yet, or not a pairing of this login |
| 503 | `database` | Nothing is known and nothing changed: try again (`Retry-After: 60`) |

**`POST /api/connectstats/mcp_start`**: a code to type in the browser. Fields: `scopes`, separated by spaces. Cancels the user's previous code, from any device.
```json
{ "pairing_id": 42, "code": "K7QF-2MXR", "expires_in": 180, "address": "https://mcp.connectstats.app/mcp" }
```
The code is only ever in this answer. Don't log it.

**`GET /api/connectstats/mcp_state`**: poll it while the screen is open (every 2 s is fine). `pairing_id` is optional: without it, the pairing in progress that this login started, for example when the app opens from the push; `{"state": "none"}` if there is none.
```json
{ "pairing_id": 42, "state": "typed", "scopes": ["activities:read"], "expires_in": 113,
  "client": "Claude", "browser": "Chrome on a Mac", "returns_to": "claude.ai" }
```
| `state` | |
|---|---|
| `waiting` | Code not typed yet. `client`, `browser` and `returns_to` are null |
| `typed` | Show what is asking, with Allow and Refuse. 2 minutes to answer |
| `allowed` | Allowed, the browser hasn't come back yet |
| `used` | Connected |
| `refused` | Refused, replaced by a newer code, or ended by a logout |
| `expired` | Too late |

`client` and `browser` are names from our own lists, never text from the request.

**`POST /api/connectstats/mcp_answer`**: fields `pairing_id` and `allow`, exactly `1` or `0`. Only from the login that started the pairing: another device of the user gets `too_late`.
```json
{ "state": "allowed" }
```
or `{ "state": "refused" }`. Refusing also works before the code is typed (Cancel in the app).

**`GET /api/connectstats/mcp_connections`**: the user's connections that aren't ended or expired, from any of their devices.
```json
{ "connections": [
  { "connection_id": 7, "client": "Claude", "browser": "Chrome on a Mac", "scopes": ["activities:read"],
    "created_at": 1797900000, "last_used_at": null, "expires_at": 1813452000, "paused": null } ] }
```
`last_used_at` is null until the first use. `paused` is null, or why the connection doesn't answer: `"app_not_used"` (90 days without a sync; the next `search` ends it). Treat another value as paused too.

**`POST /api/connectstats/mcp_disconnect`**: field `connection_id`. Works from any of the user's devices; `not_found` if it was already ended.
```json
{ "status": 1 }
```

**`POST /api/connectstats/mcp_logout`**: call it at every logout, **before** the app forgets its `server_token`. Ends all the user's connections and codes in progress, from all their devices. Touches neither Garmin's access nor any login, this one included (`user_disconnect` does).
```json
{ "status": 1, "ended": 1 }
```
`ended: 0` means there was nothing to end, and is a success. Without network, or on a 503, keep the token and send it again later with `seconds_ago`: how long ago the user logged out. What was paired after that stays, unless its code was created before. On `login_needed` stop: such a login can't have paired. On 401 stop too: the server has already forgotten this login, and whatever did that ended the connections with it, unless the user has another login.

---

### Garmin health

Three endpoints for the user's own Garmin health days and the switch. Code: `api/lib/AppEndpoint.php` (common part, shared with the MCP endpoints), `HealthEndpoint.php`, `HealthApp.php` (rules). Why: [health-mcp](health-mcp.md), "App".

**The `health` field.** `validateuser`, `search` (both paging modes) and the OAuth 2.0 login answer carry it at the top level:

| `health` | |
|---|---|
| absent | Not offered to this user, or the database failed. Show nothing, or what was last known |
| `"off"` | Offered, turned off |
| `"on"` | On. Garmin sends the data by itself |
| `"needs_permission"` | On, but the user doesn't allow health at Garmin, there is no Garmin login, or we don't know (a login exchanged from OAuth 1.0) and nothing has arrived since they turned it on. Offer a new login |

**`"health_history": "needs_permission"`** comes beside `"health": "on"`, in the same answers and in the one of the switch, when the user allows health but not historical data: new days arrive, the last month was never asked for. Offer a new login with historical data ticked, and don't announce the last month. Absent otherwise, and from a month after they turned health on: there is nothing left to get.

Treat any other value as absent. It is offered to the users listed in the config key `health_allowed_users`, or to everybody when it is `'all'`; one whose switch is on, or who has data kept, has the field anyway, so that they can turn it off and delete it.

**All of them**
- `Authorization` and `token_id` as everywhere. Reading also works with an OAuth 1.0 login; the switch needs `Bearer <server_token>`.
- Errors are `{"error": "<value>"}`: 400 `bad_request`, 400 `confirmation_needed`, 403 `health_off`, 403 `not_allowed`, 403 `login_needed` (an OAuth 1.0 login: offer a new one, it's not a sign-out), 405 `method_not_allowed`, 503 `database` (nothing is known: try again). 401 has an empty body, as elsewhere.
- **`health_off`**: the switch is off, so nothing can be read. It's checked at every call. Delete the health data on the phone: the user may have turned it off on another device.
- `null` is a value that wasn't measured, never 0. Units are in the names, times are epoch seconds.

**`GET /api/connectstats/health_days`**: the days that changed since the last sync. `since` is the `cursor` of the last answer (absent the first time), `limit` the days per page (default and max 200).
```json
{ "reset": false,
  "days": [
    { "date": "2026-12-18", "night": "recorded", "day_complete": true,
      "sleep_start_ts": 1797546600, "sleep_end_ts": 1797573600, "sleep_utc_offset_s": 3600,
      "sleep_s": 26400, "deep_s": 5400, "light_s": 15600, "rem_s": 5400, "awake_s": 600, "nap_s": 0,
      "sleep_score": 84, "sleep_quality": "GOOD", "hrv_ms": 52, "respiration_brpm": 14.2,
      "skin_temp_deviation_c": -0.4, "spo2_avg_pct": 94, "spo2_min_pct": 93, "resting_hr_bpm": 49,
      "steps": 9120, "stress_avg": 28, "body_battery_high": 80, "body_battery_low": 20, "body_battery_at_wake": 78 } ],
  "recent": [ { "date": "2026-12-18", "night": "recorded", "day_complete": true },
              { "date": "2026-12-19", "night": "not_synced", "day_complete": false } ],
  "data_since": "2026-11-20", "watch_synced_until_ts": 1797634800,
  "cursor": "1.1790000000.1797635000.20261218.0", "more": false }
```
How to sync:
1. `reset: true` → delete the health days on the phone first. It comes when there is no cursor, or one the server can't continue from: health was turned off and on again, or the fields of a day have changed.
2. Store `days` by `date`, each replacing the whole earlier one. They come in the order they changed, not by date, and a day can come twice.
3. For each entry of `recent`, replace `night` and `day_complete` of the day stored for that date. **They can change without the day being sent again**: they depend on what the watch has sent since. `recent` covers the last 35 days up to today, days without any data included, so it also says that last night isn't synced yet.
4. Store `cursor` with that page, and ask again while `more` is true. The cursor is opaque.

- `date` is the day of waking up. A night belongs to it as a whole.
- `sleep_utc_offset_s` is the time zone of the night: show its times with it, wherever the phone is now.
- `sleep_s` leaves out the time awake. `sleep_quality` is Garmin's word (`EXCELLENT`, `GOOD`, `FAIR`, `POOR`): show it as Garmin's.
- `night`: `recorded`, `not_synced` (the watch may still send it) or `no_data`. `day_complete`: the watch has sent the whole day, its values won't grow any more.
- `data_since` is the first day we have. Say it before deleting: older days than a month don't come back.
- Averages are the app's own: see `setup/health_cases/README.md` for the definition and the cases to test it with.
- A day whose only record moved to another date (a weight whose time was corrected) disappears here without notice.

**`GET /api/connectstats/health_day`**: one day in detail, for its screen. `date` is `YYYY-MM-DD`.
```json
{ "day": { "date": "2026-12-18", "night": "recorded", "...": "as in health_days" },
  "day_start_ts": 1797548400, "day_utc_offset_s": 3600, "day_data_until_ts": 1797634800,
  "sleep_stages": [ { "stage": "deep", "start_ts": 1797546600, "end_ts": 1797552000 } ],
  "body_battery": [ [1797546600, 38], [1797546780, 39] ],
  "hrv_ms": [ [1797546900, 48], [1797547200, 55] ] }
```
`stage` is `deep`, `light`, `rem`, `awake` or `unmeasurable`. Curves are `[time, value]` in time order, with gaps where nothing was measured: don't draw a line across a long one. Body Battery starts with the night, so on the evening before. A date without data has the same shape, with nulls and empty lists.

**`POST /api/connectstats/health_switch`**: fields `enabled`, exactly `1` or `0`, and with `0` optionally `confirm=delete`.
```json
{ "health": "needs_permission" }
```
- **On** is the user's consent, recorded with its time. The answer is `on` or `needs_permission`: then offer a Garmin login, with health and historical data ticked. Garmin is asked there and then what the user allows, unless both permissions are known to be granted. It can take 10 seconds. The last month is asked from Garmin at that login, or at once if it's granted already.
- **Off** (`enabled=0` alone) stops storing and keeps the data on the server. Neither the app nor Claude can read it until it's on again. Then every phone gets it all again (`reset`), and the last month is asked from Garmin, for the days it was off.
- **Delete** (`enabled=0` and `confirm=delete`) turns it off and deletes all the user's health data on the server. It works when health is off already. Ask before: Garmin gives a month back at most, and may refuse a period it has already sent. Any other value of `confirm` is a `confirmation_needed`, and nothing changes.
- After off and on again, Claude's connections keep activities and no longer have health: the user connects Claude again to share it. Say so when they turn it on.
- It's one switch for the user, not for the device.

---

### Best efforts

The user's best power, foot pod power, heart rate and pace per activity, for the app's graph over the last 12 months. Code: `api/lib/EffortsApp.php`, `AppEndpoint.php`. What the values are, and who has them: [best-efforts](best-efforts.md), "For the app".

`Authorization` and `token_id` as everywhere; both work with an OAuth 1.0 login too. Errors are `{"error": "<value>"}`: 400 `bad_request`, 405 `method_not_allowed`, 503 `database` (nothing is known: try again). 401 has an empty body. A server from before this answers 404.

**`POST /api/connectstats/efforts_start`**: calculate the last 12 months. Asking again while it's `processing` or `ready` changes nothing; after `failed` it's another try. A user who isn't in the setting `efforts_history_allowed_users` (a list of `cs_user_id`, or `'all'`; default nobody) starts nothing, and gets their state: 200, not an error.
```json
{ "state": "processing", "files_done": 0, "files_total": 212, "data_since": null }
```

**`GET /api/connectstats/efforts`**: the state, and the curves that changed since the last sync. `since` is the `cursor` of the last answer (absent the first time), `limit` the files per page (default and max 200).
```json
{ "state": "ready", "files_done": null, "files_total": null, "data_since": "2025-12-28",
  "efforts_version": 6, "reset": false,
  "curves": [
    { "file_id": 1234, "activity_id": 5678, "efforts_version": 6,
      "sessions": [
        { "session": 0, "start_ts": 1797546600,
          "power": { "points": [ [5, 612, 1204, 0], [300, 268, 802, 0] ], "joined": [ [1200, 241, 310, 0, 45] ] },
          "developer_power": { "points": [ [5, 580, 1204, 0], [300, 251, 802, 0] ], "joined": [] },
          "hr": { "points": [ [60, 171, 900, 0] ], "joined": [] },
          "pace": { "points": [], "joined": [] } } ] } ],
  "cursor": "1.6.1790000000.1797635000.1234.0", "more": false }
```

| `state` | |
|---|---|
| `none` | Never asked: offer it. Also after a year without use. `curves` has the files that came in since best efforts are kept for everyone: fewer than 12 months, so don't present them as such |
| `not_offered` | Never asked, and may not for now: don't offer it. `curves` as for `none`. It becomes `none` without notice, when the setting changes |
| `processing` | On its way. `files_done` and `files_total` say how far; waiting for another user looks like 0, and while the server has it turned off they stand still, for as long as that takes |
| `ready` | Complete from `data_since` on. A new user's date can be later than 12 months ago |
| `failed` | It didn't work. Offer to ask again. The answer can be `failed` once more, at once, when the user isn't allowed any more |

Treat any other value as `none` without the offer.

How to sync:
1. `reset: true` → delete the stored curves first. It comes without a cursor, or with one the server can't continue from: a new calculation, or data that was cleaned up and asked for again. The old curves can stay on the screen until the state is `ready`, but never next to new ones.
2. Store `curves` by **`file_id`**, each replacing all the sessions of the earlier one. They come in the order they changed, and one can come twice. Not by `activity_id`: it can change for a file, from the leg of a multisport to its parent, and several files can have the same one.
3. Store `cursor` with that page, and ask again while `more` is true. The cursor is opaque.
4. Ask while `processing` too: finished files come as they are done.

- `activity_id` is a number here and is `cs_activity_id` in `search`, a string there. For the leg of a multisport it's the parent's.
- A point is `[duration in s, value, start in the session in s, seconds standing still or null]`. For `pace` it's `[distance in m, seconds, start, standing still]`. `joined`: the windows that are better when they may go over a pause, with the paused seconds as a fifth value.
- **`null` instead of a metric: not calculated** (an unreadable file). So is an activity that never comes. **`"points": []`: not recorded**, too short, or not a metric of that sport. Weeks without a power meter must not look like lost fitness.
- Cycling has no `pace`, and only running has `developer_power`. `climb_rate` isn't sent.
- **`developer_power`** is the power of a foot pod (Stryd) or another Connect IQ app: "Foot pod power" in the app. A run can have it and `power`, the watch's, which are two measures: never in one curve, nor one in place of the other.
- **Every answer has one `efforts_version`.** When it changes, `reset` is true, and a user who was `ready` is `processing` until everything is calculated again. They don't have to ask.
- What the cleanup takes away isn't announced: use `data_since` for how far the curves are complete.

---

## Garmin Webhook Receivers

These endpoints receive POST requests from Garmin Health API. Garmin does not sign them. Two protections:

- **Webhook key.** With `garmin_webhook_secret` in `config.php`, the push URLs registered in the Garmin developer portal end with `/<secret>` (e.g. `/api/garmin/file/<secret>`; the portal drops query strings, so `.htaccess` rewrites the last segment to `?k=<secret>`, letters and digits only) and a post without it gets 403 (`GarminProcess::authenticate_garmin_webhook()`). Without the setting every post is accepted, so the code deploys before the portal changes.
- **callbackURL origin.** A file's `callbackURL` is fetched with the user's Garmin credentials, so it is only fetched when its `scheme://host[:port]` is in `garmin_callback_origins` (default `https://apis.garmin.com`, `https://healthapi.garmin.com`). Others are recorded in `error_assets` and skipped.

### Activities Callback

**Endpoint:** `POST /api/garmin/activities`

Receives activity summaries when a user completes an activity.

**Request Body (from Garmin):**
```json
{
  "activities": [
    {
      "userId": "garmin_user_id",
      "userAccessToken": "token...",
      "summaryId": "unique_id",
      "activityId": 12345,
      "startTimeInSeconds": 1234567890,
      "durationInSeconds": 3600,
      "activityType": "RUNNING"
    }
  ]
}
```

**Processing:**
1. Saves raw JSON to `cache_activities`
2. Queues task: `php runactivities.php {cache_id}`
3. Returns 200 OK

---

### File Callback

**Endpoint:** `POST /api/garmin/file`

Notifies server that a FIT file is ready for download.

**Request Body (from Garmin):**
```json
{
  "activityFiles": [
    {
      "userId": "garmin_user_id",
      "userAccessToken": "token...",
      "summaryId": "unique_id",
      "fileType": "FIT",
      "callbackURL": "https://healthapi.garmin.com/..."
    }
  ]
}
```

**Processing:**
1. Saves raw JSON to `cache_fitfiles`
2. Queues task: `php runfitfiles.php {cache_id}`
3. Returns 200 OK

---

### Deregistration Callback

**Endpoint:** `POST /api/garmin/deregistration`

Called when a user revokes app access.

**Request Body:**
```json
{
  "deregistrations": [
    {
      "userId": "garmin_user_id",
      "userAccessToken": "token..."
    }
  ]
}
```

`userAccessToken` is absent after the OAuth 2.0 migration.

**Processing:**
- With `userAccessToken`: marks that token as deregistered. The user's MCP connections end if it was their last login, or if we don't know the token
- With only `userId`: marks all that user's tokens as deregistered and ends their MCP connections, or changes nothing
- Neither, or a database failure: returns 503 and records the error, so that Garmin sends it again
- Does NOT delete user data

---

### Health Callback

`POST /api/garmin/health` (or `/api/garmin/health/<key>`), Garmin health push for every stored type. Body `{"<type>": [{userId, ...}]}`. Empty answer: 200 stored or dropped (user without the health flag, type not stored), 400 not a JSON object, 403 bad webhook key, 503 database failure. See garmin-integration.md.

## Status Endpoints

### API Status

**Endpoint:** `GET /api/status/api`

Health check for the API.

**Response:**
```json
{
  "status": 1,
  "redirect": "https://...",
  "garmin_login": "oauth2",
  "garmin_client_id": "..."
}
```

`redirect` only when `api_redirect_url` is set. `garmin_login` and `garmin_client_id` only when `oauth2ClientId` is set and either `garmin_login` is `oauth2` (everyone) or the caller's IP is in `garmin_login_test_ips` (to try OAuth 2.0 login from one phone first); without them the app uses OAuth 1.0 for new logins.

### Health

**Endpoint:** `GET /api/status/health`

For deploy checks and monitoring. Counts and times only, no user data. HTTP 200 for `ok` and `warn`, 503 for `fail` (or the database unreachable).

```json
{"status": "ok", "revision": "<git sha of the image>",
 "checks": {"db": {"status": "ok", "schema_version": 10},
            "queue": {"workers_alive": 5, "workers_expected": 5, "pending": 1, "oldest_pending_s": 2,
                      "finished_1h": 742, "failed_1h": 0, "status": "ok"},
            "webhooks": {"last_activities_s": 40, "last_files_s": 45, "status": "ok"}}}
```

- `queue`: fail with no live worker or a task pending over 30 min; warn with fewer workers than `queue_count`, a task pending over 5 min, or over 10 % failed in the last hour. A delayed task (`not_before_ts`) counts as pending from the time it is due, not from its creation.
- `webhooks`: warn when no Garmin push was stored for an hour (normal at quiet times).
- `revision`: from the `REVISION` file written at deploy; `unknown` without it.

### App Status

**Endpoint:** `GET /api/status/app`

Returns app configuration status.

**Response:**
```json
{
  "status": 1,
  "redirect": "https://alternate-server.com/api"  // Optional
}
```

### Usage Statistics

**Command line only:** `php api/status/usage.php` (the daily cron job prints it).

Usage statistics for the last two weeks.

**Response:**
```json
{
  "total_users": 1000,
  "active_today": 150,
  "activities_today": 500
}
```

---

### Cache Status

**Command line, or a system-signed request:** `php api/status/cache.php` (run by `docker/worker/check_status.sh` in the worker). Public monitoring uses `/api/status/health`.

Returns status of the cache processing, checking for old activities, fitfiles, usage, and slow cache processing times.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| verbose | int | No | 1 for detailed progress |
| max_seconds | int | No | Max processing time for a task (default: 10) |
| n | int | No | Number of recent entries to check (default: 10, max: 100) |
| threshold | int | No | Time in seconds for "old" data (default: 3600s) |
| detail | int | No | 1 for detailed report instead of counts |

**Response:**
```json
{
  "old_activities": 0,
  "old_fitfiles": 0,
  "old_usage": 0,
  "slow_cache_activities": 0,
  "slow_cache_fitfiles": 0,
  "status": 1,
  "checked": {
    "total_checked": 10,
    "max_time": 10,
    "threshold": "2024-01-01 12:00:00"
  }
}
```
---

## Notification Endpoints

### Register Device

**Endpoint:** `GET /api/notifications/register`

Registers or updates a device for push notifications. `validateuser` accepts the same `notification_*` parameters, and the app sends them on every sync. See [notifications](notifications.md#device-registration).

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| token_id | int | Yes | User token ID |
| notification_enabled | int | Yes | 1 enabled, 0 disabled |
| notification_device_token | string | No | APNs device token (hex); empty means disabled |
| notification_push_type | int | No | 0 none, 1 new activities, 2 alert only |
| notification_environment | string | No | `sandbox` or `production` (default) |
| notification_units | string | No | `metric` (default) or `imperial`, for the push text |

**Response:** the stored row, for example
```json
{ "cs_user_id": 12, "device_token": "A1B2...", "push_type": 1, "enabled": 1, "environment": "sandbox", "units": "metric" }
```

---

## Authentication

All ConnectStats App API endpoints require OAuth 1.0 authentication.

**Header Format:**
```
Authorization: OAuth
  oauth_consumer_key="your_consumer_key",
  oauth_token="user_access_token",
  oauth_signature_method="HMAC-SHA1",
  oauth_signature="base64_encoded_signature",
  oauth_timestamp="1234567890",
  oauth_nonce="random_string",
  oauth_version="1.0"
```

**Signature Base String:**
```
GET&https%3A%2F%2Fserver.com%2Fapi%2Fconnectstats%2Fsearch&
oauth_consumer_key%3Dkey%26oauth_nonce%3Dnonce%26...
```

See [authentication.md](authentication.md) for implementation details.

---

## Error Responses

All endpoints return errors in this format:

```json
{
  "error": "error_code",
  "message": "Human readable description"
}
```

**HTTP Status Codes:**
- 200: Success
- 400: Bad request (missing parameters)
- 401: Authentication failed
- 404: Resource not found
- 500: Server error
