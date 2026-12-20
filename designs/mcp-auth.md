# MCP Authentication and Security

> Design, not built (issue #5). How Claude and Antigravity sign in to the [MCP server](health-mcp.md) at `https://mcp.connectstats.app/mcp`, what each connection may read, and what protects it. Agreed 2026-12-20: the address, no app level in the path, permissions per connection from day one, tables added only when this is built. The rest is the proposal to review before coding.

The data is health and location data, and the address is public. Rule for every choice here: **closed by default, and the smallest thing that works for the clients we chose**. Anything broader has to be argued for.

## Who signs in, and how

| Access | For | Authentication |
|---|---|---|
| stdio over SSH | Us, from Claude Code or Antigravity | SSH access to the server. No port opened |
| Public HTTPS | claude.ai (web, desktop, mobile), Claude Code, Antigravity | OAuth 2.1, Garmin login |
| Fixed token (`CS_MCP_TOKENS`) | Local development only | **Not accepted on the public address** |

The fixed tokens never expire and have no owner to ask again, the weakest credential here. Claude Code and Antigravity sign in with OAuth too, so the public service doesn't need them: `http` must refuse to start with `CS_MCP_TOKENS` unless its public URL is `localhost`.

## Address

- MCP endpoint and OAuth `resource`: `https://mcp.connectstats.app/mcp`. Issuer: `https://mcp.connectstats.app`.
- One service, so no app level in the path. `/mcp` still leaves room for another path later.
- Its own host, so nothing is shared with the app's API under `connectstats.app/prod`: no cookies, no paths.
- Tokens and connectors are bound to this address. Changing it means everyone reconnects.

## Clients: a fixed list, no registration

Claude and Antigravity identify themselves with a *client ID metadata document* (CIMD): the `client_id` is a URL their maker publishes. Checked 2026-12-20:

| Client | `client_id` | Redirect |
|---|---|---|
| claude.ai, desktop, mobile | `https://claude.ai/oauth/mcp-oauth-client-metadata` | `https://claude.ai/api/mcp/auth_callback` |
| Claude Code | `https://claude.ai/oauth/claude-code-client-metadata` | `http://localhost/callback`, `http://127.0.0.1/callback`, any port |
| Google Antigravity (app, CLI, IDE 2.6.0 or later) | `https://antigravity.google/oauth/client-metadata.json` | `https://antigravity.google/oauth-callback` |

- **These three are written in our code, with their redirects. Any other `client_id` is refused.** No registration endpoint (dynamic registration is open to anyone, and deprecated in the 2026-07-28 spec), no clients table, and we never fetch a URL a caller gave us (no SSRF).
- If one of the documents changes, logins fail closed until we update the code. A scheduled check can compare them and warn.
- Redirects match exactly. The only exception is the port, and only for Claude Code's two loopback addresses (RFC 8252).
- All are public clients: no secret. PKCE (S256, required) protects the code. Nothing stops another program from using Claude Code's `client_id`, but its code can only go to the computer of the person who approved.
- **Antigravity's sign-in is the easiest to abuse**: its page shows the code, and the user copies it into Antigravity. Someone could start a sign-in on their own computer, send the link to a user, and ask for the code "to finish the setup". PKCE doesn't help, as the attacker started the sign-in. So for this client the consent page says: only continue if you started this in Antigravity yourself, and never send the code to anyone.
- Antigravity's *Remote Agents* run at Google, don't use CIMD and need open registration or fixed credentials: not supported.
- Adding a client is a code change and a review: who gets the data, where it redirects, how its sign-in can be abused.

## Sign-in flow

1. `GET /authorize`: check client, redirect, `resource` (must be ours), PKCE and scopes. A bad client or redirect gets an error page, never a redirect.
2. **Our consent page, before Garmin**: which client, where it redirects, what it will be able to read. Activities and health are separate, health not ticked. Nothing is stored in the browser before the user approves.
3. Approve: a random state, single use, 10 minutes, tied to this browser by a `__Host-` cookie (Secure, HttpOnly, SameSite=Lax). Then Garmin's login, with our own PKCE.
4. Garmin returns: check state and cookie. **PHP exchanges the code**, as it holds the Garmin client secret and the token lock. The Python service only gets a `cs_user_id`, as the direct answer to its own server-to-server call: nothing about the user passes through the browser.
5. Not a known user, or not on the allow-list: refused, with the same answer in both cases.
6. One-time code to the client, with `iss` (RFC 9207). The client exchanges it for an access token and a refresh token.

There is no "remember me": every new connection goes through consent and Garmin.

### Garmin side

- **The new Garmin tokens must be saved, not thrown away.** We treat the latest grant as the one that works (`GarminOAuth2::store()`). If a second login invalidates the first, dropping the new tokens would stop the user's downloads. Save them as an app login does, permissions included. Never call DELETE `/user/registration` on this path.
- The PHP endpoint is a new one. `user_register_oauth2.php` creates users and app tokens, and this path must do neither. It's reachable only from the MCP container: its own secret, checked on every call (no secret configured: every call refused), and Caddy refuses its path from outside (Caddy forwards all of `/prod/*` today).
- Only PHP writes `garmin_oauth2`. If saving the new Garmin tokens fails, the sign-in fails: never a connection with the downloads broken behind it. A user without a row there yet gets one, as at an app login.
- A refused user has already approved us at Garmin. With a ConnectStats account (not on the allow-list), the new tokens are saved as for any login. Without one, nothing is stored, and whether to withdraw that approval at Garmin depends on the third check below.
- To check on our own account before building:
  - [ ] Garmin accepts a second redirect address for our client
  - [ ] whether a second login invalidates the existing tokens
  - [ ] what happens for a Garmin user without a ConnectStats account: Garmin may consider them connected and push their data

## Connections, permissions and tokens

Scopes: `activities:read` and `health:read`. All read only, no scope that covers everything.

- Permissions belong to the **connection** (one user, one client, one approval). A token can only have the same or fewer.
- Each tool declares the scope it needs, and a tool without one fails at start-up. Enforced on the server for every call; hiding a tool isn't enough.
- `health:read` also needs the user's health flag (`health_settings`). More access later means a new approval.

| | Lifetime | Rules |
|---|---|---|
| Authorization code | 60 s, 5 min for Antigravity (copied by hand) | Single use. Used twice: the connection is revoked |
| Access token | 1 hour | Bound to our `resource`, looked up at every call, so revoking is immediate |
| Refresh token | 30 days unused | Replaced at every use. An old one used again: the connection is revoked, except within 60 s of its replacement: taken for a retry, answered `invalid_grant`, connection kept |
| Connection | 180 days | Then sign in again |

- Codes and tokens: 32 random bytes, only their SHA-256 is stored. A prefix (`csmcp_`) so that secret scanners recognise a leaked one.
- Using a code or refresh token is one conditional `UPDATE`, so two parallel requests can't both win.
- A refresh that fails for good always answers `invalid_grant`, and a dead access token 401 with the metadata address: the client then asks the user to connect again instead of retrying.
- Revoked when: the user disconnects, Garmin deregisters the user, the account is cleaned up, or we run a command (one connection, one user, or everything). Deregistration and cleanup are PHP, which revokes the connections in the same step as the Garmin credentials (`GarminOAuth2::remove_user()`, `cleanup_inactive_users.php`). If that fails, the webhook answers 503 so that Garmin sends it again.
- An email or app notice for each new connection, and a list to disconnect from, before it opens beyond the tester (see Order).

### Tables (created with the feature, not before)

| Table | Holds |
|---|---|
| `mcp_logins` | Sign-ins in progress: state, client, PKCE, scopes, browser binding, expiry |
| `mcp_connections` | `cs_user_id`, client, scopes, created, last used, expires, revoked and why |
| `mcp_tokens` | Hash, kind (code, access, refresh), connection, scopes, resource, expiry, used |

All new, so no existing table changes. `ensure_schema()` doesn't manage indexes on existing tables: create the keys with the tables (unique hash, `cs_user_id`, expiry). A daily script in the worker's crontab (to run once by hand after the deploy that adds it) deletes sign-ins a day after they expire, access tokens a day after they expire, and used codes and refresh tokens only with their connection, as reuse detection needs them. Ended connections are kept 90 days, to investigate an incident.

Two MySQL users: the current one only reads the tables the tools need: `activities` and `fitsession` today, `activity_metrics`, `health_*` and the flag in `health_settings` when their tools come. A second one reads and writes these three tables and nothing else. Each request uses both, one after the other: the second checks the token and gives the `cs_user_id` and scopes, then the first runs the tool's queries. Two separate database objects in the code, and the tools only get the first. Neither sees `tokens` or `garmin_oauth2`.

## Protecting the service

**Network and container**
- Caddy has a separate host for it and forwards only the paths it needs. No port published on the host.
- Its own Docker networks: it reaches `db` and the one PHP endpoint, not the internet. Adding `db` to a network recreates it, so do it with a planned MySQL restart, not in a routine deploy.
- Done in `docker-compose.mcp.yml`: not root, read-only filesystem, all capabilities dropped, `no-new-privileges`, memory and process limits.
- Done: base image pinned by digest, Python packages pinned with hashes. To do: vulnerability alerts.
- No filter on addresses: claude.ai calls from Anthropic's published ranges, but Claude Code and Antigravity call from the user's computer. A connection made by claude.ai can be tied to Anthropic's connector ranges (`160.79.104.0/21`, `153.61.216.0/21`), so its token is useless elsewhere. An extra barrier, never the only one.

**Requests**
- Rate limits per address, per connection and per user, with a stricter one on sign-in. Limits on body size, result size, query time and parallel calls.
- `Host` and `Origin` checked. No CORS on `/authorize`, the consent page or Garmin's return.
- Consent page: no scripts, `frame-ancestors 'none'`, CSRF token, `Referrer-Policy: no-referrer`, everything escaped.
- Errors say nothing about which users or activities exist.

**AI-specific**
- Activity names come from outside and could contain instructions for the model. Return them as data in named fields, never mixed into our own text, and say so in the server's instructions.
- A manipulated model can still only read what the connection allows: no write tool, no tool that fetches a URL, no user ID as a parameter.
- Locations are part of `activities:read`: users see their own coordinates and tracks. They show where someone lives, and they go to the client's AI provider, so the consent page says so in words.

**Seeing and stopping**
- Log sign-ins, refusals, refreshes, revocations and each tool call (connection, tool, size, time). Never tokens, codes, query strings of sign-in URLs, or answers. Kept 90 days, like ended connections.
- Alert on a reused refresh token or code, many refusals, or unusual volume from one connection.
- One switch turns the public service off without touching the app, plus a command that revokes everything. Try both before launch.

## What the MCP SDK does, and what we add

Read in `mcp` 2.3.0. It provides `/authorize`, `/token` and the metadata routes, requires PKCE, checks scopes and expiry, and can check that a token is for our `resource` (on). It carries the user (`subject`) from code to token, so the tools in PR #8 don't change.

Left to us:
- [ ] The metadata announces neither CIMD (`client_id_metadata_document_supported`), nor public clients (`none`), nor `iss`. The clients need the first two to use their published identity: serve our own metadata
- [ ] `iss` in the redirects
- [ ] Any port for the loopback redirects (the SDK compares exactly)
- [x] `http` refuses to start with `CS_MCP_TOKENS` unless its public URL is `localhost`, with a test (still the only way to sign in over HTTP)
- [x] `validate_token_resource=True` in `__main__.py` and `tests/test_http.py`, with a test that a token for another address is refused
- [ ] Refusing a request whose `resource` is missing or not ours
- [ ] Storage, single use, rotation, reuse detection, consent page, rate limits

The [flyfun-common](https://github.com/roznet/flyfun-common) project (its `designs/mcp-oauth.md`) solves rotation, reuse and consent for the FlyFun connectors. It's tied to their users and database: take its rules and test cases, not the package.

## Order

1. [ ] SSH on our own account (issue #2): no public address yet
2. [ ] The three Garmin checks above
3. [ ] Build, on the local stack with the Garmin mock
4. [ ] Tests for every refusal, not only for the sign-in that works: wrong client, redirect, `resource`, PKCE, state, browser; code and refresh token reused, also in parallel; expired; revoked; missing scope; another user's activity; unknown user; fixed token on the public address
5. [ ] Security review by an agent that didn't write it, then fix
6. [ ] DNS and Caddy, with an allow-list of one: our account
7. [ ] Use it ourselves until we're happy with it, from claude.ai, Claude Code and Antigravity, and read the logs
8. [ ] **One tester**, on Antigravity, the first account that isn't ours. Before adding them to the allow-list:
   - the two accounts tested against each other on the real service: lists, an activity by its ID, totals, health
   - they agree in writing to what is shared, locations included, and that it goes to Google through Antigravity. Activities only at first
   - they know how the sign-in works and that nobody will ever ask them for the code
   - disconnecting them by command tried on our own account, and deleting their connections on request
   - their account converted (`reprocess_activity_metrics.php --fitsession`)
   - OAuth only: no SSH, no fixed token
9. [ ] Opening to more users: issue #6, Garmin's answer on AI access included

## References

- [Claude: connector authentication](https://claude.com/docs/connectors/building/authentication), [Anthropic's addresses](https://platform.claude.com/docs/en/api/ip-addresses)
- [Antigravity: MCP](https://antigravity.google/docs/mcp), [building MCP servers](https://antigravity.google/docs/build-mcp-servers)
- MCP: [authorization](https://modelcontextprotocol.io/specification/latest/basic/authorization), [security best practices](https://modelcontextprotocol.io/specification/latest/basic/security_best_practices)
- [oauth2-migration](oauth2-migration.md): Garmin login. [authentication](authentication.md): the app's own credentials
