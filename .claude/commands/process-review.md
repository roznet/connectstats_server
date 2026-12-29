---
description: Watch a PR for the code-review bot's comment, then triage and act on it (fix blockers and push, or recommend landing)
argument-hint: "[PR number] (default: PR for current branch)"
---

# Process bot review

Where it sits (`CLAUDE.md`, "Development cycle"): `/implement-issue` opens the PR → the review
bot reviews each push → **this command** fixes the blockers, usually in the implementing
session, which knows the plan and the decisions in the PR's owner's brief → the user runs
`/land-pr`. Running it is the user's explicit opt-in to the review loop: nothing else watches
a PR or acts on its reviews.

## Target PR

`$ARGUMENTS` if it is a number, else the PR of the current branch
(`gh pr view --json number,headRefName,headRefOid,url`). None → stop and say so.

`gh` may need the sandbox disabled: an empty result with exit 0 means it was blocked.

## The review bot

GitHub user **`claude`**, run by `.github/workflows/claude-code-review.yml` on **every push**
to the PR. It posts one **top-level comment** (not a GitHub "Review", not inline threads)
whose first line is `## Code Review`, with findings under `### Critical` / `### Important` /
`### Minor`. Match on a first line *containing* "Code Review". The login is `claude` in
`gh pr view --json comments` but `claude[bot]` in REST.

Every push costs a full review round, so:
1. **Only push when there is a real blocker to fix.**
2. **If you're pushing anyway, batch in everything worth doing**, small fixes included.

Never re-trigger the bot by hand.

## Step 1 — Can it run, then wait

- `gh pr view <n> --json mergeable,mergeStateStatus`: `CONFLICTING` → GitHub runs nothing.
  Name the conflicting files, offer a rebase on `origin/main`, stop. `UNKNOWN` → ask again
  after 30 s.
- Ready = a comment by `claude`, first line containing "Code Review", created after the last
  push. Poll about every 60 s with a background loop that exits when found:
  ```bash
  gh pr view <n> --json comments | jq -r --arg t "<time of the last push>" \
    '[.comments[] | select(.author.login=="claude" and .createdAt > $t
      and ((.body | split("\n")[0]) | test("Code Review"; "i")))] | last | (.body // "NO_REVIEW_YET")'
  ```
- After ~20 min without one, look at the run (`gh run list --branch <head>`) and report what it
  says. A PR that changes `claude-code-review.yml` itself gets no review until it has landed:
  the action only runs a workflow file identical to the one on `main`.

Also read the `Tests` workflow (`gh pr checks <n>`): a failure is a blocker like any other.

## Step 2 — Triage

Post a short summary first: one line per finding, with its bucket and why.

- **Blocker**: bug, lost or corrupted data, a webhook that answers 200 without storing, a
  response old apps can't parse, another user's data reachable, an unindexed query on a big
  table, a schema change that locks or doesn't apply, private details in this public repo.
  Anything **Critical**, and **Important** findings that are about correctness.
- **Runs on the server but isn't a blocker**: goes in this PR if you're pushing anyway,
  otherwise `/land-pr` fixes it on `main` after the merge (after the full suite). Only a schema
  or config change, a change to an app response or a webhook outcome, or a new query on a big
  table waits for a follow-up PR.
- **Docs, comments, tests**: `/land-pr` fixes these on `main` after the merge.
- **Unsure**: can't tell whether it changes behaviour, or it asks to undo a decision made on
  purpose in the plan or the brief. Ask.

Check each finding against the code before acting on it: the bot can be wrong. Say why when
you reject one.

## Step 3 — Act

**Blockers → fix and push.**
- If `origin/main` has moved, offer to rebase first; don't do it unasked.
- Fix, and look for the same pattern in sibling code.
- `python3 scripts/ops/stack.py test full` before pushing. A bug gets a check that fails
  without the fix. New query on a big table → `EXPLAIN` it (`/implement-issue`, Step 4).
- Specific paths only, never `git add -A`. Update the design doc if behaviour changed.
- Reply on the PR: what was fixed, what was deferred, what was rejected and why.

**No blocker → don't push.** Say it's ready for `/land-pr <n>` and list the deferred items.

**Clean review and green tests** → ready for `/land-pr <n>`.

**In the cloud** (`CLAUDE_CODE_REMOTE=true`) → the Mac lands and deploys it: once CI and the review have settled, post `## Handoff → Mac`
(`designs/cloud-handoff.md`), set the `mac` label, then stop pushing to the branch.

## Guardrails

- **Never merge.** That is the user's call, through `/land-pr`.
- Pushing starts a new round: go back to Step 1, **at most 2 rounds**, then say what remains.
