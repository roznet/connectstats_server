# Privacy policy

> The public policy of ConnectStats and FIT File Explorer, kept with the code it describes

The text is `privacy/PRIVACY.md`. The App Store listings lead to `https://connectstats.app/privacy`. It covers the app
and the Mac app too (repo `connectstats`), as most of what it explains is on the server: a change there in what leaves
the device needs a PR here.

## How it is served

Caddy renders it, without PHP (`docker/caddy/Caddyfile`, `@privacy`): `privacy/index.html` is the page, and its
`templates` directive includes `PRIVACY.md` as markdown. The folder is mounted in `docker-compose.prod.yml`, so a `git pull`
publishes a new text at once, without a restart. Text between double braces in `PRIVACY.md` would run as a template: don't
write any. Apache never serves the folder (`.dockerignore`).

These paths come before the deployment's own site, so an older `redir /privacy*` there no longer applies to them.

To see it: `docker run --rm -p 8088:80 -e SITE_ADDRESSES=:80 -v $PWD/docker/caddy/Caddyfile:/etc/caddy/Caddyfile:ro -v
$PWD/privacy:/srv/privacy:ro caddy:2.11.9`, then `http://localhost:8088/privacy`.

## What the claims rest on

Change the code and the policy together.

| Claim | Where it comes from |
|---|---|
| Deleted after a year without use | `GarminProcess::INACTIVE_DATA_DAYS`, `cleanup_inactive_users.php`, run monthly; keeps `users`, `tokens`, `users_usage` |
| Garmin's messages 2 weeks, requests 6 weeks, notifications and errors 3 months | `runmaintenance.php`: `$cache_max_days`, `$max_days`, `$log_max_days` |
| Technical logs 3 months | The host's journal, 90 days, and Caddy's filter: no query strings or headers. They have the IP address, and so do the `error_*` tables (`remote_addr`) |
| Bug reports 1 year; files without a description or address the next day | `bugreport/clean.php` (`MAX_DAYS`), daily |
| Backups 6 months, files of bug reports 1 year | The deployment's own backup, not in this repo |
| Weather: 100 m, start time only | `api/lib/Weather.php` |
| Apple's weather: 1 km | `GCWeatherFallback.swift` in the app |
| Deletion on request | `delete_user.php` ([user-deletion](user-deletion.md)), and by hand for bug reports |
| What a bug report contains | `GCSettingsBugReport.swift` in the app |

## Sections to add when a feature opens

Not in the policy, as users don't have these yet. **Each goes in before its allow-list is opened**, after a check that it is
still true. "In short" and the tables change with them.

**Garmin health** (`health_allowed_users`). In "What the server keeps":

> **Garmin health**, only if you turn it on in the app: sleep, heart rate, heart rate variability, stress, Body Battery,
> breathing, skin temperature, steps, weight and body composition, and blood pressure, as far as your device measures them.
> This is health data, used only to show it to you, with your explicit consent, which you can withdraw at any time. Turning
> it off stops the collection and hides the data, but keeps it in case you come back. *Delete* removes it from the server.
> It is also deleted 30 days after you disconnect from Garmin, and with your account.

**AI assistants** (`mcp_allowed_users`). In "Who else receives data":

> **The AI assistant you connect**, such as Claude (Anthropic) or Antigravity (Google): what it asks for to answer you, among
> what you allowed when connecting it. This can include your activities, where they took place, and your health data. What it
> receives is then under that company's policy, and ConnectStats can't take it back. You can disconnect it in the app at any
> time. A record of its requests, without the answers, is kept for 90 days.

**Delete account in the app** (`account_deletion_allowed_users`). "Deleting your data" then starts with the path in the app.
A bug report stays the way for who can't use it.
