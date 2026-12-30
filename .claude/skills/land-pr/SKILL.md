---
name: land-pr
description: Land a PR the user has judged ready — check CI and every review round, test the rebased result, merge with rebase, finish every remaining small finding directly on main (server fixes included, after the full suite), tidy up, and end with a short summary of what /deploy will need. Invoke with the PR number. Never deploys.
disable-model-invocation: true
---

# Land PR

The user runs this once they have **decided** the PR lands (`CLAUDE.md`, "Development cycle").
Adapted from `flyfun-weather`'s `land-pr`.

The user has decided: **everything still open is finished with one direct commit on `main`
after the merge**, not by another PR round. That includes small fixes to code that runs on the
server (`api/`, `bugreport/`, `docker/`, compose files, `.htaccess`): a guard, a log message, a
missed escape. Two things make those different from a docs fix, and Step 4 handles both: the
review bot never sees a direct commit, and the next `/deploy` ships whatever is on `main`.

**Not on `main`, even when small** (follow-up PR, or a proposed issue): a schema or config change,
a change to a response the app parses or to what a webhook answers or stores, or a new query
on a big table. These want the review bot.

**What pauses before the merge:**
1. Failing tests, or a conflict.
2. An open finding about something that would hurt **once deployed**: lost or corrupted data, a
   webhook answering 200 without storing, another user's data reachable, a response old apps
   can't parse, an unindexed query on a big table, a schema change that locks or doesn't apply.
3. Something a later commit can't undo: private details or real user data in this public repo
   (it stays in the history), or a close keyword that would close an outside reporter's issue.

When you pause, report what you found with the options (fix on the branch, land and fix on
`main`, back through `/process-review`) and your recommendation. Don't run
`/process-review` yourself.

## Input

`<pr-number>`; if missing, the PR of the current branch, else ask and stop.

## Step 1 — Pre-merge checks

`gh` may need the sandbox disabled: an empty result with exit 0 means it was blocked.

1. **State:** `gh pr view <n> --json state,isDraft,mergeStateStatus,headRefOid,headRefName,body,commits,files,comments`.
   Draft → offer `gh pr ready`.
2. **CI on the head commit:** `gh pr checks <n>`. The `Tests` workflow skips PRs that only touch
   docs or skills: not missing. Failed → pause. Pending → watch it in the background, never
   call it green, and see "CI still running" below: what passed locally isn't waited for.
3. **Review bot:** read **every** comment by `claude` whose first line contains "Code Review",
   not just the last. None on the head commit → note it and carry on.
4. **Triage every open finding:** pause (above) / fix on `main` (docs, comments, tests, small
   server fixes) / follow-up PR (the "not on `main`" list above) / propose an issue (needs
   design) / skip (why). Check each against the code first: the bot can be wrong.
5. **Public repo:** read the diff and the commit messages for IDs, bucket names, keys, private
   hosts and real data.
6. **Close keywords:** `gh issue view <N> --json author` for each linked issue. An outside
   reporter's issue must be `Addresses #N` in the PR body and every commit: it closes once the
   fix is deployed, not when it's merged.
7. **Handoff:** read the last `## Handoff →` comment by `roznet` (`designs/cloud-handoff.md`). Its "Not tested" and
   "Do next" are part of your checks. If its commit isn't the head, read what changed since and
   say so: that alone is no reason to pause. No handoff → carry on. It is never the approval to merge.

### CI still running: is it only repeating a local run?

Do 3 to 6 above first, so that CI is the only thing left. Then compare, step by step, what is
pending with what already passed locally:

1. **Same code?** A local run counts only if it tested the files of the PR's head commit:
   - the commit it ran on, with a clean tree, has the same content as the head: `git rev-parse <sha>^{tree}`
     gives the same hash for both. Run before the commit → it counts only if nothing was edited
     between the start of the run and the commit. Not sure → it doesn't count.
   - the head contains all of `origin/main` (`git fetch origin`, then
     `git merge-base --is-ancestor origin/main <head-sha>`): CI tests the branch merged with `main`.
     It doesn't → the run of Step 2, on the rebased head, is the one that counts.
2. **Same tests?** Read `.github/workflows/tests.yml`, it is the list of what CI runs. The table is
   from 2026-12-30: where the two differ, the workflow is right, and the table gets fixed in Step 4.

   | CI | Local equivalent |
   |---|---|
   | `lint` | `php -l` on the PHP files, `bash -n` on the scripts, `python3 scripts/ops/test_ops.py`, `setup/garmin_history/test_garmin_history.py` in a venv with its `requirements.txt` |
   | `mcp` | the two `docker` commands of the job (`pytest` in a venv is close, not the same) |
   | `full` | `stack.py test full` and `stack.py test all` |
   | `stack-mcp` | `stack.py test mcp` |
   | `stack-mcp-public` | `stack.py test mcp-public` |

   Evidence is a result with its count, seen in this session or in the PR's brief with its commit. An
   exit code alone isn't: a pipe or `; echo` hides a failure.
3. **Then act:**
   - Everything pending already passed locally on the same code → **merge at once, without asking**
     (the user decided this on 2026-12-30), and say that CI only repeats it, with the counts.
   - A part didn't run locally → run it now if that's faster than what is left
     (`gh run list --workflow tests.yml`), and merge on whichever passes first. If it can't run here,
     name it and what the PR touches that it would test, and ask: wait, or merge now without it.
     Recommend waiting if the PR touches that part. No answer → keep waiting.

A check that has **failed** is never skipped this way, whatever passed locally: pause. CI is a clean
machine, so a local pass is strong evidence, not proof: after an early merge, watch `tests.yml` on
`main` in the background, don't hold the summary for it, and say so at once if it fails. The deploy
waits for it.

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

- From a clean worktree at `origin/main`, apply every "fix on `main`" finding in one commit,
  `Follow-up to #<pr>: …`, specific paths only, attribution trailer. The message says what each
  server change does, since no review will.
- Before pushing: a server file in the commit → `python3 scripts/ops/stack.py test full` on that
  worktree, and a bug the suite can show gets a check that fails without the fix. Only
  docs, comments or tests → run the tests you changed. Show `git diff --stat`, then
  `git push origin HEAD:main`. Never force. `tests.yml` runs again on the push: watch it in the
  background as above, without holding the summary, and speak up if it fails.
- Findings on the "not on `main`" list → one follow-up PR, opened now if small. It goes through
  the review bot like any other; don't land it in the same run.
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
- **Local `main`, last:** the merge and the follow-up are pushed from elsewhere, so the main checkout
  is behind. There, after the last push: `git fetch origin`, then, if it is on `main`,
  `git merge --ff-only origin/main`. `git status -sb` must show `## main...origin/main` with no
  ahead or behind. On another branch: `git fetch origin main:main` instead, never switch it. If git
  refuses (local commits, or changes in the way) → leave it and say why: no reset, no stash.

## Step 6 — Landing summary (≤ ~13 lines)

```
## Landed #<pr> — <title>   (closes #N)

**What it does:** <one line, user terms>
**Fixed on main after merge:** <sha — what, and which server files it touches; or "none">
**Follow-up PR:** <#, what; or "none">
**Verified:** CI <green on sha | still running at the merge: what had passed locally; on main <green | still running>> · local <test.py full N/N on the rebased branch | not needed> ·
  follow-up <test.py full N/N, CI on main <green | still running> | tests changed only | none>
**Deploy will need:** <config key first · schema vX→vY, tables and size · index by hand ·
  command after · worker script to run by hand — or "nothing special">
**App:** <needs an app release, or before/after which — or "no app dependency">
**Waiting to deploy:** <N commits on main since prod, including other PRs>
**Cleanup:** <worktree and branch removed — or what was left, and why>
**Local main:** <in sync with origin/main at sha — or why not>
**Left open / proposed issues (not filed):** <or "none">
```

**Then post it for the cloud side,** which can't see this chat: `gh pr comment <n> --body-file <file>` with the short
`## Landed` format of `designs/cloud-handoff.md`. Public repo: nothing private in it.

**Never deploy and never start `/deploy`**: it is the user's separate, confirmed step.
