# OAuth 2.0 Migration Plan

> Garmin retires OAuth 1.0 on **31 Dec 2026**. This is the tracking doc: update the checklists as work lands. Rewritten 2026-11-02; replaces the February plan, which moved every app install to Bearer tokens.

**Status (2026-12-29):** ready for 31 Dec. 4,859 Garmin users have OAuth 2.0 credentials, no refresh failures. Left: Garmin still sends the old token for the users exchanged on 22 Nov, so close the issue once some of them arrive without it (check in January); then the cleanup. Details in the 29 Dec check under Work 5.

**Status (2026-12-14):** **Garmin told the migration is complete (14 Dec)**: from now on OAuth 1.0 can't connect new users. OAuth 2.0 login on for everyone since 1 Dec (`garmin_login` = `oauth2`): app 10.0 uses it; builds before 10.0 can no longer log in (Garmin refuses their OAuth 1.0 sign-in before our server sees it), while signed-in users on any version keep working. **4,826 Garmin users have OAuth 2.0 credentials** and downloads use Bearer. Last check 14 Dec (8 Dec 21:05 to 14 Dec 19:30 UTC): 71 OAuth 2.0 logins, all with credentials except one user who deregistered at Garmin on 14 Dec; 1 OAuth 1.0 login (13 Dec, old build), exchanged 14 Dec before the email; no refresh failures, refresh job OK every day, no refresh token expiring before 20 Feb; webhooks all 200 (8,836 activities, 6,198 files), no 5xx. Left: a check of the new-format activity and file webhooks around 23 Dec, then close the issue; January cleanup.

## Decisions

| Decision | Choice | Why |
|---|---|---|
| Existing users, app → server | **Unchanged**: keep the OAuth 1.0 signature | The server checks it against its own stored secret, Garmin isn't involved. No re-login, no app update |
| Existing users, server → Garmin | **Token exchange, run by the server** | Must happen for everyone we keep. Invisible to users |
| New logins, app → server | **Server-issued `server_token`** (Bearer) | OAuth 2.0 gives no secret to sign with, and access tokens change on refresh, so they can't identify a user |
| OAuth 2.0 code exchange at login | **Server does it** | The server has to hold and refresh the tokens anyway, and the client secret stays off the device |
| Dormant users | **Deregister with a 1 year cutoff, before the exchange** | Stops Garmin pushing their activities, and leaves ~5k tokens to move instead of ~27k |
| Moving existing installs to Bearer | **Not needed for the deadline** | Optional later |
| App release | **One version supporting both, released early** | Signed-in users: the stored credential decides how to sign. New logins: a server setting picks the flow, so OAuth 2.0 can be turned on, or back off, without an App Store release |
| Server release | **Handles both, deployed before Garmin's conversion** | No global switch: each case decides from the data (see below). Until the conversion nobody has OAuth 2.0 tokens, so everything keeps using OAuth 1.0 and nothing changes for users |

## How identity works

Two separate relationships use the Garmin token today, plus webhooks:

| | Today | After migration, existing user | After migration, new login |
|---|---|---|---|
| App → server | OAuth 1.0 signature with the token and secret | Same | `Authorization: Bearer <server_token>` + `token_id` |
| Server → Garmin | OAuth 1.0 signature | `Bearer <garmin_access_token>` | `Bearer <garmin_access_token>` |
| Garmin webhook → server | User found by `userAccessToken` | User found by `userId` | User found by `userId` |

**Consequence:** the OAuth 1.0 token and secret stop working at Garmin but remain the app's credentials with our server, like a username and password we own. They must never be removed while those app installs exist, and neither can the consumer key and secret in the server config.

The server code handles both from the start, and is inactive until Garmin converts the app:

| Part | Behaviour | Before the conversion |
|---|---|---|
| Calling Garmin | Bearer if the user has OAuth 2.0 tokens, otherwise OAuth 1.0 | Nobody has OAuth 2.0 tokens: all OAuth 1.0 |
| Webhooks | Find the user by `userId`, with or without a token | Old-format webhooks keep working |
| App → server auth | Accepts Bearer and OAuth 1.0 signatures | Only OAuth 1.0 arrives |
| OAuth 2.0 login endpoint | Off until `oauth2ClientSecret` is in the config | Unused |
| Scheduled refresh | Only acts on OAuth 2.0 tokens | Nothing to do |
| Exchange script | Run by hand | Not run |
| `garmin_login` setting | Not set means OAuth 1.0 | Not set |

Turning it on: add the secret to the config, test on one's own account, set `garmin_login`, run the exchange.

## Garmin's process

From Garmin's migration guide:

1. Email connect-support@developer.garmin.com with the consumer key(s). Garmin converts the app and a new OAuth 2.0 secret appears in the Developer Portal. Existing connections keep working, and new users can still use OAuth 1.0 for now.
2. Exchange tokens per user: `POST https://apis.garmin.com/partner-gateway/rest/user/token-exchange`, signed with OAuth 1.0, **200 requests/minute**. The response has the access and refresh tokens.
3. The OAuth 1.0 token stays valid for **30 days** after its exchange. Then that user's webhooks switch to the new format: **no `userAccessToken`, `userId` only**, and an extra `token` parameter on the callback URL.
4. Once we complete the migration, all new connections must use OAuth 2.0.

From Garmin's *OAuth2.0 PKCE Specification*:

- **Code exchange and refresh must run on our backend.** The client secret must not be on a device, and there's no secretless flow. Token endpoint: `https://diauth.garmin.com/di-oauth2-service/oauth/token`. The examples send the client credentials as a Basic auth header, while the parameter list shows them as fields: test both.
- **Lifetimes:** access token 24 hours (`expires_in` 86400, subtract 600 seconds or more), refresh token 3 months (`refresh_token_expires_in` 7775998).
- **Every refresh returns a new refresh token**, and the next refresh uses the latest one.
- **`userId` is stable** across tokens, re-logins and programs of the same licensee. The spec says PUSH and PING notifications carry the user ID and client ID "in the header", while its deregistration and permission examples have `userId` in the body. To confirm for activity and file webhooks.
- **Deregistration webhook:** `{"deregistrations":[{"userId":"..."}]}`. It's also sent when **we** call DELETE.
- **Bearer endpoints:** `https://apis.garmin.com/partner-gateway/rest/user/id`, `/user/registration` (DELETE) and `/user/permissions`.
- **DELETE is required** when an app offers a disconnect, or anywhere a user would reasonably believe they're removing consent.
- **Users can turn off sharing** in Garmin Connect, per permission. The token stays valid but no data flows. A `userPermissionsChange` webhook reports changes.
- **Testing tool:** `https://apis.garmin.com/tools/oauth2/authorizeUser`. Webhooks are configured at `https://apis.garmin.com/tools/login`.

## Order constraints

- **Deregister before the exchange**: deregistering is signed with the OAuth 1.0 token.
- **Webhook changes live before requesting the conversion**: Garmin's guide asks partners to be ready for the new format first. A user's format actually changes 30 days after their exchange, and both formats arrive during the transition.
- **Ask Garmin early**: its answers can change the code, and how long a conversion takes is unknown. According to the guide, converting doesn't immediately affect existing users, and new users can still connect with OAuth 1.0.
- **Exchange by about 1 Dec**: this leaves the full 30 day overlap before retirement. A token not exchanged by 31 Dec probably can't be: that user has to log in again, on an app version with OAuth 2.0.
- **App released before Garmin's conversion is needed**: with the setting off it behaves as today, so it can ship early. Until the conversion its OAuth 2.0 login can only be tested against the mock, so leave time for a fix release.
- **Setting on before telling Garmin the migration is complete**, and before 31 Dec, when OAuth 1.0 login stops working. This needs the app live, Garmin's conversion and the server's login endpoint.

## Timeline

Revised 2026-11-21 (the 2 Nov proposal slipped by about 3 weeks). Hard limit: OAuth 1.0 retires 31 Dec, so the exchange must be done well before; the 30 day overlap is only rollback margin, not a requirement.

| By | Step |
|---|---|
| Done 3 Nov | Email Garmin the open questions (no reply) |
| Done 7 Nov | Webhook changes deployed |
| Done 21 Nov | **Request the conversion**, both keys, `garmin_dev` first if they can. Unanswered questions repeated |
| Done 21 Nov | Deregistration: config, `userId` index, dry run, `--limit=1`, `--limit=50`, 2,000, full run |
| Done 21 Nov | Rest of the server deployed, inactive: OAuth 2.0 token storage and refresh, Bearer calls, exchange script, login endpoint, status endpoint, disconnect endpoint |
| Done by 29 Nov | App 10.0 released: supports both flows, setting off |
| Done 22 Nov | Exchange own account, Bearer FIT download checked; batch of 100; full exchange (4,762 Garmin users) |
| Done 24 Nov | Test OAuth 2.0 login in the app on own account (`garmin_login_test_ips`): works, token row with `server_token_hash` and no OAuth 1.0 secret. Again from the simulator on 1 Dec |
| Done 1 Dec | Setting on for everyone (`garmin_login` = `oauth2`, test IPs removed); exchange re-run: 33 of 34 new OAuth 1.0 logins exchanged |
| Done 2 Dec | Last exchange check (dry run): 106 tokens left, matching the 101 dead + 5 failed of 1 Dec; no new OAuth 1.0 login, so no run needed |
| Done 8 Dec | Last check before telling Garmin: one new OAuth 1.0 login since 2 Dec (7 Dec, old app build on iOS 15), exchanged; everything else clean |
| Done 14 Dec | Last check (token 33453 exchanged), then **Garmin told the migration is complete**: from then on OAuth 1.0 can't connect new users (old app versions can't log in; signed-in users keep working) |
| ~23 Dec | 30 days after the 22 Nov exchange: check that real activity and file webhooks without `userAccessToken` arrive and link to their users (`activities` / `fitfiles` with `cs_user_id`, FIT files downloaded), then close the issue |
| January | Old-format webhooks should have stopped (the 1 Dec exchanges reach 30 days on 31 Dec); remove what's no longer needed (see Cleanup) |

If the conversion hasn't come through by ~5 Dec: chase Garmin (email + developer forum), and prepare the message to users that a re-login will be needed.

## Work

### 1. Deregistration (`api/connectstats/deregister_dormant_users.php`)

Selection measured on prod 2026-11-02: **21,713 tokens to deregister** (21,680 users), 5,010 kept. About 3.6 hours at 100 calls/minute.

- [x] Script: dry run by default, skips anything recent, resumable, stops after repeated failures
- [x] Deploy, add `url_user_registration` to the config (2026-11-21)
- [x] Dry run (21,760 to deregister, 4,910 kept) and `--execute --limit=1` (2026-11-21): 204 from `healthapi.garmin.com/wellness-api`, Garmin's deregistration webhook arrived 3 s later and was handled (200, no error row)
- [x] `--limit=50` (2026-11-21): 49 × 204, 1 × 401 "OAuthToken is invalid" (token already dead at Garmin, left as is). Garmin batched the deregistration webhooks (~5 users per request), all answered 200, no error rows
- [x] Full run (2026-11-21, 15:32–18:51 UTC): 19,574 deregistered, 152 dead (secret cleared), 5 failed with 401 "Invalid signature" (same token/secret format as the rest, dormant since 2020–21: probably a stale secret, left as is), 0 × 429, 4,579 webhooks all 200, no error rows. Left: 4,922 live tokens for 4,771 Garmin users (6 without `cs_user_id`, 4 without `userId`)
- [x] Batch of 2,000 (2026-11-21): 1,978 × 204, 22 dead (401 "OAuthToken is invalid", 1.1%), no 429 at 100/min, 459 webhooks all 200
- [x] Tokens that keep failing: a 401 "OAuthToken is invalid" now clears the secret like a success (`DEAD` in the log), so dead tokens don't pile up at the head of the next run; `--max-dead` (50) stops a run if every answer is "invalid"

Deregistered users keep their rows. Coming back, they get a 401, and the app asks for a login.

Two things to watch on the first calls:

- **URL:** confirmed working with OAuth 1.0 on 21 Nov. The script is set to `healthapi.garmin.com/wellness-api/rest/user/registration`, the same base as `url_user_id`. The PKCE spec has `apis.garmin.com/partner-gateway/rest/user/registration`, without saying whether OAuth 1.0 calls can use it. If `--limit=1` fails, try that URL: it's only a config change.
- **Webhooks:** Garmin notifies us of each DELETE, so expect up to ~21.7k deregistration webhooks during the run. The handler clears the same secret again, which should be harmless. Not tested at that volume.

### 2. Webhooks (server)

The code assumes `userAccessToken` is always present. Without it:

| Where | What happens today |
|---|---|
| `process()` in `api/shared.php` | **`Missing end point field`: the activity or file is not saved** |
| Linking a row to its user (`cs_user_id`, in the update step after `process()`) | Skipped |
| FIT download (`userAccessToken` lookup before `get_url_data()`) | Fails with "unregistered user" |
| `deregister_user()` | **Silently does nothing**: the token stays live |

- [x] `userId` body vs header: best guess body (see best guesses). Add a header fallback when the body has none, and record the headers of such webhooks so the real format shows up — done in `save_to_cache()` (`add_user_id_from_headers()`), records in `error_cache_*`
- [x] `process()`: `userId` required, `userAccessToken` optional
- [x] Add a lookup by `userId`, used wherever `user_info()` takes a webhook's token (`user_info_for_notification()`). Several rows can share a `userId`: pick the newest live row. Multi-sport parent links now use `userId` too. Must also prefer rows with OAuth 2.0 tokens once those exist (Work 3)
- [x] Index `tokens.userId` (done on prod 2026-11-21), by hand at deploy, as `ensure_schema()` doesn't manage indexes: `CREATE INDEX idx_tokens_userId ON tokens(userId)`
- [x] `deregister_user()`: handle `{"deregistrations":[{"userId":"..."}]}` by clearing the secret on all that user's rows; a token only clears that token
- [x] `deregister_user()`: also clear the Garmin tokens and server token, once those columns exist (Work 3, 4) — `GarminOAuth2::remove_user()`
- [x] Check nothing depends on `activities.userAccessToken` being set. Only the debugging output of `search` with `activities_garmin_health` shows it, as null
- [x] Test the callback URL with the extra `token` parameter on the mock (OAuth 1.0). Repeat against real Garmin
- [x] Deploy (app image of 7 Nov)

### 3. Token storage and calling Garmin (server)

- [x] Fix `sql_helper::create_or_alter()`. On MySQL 8, `DESCRIBE` reports `bigint unsigned` while the schema says `BIGINT(20) UNSIGNED`, so a version bump treated every such column as changed and rewrote it without `AUTO_INCREMENT`, after which inserts failed. It now compares types only and keeps the rest of the definition. Prod's column types match the schema (checked 2026-11-03), so a bump changes nothing there except recreating the empty `assets_s3`. **Don't bump the version on prod until this fix is deployed**
- [x] Schema version bump in `ensure_schema()`. New table **`garmin_oauth2`, keyed by Garmin `userId`** (changed 2026-11-21 from columns on `tokens`): `access_token`, `refresh_token`, `access_expires_at`, `refresh_expires_at`, `permissions`, timestamps. The OAuth 2.0 grant is per Garmin user, while `tokens` has one row per app login: keying by `userId` means one exchange covers all of a user's rows, a new OAuth 2.0 login replaces the grant in one place, and the refresh lock is per user. `tokens` only gains `server_token_hash` (Work 4) — v9 written; applies itself on prod on the first request after deploy
- [x] `Auth::get_url_data()` and callers: use Bearer if the user has an OAuth 2.0 token, otherwise OAuth 1.0. Bearer calls to Garmin's user endpoints use `partner-gateway` — `Auth::get_url_data_for_user()`; the FIT download is the only per-user Garmin call besides OAuth 1.0 `register_user()`
- [x] Refresh the access token 600 seconds before it expires. Take a lock (`GET_LOCK` per `userId`) and re-read after getting it: queue workers run concurrently, and every refresh replaces the refresh token, so a lost update loses the user's access. Store the response before doing anything else — `GarminOAuth2::access_token()` / `refresh_user()`; a 401 from Garmin also triggers one refresh and a retry
- [x] **Scheduled refresh job** (in the crontab since 21 Nov, daily 02:15 UTC, healthcheck `connectstats-refresh-oauth2`): on-demand refresh isn't enough. Downloads are skipped for users idle over `active_user_days` (180 since 29 Nov, was 45), so their tokens would never refresh and the refresh token would expire after 3 months. Refresh anything within about 30 days of `garmin_refresh_expires_at` — `api/connectstats/refresh_oauth2_tokens.php`.
- [x] Refresh failing for good: clear the row's app credentials, so the app gets a 401 and asks for a login, as with deregistration. Log it — 400/401 from the token endpoint removes the user's credentials and logs to `error_garmin_oauth2`; other failures keep the token and count `refresh_failures`

### 4. Login for new users (server + app)

Flow:

1. The app creates the PKCE verifier and challenge, and opens Garmin's authorization page (`https://connect.garmin.com/oauth2Confirm`) with the `client_id`, challenge, `state` and redirect URI.
2. Garmin redirects back with a `code`. The app checks `state`.
3. The app sends `code`, `code_verifier` and `redirect_uri` to a new endpoint, by POST so they don't end up in URLs and logs.
4. The server exchanges them using the client secret (`https://diauth.garmin.com/di-oauth2-service/oauth/token`), gets the `userId` and permissions with the new token, and creates or reuses the `users` row and adds a `tokens` row with no OAuth 1.0 token or secret.
5. The server returns `token_id`, `cs_user_id`, a new `server_token`, and whether activity export was granted. The app keeps the credentials in the Keychain. It never sees Garmin's tokens.

Server:

- [x] New endpoint `api/connectstats/user_register_oauth2.php`
- [x] Config: `oauth2ClientId`, `oauth2ClientSecret` (+ optional `oauth2ClientAuth` = `basic`, and `url_oauth2_*` overrides for the mock; see `config.sample.php`)
- [x] `server_token`: 32 random bytes; store only its SHA-256 (`tokens.server_token_hash`), so a database leak doesn't expose it
- [x] `Auth::authenticate_header()`: accept `Bearer`, and check the row matches `token_id`. Every endpoint using it gets this automatically (`search`, `json`, `file`, `sync`, `validateuser`, `notifications/register`)
- [x] Check code that assumes `userAccessToken` is set on a `tokens` row (`user_info()`, `Auth::authorization_header_for_token_id()`, `api/garmin/sign.php`) — `user_info()` is only used with a token from a webhook; `api/garmin/sign.php` is a CLI debug tool and prints nothing useful for an OAuth 2.0 row, which is fine
- [x] Permissions: read `/user/permissions` at login (stored in `garmin_oauth2.permissions`, `activity_export` returned to the app). Still open: Decide whether to also store `userPermissionsChange` webhooks: without them, a user who later turns off sharing just stops getting data
- [x] `/api/status/api` returns the setting and client ID from the config: `{"status":1, "garmin_login":"oauth2", "garmin_client_id":"..."}`. It sends both only when `garmin_login` and `oauth2ClientId` are set; otherwise neither, which means OAuth 1.0. The client ID isn't secret (it's in the authorization URL), and Garmin only issues it at conversion, so an app build submitted earlier can't have it compiled in

App, one version supporting both:

Signed-in users need no mode: a stored `server_token` means Bearer, otherwise OAuth 1.0 as today. Whether the server has exchanged that user's Garmin token makes no difference to the app. Only a new login needs the setting, to choose the flow.

- [x] `GCConnectStatsRequest.m`, `signIn`: use the PKCE flow if the setting says `oauth2` and there's a client ID, otherwise `signInGarminStep`
- [x] `isSignedIn`: currently requires a secret, must accept a `server_token` instead
- [x] `preparedUrlRequest:params:`: Bearer if the app has a `server_token`, otherwise the existing OAuth 1.0 signing
- [x] `signout`: also clears the `server_token`
- [x] New login without `ACTIVITY_EXPORT`: explain why no activities will arrive
- [x] 401 keeps forcing a new login (already the case, in `checkNoErrors`)
- [x] `GCConnectStatsRequestAPICheck.swift`: read `garmin_login` and `garmin_client_id` and save them, like `redirect`. The app calls this just before login on each sync
- [x] Fresh install: make sure login waits for the status check. If there's no answer, use the last saved value, or OAuth 1.0 if none — app items shipped in 10.0 (released by 29 Nov)

**Logout (decided 22 Nov): no DELETE.** Logging out of the app clears the phone only, as before. Garmin asks for DELETE when a user "is no longer valid on your side", and a user who logs out may come back. Access at Garmin is removed for users dormant over a year (`deregister_dormant_users.php`) and when Garmin sends a deregistration.

- [x] Server: `api/connectstats/user_disconnect.php` exists (DELETE at Garmin, Bearer or OAuth 1.0, then clears the credentials), **not called by the app**. Kept for a possible explicit "disconnect from Garmin" action
- [x] App: logout does not call it (the call added 21 Nov was reverted 22 Nov)

Versions without this only have OAuth 1.0 login. They keep working for anyone signed in, but after 31 Dec anyone signed out, including deregistered users, has to update first.

### 5. Token exchange (server)

- [x] New script, same shape as the deregistration script: dry run by default, limit, rate, resumable, stops after repeated failures. Logs IDs only — `api/connectstats/exchange_oauth2_tokens.php`, with `--user-id` / `--cs-user-id` for the own-account run
- [x] Rate: at most 200/minute, default 150: about 33 minutes for ~4.9k tokens
- [x] Store the response immediately, and skip rows that already have an OAuth 2.0 token on a re-run
- [x] **Every live token exchanged** (changed 22 Nov after Garmin's answer, was one per Garmin user): 4,918 tokens for 4,771 users. Credentials stay per `userId`; tokens go oldest first so the newest token's grant is kept. `tokens.oauth2_exchanged_ts` marks done tokens
- [x] Before running: fill in missing `userId` values with `url_user_id` (the script does it in `--execute`), and tokens without a `cs_user_id` are skipped and listed. On 2026-11-02, 7 tokens had no `userId`, and 7 live tokens had no `cs_user_id`
- [x] Own account exchanged 2026-11-22 15:59 UTC (token 1): 200; access token 24 h, refresh token 90 days, scope `PARTNER_WRITE PARTNER_READ CONNECT_READ CONNECT_WRITE`. Bearer `user/id` returns the same userId, `user/permissions` answers `{"permissions":["ACTIVITY_EXPORT"]}` (an object: login code fixed to unwrap it), forced refresh OK with a new refresh token, client credentials as form fields accepted
- [x] Own account: Bearer FIT download confirmed 22 Nov (strength workout, 16:13 UTC), opened in the app
- [x] Batch of 100 (22 Nov 16:20 UTC): 99 × 200, 1 dead (401 "OAuthToken is invalid": a 2019 token of a user with a newer working token), no 429, 40 s
- [x] Dead tokens: logged as DEAD and left unchanged (the secret may still sign an app install's requests), not counted as failures; `--max-dead` (100) stops a run of only "invalid" answers
- [x] Full run (22 Nov 19:08–19:41 UTC): 4,663 exchanged, 101 dead, 5 failed with 401 "Invalid signature" (the same 5 stale tokens as in the deregistration), 0 × 429. **4,762 Garmin users now have OAuth 2.0 credentials** (4,805 token rows marked). 113 live tokens not exchanged, 105 of them belong to users whose other token was. First 25 FIT files of active users after the run all downloaded with Bearer, no error rows
- [x] Re-run 1 Dec after `garmin_login` went on: 33 exchanged (the OAuth 1.0 logins since 22 Nov but one dead), 101 dead and 5 failed retried, 0 × 429. 4,793 Garmin users with OAuth 2.0 credentials. 113 live tokens not exchanged, only 8 of them for a user without OAuth 2.0 credentials (the 5 "Invalid signature" and 3 dead). **The first attempt stopped on `--max-dead` (100)**: the 101 known dead tokens sit together at the head of the list (oldest first), so it hit the limit before reaching the new logins, changing nothing. Re-runs need `--max-dead=1000`, or record dead tokens so they're skipped
- [x] Last run: not needed, the 2 Dec dry run found nothing new (106 left, same count as the dead and failed). If an OAuth 1.0 login still appears before Garmin closes it: `php exchange_oauth2_tokens.php --execute --max-dead=1000`
- [x] 8 Dec check: dry run found 108 tokens for 105 users (106 on 2 Dec). One was a new OAuth 1.0 login (token 33392, 7 Dec 21:47 UTC, `ConnectStats/3 CFNetwork/1335.0.3.4 Darwin/21.6.0`, an app build before 10.0 on iOS 15.6+), exchanged with `--execute --cs-user-id=32158`: 200, credentials stored. Old builds can log in with OAuth 1.0 until Garmin is told the migration is complete
- [x] 14 Dec check, before the email: dry run found 108 tokens for 105 users. One was a new OAuth 1.0 login (token 33453, 13 Dec 20:16 UTC, old build), exchanged with `--execute --cs-user-id=15735`: 200, credentials stored; dry run then 107 tokens for 104 users, only the known dead and "Invalid signature" ones. Also seen: since 4 Dec about 8 OAuth 2.0 logins got a 403 from `/user/permissions` (logged as "oauth2 permissions failed" in `error_users`); not fatal, login and credentials fine, probably users who didn't grant sharing. The "unregistered user" FIT download errors in `error_assets` (45 to 70 a day) predate the migration and are unrelated
- [x] New-format activity and file webhooks on real Garmin (29 Dec): since 23 Dec all linked to a user, all FIT files downloaded. **All come from OAuth 2.0 logins**
- [x] 29 Dec check, the last before the retirement:
  - Dry run: 108 tokens, one more than on 14 Dec. It was an OAuth 1.0 login of 20 Dec (token 33501, very likely an app before 10.0), so Garmin still allowed them after we declared the migration complete. Exchanged with `--execute --cs-user-id=N`: 200, credentials stored
  - Lookup by `userId` compared with the current link for the 3,626 users with recent token pushes: 2 active Garmin users would have moved to another account. Each had duplicate, never used accounts created in the same second in 2021, and `user_info_for_garmin_user_id()` takes the newest live row. Fixed by clearing the secrets of the 5 unused duplicate tokens; no user is linked differently now
  - 4 tokens still get pushes but can't be exchanged ("Invalid signature" or dead); their users last used the app in 2021. Left alone
- [ ] January: confirm that users exchanged on 22 Nov arrive without `userAccessToken`. None had after 37 days, although Garmin's guide says 30

## Cleanup (January 2027)

- [ ] Remove OAuth 1.0 from server → Garmin calls, and the OAuth 1.0 branch in webhook handling once no webhook has carried a token for a while
- [ ] Remove `deregister_dormant_users.php` and the exchange script. Deregistering any user afterwards needs Bearer
- **Keep** OAuth 1.0 signature checking, `userAccessToken`, `userAccessTokenSecret` and the consumer key and secret: existing installs depend on them

## Testing

There's no dev instance on the new droplet: test on the local stack (`docker compose`, see [testing](testing.md)).

- **Local:** done 21 Nov. `docker/dev/mock/garmin/oauth2.php` mocks the token endpoint (code and refresh grants, single-use refresh tokens), the OAuth 1.0 signed exchange and the Bearer user endpoints; the dev config turns OAuth 2.0 login on. `test_full.py` (`_test_oauth2`, `_test_user_id_header`) covers login, Bearer auth (valid, wrong `token_id`, invalid), exchange, OAuth 1.0 auth after exchange, Bearer downloads, refresh on expiry and on a 401, scheduled refresh, rejected and failing refresh, deregistration and disconnect (OAuth 2.0 and 1.0), `userId` from a header. Not covered: concurrent refreshes (the lock)
- **Real Garmin:** the `garmin_dev` key, if Garmin converts it first, with a test account through login, exchange and a real activity. Garmin's OAuth 2.0 tool can check the server's token handling before the app is ready
- **Prod:** own account first (see Work 5)

Watch during the transition: 401 rate, `error_*` tables, refresh failures, activities with no `cs_user_id`, FIT download failures.

## Rollback

- **Webhooks, Bearer auth:** additive, old paths keep working; revert the deploy
- **OAuth 2.0 login:** turn the setting off, which worked until the migration was declared complete (14 Dec): no longer an option. Users who already logged in with OAuth 2.0 keep their `server_token`
- **Exchange, first 30 days:** the OAuth 1.0 tokens are still valid at Garmin, so calls can go back to OAuth 1.0
- **Exchange, after 30 days:** no rollback, only fixing forward
- **Deregistration:** no rollback; the user logs in again

## Garmin's answers (22 Nov)

Asked 3 Nov, answered 22 Nov with the conversion. We had worked from best guesses in the meantime.

| Question | Our guess | Garmin | Result |
|---|---|---|---|
| New-format webhooks: `userId` in body or header? | Body | "User ID is part of PUSH/PING notification similar to user access token" | As built. The header fallback stays as a safety net |
| Several OAuth 1.0 tokens for one Garmin user | One exchange per user | "Each token = 1 account. You need to convert each token" | **Changed**: the exchange script converts every live token (`tokens.oauth2_exchanged_ts`, schema v10); credentials stay per `userId`, the newest token's grant kept |
| Exchange after 31 Dec? | No | "Possibly for a short period of time, OAuth1 sunset will be complete in stages" | Don't rely on it: exchange by mid-December |
| Logout that only clears local data: DELETE? | Yes | "If user is no longer valid on your side = call DELETE registration" | **No DELETE on logout**: a user who logs out is still valid. DELETE only for dormant users (deregistration script); `user_disconnect` stays unused |
| Conversion time, `garmin_dev` first | Days to 2 weeks | Converted 22 Nov ("app(s) has/have been converted") | Check the portal for both keys |
| Deregistration URL, rate, responses | `wellness-api`, 100/min | (not answered; confirmed in practice) | 204 OK, 401 "OAuthToken is invalid" for dead tokens, no 429 at 100/min |

Garmin also restated: retrieve the userId for all existing users before migration (done: every live token with a `cs_user_id` has one); once the migration is complete, OAuth 2.0 only for new connections and for all API calls.

## References

- Garmin's *OAuth 1 to OAuth 2 Migration* guide and *OAuth2.0 PKCE Specification* (Developer Portal); questions to connect-support@developer.garmin.com
- [authentication](authentication.md), [garmin-integration](garmin-integration.md), [droplet-migration](droplet-migration.md)
