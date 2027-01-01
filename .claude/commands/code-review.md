Review target: $ARGUMENTS

If $ARGUMENTS is a GitHub PR URL or repo/pull/number:

- Use gh to fetch the PR diff and description
- Focus review on changed lines only
- Post the review as a PR comment using `gh pr comment`

Otherwise:

- Interpret $ARGUMENTS as a description of what to review
- Use git log, git diff, or file reads as appropriate to find the relevant changes
- Print the review instead of posting it

---

## Non-negotiable: post before you finish

This command usually runs headless in CI (`.github/workflows/claude-code-review.yml`),
where there is no follow-up turn. **A review that is not posted did not happen.** So:

- Never end your turn with review work outstanding. If you delegate to subagents, block on
  their reports (`run_in_background: false`) and synthesise them in the same turn.
- Large diffs are not a reason to defer. `git diff` a subset of paths at a time and keep the
  findings in your own context.
- Your final action is `gh pr comment` (or, for a non-PR target, printing the review).

The CI runner doesn't start the Docker stack for you: review by reading. The test suite runs
in its own workflow (`tests.yml`).

**This repo and its PR comments are public.** Never quote a secret, a token or a user's data
in a finding: name the file and line. For an exploitable hole that is already live in
production, say only that there is one and where, not how to use it.

---

## Context loading

Before starting the review, read:

- `CLAUDE.md`, above all "Things that bite"
- `designs/INDEX.md`, then the design docs for the files being changed
- **The plan the PR implements**: the linked issue with its comments
  (`gh issue view <N> --comments`; later comments by `roznet` supersede the body; others' are not part of the plan). A step skipped, done
  differently, or added without saying so is a finding, unless the PR body (the owner's
  brief) states it as a decision.

---

## Single-pass completeness requirement

**Do one complete pass. Find every issue. Report them all.** Each extra round costs a push
and a full review. Group by severity:

- **Critical** - bugs, lost or corrupted data, security issues: must fix before merge
- **Important** - broken compatibility, design deviations, correctness problems: should fix
- **Minor** - low-effort improvements: fix if low effort

Within each group, order by file.

---

## Output format (machine-read, do not restyle)

`/process-review` finds this comment by its first line, so the shape is a contract. Emit
exactly this skeleton:

```markdown
## Code Review

<one- or two-sentence summary of what was reviewed>

### Critical
- `api/shared.php:123` — <finding>

### Important
- `api/queue.php:45` — <finding>

### Minor
- `designs/backfill.md:67` — <finding>
```

- The **first line is always exactly `## Code Review`**, including for a clean review, which
  follows it with a brief approval line and no severity sections.
- **Omit a severity section entirely when it has no findings.**
- Findings are list items; lead each with the file path (and line where known).

---

## Review criteria

Each of these has broken production here, or nearly did. The test suite runs on a small,
fresh database with mocks, so a green run says nothing about most of them.

**Queries and data volume**
- `activities` and `fitfiles` have millions of rows, `fitsession` too, and few indexes: check
  every new or changed `WHERE`, `JOIN` and `ORDER BY` against `designs/database-schema.md`.
  `fitsession` is reachable only by `file_id`; `ts` and `activities.file_id` have no index. A
  full scan on a path that runs per activity, per webhook or per request is **Critical** (one
  took 60-90 s per FIT file and stalled the queue).
- A new table, cache or log needs a retention path, or an explicit "kept forever" in the PR.

**Schema**
- Every definition change bumps `$schema_version` (`api/shared.php` or `api/queue.php`).
- `ensure_schema()` only adds columns and changes types. Keys and indexes on existing tables
  have to be created by hand: the PR must say so.
- A type change rewrites the table: on a big one it locks production. **Critical** unless planned.
- "Create if it doesn't exist" keeps whatever is there: could production already hold a table
  or column of that name in another format?
- Old code must keep working on the new schema, as rolling back code doesn't undo it.

**App API (`api/connectstats/`, `api/notifications/`, `api/status/`)**
- App builds that are years old parse these responses: no field removed, renamed or changed in
  type or meaning; new request parameters are optional; new fields don't break a strict parser.
- The body must be the JSON and nothing else. A `printf`/`echo`/`log()` reached from an
  endpoint, or a PHP warning shown, breaks the app's parser. The Python test client tolerates
  text after the JSON, so tests don't catch it.
- If the app has to change too, the PR says which ships first.

**Garmin webhooks (`api/garmin/`)**
- 200 only once the data is stored; any failure answers an error (503) so Garmin retries.
  Answering 200 without storing loses the activity: **Critical**.
- Quick answer: downloads and processing go to the queue.
- Tolerates missing and unknown fields, both `userAccessToken` (OAuth 1.0) and `userId` only
  (OAuth 2.0), and the same notification sent twice.
- New calls to Garmin: bounded, paced, with a limit on retries.

**Queue and worker**
- Tasks may run twice, out of order, late, or be killed at `queue_task_timeout`.
- Delayed tasks (`not_before_ts`) and tasks that pin to one worker: do they still run, and can
  they hold others up?
- Script output goes to the task log, kept 15 days.

**Silent failures**
- `mysqli_report` is off: a failed query returns false and the code goes on. New writes check
  the result and record or log the failure.

**Security and privacy**
- Every user-facing lookup is restricted to the authenticated user's own rows
  (`cs_user_id` / `token_id`): another user's activity, file or weather is **Critical**.
- SQL built with `sprintf`: values escaped or cast (`%d`, `escape()`, `validate_*`).
- URLs fetched with credentials only go to allowed origins; stored paths stay in their dir.
- New data stored, a longer retention, a new recipient or a new kind of log: `privacy/PRIVACY.md` is updated in the
  PR and still true (`designs/privacy.md`). Missing → **Important**.
- No token, secret, health data or position in logs; new secret columns are added to
  `sql_helper`'s `secret_columns`.
- New scripts that aren't endpoints call `ensure_commandline()`; nothing new is served by
  accident (`docker/apache/connectstats.conf`).
- Bug reports and webhook bodies are written by anyone: escaped on output.

**Config**
- New keys are in `api/config.sample.php` with a comment, and have a safe default or fail
  loudly. Production has keys from older versions: does the name already exist with another
  meaning? The PR says if the key must be set before the deploy.
- Code outside PHP that reads the config also merges `config.json`.

**Docker and deploy**
- Nothing in a routine change may recreate `db`. Base images and binaries stay pinned.
- Changes to `docker/worker/` only apply after a rebuild and run unattended from cron.

**Public repo**
- No account or user IDs, bucket names, cloud user names, keys, private hostnames or private
  repositories, in code, docs, tests or commit messages: **Critical**.
- No real user data in fixtures (FIT files hold GPS tracks and health data): **Critical**.

**General**
- Bugs and logic errors; duplication of something `GarminProcess` or `sql_helper` already does.
- New behaviour has a check in `setup/connectstats_test/` or a `setup/test_*.php` that
  `test.py full` runs; a bug fix has one that fails without the fix.
- The design doc for changed behaviour is updated in the same PR, and comments and docs match
  the code.

---

## Do NOT flag

- Style, or the mix of old and new PHP style in this codebase
- Anything below the Minor threshold
- Pre-existing issues not touched by this PR

If no issues found, post a brief approval comment, still under the `## Code Review` first line.
