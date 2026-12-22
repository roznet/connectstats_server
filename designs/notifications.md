# Notifications

## Overview

The server sends one push per new activity, and two about connecting Claude (below), through Apple Push Notification service (APNs), once the activity can be opened in full: its summary and its FIT file are both in. The push shows the activity type, distance, duration and pace (runs and walks), and also wakes the app in the background so it can download the activity. Code: `api/lib/Apns.php` (APNs client and push text, no database) and the `notification_*` functions of `api/shared.php`.

```
Garmin ping: activity summary ──▶ runactivities.php ──▶ process('activities')
                                                          │ new activity_ids
                                     ┌────────────────────┴──────────────────────┐
                                     ▼                                           ▼
                     activity.php ready ids (now)              activity.php fallback ids
                     pushes only those with a FIT              (not before +10 min) pushes the
                     already saved                             ones still not pushed, FIT or not
Garmin ping: file ──▶ runfitfiles.php ──▶ runcallback.php
                                           run_file_callback(): FIT saved
                                           └─▶ notification_push_for_activities(ids, ready)
                                                         │
                                                         ▼
                                        one push per user ──▶ APNs ──▶ device
```

The FIT normally arrives a few seconds to minutes after the summary, so most pushes are sent by `run_file_callback`. It finds the activity through `fitfiles.activity_id` (`activity_ids_for_files`, by primary key): `activities.file_id` has no index, and looking it up there scanned the whole table, over a minute per FIT callback on prod (10 Dec 2026). The `ready` task covers a FIT that arrived first, the `fallback` task covers activities that never get a FIT (manual entries) or whose download failed.

## Rules (`notification_push_for_activities`)

An activity is pushed at most once (`notifications_activities`), and is skipped when:

- it started more than `notification_max_age_hours` ago (default 48): backfills and first syncs never push
- it started before the end of the user's latest backfill window (`backfills.end_ts`): the initial backfill ends when the user first used the app, so the last 48 h of a new user's history doesn't push either (backfill.md)
- it is a leg of a multisport activity (`parent_activity_id`, or `parentSummaryId` in the summary) or a `TRANSITION`: the parent is pushed
- its user has not used the app within the active window (`user_is_active`)
- in `ready` mode, its FIT file is not saved yet (`activities.file_id` → `fitfiles.asset_id`)

Activities of the same user handled in one run are coalesced into one push ("2 new activities"). Before pushing, each activity is claimed with `INSERT IGNORE` into `notifications_activities` (`notification_id = 0`), because the FIT callback and the fallback task can run at the same time. If no device accepted the push, the claim is deleted so the fallback task can try again.

## Payload

```json
{
  "aps": {
    "alert": { "title": "Running", "body": "Morning Run: 10.00 km in 50:00, 5:00 /km" },
    "badge": 1,
    "sound": "default",
    "content-available": 1,
    "thread-id": "running"
  },
  "activity_id": 1234
}
```

- Title: activity type (`STRENGTH_TRAINING` → "Strength training"). Body: the activity name if Garmin sent one, distance and duration, pace for running, walking and hiking types. Duration only when there is no distance. Generic text when nothing is known.
- Units: from the device row (`units`, sent by the app), metric by default.
- Several activities: title "N new activities", one line each; `activity_id` is the most recent (what a tap opens) and `activity_ids` lists them all; badge = count.
- `content-available: 1` lets iOS wake the app in the background (not after a force quit). `push_type` 2, never set by the app today, leaves it out.
- `cs_user_id` is no longer sent.

Distance, duration and type in the alert text travel through APNs (decided by Brice, 2026-12-07).

## Connect Claude (`api/lib/McpNotices.php`)

Two pushes about pairing ([mcp-auth](mcp-auth.md)), sent by `php api/notifications/mcp.php <pairing_id> <asked> <tries>`, a task that queues its own next look every 5 seconds while the pairing is open:

| `mcp` | When | Title, body | Kept by APNs |
|---|---|---|---|
| `asks` | The code was typed, once | "Claude wants to connect", and from which browser | Until the pairing expires (2 min) |
| `connected` | Every new connection | "Claude is connected", and how to end it | 7 days |

```json
{ "aps": { "alert": { "title": "...", "body": "..." }, "sound": "default", "thread-id": "mcp" }, "mcp": "asks" }
```

- **No code and no id in them.** A tap on `asks` opens the Allow screen, which asks `mcp_state` for the pairing in progress; a tap on `connected` opens the list. No `activity_id`, no `badge`, no `content-available`. Older app versions just open.
- Both have the collapse id `mcp-pairing-N`, so the second replaces the first.
- **Also sent to devices whose activity notifications are off in the app** (`enabled = 0`, `push_type = 0`): that switch is about new activities, and these warn about access to the user's data. Turned off in iOS's own settings, nothing shows. Not sent to a token APNs refused for good: that sets `enabled = 0` and, to tell the two apart, `push_type` to NULL if it was 0.
- `asks` isn't repeated. `connected` is tried again after a minute, five times at most, for as long as one device failed: a device that already got it may get it again, replacing itself. Then the task fails, which shows in the queue's status.

## APNs (`api/lib/Apns.php`)

- Headers, as `name: value` strings: `apns-push-type: alert`, `apns-priority: 10` (`background` / 5 for a push without alert), `apns-topic`, `apns-collapse-id` = activity_id, `apns-expiration` = now + `notification_expiration_hours` (default 24).
- Provider token: ES256 JWT with a raw R||S signature, base64url (openssl gives DER, converted). Reused for 40 minutes and shared between queue workers through `tmp/apns_token_<keyid>.json`: APNs asks for a refresh between 20 and 60 minutes and answers 429 `TooManyProviderTokenUpdates` when the token changes more often. An `ExpiredProviderToken` answer drops the cached token.
- One curl handle per process, so pushes in one run share the HTTP/2 connection.
- Environment per device: `environment = 'sandbox'` (debug builds) uses `apn_url_sandbox` (default `https://api.sandbox.push.apple.com`), anything else `apn_url`. One server serves both.
- Dead tokens: 410, or 400 with `BadDeviceToken` / `DeviceTokenNotForTopic`, set `enabled = 0` on the device row (and `push_type` from 0 to NULL, see "Connect Claude"). The app re-registers its current token on every `validateuser`, which enables it again if it is valid.
- Each attempt is recorded in `notifications` (`status` = HTTP status or 0, `apnid` = the `apns-id` header).

### Configuration (`config.php`)

| Key | Default | |
|---|---|---|
| `apn_url` | none | Production APNs host. Without it, nothing is pushed or queued |
| `apn_url_sandbox` | `https://api.sandbox.push.apple.com` | Host for devices registered as `sandbox` |
| `apn_keyfile`, `apn_keyid`, `apn_teamid`, `apn_bundleid` | none | Token signing key (.p8), its id, team, app bundle id |
| `notification_fallback_minutes` | 10 | Delay of the fallback push |
| `notification_max_age_hours` | 48 | Older activities never push |
| `notification_expiration_hours` | 24 | How long APNs keeps an undelivered push |
| `apn_allow_in_sandbox` | false | Push even when `sandbox` is on |

With `'sandbox' => true` (test boxes on a copy of real data) nothing is sent unless `apn_allow_in_sandbox` is set.

## Device registration

The app sends its token with `notification_*` GET parameters on `api/notifications/register` and on every `api/connectstats/validateuser` (each sync), handled by `notification_register`:

| Parameter | |
|---|---|
| `notification_enabled` | Required, 0 or 1. Without it nothing is registered |
| `notification_device_token` | Hex token; empty means disabled |
| `notification_push_type` | 0 none, 1 new activities (alert + background), 2 alert only |
| `notification_environment` | Optional, `sandbox` or `production`; other values ignored |
| `notification_units` | Optional, `metric` or `imperial`; other values ignored |

`notifications_devices` is keyed by `device_token`, so a device belongs to the last user who registered it.

## Database

See [database-schema](database-schema.md#notification-tables). `environment` and `units` were added in schema v11; `ensure_schema` creates the three notification tables if missing, then adds the columns.

## Scripts

- `php api/notifications/activity.php ready|fallback id ...`: queued by `process()`, see above. Tasks queued before v11 used `activities` as mode and run as `fallback`.
- `php api/notifications/push.php cs_user_id [activity_id]`: test push to all the user's devices, with the activity's text if given (ignores the once-only rule).

## Testing

- `php setup/test_notifications.php`: unit tests of `api/lib/Apns.php` (signature, token reuse, headers, dead tokens, texts, payload). No database or network; `test.py full` runs it first.
- `php setup/test_notifications_db.php [-v]`: integration tests of the database rules against a mock APNs (`setup/mock/apns.php`, served by `php -S` on localhost). It covers registration (environment, units), no push on the summary alone, one push per device once the FIT is in (production and sandbox hosts, headers, text, imperial units), no repeat, the coalesced fallback, skipping old activities, multisport legs, transitions and inactive users, 410 disabling a device, a 500 releasing the claim, a 200-activity backfill sending nothing, one JWT across pushes, and the `ready` and delayed `fallback` tasks queued for a new activity. It needs `config.php` on the include path, only touches its own rows (cs_user_id 990001-990003, activity_id 99000000+) and overrides the `apn_*` config in memory, so it never reaches Apple. `test.py full` runs it after the reset.

- `php setup/test_mcp_notices_db.php [-v]`: the Connect Claude pushes, with the same mock: who gets them, texts, expiry, once only, retries, dead tokens, no code. Tasks are recorded instead of queued.

## Not done

- Rate limiting and retry with backoff on 429 / 5xx: a failed push is retried only by the fallback task.
- `received_ts` is never set (APNs gives no delivery receipts).
- Other notification kinds (service problems, weekly summary): roznet/connectstats#145.
