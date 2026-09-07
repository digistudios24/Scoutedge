# The Scouting Log — Database Design

**Project:** The Scouting Log (ScoutEdge)
**Author:** Ingrid (Data Architect)
**Status:** Draft v1 — Gate 5 candidate
**Date:** 2026-09-07
**Engine:** MySQL 8.0 (Hostinger shared hosting)
**Framework:** Laravel 12 (Breeze scaffold)

---

## 1. Design principles (non-negotiable)

1. **One row per flag.** A flag is created once and lives forever as a single row. A
   verdict (`hit`, `miss`, `expired`) is a **field update** on that row — never a new row
   in an audit or verdict table. Phase 1 has **no** verdict history.
2. **Stats are computed live from `flags`.** No stats tables, no materialized views, no
   caches. The dataset is small (single owner, Phase 1) — MySQL 8 with correct indexes
   handles every dashboard query in single-digit ms.
3. **The database enforces every invariant it can.** Enum columns, `NOT NULL` where the
   business rule says required, `CHECK` on the closed set `conversion_window_days ∈ {1,2,3}`,
   and a stored computed date (`window_closes_at`) so the sort key for "expiring soonest"
   is indexable rather than expression-based.
4. **Two tables only in Phase 1.** `users` (Breeze default + role/subscription columns)
   and `flags`. Anything beyond that (payments, audit, session store other than Laravel's
   default) is out of Phase 1 scope.

---

## 2. Timezone & date handling policy

**Decision:** Phase 1 uses a **single application timezone** set to
`APP_TIMEZONE=America/New_York` in `.env`. All `_date` columns (`flagged_date`,
`window_closes_at`, `verdict_date`) store the calendar date in that timezone. All
`TIMESTAMP` columns (`created_at`, `updated_at`, `subscription_started_at`) are stored
in **UTC** at the database layer (MySQL's TIMESTAMP behaviour) and converted to
`America/New_York` on read via Laravel's Carbon casts.

**Rationale:**
- Phase 1 has a **single owner** (Daniel, East Coast) who authors every flag. All flag
  dates are "his day" — the day he watched the game and logged the read. There is no
  cross-timezone ambiguity to solve.
- MLB/NBA/NFL scheduling is inherently North-American; a single US Eastern anchor is the
  natural fit for "the day of the game."
- The nightly expiry sweep runs on a fixed cron in `America/New_York` — a flag with
  `window_closes_at = 2026-09-07` expires at 00:00:00 ET on 2026-09-08.

**Future (Phase 2+):** If subscribers ever become flag authors (currently they are
read-only per SSOT), add a `users.timezone VARCHAR(64) NULL` column and route date
computations through that user's zone. Owner's flags continue to use `APP_TIMEZONE` as
the fallback. This is an additive migration — no restructuring.

**MySQL server config assumed:** `time_zone = '+00:00'` (UTC). Hostinger shared MySQL
defaults to UTC; verify at deploy.

---

## 3. Entity Relationship Diagram

```mermaid
erDiagram
    USERS ||--o{ FLAGS : "authors (owner only)"

    USERS {
        bigint id PK
        varchar name
        varchar email UK
        timestamp email_verified_at
        varchar password
        enum role "owner|subscriber"
        enum subscription_status "none|active|cancelled|past_due"
        timestamp subscription_started_at
        varchar remember_token
        timestamp created_at
        timestamp updated_at
    }

    FLAGS {
        bigint id PK
        bigint user_id FK
        varchar player_name "120"
        enum sport "MLB|NBA|NFL"
        varchar team "8"
        varchar position "6, nullable"
        varchar observation_note "200"
        enum confidence_tier "high|medium|watch"
        tinyint conversion_window_days "CHECK IN (1,2,3)"
        date flagged_date
        date window_closes_at "computed = flagged_date + window"
        enum verdict "hit|miss|expired, nullable"
        date verdict_date "nullable"
        timestamp created_at
        timestamp updated_at
    }
```

Cardinality note: in Phase 1 exactly **one** user has `role='owner'` and authors flags.
Subscribers exist as `role='subscriber'` rows with `subscription_status='active'` but
own zero flags. The FK relationship is left as `1..N` for forward-compatibility.

---

## 4. Table: `users`

Laravel Breeze default schema plus three columns.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| `id` | `BIGINT UNSIGNED` | NO | AUTO_INCREMENT | PK |
| `name` | `VARCHAR(255)` | NO | — | Breeze default |
| `email` | `VARCHAR(255)` | NO | — | Breeze default, UNIQUE |
| `email_verified_at` | `TIMESTAMP` | YES | NULL | Breeze default |
| `password` | `VARCHAR(255)` | NO | — | Breeze default (bcrypt) |
| `role` | `ENUM('owner','subscriber')` | NO | `'subscriber'` | Added by migration 000002 |
| `subscription_status` | `ENUM('none','active','cancelled','past_due')` | NO | `'none'` | Added by 000002 |
| `subscription_started_at` | `TIMESTAMP` | YES | NULL | Added by 000002 |
| `remember_token` | `VARCHAR(100)` | YES | NULL | Breeze default |
| `created_at` | `TIMESTAMP` | YES | NULL | Breeze default |
| `updated_at` | `TIMESTAMP` | YES | NULL | Breeze default |

### Constraints
- `PRIMARY KEY (id)`
- `UNIQUE KEY users_email_unique (email)` — Breeze default
- No FK on `role` — enforced by ENUM.
- No FK on `subscription_status` — enforced by ENUM.

### Indexes
| Name | Columns | Rationale |
|---|---|---|
| `users_email_unique` | `(email)` | Auth lookup. Breeze default. |
| `users_role_subscription_idx` | `(role, subscription_status)` | Admin queries: "list active subscribers," "count paying members." Small table, but the index keeps future subscriber-list pagination cheap. |

### Owning module
`app/Modules/Auth` (Laravel default `App\Models\User` lives here). Any change to
`users.role` semantics or subscription state machine goes through backend-lead and is
re-approved by chief-architect.

---

## 5. Table: `flags`

The SSOT table. One row per flag; verdict is a field update.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| `id` | `BIGINT UNSIGNED` | NO | AUTO_INCREMENT | PK |
| `user_id` | `BIGINT UNSIGNED` | NO | — | FK `users(id)` ON DELETE CASCADE |
| `player_name` | `VARCHAR(120)` | NO | — | Free text, capped by UI |
| `sport` | `ENUM('MLB','NBA','NFL')` | NO | — | Enum enforced at DB |
| `team` | `VARCHAR(8)` | NO | — | 3–4 letter code (HOU, NYY, ARI); length cap allows future 4-letter international codes |
| `position` | `VARCHAR(6)` | YES | NULL | e.g. DH, RF, PG; nullable because not every read is position-anchored |
| `observation_note` | `VARCHAR(200)` | NO | — | Matches design's 200-char counter |
| `confidence_tier` | `ENUM('high','medium','watch')` | NO | — | Drives dashboard grouping & "Today's Top Plays" |
| `conversion_window_days` | `TINYINT UNSIGNED` | NO | — | CHECK constraint `IN (1,2,3)` |
| `flagged_date` | `DATE` | NO | — | Day the flag was created, in `APP_TIMEZONE` |
| `window_closes_at` | `DATE` | NO | — | Stored, computed on insert = `flagged_date + conversion_window_days`. Stored so it can be indexed. Enforced consistent by app layer + application-level validation; not a MySQL GENERATED column so we keep portability. |
| `verdict` | `ENUM('hit','miss','expired')` | YES | NULL | NULL = active/pending. Field-updated when window closes or owner rules. |
| `verdict_date` | `DATE` | YES | NULL | When verdict was recorded (may lag the window). NULL iff `verdict` is NULL. |
| `created_at` | `TIMESTAMP` | YES | NULL | Laravel timestamps |
| `updated_at` | `TIMESTAMP` | YES | NULL | Laravel timestamps |

### Constraints
- `PRIMARY KEY (id)`
- `FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE`
  — if the owner is ever deleted, their flags disappear (SSOT: no orphan flags).
- `CHECK (conversion_window_days IN (1,2,3))` — hard-enforced set; UI offers only 1/2/3.
- `CHECK (verdict IS NULL OR verdict_date IS NOT NULL)` — verdict and verdict_date
  travel together. When verdict is set, verdict_date must be set too.
- `CHECK (verdict_date IS NULL OR verdict_date >= flagged_date)` — you can't resolve a
  flag before you made it.

> **MySQL 8 note:** `CHECK` constraints are enforced natively from 8.0.16+. Hostinger
> currently ships 8.0.x which supports them. Application-layer validation still runs as
> defense-in-depth.

### Indexes
| Name | Columns | Rationale |
|---|---|---|
| `PRIMARY` | `(id)` | Row lookup by primary key. |
| `flags_user_verdict_close_idx` | `(user_id, verdict, window_closes_at)` | **Primary dashboard index.** Powers "Today's Attention" (verdict IS NULL AND window_closes_at <= today), "In Window" list (verdict IS NULL AND window_closes_at >= today), sorted by urgency. |
| `flags_user_verdict_sport_idx` | `(user_id, verdict, sport)` | Filter by sport on active/history lists; hit-rate by sport group-by. |
| `flags_user_verdict_confidence_idx` | `(user_id, verdict, confidence_tier)` | Filter by confidence; hit-rate by confidence group-by; "Today's Top Plays" (high-confidence active). |
| `flags_user_verdict_window_idx` | `(user_id, verdict, conversion_window_days)` | **NEW.** Hit-rate broken down by conversion window (1/2/3 days). Founder-proposed index list was missing this. |
| `flags_user_flagged_date_idx` | `(user_id, flagged_date)` | Chronological listings, "log by day" views, trend windows filtered by flagged date. |
| `flags_user_verdict_date_idx` | `(user_id, verdict_date)` | **NEW.** Powers current-streak query (order by verdict_date DESC where verdict resolved) and 60/90-day rolling hit-rate sparkline. Founder list didn't have this and streak/trend queries would otherwise filesort. |
| `flags_verdict_close_sweep_idx` | `(verdict, window_closes_at)` | **NEW.** Global (not user-scoped) index for the nightly expiry sweep — even in Phase 1 (single owner) this scans efficiently, and it stays correct when Phase 2 opens flag authorship to more users. |

### Owning module
`app/Modules/Flags` — the `Flag` model, request/form classes, controllers, and the
nightly expiry job all live under this module. Any schema change request is filed here
and routed to Ingrid for DB-DESIGN.md amendment before migration lands.

### Tenancy
Phase 1 has a single owner; a subscriber's `user_id` will never appear in `flags.user_id`.
All queries **still** scope by `user_id = auth()->id()` in application code
(per-request scoping, not RLS) — this keeps the code Phase-2-ready when additional
authors might exist.

---

## 6. Data classification

| Column | Classification | Handling |
|---|---|---|
| `users.name`, `users.email` | PII | Standard app-layer access controls; do not log in plaintext. |
| `users.password` | Secret | Bcrypt, never logged. Breeze default. |
| `users.subscription_status`, `subscription_started_at` | Business-sensitive | Owner and support can read; subscribers only see their own. |
| `flags.*` | Owner-confidential IP | This is the founder's proprietary read history — the whole product's moat. Never expose in URLs, logs, or public feeds. Public aggregate metrics (hit-rate) are derived, never row-level. |

---

## 7. Retention & archival

Phase 1: **retain everything indefinitely.** The historical flag corpus is the product's
credibility asset (per SSOT: "a 90-day log showing your MLB HR flag hit rate at 27%…").
Deletion happens only on:
- Owner-initiated flag delete (hard delete — no soft-delete column in Phase 1 to keep
  SSOT clean).
- Account deletion (CASCADE removes all flags).

**12-month capacity note:** at a founder-realistic pace of ~10 flags/day, the `flags`
table reaches ~3,650 rows after year 1 and ~11,000 rows after year 3. This is trivial
for MySQL 8 — no partitioning, sharding, or archival is warranted in Phase 1 or Phase 2.

Revisit if row count crosses **100,000** or if a single query starts exceeding **50 ms**
on the primary dashboard index.

---

## 8. Migration order & Breeze compatibility

Draft migration files live in `docs/database/migrations-draft/` and are **not** yet in
`database/migrations/`. Backend-lead applies them in this order after Gate 5 sign-off:

1. Laravel Breeze default migrations (users, password_reset_tokens, sessions, etc.) —
   Breeze-generated timestamps (typically `2014_10_12_000000_create_users_table.php`).
2. `2026_09_07_000001_create_flags_table.php` — creates `flags` with FK to `users`.
3. `2026_09_07_000002_add_role_and_subscription_to_users_table.php` — adds role +
   subscription columns to the existing `users` table.

Order rationale: `flags.user_id` FK only needs `users(id)` to exist — it does not depend
on the new role/subscription columns. Splitting the users mutation into 000002 keeps
Breeze's original migration untouched (upgrade-safe) and makes the org-added surface
obvious to future auditors.

---

## 9. Migration rules (binding on every future change)

- **Expand → migrate → contract.** No destructive column change in one deploy.
- **Every migration has a working `down()`.** Reviewed by Ingrid; verified locally by
  the author before PR.
- **Destructive migrations never ride with code deploys.** They ship in a follow-up
  release after the code that depended on the old shape is gone.
- **Index changes to `flags`.** Any new query pattern that would filesort >1000 rows
  requires a covering index amendment to this doc first.

---

## 10. Open questions / Phase-2 notes

- **Soft delete?** Currently NO. If audit demand arises, add `deleted_at` and update
  every scoped query. Deferred until real requirement surfaces.
- **Multi-owner authoring.** If a partner/analyst is added, all queries already scope by
  `user_id`; new work is limited to a `users.timezone` column and TZ-aware `_date`
  computation.
- **Public leaderboard.** If aggregated hit-rate ever becomes a public marketing surface,
  add a read-through cache layer (Redis or Laravel cache), never a stats table. SSOT
  principle holds.
