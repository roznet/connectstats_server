# MCP Authentication and Security

> The service, its tables and `mcp_pair.php` are built (issue #55), the app's endpoints with their pushes (issue #57), and what makes the service public (issue #56, "Public service" below). **Public since 22 December 2026**, for the users in the allow-list. What was built and where it departs from this design: "As built" below. Design of issue #5. How Claude signs in to the [MCP server](health-mcp.md) at `https://mcp.connectstats.app/mcp`, what each connection may read, and what protects it. Agreed 2026-12-20: the address, no app level in the path, permissions per connection from day one, tables added only when this is built. **Changed 2026-12-22: users connect by pairing with the ConnectStats app, not by a Garmin login.**

The data is health and location data, and the address is public. Rule for every choice here: **closed by default, and the smallest thing that works for the clients we chose**. Anything broader has to be argued for.

## Who signs in, and how

| Access | For | Authentication |
|---|---|---|
| Public HTTPS | claude.ai (web, desktop, mobile), Claude Code and Google Antigravity | OAuth 2.1, approved in the ConnectStats app |
| stdio over SSH | Us, as a fallback until the public service has proved itself | SSH access to the server. No port opened |
| Fixed token (`CS_MCP_TOKENS`) | Local development only | **Not accepted on the public address** |

SSH isn't good enough for daily use: every session starts its own container, which can stay behind when the connection drops, and an open session keeps running the old version after a new build.

The fixed tokens never expire and have no owner to ask again, the weakest credential here. `http` refuses to start with `CS_MCP_TOKENS` unless its public URL is `localhost`.

### Why pairing with the app, not a Garmin login

- Garmin's client accepts a single redirect address, and the app's login uses it.
- **No app, no access**: only a signed-in ConnectStats app can create a code, so everyone who connects has an account and a place to see and stop their connections.
- A second Garmin login could invalidate the tokens the downloads depend on. Pairing never touches Garmin.
- The MCP container needs neither a PHP endpoint nor anything about Garmin: it and PHP only share tables.

## Address

- MCP endpoint and OAuth `resource`: `https://mcp.connectstats.app/mcp`. Issuer: `https://mcp.connectstats.app`.
- One service, so no app level in the path. `/mcp` still leaves room for another path later.
- Its own host, so nothing is shared with the app's API under `connectstats.app/prod`: no cookies, no paths.
- Tokens and connectors are bound to this address. Changing it means everyone reconnects.

## Clients: a fixed list, no registration

The clients identify themselves with a *client ID metadata document* (CIMD): the `client_id` is a URL their maker publishes. Checked 2026-12-20, Antigravity's again on 2026-12-24:

| Client | `client_id` | Redirect | When |
|---|---|---|---|
| claude.ai, desktop, mobile | `https://claude.ai/oauth/mcp-oauth-client-metadata` | `https://claude.ai/api/mcp/auth_callback` | First version |
| Claude Code | `https://claude.ai/oauth/claude-code-client-metadata` | `http://localhost/callback`, `http://127.0.0.1/callback`, any port | First version |
| Google Antigravity (app, CLI, IDE 2.6.0 or later) | `https://antigravity.google/oauth/client-metadata.json` | `https://antigravity.google/oauth-callback` | Added 2026-12-24, for our own account first |

- **The enabled clients are written in our code, with their redirects. Any other `client_id` is refused.** No registration endpoint (dynamic registration is open to anyone, and deprecated in the 2026-07-28 spec), no clients table, and we never fetch a URL a caller gave us (no SSRF).
- If one of the documents changes, logins fail closed until we update the code. A scheduled check can compare them and warn.
- Redirects match exactly. The only exception is the port, and only for Claude Code's two loopback addresses (RFC 8252).
- All are public clients: no secret. PKCE (S256, required) protects the code. Nothing stops another program from using Claude Code's `client_id`, but its code can only go to the computer where the pairing code was typed. Someone who follows a stranger's link ends on a dead `localhost` address that holds the code: our page says never to give that address to anyone.
- **Antigravity's sign-in is the easiest to abuse**, so it came later: its page shows the authorization code, and the user copies it into Antigravity. Someone could start a sign-in on their own computer, send the link to a user, and ask for the code "to finish the setup". PKCE doesn't help, as the attacker started the sign-in. For this client (`by_hand` in `oauth.py`) both our pages, before and after the pairing code, say to stop if someone sent you there and never to send the code to anyone, and `mcp_pair.php` says it before Allow. The app must say it too, before anyone else uses it: to do in the app.
- Antigravity's *Remote Agents* run at Google, don't use CIMD and need open registration or fixed credentials: not supported.
- Adding a client is a code change and a review: who gets the data, where it redirects, how its sign-in can be abused.

## Pairing

### What the user does

1. **App**: *Connect Claude*. Choose what to share: activities, health (only offered when health data is on; on by default from the app version with roznet/connectstats#181, decided 2026-12-24, off before; to check against GDPR consent before other users, issue #6). Confirm with Face ID or the passcode. The app shows a code such as `K7QF-2MXR`, the address to add in Claude, and a copy button for each.
2. **Claude**: add the connector and connect. Our page opens and asks for the code.
3. **App**: "Claude wants to connect, from Chrome on a Mac. It will read your activities, including where they took place." Allow or Refuse. Allow asks for Face ID again.
4. **Browser**: goes back to Claude, connected.

On one phone that's two switches between apps; a push brings the user back for step 3.

### What the server does

1. **Start** (app → PHP). Creates a pairing: user, app login (`token_id`), permissions, code hash, 3 minutes to live. A new one cancels the user's previous one.
2. **`GET /authorize`** (browser → MCP service). Check client, redirect, `resource` (must be ours), PKCE and scopes. A bad client or redirect gets an error page, never a redirect. Store the sign-in for 10 minutes, tied to this browser by a `__Host-` cookie (Secure, HttpOnly, SameSite=Lax). The page names the client and where it redirects, and asks for the code.
3. **Code typed**. One conditional `UPDATE` ties the pairing to this sign-in, and the code is dead from then on. Wrong, expired and used codes get the same answer.
4. **The app asks.** It polls while its screen is open, and a push is sent for the case where it isn't. It shows the client's name from our list, and the browser and system reduced to a known name ("Chrome on a Mac", else "unknown browser"): never text taken from the request.
5. **Allow** (app → PHP), within 2 minutes of the code being typed, only from the app login that started the pairing. Refuse sends `access_denied` to the client.
6. The waiting page sees the answer and, with the cookie of step 2, gets a one-time authorization code for the client, with `iss` (RFC 9207). The client exchanges it for an access token and a refresh token.

The waiting page reloads itself with a `Refresh` header, so it needs no script. There is no "remember me": every new connection goes through the app.

### The code

- 8 characters from 32 (no `0`/`O`, `1`/`I`), about 10¹² values, random. Case and the dash are ignored.
- 3 minutes, single use, one per user at a time. Only its SHA-256 is stored.
- 5 wrong codes end the sign-in. Also limited per address, and overall.
- The code alone gives nothing: without Allow in the app there is no connection. That's why it can be short enough to type.

### Attacks

| Attack | What stops it |
|---|---|
| Guessing codes | The limits above; a lucky guess only makes the app ask |
| A link sent to a user "to approve" | **The app never approves from a link, a QR code or a push alone**: the code has to be typed in the browser that carries the sign-in. No such shortcut may be added later |
| An attacker starts a sign-in in their own Claude and sends the user our page's link | The browser that typed the code returns to Claude, with a `state` that isn't its own. **This relies on claude.ai refusing it**: we can't check it on our side, so it's tested before launch (see Order) |
| Getting the user to read out their code | The app says never to give it to anyone, then shows what is connecting before Allow |
| A fake copy of our page that relays the code | Same: only the address bar and the Allow screen can tell. The app shows our address next to the code |
| Taking over a sign-in in another browser | The cookie |
| A stolen, unlocked phone | Face ID to start and to allow. This is a check in the app: the server can't verify it |
| Stolen app credentials | They already give the app's own access. Every device of the user gets a push about the new connection |

**What remains**: a user who gives their code to a stranger *and* taps Allow. No pairing removes that. The push for every new connection, the list and the disconnect button limit the damage.

### App endpoints (PHP, under `api/connectstats/`)

Start, state of my pairing, allow or refuse, list my connections, disconnect one, log out. Contract, statuses and samples: [api-endpoints](api-endpoints.md), "Connect Claude".

- Authenticated as the app's other calls, `token_id` included, but **only with a `server_token`** (the OAuth 2.0 app login), which the server stores only as a hash. An older login gets an answer that tells the app to offer a new login, which health data needs anyway.
- Changes are POST only. The code appears only in the answer to Start: never in a URL, a log or an `error_*` table.
- All new, so existing app builds aren't affected. Whether the feature is available for the user is a new field in an answer the app already reads: without it the app shows nothing.
- During the rollout, the allow-list is checked at Start, and again by the MCP service at every call.

### Command line

`mcp_pair.php`, command line only (refused over the web), in the app or worker container. It lets us test the whole service before the app has its screen, and stays as the emergency tool:

- create a code for a user on the allow-list, wait, show what is connecting, ask yes or no;
- list connections; revoke one connection, one user, or everything.

It approves without the app, so it's only for our own account.

## Connections, permissions and tokens

Scopes: `activities:read` and `health:read`. All read only, no scope that covers everything.

- Permissions belong to the **connection** (one user, one client, one approval). It gets what was chosen in the app **and** requested by the client, and the token answer states it. Nothing in common: refused. A token can only have the same or fewer.
- Each tool declares the scope it needs, and a tool without one fails at start-up. Enforced on the server for every call; hiding a tool isn't enough.
- `health:read` also needs the user's health flag (`health_settings`). More access later means a new approval.

| | Lifetime | Rules |
|---|---|---|
| Authorization code | 60 s, 5 min for Antigravity (copied by hand) | Single use. Used twice: the connection is revoked |
| Access token | 1 hour | Bound to our `resource`, looked up at every call, so revoking is immediate |
| Refresh token | 30 days unused | Replaced at every use. An old one used again: the connection is revoked, except within 60 s of its replacement: taken for a retry, answered `invalid_grant`, connection kept |
| Connection | 180 days | Then pair again |

- Codes and tokens: 32 random bytes, only their SHA-256 is stored. A prefix (`csmcp_`) so that secret scanners recognise a leaked one.
- Using a code or refresh token is one conditional `UPDATE`, so two parallel requests can't both win.
- A refresh that fails for good always answers `invalid_grant`, and a dead access token 401 with the metadata address: the client then asks the user to connect again instead of retrying.

### Paused without the app

A connection only answers while the app is in use: after **90 days** without a call from the app (`users_usage.last_ts`), every tool answers "open ConnectStats on your phone to continue". The next sync ends the pause, without pairing again.

- What is measured is the app asking for data: `search`, `file` and `json` write `users_usage` (at most once a day), `validateuser` doesn't. A background sync after an activity counts too, so this means "installed, signed in and syncing", not "opened".
- **MCP calls never write `users_usage`**, or a connection would keep itself alive. As 90 days is shorter than the limit of the inactive-users cleanup (`INACTIVE_DATA_DAYS`, 365), nobody can be using MCP while their data is cleaned up as inactive.
- A paused connection can still refresh its tokens, and its other limits keep running.

### Revoked

- When the user disconnects it in the app, logs out of the app, or is deregistered at Garmin; when the account is cleaned up; or by the command above.
- **One PHP function revokes a user's connections**, called wherever the app's credentials are removed or the account is cleaned up, in the same step: `disconnect_user()` (`user_disconnect`, leaving Garmin), `GarminOAuth2::remove_user()` (deregistration, and a refresh Garmin refuses for good), `cleanup_inactive_users.php`, `deregister_dormant_users.php`. When building, search for every place that clears `server_token_hash`: a missed one leaves access open. If revoking fails on a deregistration, the webhook answers 503 so that Garmin sends it again.
- **The app's logout has its own call**, `mcp_logout`: it ends the connections and nothing else. Not `user_disconnect`, which also deletes the user's consent at Garmin: a user who logs out may come back, and their activities must keep arriving meanwhile ([oauth2-migration](oauth2-migration.md)).
- Logging out and in to grant a permission therefore means pairing again. Accepted: it takes a minute, and keeping access for someone who logged out would be worse. The app offers *Connect Claude* after the health login, not before.
- **Every new connection sends a push** to all the user's devices, which opens the list with its Disconnect button. The list shows client, permissions, created and last used.

### Tables (created with the feature, not before)

| Table | Holds |
|---|---|
| `mcp_pairings` | Code hash, `cs_user_id`, `token_id`, permissions, state (waiting, typed, allowed, refused, used), the sign-in it's tied to, expiry |
| `mcp_logins` | Sign-ins in progress: `state`, client, redirect, PKCE, scopes, browser binding, wrong codes, expiry |
| `mcp_connections` | `cs_user_id`, client, scopes, created, last used, expires, revoked and why |
| `mcp_tokens` | Hash, kind (code, access, refresh), connection, scopes, resource, expiry, used |
| `mcp_history` | Per user: are the older FIT files converted (running, done, failed), and how far (issue #57) |

All new, so no existing table changes. `ensure_schema()` doesn't manage indexes on existing tables: create the keys with the tables (unique hash, `cs_user_id`, expiry). A daily script in the worker's crontab (to run once by hand after the deploy that adds it) deletes pairings and sign-ins a day after they expire, access tokens a day after they expire, and used codes and refresh tokens only with their connection, as reuse detection needs them. Ended connections are kept 90 days, to investigate an incident.

Two MySQL users: the first only reads the columns the tools need, in `activities`, `fitsession`, `activity_metrics`, `activity_efforts`, `activity_tracks`, `health_daily`, `health_summaries` (never Garmin's record, `data`) and the flag in `health_settings`. A second one reads and writes the first four tables, reads `cs_user_id` and `last_ts` in `users_usage` and `cs_user_id` and `history_state` in `mcp_history`, and nothing else. Each request uses both, one after the other: the second checks the token, the allow-list and the pause, and gives the `cs_user_id` and scopes, then the first runs the tool's queries. Two separate database objects in the code, and the tools only get the first. If either fails, the call ends with an error: never an answer that reads like "no data", and never data without the check. Neither sees `tokens` or `garmin_oauth2`. The FIT reader has a third one, which `mcp` doesn't know: which file belongs to whom and where it is stored ([mcp-tools](mcp-tools.md), "Reading FIT files").

## Protecting the service

**Network and container**
- Caddy has a separate host for it and forwards only the paths it needs. No port published on the host.
- Its own Docker networks: it reaches `db`, Caddy and the FIT reader, not the internet nor the app. It never gets the storage's keys: the reader has them, and passes on only parts of a file. Adding `db` to a network recreates it, so do it with a planned MySQL restart, not in a routine deploy.
- Done in `docker-compose.mcp.yml`: not root, read-only filesystem, all capabilities dropped, `no-new-privileges`, memory and process limits.
- Done: base image pinned by digest, Python packages pinned with hashes, vulnerability alerts on the packages. GitHub has none for images: Dependabot proposes newer builds.
- No filter on addresses: claude.ai calls from Anthropic's published ranges, but Claude Code and Antigravity call from the user's computer. A connection made by claude.ai can be tied to Anthropic's connector ranges (`160.79.104.0/21`, `153.61.216.0/21`), so its token is useless elsewhere. An extra barrier, never the only one.

**Requests**
- Rate limits per address, per connection and per user, with a stricter one on sign-in and on pairing codes. Limits on body size, result size, query time and parallel calls.
- `Host` and `Origin` checked. No CORS on `/authorize` or the pairing pages.
- Pairing pages: no scripts, `frame-ancestors 'none'`, CSRF token, `Referrer-Policy: no-referrer`, everything escaped.
- Errors say nothing about which users or activities exist.

**AI-specific**
- Activity names come from outside and could contain instructions for the model. Return them as data in named fields, never mixed into our own text, and say so in the server's instructions.
- A manipulated model can still only read what the connection allows: no write tool, no tool that fetches a URL, no user ID as a parameter.
- Locations are part of `activities:read`: users see their own coordinates and tracks. They show where someone lives, and they go to the client's AI provider, so the app says so in words before the user allows it.

**Seeing and stopping**
- Log sign-ins, pairings, refusals, refreshes, revocations and each tool call (connection, tool, size, time). Never tokens, codes of any kind, query strings of sign-in URLs, or answers. Kept 90 days, like ended connections.
- Alert on a reused refresh token or code, many refusals or wrong pairing codes, or unusual volume from one connection.
- One switch turns the public service off without touching the app, plus a command that revokes everything. Try both before launch.

## As built (issue #55)

| Part | Where |
|---|---|
| Pairing codes, Allow, list, ending access, daily cleanup; the tables' definition | `api/lib/McpPairing.php` (`GarminProcess::mcp()`) |
| Command line | `api/connectstats/mcp_pair.php` |
| Sign-ins, connections, tokens: the rules | `mcp_server/connectstats_mcp/oauth_store.py` |
| Routes, clients, bearer check, `Guard` around everything | `oauth.py`; pages in `pages.py`, limits in `limits.py` |
| The sign-in's own MySQL user | `auth_db.py`, `create_db_user.sh` |
| Scope of each tool | `ToolAccess` in `server.py` |

**Choices made while building**
- **Our own `/authorize` and `/token` routes**, not the SDK's: its handlers can't refuse a missing `resource`, answer with a page, send `iss`, accept any loopback port or announce public clients. The SDK still checks the bearer token of every call, its resource and its scope, and serves the protected resource metadata.
- **`health:read` came with its first tool** (`get_daily_health`, issue #64). PHP offers it only to a user whose health flag is on, and the service checks the flag again at every call. Turned off and on again, it has to be allowed again ([health-mcp](health-mcp.md), "App"). No scope is required of every token (`required_scopes` is empty), each tool checks its own: requiring both would have locked out the connections that have activities only. The service announces both scopes in its resource metadata itself, as the SDK announces the required ones.
- `state` is required. `resource` is required in the token requests too, refresh included.
- **Two allow-lists**: `mcp_allowed_users` in `config.php` (who gets a code) and `CS_MCP_ALLOWED_USERS` of the service (checked at every step and call). Both empty by default, which means nobody. Taking a user off the service's list needs its restart; `--revoke-user` doesn't.
- After the code is typed the page answers directly and reloads with `Refresh`; it doesn't redirect, as `form-action 'self'` also applies to where a form's answer redirects.
- With `Referrer-Policy: no-referrer` browsers send `Origin: null` for our own form. So `Origin` only refuses what is certainly foreign, and the cookie with the CSRF token decides.
- Signing out and ending MCP access are **one transaction** (`McpPairing::sign_out()`): both or neither. When it fails, a deregistration answers 503 (it was 500, also for a push without an identifier: Garmin sends that one again for nothing, better than losing a deregistration we failed to read) and `user_disconnect` answers 503 with nothing changed.
- A logout (`mcp_logout`, `user_disconnect`) ends all the user's connections, even when they are still signed in on another device: they asked to leave, and a connection doesn't belong to one login. Pairing again takes a minute.
- A deregistration naming one OAuth 1.0 token leaves the connections as long as the user has another login. They end when it was the last one, or when we don't know the token. The user's logins are locked while it looks, so that the last two going at once don't each count on the other.
- A user on `config.php`'s list but not on the service's gets the same page as anyone, then `access_denied`.
- Lifetimes are in `oauth_store.py` and `McpPairing.php`, limits in `OAuthService`. The limits are in memory, one table each, so filling one doesn't close the others: a restart forgets them.
- Wrong access tokens are logged, not blocked by address: claude.ai's users share its addresses.
- Each MySQL user has 10 connections and the service uses at most 8: more requests wait up to 10 seconds, then get an error.

**Known limits**
- **Logging out ends access only in app versions that call `mcp_logout`** (the app part of issue #57). An older version only clears the phone, but can't have paired either: its user has a connection only through another device or the command line. Then `mcp_pair.php --revoke-user`, the app's list on another device, and the 90 days without the app end it.
- 100 wrong codes in 10 minutes, from anywhere, stop everyone's pairing for up to 10 minutes. Someone could do that on purpose: it blocks new connections, not those that exist.
- 200 valid sign-in requests in 10 minutes, from anywhere, do the same.
- Pairing the same client again doesn't end its earlier connection, as it may be another computer. `mcp_pair.php` says how many there are, and the app's list gives created and last used, to find the old ones, above all after a refused refresh.
- A client that sends its authorization code twice, even as a retry, loses the connection and has to pair again: strict, as designed.
- Without `docker-compose.mcp-public.yml` (local stack, stdio on the server) the service shares the default Docker network.

**Settings of the service**: at the top of `docker-compose.mcp.yml`. OAuth is chosen by the presence of `CS_MCP_AUTH_DB_PASSWORD`, and refused together with `CS_MCP_TOKENS`. `CS_MCP_TRUSTED_PROXIES` must hold Caddy's address once it's in front, or every caller shares one address and its limits.

**When it is deployed**: schema v15 only adds four empty tables, v16 a fifth; `create_db_user.sh` again once they exist, **before the service's new version starts** (without the grant on `mcp_history` every call fails); v17 (issue #64) adds `health_daily.bb_wake`, and the script refuses to run before it exists; the `mcp_cleanup` line in the deployment's own crontab, after running it once by hand.

## As built: the app's side (issue #57, server half)

| Part | Where |
|---|---|
| Endpoints, and what they share | `api/connectstats/mcp_{start,state,answer,connections,disconnect,logout}.php`, `api/lib/McpEndpoint.php` |
| Is it available: field `mcp` of `validateuser` | `GarminProcess::mcp_for_app()` |
| Pushes | `api/lib/McpNotices.php`, task `api/notifications/mcp.php`; [notifications](notifications.md), "Connect Claude" |
| Converting the FIT history of a new user | `api/lib/McpHistory.php`, task `api/connectstats/mcp_history.php` |
| Saying that it isn't finished | `history_notice` in every tool's answer, `HISTORY` in `server.py` |

- **PHP finds out by looking, the service doesn't tell it.** The code is typed, and the connection created, in the MCP service, but the pushes and the conversion are PHP's. Giving the service's MySQL user the right to queue a task would let anyone who breaks into the public service run commands in the worker. So Start queues a small task that looks at the pairing every 5 seconds until it's over (at most 5 minutes and a half), then ends. It's a new short task each time, never a worker that waits.
- **No watcher, no code**: when the queue doesn't take the task, Start fails. A connection the user isn't told about is worse than a second try.
- The app's login is checked with 403 `login_needed` for OAuth 1.0, not 401: the app signs the user out on a 401. This also goes for a login that has a `server_token` but signs the old way. Any other scheme than `Bearer` is a 401: `authenticate_header()` would take it for an OAuth 1.0 signature.
- Ending things (list, disconnect, logout) works for a user taken off the allow-list. Starting doesn't.
- **A logout sent late** (no network at the time) says how long ago it was, so that it doesn't end what the user paired after logging in again. For a connection, what counts is when its code was created.
- Allow from another login, for another user's pairing or for one that doesn't exist gives the same `too_late`.
- **The history is converted once per user**, by their first connection: newest files first, in tasks of a minute at most so that Garmin's downloads get their turn, resumed where it stopped. A file that fails five times is skipped and the state is `failed` until `mcp_pair.php --cleanup` (daily) starts again after it. The same cleanup starts a history whose task was lost, which it takes from a day without progress: if that task was only late, two work on the same user, which costs repeated work and nothing else (converted files are skipped). Kept for 30 days after the last connection ended, with files imported meanwhile already converted; then it goes with the tracks, and connecting again starts it anew (`efforts_history.php --cleanup`, [best-efforts](best-efforts.md), "Filling and deleting"). After a deploy that calculates something new from the files, `mcp_history_again.php` starts it again by hand ([best-efforts](best-efforts.md), "Filling and deleting").
- These endpoints don't write `users_usage`: looking at the list isn't a sync, so a paused connection stays paused.

**Known limits of this part**
- If MySQL stops while a pairing is in progress, its watcher can be lost, and with it the push about the new connection. The connection is in the app's list, and the daily cleanup still starts the history.
- With a full queue the push about a typed code can come late. It expires with the code, and the app's screen doesn't depend on it.
- A device belongs to the last user who registered it. A phone whose user logged out still gets that user's pushes until someone else logs in on it.
- An outage of the file storage during the conversion counts files as having no data, and it can end as `done` with files missing. `reprocess_activity_metrics.php --user=N --fitsession` shows and repairs that.

## Public service (issue #56)

| Part | Where |
|---|---|
| On/off, networks, settings | `docker-compose.mcp-public.yml`; going live, off switch: `docker/README.md` |
| Its host in Caddy | `docker/caddy/mcp.caddy` |
| Log files, alerts | `mcp_server/connectstats_mcp/audit.py`, read by `docker/worker/check_status.sh` |
| Limits | `server.py` (tools), `oauth.py` (`OAuthService`, `Guard`), `limits.py` |
| Rehearsal with real networks and Caddy | `scripts/ops/stack.py test mcp-public` |

- **A compose file of its own**, not a change to the existing ones: otherwise new networks would have appeared on `db` at the next pull, and any plain `up` would have restarted MySQL. It keeps the service's profile, so a plain `up` never starts it and `stop` stays stopped.
- **Three networks** (MySQL, Caddy, the FIT reader), all `internal` and with Docker's `isolated` gateway mode: `internal` alone still lets a container reach the server itself (SSH) at the gateway's address. The service does reach Caddy, and so the app's public address through it: no more than anyone on the internet.
- **Caddy has a fixed address**, the only one in `CS_MCP_TRUSTED_PROXIES`, outside the range Docker gives out. The service has none: a second container (stdio) could not start next to it.
- **Caddy can't limit connections per address** without a plugin, and adding one means building our own Caddy. Instead it reads the whole body before it takes a place in the service, opens at most 40 connections to it (it has 60), and the service counts requests per address. Caddy's body timeout is per port, so it would also cut the app's slow uploads: left out.
- **Limits**: per address 600 requests a minute and 20 at once (generous, as claude.ai's users share its addresses); per connection 60 calls a minute; per user 120, 3 running and 10 waiting up to 20 s. Waiting rather than refusing, because Claude asks several things at once. An answer over 500 kB is refused with a hint to ask for less. The limits on calls and answers are in the tools, so they also apply without `docker-compose.mcp-public.yml` (local stack, stdio). A query stops after 20 s.
- **The log is a file on the Volume**, because a container's own log goes away at each deploy. Kept 90 days by age. Each limit is written once per window, so that a flood doesn't fill the disk. If the folder can't be written the service doesn't start.
- **Off is a 503**, never a 401, which would make clients drop their tokens.
- Not done: tying a claude.ai connection to Anthropic's addresses. It's possible now that the caller's address is known.

### Alerts

The service writes a line with `ALERT`; the status check fails while there is one from the last 24 hours, and shows it. That reuses the one channel that already reaches us. The delay is the time between two status checks.

| Line | Means | Do |
|---|---|---|
| `connection N: ... used twice` | A code or refresh token was stolen, or a client repeated itself. The connection is already ended | Read the lines around it, pair again |
| `10 wrong pairing codes in an hour` | Someone guesses | Off switch if it goes on |
| `100 refused requests in an hour` | A scanner, or a client whose identity changed | Read the lines before it |
| `20 failed requests in an hour` | Database or code problem | Read the lines before it |
| `connection N: 1000 calls` / `50 MB in a day` | A runaway or stolen connection | `mcp_pair.php --revoke=N` |

The counts are in memory: a restart starts them again.

## What the MCP SDK does, and what we add

Read in `mcp` 2.3.0. It provides `/authorize`, `/token` and the metadata routes, requires PKCE, checks scopes and expiry, and can check that a token is for our `resource` (on). It carries the user (`subject`) from code to token, so the tools in PR #8 don't change.

Left to us:
- [x] The metadata announces neither CIMD (`client_id_metadata_document_supported`), nor public clients (`none`), nor `iss`. The clients need the first two to use their published identity: serve our own metadata
- [x] `iss` in the redirects
- [x] Any port for the loopback redirects (the SDK compares exactly)
- [x] `http` refuses to start with `CS_MCP_TOKENS` unless its public URL is `localhost`, with a test
- [x] `validate_token_resource=True` in `__main__.py` and `tests/test_http.py`, with a test that a token for another address is refused
- [x] Refusing a request whose `resource` is missing or not ours
- [x] Pairing pages, storage, single use, rotation, reuse detection, rate limits

The [flyfun-common](https://github.com/roznet/flyfun-common) project (its `designs/mcp-oauth.md`) solves rotation, reuse and consent for the FlyFun connectors. It's tied to their users and database: take its rules and test cases, not the package.

## Order

1. [x] Agree on this design
2. [x] Build the service, the tables and `mcp_pair.php`, on the local stack. Claude Code and claude.ai only (issue #55)
3. [x] Tests for every refusal, not only for the sign-in that works: wrong client, redirect, `resource`, PKCE, state, browser; pairing code wrong, expired, used, another user's, typed twice in parallel; Allow from another app login, too late, or without a typed code; authorization code and refresh token reused, also in parallel; expired; revoked; paused; logged out; missing scope; another user's activity; user not on the allow-list; app login with OAuth 1.0; fixed token on the public address. See [testing](testing.md)
4. [x] Security review by an agent that didn't write it, then fix (PR #58)
5. [x] A planned MySQL restart for the network change, then DNS and Caddy, with an allow-list of one: our account (issue #56, 2026-12-22). Steps in `docker/README.md`
6. [x] The deploy skill builds and restarts the MCP service with the others
7. [ ] On our own account, paired from the command line:
   - from claude.ai (web and phone) and Claude Code
   - **a sign-in started in one Claude account, then opened and paired in a browser signed in to another: it must not connect the first one**
   - the off switch and "revoke everything" tried
8. [ ] New tools (health, trends, laps) are then built and tested through this connection
9. [ ] App: *Connect Claude*, the Allow screen, the list, the pushes, **and logout calling `mcp_logout` so that access ends**. The server half is built (issue #57), deploy it first. Released, then our own account paired again from the app
10. [ ] **One tester**, on Antigravity, the first account that isn't ours. Before adding them to the allow-list:
   - [x] Antigravity added to the clients, with the warnings on our pages (2026-12-24)
   - [x] its sign-in tried on our own account, on the real service (2026-12-24)
   - the same warning in the app's Allow screen, and texts that don't say everything goes to Anthropic (app repository)
   - they have the app version of step 9: the command line is never used for anyone else
   - the two accounts tested against each other on the real service: lists, an activity by its ID, totals, health
   - they agree in writing to what is shared, locations included, and that it goes to Google through Antigravity. Activities only at first
   - they know how the sign-in works and that nobody will ever ask them for a code
   - disconnecting them by command tried on our own account, and deleting their connections on request
   - their account's conversion, started by their first connection, watched until `done` (`mcp_history`)
   - OAuth only: no SSH, no fixed token
11. [ ] Opening to more users: issue #6, Garmin's answer on AI access included

## References

- [Claude: connector authentication](https://claude.com/docs/connectors/building/authentication), [Anthropic's addresses](https://platform.claude.com/docs/en/api/ip-addresses)
- [Antigravity: MCP](https://antigravity.google/docs/mcp), [building MCP servers](https://antigravity.google/docs/build-mcp-servers)
- MCP: [authorization](https://modelcontextprotocol.io/specification/latest/basic/authorization), [security best practices](https://modelcontextprotocol.io/specification/latest/basic/security_best_practices)
- [authentication](authentication.md): the app's own credentials. [oauth2-migration](oauth2-migration.md): `server_token`. [notifications](notifications.md): pushes
