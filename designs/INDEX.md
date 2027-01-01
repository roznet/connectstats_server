# ConnectStats Server

> PHP/MySQL backend integrating with Garmin Health API to provide fitness activity data to the ConnectStats iOS app.

ConnectStats Server acts as:
1. **Webhook receiver** for Garmin Health API callbacks (activities, FIT files)
2. **Data store** for user fitness activities and FIT files
3. **API server** for the ConnectStats iOS app to retrieve activity data
4. **Background processor** for async file downloads and data extraction

## Modules

### architecture
Overall system architecture, components, and data flow.
→ Full doc: architecture.md

### database-schema
Database tables, relationships, and schema versioning.
→ Full doc: database-schema.md

### api-endpoints
All API endpoints with request/response formats.
→ Full doc: api-endpoints.md

### authentication
OAuth 1.0 implementation and security model.
→ Full doc: authentication.md

### garmin-integration
Garmin Health API integration and webhooks.
→ Full doc: garmin-integration.md

### queue-system
Background job processing architecture.
→ Full doc: queue-system.md

### storage
File storage options (S3, local, MySQL).
→ Full doc: storage.md

### weather-integration
Weather at the start of an activity, asked once at the FIT extract: Visual Crossing Timeline, then Open-Meteo, stored in the one format every app build reads (`lib/Weather.php`).
→ Full doc: weather-integration.md

### notifications
Push per new activity through APNs, sent once the FIT file is in, with type, distance and time.
→ Full doc: notifications.md

### backfill
Garmin history for new users: 3 months requested automatically at first use, in paced 30-day windows (`lib/Backfill.php`). Longer history on request is phase 2.
→ Full doc: backfill.md

### garmin-history
Downloading the owner's own old activities and original files with a Garmin personal API key, on their own computer, and correcting them into the Health API's format (`setup/garmin_history/`), then adding what the server lacks (`connectstats/import_history.php`, dry run by default, with undo).
Key exports: `HistoryImport` (`api/lib/HistoryImport.php`)
→ Full doc: garmin-history.md

### user-deletion
Deleting everything about one user on request, and disconnecting them from Garmin: `connectstats/delete_user.php`, for the operator, with its gates, order, and what it doesn't cover. And from the app: `connectstats/delete_account`, done by `connectstats/delete_requested.php` from the crontab.
Key exports: `UserDeletion` (`api/lib/UserDeletion.php`), `AccountDeletion` (`api/lib/AccountDeletion.php`)
→ Full doc: user-deletion.md

### bugreport
In-app bug report submission, storage, and admin review.
→ Full doc: bugreport.md

### testing
Test infrastructure: schema validation, API smoke tests, full integration tests, CI, a stack per worktree, and what the suite can't see.
Key exports: `test.py`, `connectstats_test/`, `scripts/ops/stack.py`, `scripts/ops/deploy.py`
→ Full doc: testing.md

### oauth2-migration
**Migration plan and tracking**: OAuth 1.0 → OAuth 2.0 (deadline: 31 Dec 2026). Existing users keep their app login and the server exchanges their Garmin token; new logins use a server-issued token; webhooks identify users by `userId`.
→ Full doc: oauth2-migration.md

### php-upgrade
Plan and evaluation for moving prod to Ubuntu 26.04 LTS + PHP 8.5 + MySQL 8.4.
→ Full doc: php-upgrade.md

### droplet-migration
**Tracking plan**: move to a new Docker-based droplet (prune data, PHP 8, Docker, data migration, parallel test, cutover).
→ Full doc: droplet-migration.md

### health-mcp
**Plan (partly built)**: Garmin health data (sleep, HRV, resting HR, Body Battery...) ingestion with a per-user flag (built: `lib/Health.php`, `api/garmin/health.php`, `connectstats/health.php`), full FIT parse (built: `fitjson`, `activity_metrics`), an MCP server (proof of concept built: `mcp_server/`) with its own OAuth so users can give Claude access, and health in the app (server half built: `lib/HealthApp.php`, `connectstats/health_days`, `health_day`, `health_switch`).
→ Full doc: health-mcp.md

### mcp-auth
**Built, public since 22 December 2026**: signing in to the MCP server at `mcp.connectstats.app` and keeping it secure (`lib/McpPairing.php`, `connectstats/mcp_*.php`, `lib/McpNotices.php`, `lib/McpHistory.php`, `mcp_server/`). What makes it public: `docker-compose.mcp-public.yml`, `docker/caddy/mcp.caddy`. OAuth 2.1 for a fixed list of clients (Claude, Google Antigravity), users pair with a code from the ConnectStats app and allow it there, permissions per connection, tokens, tables, hardening.
→ Full doc: mcp-auth.md

### mcp-tools
The MCP server's tools: daily health, the activity tools with laps, splits, strength sets, streams, interval stats, best efforts and sections (built), their shape, what was checked against real data, and the internal service that reads FIT files for them (`docker/fit-reader/`, `lib/FitReader.php`).
→ Full doc: mcp-tools.md

### best-efforts
Best power, foot pod power, heart rate, pace and climb rate per activity and over a date range, calculated at import for every user by `fitjson` (built: `lib/ActivityEfforts.php`, `activity_efforts`, `get_best_efforts`), the last 12 months of existing users for the app on request (`lib/EffortsHistory.php`, `lib/EffortsApp.php`, `efforts_history`), and light tracks to find every pass over a point or a section (built: `lib/ActivityTracks.php`, `activity_tracks`, `find_section_efforts`), for MCP users only. The definition the app will share.
→ Full doc: best-efforts.md

### cloud-handoff
How cloud agents and Mac agents pass work to each other on issues and PRs: who does what, the `## Handoff →`, `## Landed`, `## Deployed` comments and their exact format, approval in chat only, how to see what is live.
→ Full doc: cloud-handoff.md

### privacy
The public privacy policy (`privacy/PRIVACY.md`, `connectstats.app/privacy`): how it is served, what each claim rests on, and the sections to add when health, AI assistants and deletion in the app open to users.
→ Full doc: privacy.md
