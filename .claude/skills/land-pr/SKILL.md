---
name: land-pr
description: Land a PR the user has judged ready — check CI and every review round, test the rebased result, merge with rebase, finish the remaining docs, comment and test findings directly on main, tidy up, and end with a short summary of what /deploy will need. Invoke with the PR number. Never deploys.
disable-model-invocation: true
---

# Land PR

The user runs this once they have **decided** the PR lands (`CLAUDE.md`, "Development cycle").
Adapted from the app repo's `land-pr`.

**What may go straight to `main` afterwards: docs, comments and tests.** Anything that runs on
the server (`api/`, `bugreport/`, `docker/`, compose files, `.htaccess`) goes through a PR: the
next `/deploy` ships whatever is on `main`, and the review bot never sees a direct commit.

**What pauses before the merge:**
1. Failing tests, or a conflict.
2. An open finding about something that would hurt **once deployed**: lost or corrupted data, a
   webhook answering 200 without storing, another user's data reachable, a response old apps
   can't parse, an unindexed query on a big table, a schema change that locks or doesn't apply.
3. Something a later commit can't undo: private details or real user data in this public repo
   (it stays in the history), or a close keyword that would close an outside reporter's issue.

When you pause, report what you found with the options (fix on the branch, land and open a
follow-up PR, back through `/process-review`) and your recommendation. Don't run
`/process-review` yourself.

## Input

`<pr-number>`; if missing, the PR of the current branch, else ask and stop.

## Step 1 — Pre-merge checks

`gh` may need the sandbox disabled: an empty result with exit 0 means it was blocked.

1. **State:** `gh pr view <n> --json state,isDraft,mergeStateStatus,headRefOid,headRefName,body,commits,files,comments`.
   Draft → offer `gh pr ready`.
2. **CI on the head commit:** `gh pr checks <n>`. The `Tests` workflow skips PRs that only touch
   docs or skills: not missing. Pending → wait in the background (~10 min max), never call it green.
3. **Review bot:** read **every** comment by `claude` whose first line contains "Code Review",
   not just the last. None on the head commit → note it and carry on.
4. **Triage every open finding:** pause (above) / fix on `main` (docs, comments, tests) /
   follow-up PR (runs on the server, can wait) / propose an issue (needs design) / skip (why).
5. **Public repo:** read the diff and the commit messages for IDs, bucket names, keys, private
   hosts and real data.
6. **Close keywords:** `gh issue view <N> --json author` for each linked issue. An outside
   reporter's issue must be `Addresses #N` in the PR body and every commit: it closes once the
   fix is deployed, not when it's merged.

## Step 2 — Test what will be on main

CI tests the branch merged with the `main` of that moment. If it is green on the head commit
and `origin/main` hasn't moved since, that's enough. Otherwise, for a PR with server code:

```bash
git worktree add .claude/worktrees/land-<n> <head-sha> && cd .claude/worktrees/land-<n>
git rebase origin/main
python3 scripts/ops/stack.py test full && python3 scripts/ops/stack.py test all
python3 scripts/ops/stack.py down
```
Never switch the main checkout's branch. No Docker here → rely on CI, and say so. Failure →
pause, with the failing checks. Remove this worktree when done.

Two PRs that both bump `$schema_version` to the same number merge without a conflict and the
second change never applies: compare the PR's version with `origin/main`'s.

## Step 3 — Merge

`gh pr merge <n> --rebase`, then `git push origin --delete <branch>` (with `--delete-branch`,
`gh` also tries to switch local branches, which fails when a worktree has them). If the rebase
doesn't apply, pause: no merge commits here. Confirm the linked issues closed, or didn't for
`Addresses`.

## Step 4 — Finish it

- From a clean worktree at `origin/main`, apply the docs, comments and tests findings in one
  commit, `Follow-up to #<pr>: …`, specific paths only, attribution trailer. Changed a test →
  run it first. Show `git diff --stat` and check that no server file is in it, then
  `git push origin HEAD:main`. Never force.
- Server findings left → one follow-up PR, opened now if they're small. It goes through the
  review bot like any other; don't land it in the same run.
- Needs design → **propose** an issue (cause, places in the code, acceptance criteria). File it
  only if the user agrees.

## Step 5 — Bookkeeping

- **Design docs:** if the PR changed documented behaviour and `designs/` wasn't updated, update
  the doc in the follow-up commit (`/sync-designs <doc path>`).
- **Memory:** grep the memory dir for the PR and issue numbers; update or delete notes that
  still call this pending.
- **The PR's local worktree and branch: remove both without asking** once everything is on
  `main`. Running `/land-pr` is the user's confirmation, also for `ExitWorktree`. The rebase
  merge gives the commits new hashes, so "unmerged commits" from `ExitWorktree` or
  `git branch -d` says nothing; compare the content, after `git fetch origin`:
  - `git cherry origin/main <branch>` has no `+` line (each commit is on `main`),
  - `git -C <worktree> status --porcelain` is empty.

  Both true → `python3 scripts/ops/stack.py down` in the worktree, then, if this session entered
  it with `EnterWorktree`, `ExitWorktree` with `action: "remove", discard_changes: true`;
  otherwise `git worktree remove <worktree>` and `git branch -D <branch>` from the main checkout.
  Any `+` line, a dirty tree, or a worktree locked or used by another session → leave it and say
  why. Only this PR's worktree: not others that look stale.

## Step 6 — Landing summary (≤ ~12 lines)

```
## Landed #<pr> — <title>   (closes #N)

**What it does:** <one line, user terms>
**Fixed on main after merge:** <sha — what; or "none">
**Follow-up PR:** <#, what; or "none">
**Verified:** CI <green on sha> · local <test.py full N/N on the rebased branch | not needed>
**Deploy will need:** <config key first · schema vX→vY, tables and size · index by hand ·
  command after · worker script to run by hand — or "nothing special">
**App:** <needs an app release, or before/after which — or "no app dependency">
**Waiting to deploy:** <N commits on main since prod, including other PRs>
**Cleanup:** <worktree and branch removed — or what was left, and why>
**Left open / proposed issues (not filed):** <or "none">
```

**Never deploy and never start `/deploy`**: it is the user's separate, confirmed step.
