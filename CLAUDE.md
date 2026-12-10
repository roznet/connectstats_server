# ConnectStats Server

## Git workflow

- Keep history linear: prefer **rebase** over merge commits.
  - Update a branch with `git rebase origin/master` (or `git pull --rebase`), not `git merge master`.
  - Land pull requests with **Rebase and merge** (`gh pr merge --rebase`), not "Create a merge commit".
  - Before landing, rebase the branch onto the latest `master` and resolve conflicts there.
- Never force-push `master`; force-pushing (`--force-with-lease`) your own feature branch after a rebase is fine.
