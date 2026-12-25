# Health cases

Invented days of a user, and what must be said of them. One definition, several programs: the app's API
(`setup/test_health_app_db.php`: `night`, `day_complete`), the MCP tool (`mcp_server/tests/test_health.py`: both, and
the averages) and the app (its own tests: the averages) run the same files.

- `days`: rows of `health_daily`, with the names of `health_days`. `null` or left out: not measured.
- `dailies`: the watch's records of whole days, as `health_summaries` has them.
- `now`: epoch seconds at the time of asking.
- `expected`: per date, only what the case is about. An average is the mean of the values present in the 7 or 28 days
  ending with that date, rounded to one decimal, with their number. `null` and 0 when there is none.

`night`: `recorded`, `not_synced` (the watch may still send it) or `no_data`. The rules: `designs/mcp-tools.md`.
