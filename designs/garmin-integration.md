# Garmin Integration

## Overview

The server integrates with the [Garmin Health API](https://developer.garmin.com/health-api/overview/) to:
1. Receive activity data via webhooks
2. Download FIT files from Garmin's servers
3. Validate user OAuth tokens

## Webhook Configuration

Register these endpoints with Garmin Health API:

| Garmin Endpoint Type | Server URL |
|---------------------|------------|
| Activities | `https://{baseurl}/api/garmin/activities` |
| Manually Updated Activities | `https://{baseurl}/api/garmin/activities` |
| Activity Files | `https://{baseurl}/api/garmin/file` |
| Deregistration | `https://{baseurl}/api/garmin/deregistration` |
| Health: every stored type (dailies, sleeps, hrv, stressDetails, userMetrics, skinTemp, breathingVariations, bodyComps, bloodPressures) | `https://{baseurl}/api/garmin/health` (one URL for all) |

With `garmin_webhook_secret` set, each URL ends with `/<secret>` (`.htaccess` rewrites it to `?k=`). Health types we don't store stay disabled in the portal.

## Activity Webhook

### Trigger
Garmin calls this endpoint when:
- User completes a new activity
- Activity is manually updated (edited times, deleted, etc.)

### Payload Structure

```json
{
  "activities": [
    {
      "userId": "garmin_user_id",
      "userAccessToken": "oauth_access_token",
      "summaryId": "unique_activity_id",
      "activityId": 12345678,
      "activityType": "RUNNING",
      "startTimeInSeconds": 1609459200,
      "startTimeOffsetInSeconds": -28800,
      "durationInSeconds": 3600,
      "distanceInMeters": 10000.5,
      "activeKilocalories": 500,
      "averageHeartRateInBeatsPerMinute": 145,
      "maxHeartRateInBeatsPerMinute": 175,
      "averageSpeedInMetersPerSecond": 2.78,
      "maxSpeedInMetersPerSecond": 4.5,
      "steps": 8500,
      "parentSummaryId": null
    }
  ]
}
```

### Processing Flow

```
POST /api/garmin/activities
         │
         ▼
┌─────────────────────┐
│ Save to             │
│ cache_activities    │
└─────────────────────┘
         │
         ▼
┌─────────────────────┐
│ Queue task:         │
│ runactivities.php   │
└─────────────────────┘
         │
         ▼ (async)
┌─────────────────────┐
│ Parse JSON          │
│ Insert/update       │
│ activities table    │
└─────────────────────┘
         │
         ▼
┌─────────────────────┐
│ Link to fitfiles    │
│ if available        │
└─────────────────────┘
```

### Key Processing Logic

Location: `api/shared.php` - `process()` method

1. **Parse activities array** from JSON
2. **Lookup user** by `userAccessToken`
3. **For each activity**:
   - Check if `summaryId` already exists
   - Insert new or update existing record
   - Store full JSON for future reference
   - Link to FIT file if `startTimeInSeconds` matches

### Manually updated activities

Garmin sends `manuallyUpdatedActivities` after an edit in Garmin Connect, and also without any
edit: in a sample of December 2026, 85% of Fenix 9 runs got one about a minute after the
original push, for every Fenix 9 user (14 to 33% of activities from other devices). The update is
the whole summary again, with `manual: true`, but it never knows what recorded the activity: no
`steps`, no `isWebUpload`, and `deviceName` is `unknown`.

`keep_recorded_fields()` keeps those three from the stored summary and takes everything else from
the update. It keeps nothing more: a field missing from the update can be meant (the run cadence of
a run changed to a ride). `manual: true` stays, so it means "sent as an update", not "typed in by
hand": an activity with a FIT file was recorded.

Rows stored before this fix have lost the three fields. The FIT file's push (`fitfiles.json`) still
has `deviceName`; steps are about twice the FIT session's `total_strides`.

Known gaps, not handled:
- The unique key is `summaryId` + `startTimeInSeconds`, so an update that changes the start time
  (1.7% of updates in the sample) adds a second row instead of updating the first.
- Pushes are processed in parallel: when the original is processed after its update (about 1% in
  the sample), it overwrites the edits.

## Activity Files Webhook

### Trigger
Garmin calls this when a FIT file is ready for download.

### Payload Structure

```json
{
  "activityFiles": [
    {
      "userId": "garmin_user_id",
      "userAccessToken": "oauth_access_token",
      "summaryId": "activity_summary_id",
      "fileType": "FIT",
      "callbackURL": "https://healthapi.garmin.com/wellness-api/rest/backoffice/file/..."
    }
  ]
}
```

### Processing Flow

```
POST /api/garmin/file
         │
         ▼
┌─────────────────────┐
│ Save to             │
│ cache_fitfiles      │
└─────────────────────┘
         │
         ▼
┌─────────────────────┐
│ Queue task:         │
│ runfitfiles.php     │
└─────────────────────┘
         │
         ▼ (async)
┌─────────────────────┐
│ Parse JSON          │
│ Insert fitfiles     │
│ record              │
└─────────────────────┘
         │
         ▼
┌─────────────────────┐
│ Queue task:         │
│ runcallback.php     │
└─────────────────────┘
         │
         ▼ (async)
┌─────────────────────┐
│ Download FIT via    │
│ callbackURL         │
│ (OAuth signed)      │
└─────────────────────┘
         │
         ▼
┌─────────────────────┐
│ Store to S3 or      │
│ assets table        │
└─────────────────────┘
         │
         ▼
┌─────────────────────┐
│ Queue task:         │
│ runfitextract.php   │
└─────────────────────┘
         │
         ▼ (async)
┌─────────────────────┐
│ Extract session     │
│ data, query weather │
└─────────────────────┘
```

### Callback URL Download

`runcallback.php` calls `GarminProcess::file_callback_one` for each file: it asks the `callbackURL` with the user's
credentials (Bearer, or OAuth 1.0 for a login not yet migrated), checks the format and stores the file
([storage](storage.md)). Three tries, one after the other.

**Every file is downloaded when it is notified, whether or not the user still opens the app** (issue #51). Until December 2026
the files of inactive users were skipped, to be fetched later if needed. But the link expires: a file skipped 5 weeks
earlier got HTTP 410 from Garmin on each try. Users who open the app every few months lost the track and laps of
whole months. The inactive check (`user_is_active`, `active_user_days`, 180 days) only decides the extract
(`should_fit_extract`: session, weather, efforts, light track) and the pushes.

- **How long a link lasts** isn't known: Garmin's public pages don't say. What our own downloads show:
  `php fitfiles_report.php --link-lifetime` (not run on production yet).
- **Kept for at most 180 days without using the app, plus the time to the next cleanup**: `cleanup_inactive_users.php` and
  `cleanup_orphan_s3.php` then delete the user's files along with their activities. So what is stored for users past the limit
  is only what came since the last cleanup. A longer life for these files needs a longer `--days` there, not a change here.
- **Storage**: about 136 KB per file (351 GB for 2.58M files on 2 November 2026), so 1.4 GB per 10,000 files.
- **A returning user** has their files, but those that came while inactive have no `fitsession`, metrics or efforts.
  `reprocess_activity_metrics.php --user=N --fitsession --execute` makes the first two from the stored files, and
  the job of [best-efforts](best-efforts.md) the last if it runs after that. The weather isn't asked later.

**A file without an asset has its reason recorded**, until `runmaintenance.php` prunes the error tables:

| Reason | Where |
|---|---|
| Activity older than `ignore_activities_months_threshold`, outside the initial backfill | `error_fitfiles`, `skipped: ...` |
| No Garmin credentials for the user | `error_fitfiles`, `skipped: ...` |
| Unknown user, URL not Garmin's, failed download (with the HTTP status for OAuth 2.0) | `error_assets`, one row or more per try |
| Account being deleted | Not recorded: nothing new is written about that user |

A skip has one row per file, with the latest reason, and holds only the `file_id`. It isn't an error of the callback.

`php fitfiles_report.php` (from `api/connectstats`, read only) lists the active users with files missing;
`--user=N` gives one user's files per month and the reasons.

## Deregistration Webhook

### Trigger
User revokes app access in Garmin Connect, or our `DELETE /user/registration` call.

### Payload Structure

```json
{
  "deregistrations": [
    {
      "userId": "garmin_user_id",
      "userAccessToken": "oauth_access_token"
    }
  ]
}
```

`userAccessToken` is absent after the OAuth 2.0 migration. Activity and file notifications also lose it, and users are then found by `userId` ([oauth2-migration](oauth2-migration.md)).

### Processing
- With `userAccessToken`: marks that token as inactive
- With only `userId`: marks all that user's tokens as inactive
- Does NOT delete user data (preserved for historical reference)

Health data is not deleted here either: a logout and new login is how a user grants the health permission, so a deregistration arrives in the middle of it. The daily `health.php --cleanup` deletes it after 30 days without Garmin credentials (health-mcp.md).

## Health Webhook

`POST /api/garmin/health[/<key>]` (`api/garmin/health.php`, `lib/Health.php`). The payload names its types: `{"sleeps": [{userId, ...}]}`, several types and users in one push.

- Records of users without our flag (`health_settings`) are dropped first; so are types we don't store.
- The rest is written straight to `health_summaries` and `health_daily` in one transaction: no cache table, no queue (no file to download, storing takes milliseconds).
- Answers: 200 once stored (or dropped), 400 for a body that isn't a JSON object, 503 if the database failed (Garmin retries hourly for 7 days; storing is idempotent). A record that can't be keyed (no date or time) is skipped and noted in `error_health` without its values; the push still gets a 200.
- Re-sent summaries replace the stored one, except a shorter `dailies` or `stressDetails`, which is an old push retried late.
- A watch sync can push several types at the same moment, and two pushes of a user can deadlock in MySQL. The request tries again at once (up to 5 times) before answering 503. Lock wait timeouts are not retried: each can last 50 s, and Garmin waits 30.

## User ID Validation

When registering a user, the server validates the OAuth token with Garmin:

```php
$url = $this->config['url_user_id'];
// https://healthapi.garmin.com/wellness-api/rest/user/id

$response = $this->get_url_data($url, $userAccessToken, $userAccessTokenSecret);
$userId = json_decode($response)->userId;
```

## Configuration Requirements

```php
$api_config = array(
    // Garmin Health API credentials
    'consumerKey' => 'your_garmin_consumer_key',
    'consumerSecret' => 'your_garmin_consumer_secret',

    // Garmin API endpoint for user validation
    'url_user_id' => 'https://healthapi.garmin.com/wellness-api/rest/user/id',
);
```

## Activity Types

Common `activityType` values from Garmin:

| Type | Description |
|------|-------------|
| RUNNING | Running/jogging |
| CYCLING | Cycling |
| SWIMMING | Swimming |
| WALKING | Walking |
| HIKING | Hiking |
| FITNESS_EQUIPMENT | Gym equipment |
| MULTI_SPORT | Triathlon, etc. |
| OTHER | Uncategorized |

## Multi-Sport Activities

For activities like triathlons:
- Parent activity has null `parentSummaryId`
- Child activities reference parent via `parentSummaryId`
- Server links via `parent_activity_id` field

## Data Retention

The server implements configurable retention:

```php
// FIT files of activities older than this are not downloaded (file_callback_one).
// Summaries are always stored. Must stay above the 3-month initial backfill (backfill.md)
'ignore_activities_months_threshold' => 12,

// No weather query for activities older than this (fit_extract). The FIT extract itself
// (fitsession) runs at any age since the backfill (backfill.md)
'ignore_fitextract_hours_threshold' => 120,
```

## Error Handling

Failed webhook processing:
1. Original JSON saved in `cache_*` table
2. Error recorded in `error_*` table
3. Can be manually reprocessed:
   ```bash
   php runactivities.php {cache_id}
   ```
   or all the failed ones together, from `api/garmin` (lists them without `--execute`):
   ```bash
   php replay_failed_pushes.php --execute
   ```

A failed push keeps `processed_ts` NULL in its cache table. The weekly maintenance deletes cache
rows after 14 days, failed ones included, so replay before that. The script is a manual tool, to
run after fixing what made the pushes fail, not a scheduled job. It skips a push if one of its
rows was updated since; any update counts (file link, multisport parent), so check the skipped
ones and use `--include-newer` if nothing newer came from Garmin. Garmin's callback URLs expire,
so the files of old pushes may not download: a backfill makes Garmin send them again.

`sql_helper` returns values as stored. Until PR #39 (December 2026) it ran `stripslashes()` on everything
it read: a push with a `"` in any text (an activity name) couldn't be decoded and was lost, and
accents were stored as `u00e9`. Rows written before then keep those names.

## Testing Without Garmin

For development, you can:
1. Create test entries directly in cache tables
2. Run processing scripts manually
3. Use `setup/test.sh` for basic validation

See `setup/README.md` for testing procedures.
