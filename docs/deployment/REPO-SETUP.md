# REPO-SETUP.md — Git Repo Initialization Plan for ScoutEdge

Owner: devops-lead (Jonas) | Status: **PLAN ONLY — awaiting founder go-ahead** | Version: 0.1

> **This document is a plan, not an execution log.** No git repo will be
> initialized until the founder approves and provides a GitHub repository URL.
> When approved, follow §7 (Execution checklist) step by step.

---

## 1. Directory decision (pending founder)

The project currently lives at `C:\Digistudios24\projects\Scout app\`. Options:

- **A. Keep as `Scout app/`** — matches founder's existing folder name.
- **B. Rename to `scouting-log/`** — matches the recommended GitHub repo name
  and the target directory on Hostinger. Cleaner long-term; requires closing
  and reopening any editor/session referencing the old path.

**RECOMMENDATION: B (rename).** Consistent naming across local, GitHub, and
server reduces confusion later. If founder rejects, we proceed with A and note
the mismatch in a comment on the repo README.

**Flagged to founder — needs decision before §7 step 1.**

---

## 2. GitHub repository

**Recommended name:** `scouting-log`
**Owner:** Founder's GitHub account (`Daniel01315`)
**Visibility:** **Private**
**Initialize:** empty — NO README, NO .gitignore, NO license from GitHub
(the local repo brings its own).
**Default branch:** `main`

**Flagged to founder — needs to create the private repo and provide the
`git@github.com:owner/scouting-log.git` URL before §7 step 3.**

---

## 3. Branch strategy — trunk only

- Single branch: **`main`**.
- All work commits directly to `main` from the founder's local Laravel Herd
  environment.
- No `develop`, no `staging`, no long-lived feature branches. Rationale: solo
  developer, no code-review handoff, no need for parallel integration lines.
- Feature branches ARE allowed for larger changes as a personal habit
  (e.g. `feat/whop-webhook`) — they must be short-lived (<3 days) and
  fast-forward merged into `main` with `git merge --ff-only` to preserve a
  linear history.

**Branch protection (GitHub → Settings → Branches → Add rule):**
- Branch name pattern: `main`
- Require status checks to pass before merging: yes — require `CI / php` and
  `CI / assets` (see CI-CD-PLAN.md §2).
- Require branches to be up to date before merging: yes.
- Allow force pushes: **no**.
- Allow deletions: **no**.

**All changes reach `main` via PR** per `standards/GIT-STANDARDS.md` — no
direct pushes to `main`, even for solo dev. Rationale: CI-green + self-review
(and, for architecturally significant PRs, `principal-code-reviewer` at
Gate 16) is a discipline instrument, and branch protection enforces it in
GitHub. Founder creates a short-lived branch (e.g. `feat/whop-webhook`), opens
a PR, waits for CI green, then fast-forward merges (`git merge --ff-only`).
This adds ~30 seconds per change and buys uniform history across all
Digistudios24 projects. Direct-push exception requires an ADR.

---

## 4. Commit convention — Conventional Commits

Per `standards/GIT-STANDARDS.md`. Format:

```
<type>(<scope>): <short imperative subject>

<optional body>

<optional footer, e.g. Refs: TASK-123>
```

Types used in this project: `feat`, `fix`, `chore`, `docs`, `refactor`,
`test`, `perf`, `build`, `ci`, `revert`.

Scopes match Laravel module folders as they emerge (`auth`, `flags`, `whop`,
`livewire`, `deploy`, `vendor`, `assets`, `db`).

Examples aligned with this deployment plan:
- `chore(vendor): refresh production vendor for deploy`
- `chore(assets): rebuild vite bundle for deploy`
- `feat(flags): add expiry sweep job`
- `docs(deploy): add hostinger runbook`

---

## 5. `.gitignore` (final)

Committed at the repo root as `.gitignore`:

```gitignore
# --- Framework runtime state ---
/.phpunit.cache
/node_modules
/public/hot
/public/storage
/storage/*.key
/storage/logs/*
!/storage/logs/.gitkeep
/storage/framework/cache/data/*
/storage/framework/sessions/*
!/storage/framework/sessions/.gitkeep
/storage/framework/testing/*
!/storage/framework/testing/.gitkeep
/storage/framework/views/*
!/storage/framework/views/.gitkeep
/vendor/bin/.phpunit
/.phpunit.result.cache
/coverage

# --- Secrets ---
.env
.env.backup
.env.production
auth.json

# --- IDE / OS junk ---
.idea
.vscode/*
!.vscode/settings.json.dist
*.iml
.DS_Store
Thumbs.db

# --- Hostinger workaround (see docs/deployment/HOSTINGER-DEPLOY.md §3) ---
# composer.json is renamed to composer.json.dist for deploys so Hostinger's
# auto-build never runs. Local dev copies .dist -> composer.json before
# running composer, then removes it before commit.
/composer.json

# --- INTENTIONALLY TRACKED (do NOT ignore these) ---
# /vendor         <-- committed on purpose (Hostinger workaround)
# /public/build   <-- committed on purpose (no Node on Hostinger)
```

**Key departures from Laravel's default `.gitignore`:**

- **`/vendor` is TRACKED.** The stock Laravel `.gitignore` ignores it; we
  DELETE that line. Rationale: HOSTINGER-DEPLOY.md §3 — Hostinger shared
  hosting can't reliably run `composer install`, so we ship built vendor.
- **`/public/build` is TRACKED.** Stock Laravel doesn't have this rule; we
  ensure it's NOT added. Rationale: HOSTINGER-DEPLOY.md §4 — no Node on
  Hostinger, so we ship built assets.
- **`/composer.json` IS IGNORED.** Only `composer.json.dist` is committed. See
  §6 below and HOSTINGER-DEPLOY.md §3.

---

## 6. Composer.json handling — the `.dist` pattern

**Committed:** `composer.json.dist`
**Ignored:** `composer.json`

**Local dev workflow:**

```bash
# start of a dev session:
cp composer.json.dist composer.json
composer install       # or composer require, composer update, etc.

# whenever you added/removed dependencies:
cp composer.json composer.json.dist
git add composer.json.dist composer.lock vendor/
git commit -m "chore(vendor): add package X"

# before commit (or via pre-commit hook):
rm composer.json
```

**Optional pre-commit hook** (`.git/hooks/pre-commit`, NOT committed — a personal
convenience the founder installs locally):

```bash
#!/usr/bin/env bash
if git diff --cached --name-only | grep -qx 'composer.json'; then
  echo "ERROR: composer.json is tracked; commit composer.json.dist instead."
  exit 1
fi
```

---

## 7. Execution checklist — ONLY run after founder approval

**Prerequisites:**
- [ ] Founder confirms directory name (§1 A or B).
- [ ] Founder creates private GitHub repo `scouting-log` (§2) and provides URL.
- [ ] Founder decides who executes: Jonas (via SSH access to founder's box) or
      founder himself (this is the safer default — repo init is a founder-owned
      action).

**Steps** (assuming Option B rename accepted, repo name = `scouting-log`):

```bash
# 1. Rename local directory (founder does this, close editor first)
cd C:\Digistudios24\projects\
ren "Scout app" scouting-log
cd scouting-log

# 2. Copy .env.example and .gitignore from HOSTINGER-DEPLOY.md §5 and this file §5
#    (Laravel scaffold will supply most; overwrite .gitignore with our version)

# 3. Init git and first commit
git init -b main
git add .
git commit -m "chore(repo): initial commit — docs and deployment plan"

# 4. Add remote and push
git remote add origin git@github.com:Daniel01315/scouting-log.git
git push -u origin main

# 5. On GitHub: apply branch protection per §3
```

**Post-init verification:**

- [ ] `git status --porcelain | grep -E '(^|/)\.env$'` prints nothing (`.env` is ignored).
- [ ] `git ls-files vendor/ | head -5` prints entries (vendor IS tracked).
- [ ] `git ls-files public/build/ | head -5` prints entries when Laravel is
      scaffolded and built (§7 depends on Laravel scaffold — this check happens
      after backend-lead has scaffolded).
- [ ] GitHub repo shows Private, no README from GitHub (only ours if we add one),
      branch protection active on `main`.

---

## 8. What is NOT initialized in this task

Explicitly out of scope for this deliverable:

- **Laravel scaffold.** No `laravel new scouting-log` yet. That is a
  backend-lead task after founder approves stack ADR.
- **.env.example commit.** The template in HOSTINGER-DEPLOY.md §5 is the
  content; the file lands in the repo at Laravel scaffold time.
- **CI workflow file.** The YAML in CI-CD-PLAN.md §2 lands at repo init time
  under `.github/workflows/ci.yml`.
- **hPanel Git integration setup.** That happens after the repo exists on
  GitHub and founder is ready to deploy.

---

## 9. Escalation

Any deviation from this plan (different repo name, different branch strategy,
public visibility, skipping branch protection) requires founder written
approval in the plan-review reply. Jonas will not proceed on verbal or
implied consent.
