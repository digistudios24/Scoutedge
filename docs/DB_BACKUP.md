# Database Backups (Hostinger)

ScoutEdge's MySQL database holds every flag a user has filed. Losing it means
losing the entire scouting record — months of work, the whole proof-engine
history, every hit rate. **Backups are not optional** before accepting paid
subscriptions.

Hostinger's shared hosting includes automatic daily backups on all paid plans.
This doc walks through enabling them, retention, restoration, and a manual
`mysqldump` escape hatch over SSH.

---

## 1. Enable automatic backups in hPanel

1. Log in to **hPanel** (https://hpanel.hostinger.com).
2. Pick the `scoutedge.site` hosting account.
3. **Files → Backups** (or **Databases → Backups**, depending on current UI).
4. Find the **Database Backups** section.
5. Toggle **Automatic Backups → On**.
6. Confirm the schedule reads **Daily**.

Hostinger starts producing a new full database snapshot every 24 hours. The
first run happens within the day; subsequent runs are at the same hour each
night.

### Retention

- **Daily backups: retained for 30 days** on the paid shared plan.
- Older backups roll off automatically; there's no "archive forever" option
  on this tier.
- If you need backups older than 30 days, download them to a safe off-host
  location on a schedule (manual, or scripted — see §4 below).

---

## 2. Verify a backup exists

In **hPanel → Files → Backups → Database Backups**:

- The list shows one row per snapshot date.
- Each row has a **Database name**, **Backup date**, and action buttons.
- A healthy state is: at least one row dated **today or yesterday**, matching
  the production database name (whatever `DB_DATABASE` in `.env` is set to).

If the list is empty 48 hours after enabling, open a Hostinger support
ticket — automatic backups should populate within 24 hours of activation.

---

## 3. Restore a backup

> **Before restoring anything in production:** take a fresh manual dump
> first (§4) so you can roll forward if the restore replaces data you
> didn't mean to lose.

### 3a. Via hPanel (one-click restore)

1. **Files → Backups → Database Backups**.
2. Find the snapshot you want.
3. Click **Prepare to restore** on that row. Hostinger stages the backup
   (takes a minute or two).
4. Once staged, click **Restore**.
5. Confirm. The current production database is **replaced** with the snapshot.

The app may 500 for 30-60 seconds during the swap. Afterwards, run:

```bash
cd ~/domains/scoutedge.site/public_html
php artisan config:clear
php artisan cache:clear
```

### 3b. Download a backup to your machine

If you need the raw `.sql` file (for forensic review, local inspection, or
restoring to a dev environment):

1. On the backup row, click **Download**.
2. Hostinger generates a `.sql.gz` or `.zip` archive.
3. Save it somewhere safe. **Never commit it to the repo** — it contains all
   user email addresses and hashed passwords.

---

## 4. Manual `mysqldump` over SSH

Useful before risky deploys, or on a schedule more frequent than daily.

### 4a. Get your DB credentials

They're already on the host, in `.env`:

```bash
ssh u<account>@scoutedge.site -p 65002
cd ~/domains/scoutedge.site/public_html

grep '^DB_' .env
```

You'll see values for `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`.

### 4b. Dump the database

Hostinger shared hosting typically uses a local MySQL socket, so `-h` is
usually not needed. If it is, use the `DB_HOST` from `.env`.

```bash
# Replace the three env values with the ones from `.env`.
DB_DATABASE=u123_scoutedge
DB_USERNAME=u123_scoutedge
DB_PASSWORD='the-password-from-env'

STAMP=$(date +%Y%m%d-%H%M%S)
mkdir -p ~/backups
mysqldump \
  --single-transaction \
  --quick \
  --skip-lock-tables \
  --default-character-set=utf8mb4 \
  -u "$DB_USERNAME" -p"$DB_PASSWORD" \
  "$DB_DATABASE" \
  | gzip > ~/backups/scoutedge-${STAMP}.sql.gz

ls -lh ~/backups/
```

> `--single-transaction` keeps the dump consistent on InnoDB without locking
> the whole DB — safe to run against the production database while the app
> is live.

### 4c. Pull the dump down to your machine

From your local workstation:

```bash
scp -P 65002 u<account>@scoutedge.site:~/backups/scoutedge-*.sql.gz ./backups/
```

Store those off the host (encrypted cloud storage, external drive, etc.).

### 4d. Restore a manual dump

To a fresh database (recommended — don't restore directly on top of production
unless you've already dumped the current state):

```bash
# Create a scratch DB first via hPanel → Databases → MySQL Databases,
# then on the host:
gunzip -c scoutedge-20261004-030000.sql.gz | \
  mysql -u "$NEW_DB_USERNAME" -p"$NEW_DB_PASSWORD" "$NEW_DB_DATABASE"
```

Verify it looks right by pointing a staging `.env` at the new DB and loading
`/flags/history`. Only then swap production.

---

## 5. Pre-deploy checklist (burn this in)

Before any deploy that touches migrations, destructive changes, or schema:

- [ ] Run a manual `mysqldump` (§4b) **right now**, not two hours ago.
- [ ] Confirm the dump file is non-trivial in size (`ls -lh`).
- [ ] Confirm Hostinger's automatic backup from last night exists in hPanel.
- [ ] Deploy.
- [ ] If anything goes wrong, you have both the auto-snapshot and the fresh
      manual dump to roll back from.

---

## 6. What to back up besides the DB

- `.env` — not in the backup, not in the repo. Keep an encrypted copy
  somewhere you control (password manager vault, etc.).
- `storage/app/public/` — user-uploaded files, if any. Hostinger's file
  backup covers this.
- `storage/logs/` — not critical; roll off naturally.

---

**Last updated:** 2026-10-04
