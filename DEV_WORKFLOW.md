# Dev Workflow — From Claude to the Dev and Live Sites

There are two ways of working. The line **Current plan** at the top of `CLAUDE.md` says which one is in use.

| | Part 1: Pro plan | Part 2: Free plan |
|---|---|---|
| Claude delivers | A commit on `main` | A zip |
| Who runs git | Claude, after I say **push** | Me, in the local copy |
| Dev site | Updates after **push** | Updates after my `git push` |
| Live site | Claude deploys after I say **dpl** | I press "Run workflow" on GitHub |
| Database updates | I run them on the site | I run them on the site |

## Branches and where they deploy

| Branch | Deploys to | How |
|---|---|---|
| `main` | Dev server | `deploy-to-dev.yml` — automatic on every push |
| `main` | Live | `deploy-to-live.yml` — manual only ("Run workflow"), pushes to `Apex_live` |
| Any other branch | Nowhere | No workflow runs for it |

Both workflows refuse to run from any branch other than `main`, so the
"Run workflow" button cannot send another branch's files to a server.

`config.php` and `service-account-key.json` are gitignored and never deployed.
Each server has its own copy, added by hand with the file manager.

## Database updates (both plans)

When a change comes with a file in `migrations/`, open **Services → Database Updates** and run it: on dev after
the push, on live after the live deploy. Claude never runs these.

---

# Part 1 — Pro plan (Claude pushes)

1. I ask for something. Claude shows an example or asks first, unless I said to build it.
2. Claude builds and tests it in its own copy, and tells me what changed. Nothing is on GitHub yet.
3. I reply **push**. Claude commits everything that is waiting, pushes to `main`, and replies with the commit link
   once the dev site has it.
4. I test on the dev site and run any database update there.
5. I reply **dpl**. Claude deploys `main` to live and replies when the upload has finished.
6. I run any database update on live.

- **push** and **dpl** each count for one step, once. A push never goes to live on its own.
- **dpl** sends everything on `main` to live, not only the last push.
- The local copy is only a backup here. To bring it up to date, see `GIT_COMMANDS.md` Part 1.
- If I edit a file on GitHub myself, Claude picks it up before the next change.

# Part 2 — Free plan (I unzip and push)

Local repo: `~/Projects/Apex-Transit/Apex_dev`

### 1. Get the files

Claude delivers changed files as a `.zip` whose internal folder structure already
matches the repo (e.g. `modules/Bookings/api/index.php`). Download it — it lands in
`~/Downloads/`.

### 2. Extract into the repo — with the branch check

Always use `apexzip` instead of a bare `unzip`. It shows the branch the repo is
on and asks `Confirm you are using [branch]? (Y)es/(N)o` before anything is extracted.

```bash
apexzip ~/Downloads/<zip-name>.zip
```

Or just `apexzip` with no path: it asks for the zip name, does the same unzip and
branch check, then commits (message = the zip name) and pushes if nothing went
wrong. It refuses to commit when git shows files that are not in the zip. See
`GIT_COMMANDS.md` section 4.

- It always works on `~/Projects/Apex-Transit/Apex_dev`, whatever folder your
  terminal is in, and never changes your terminal's folder.
- It prints the branch and the zip's file list, then asks you to confirm the branch.
  Anything other than Y or Yes aborts with nothing changed.
- It warns if the working tree already has uncommitted changes, and asks before
  continuing (useful when one chat gives you two zips in a row).
- It refuses zips containing absolute paths, `..` paths or `.git` entries.
- With a path given it never runs `git add`, `commit`, `push` or `pull`; the commit and push only happen in the no-path version.

The terminal prompt also shows the current branch: green `[main]`, red for any
other branch. If the red tag is there and you did not expect it, stop.

One-time setup (put `apex-git-helpers.sh` in your home folder as
`~/.apex-git-helpers.sh`):

```bash
echo 'source ~/.apex-git-helpers.sh' >> ~/.bashrc && source ~/.bashrc
```

Switching branch before unzipping:

```bash
cd ~/Projects/Apex-Transit/Apex_dev && git switch main
cd ~/Projects/Apex-Transit/Apex_dev && git switch BRANCHNAME
```

### 3. Check what changed before committing

```bash
git status
```

Confirm it lists only the files you expect as modified — nothing extra, nothing missing.

### 4. Commit and push

```bash
git add -A
git commit -m "Describe what changed"
git push
```

Pushing `main` deploys to dev. Pushing any other branch deploys nowhere. Check the Actions tab shows only the workflow you expected.

### 5. Deploy to live

When dev works: GitHub, Actions, Deploy to Live, Run workflow, branch `main`. See `GIT_COMMANDS.md` section 7.

### Keeping a feature branch in sync with `main`

Do this whenever `main` has moved on. Commit or stash anything uncommitted first.

```bash
cd ~/Projects/Apex-Transit/Apex_dev && git fetch origin && git switch BRANCHNAME && git pull
git merge --no-edit origin/main
```

- Use `origin/main`, not local `main`: small fixes pasted straight onto GitHub
  mean local `main` can be behind.
- If the branch has no commits of its own yet, `git merge --ff-only origin/main`
  is safer — it refuses rather than creating a merge commit.
- If git reports conflicts, fix them, then `git add <file> && git commit --no-edit`.
- Then `git push`.

**Editing the deploy workflows:** edit them on `main` only, then sync the branch
with the steps above, so the copies never diverge.

### Avoiding a username/PAT prompt on every push

Pick one:

**A. Cache the credential permanently**
```bash
git config --global credential.helper store
```
Enter username + PAT once on the next push; it's saved in `~/.git-credentials`
(plain text) and never asked again.

**B. Switch to SSH (no PAT at all) — recommended for a long-term machine**
```bash
ssh-keygen -t ed25519 -C "your_email@example.com"
cat ~/.ssh/id_ed25519.pub
```
Paste the public key at https://github.com/settings/keys → **New SSH key**.
Then point the repo at the SSH remote:
```bash
cd ~/Projects/Apex-Transit/Apex_dev
git remote set-url origin git@github.com:Hero-TPS/Apex_dev.git
```
After that, `git push` authenticates via the key — no username/password/PAT ever again.

### Troubleshooting notes

- If `find ~ -maxdepth 5 -type d -name ".git"` doesn't show the expected repo, the
  local folder name may not match what you'd guess — this repo's folder is
  `Apex_dev` (underscore), not `Apex-dev`.
- If files were unzipped onto the wrong branch **before committing**: nothing is
  lost yet. Run `git status` to see them, then `git stash -u`, `git switch <right
  branch>`, `git stash pop`. Do not commit them on the wrong branch first.

---

# Changing plan

**Pro to free**
1. Make sure nothing is still waiting for a **push**, because Claude's own copy does not last.
2. Set `**Current plan: FREE**` at the top of `CLAUDE.md` (ask Claude, or edit it on GitHub).
3. Bring the local copy up to date **before** the first zip (`GIT_COMMANDS.md` Part 1). It will be behind, and
   unzipping onto an old copy makes the push fail.

**Free to Pro**
1. Commit and push everything in the local copy, so GitHub has the latest.
2. Set `**Current plan: PRO**` at the top of `CLAUDE.md`.

# When a deploy goes wrong (both plans)

- **A page I did not change breaks after a deploy** (blank, or "undefined function"): the host sometimes leaves an
  uploaded file empty. Each deploy checks the files it sent and sends wrong ones again. If it still happens, open the
  last deploy run on GitHub (`Apex_dev` for dev, `Apex_live` for live) and press **Re-run jobs**: a repeated run
  checks every file.
- **Red run or "Timeout":** use **Re-run jobs** in the same place.
- **Database Updates says a file no longer matches,** and nobody edited it: the server's copy is damaged. A repeated
  run repairs it. Never edit a migration file to force it through.
