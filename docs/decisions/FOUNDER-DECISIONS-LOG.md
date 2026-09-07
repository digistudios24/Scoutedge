# Founder Decisions Log — The Scouting Log

**Purpose.** This is the authoritative record of every decision the founder (Daniel) has made during Phase 0. If any other doc contradicts an entry here, this log wins and the other doc gets updated. Newest entries at the top.

**Owner.** Daniel (founder). Amendments require Daniel's explicit "approved" in a session or PR comment.

---

## 2026-09-07 — Wave 1 Ratification Package

### Product decisions (from Priya's Wave 1 open questions)

| ID | Decision | Rationale |
|---|---|---|
| **P1** | Owner timezone = `APP_TIMEZONE='America/New_York'`. **Fixed at the app level, no `users.timezone` column in Phase 1.** | Phase 1 has exactly one owner (Daniel, East Coast). A per-user timezone column is Phase 2+ when it actually matters. |
| **P2** | Verdict-correction audit visibility in v1 = **DB-level only** (`updated_at`). No visible audit log UI. | Single-owner Phase 1 — audit UI is work for a use case that doesn't exist yet. |
| **P3** | **Phase 3 (public hit-rate marketing page) collapses into Phase 2.** The subscriber gate and the public hit-rate page share the same product surface. | Simpler phasing; the hit-rate is the sales tool for the gate. |
| **P4** | Pick-Card tiebreak (when > 3 high-confidence flags on the same day) = **earliest filed wins**. | Deterministic; "first read stays freshest" matches founder's observational method. |

### Security decisions (from Aisha's Wave 1 open questions)

| ID | Decision | Rationale |
|---|---|---|
| **S1** | Public `/register` is **feature-flagged OFF** in Phase 1 via `INVITE_CODE_REQUIRED=true` env var. Password reset still works for existing users. | Phase 1 is just Daniel. Shrinking attack surface until subscribers exist. |
| **S2** | HIBP breach check on registration = **deferred to Phase 2**. | Low value with zero real users right now; add before subscribers can register. |
| **S3** | `auth_events` and `webhook_events` retention = **1 year**. | Long enough to reconstruct incidents; short enough to keep MySQL small on Hostinger shared plan. |

### Ops decisions (from Jonas's Wave 1 open questions)

| ID | Decision | Status |
|---|---|---|
| **J1** | SSH access on Hostinger — need Daniel's confirmation + username + host. | **PENDING — Daniel to provide.** |
| **J2** | Production domain — recommendation is `scout.digistudio24.com` (subdomain of the existing site). | **PENDING — Daniel to confirm subdomain vs new domain.** |
| **J3** | PHP version + cron limit on current Hostinger plan — need Daniel to check hPanel. | **PENDING — Daniel to verify PHP 8.3+ and cron slots ≥ 2.** |
| **J4** | Rename `Scout app/` → `scouting-log/` locally. GitHub repo = `Daniel01315/scouting-log`, private. | **APPROVED. Executing in Wave 2 close-out.** |

---

## 2026-09-07 — Cross-doc conflict resolutions (from Wave 1 sync)

### C1 — Timezone model unified

- **Decision:** Phase 1 uses a **single fixed** `APP_TIMEZONE='America/New_York'`. No `users.timezone` column exists in Phase 1. Ingrid's DB-DESIGN.md is authoritative on this.
- **Docs to reconcile:**
  - `docs/ssot/SSOT.md` **BR-013** — must remove "owner-editable in settings" (settings UI does not exist Phase 1).
  - `docs/architecture/ARCHITECTURE.md` §"Time zone" (line ~113) — must remove `users.timezone` column reference; align with fixed APP_TIMEZONE model.
  - `docs/architecture/ARCHITECTURE.md` risk R5 — reword to reflect the simpler model.
  - `docs/deployment/HOSTINGER-DEPLOY.md` — `.env` template updated from `America/Toronto` to `America/New_York`. (**Done 2026-09-07.**)
- **Future:** If we ever get a non-East-Coast owner or a per-subscriber "your local hit-rate" feature, add `users.timezone VARCHAR(64) NULL` and route date computations through Carbon's `Carbon::now($user->timezone ?? config('app.timezone'))`. This is documented in `DB-DESIGN.md §2`.

### C2 — Role storage: DB uses `role` enum, security docs use `is_owner` boolean

- **Decision:** The database schema (Ingrid) uses `role ENUM('owner','subscriber')`. This is authoritative — it's what the migration creates.
- Aisha's security docs (THREAT-MODEL, PERMISSION-MATRIX, HARDENING-CHECKLIST, OWNER-MGMT) reference `is_owner` boolean. This is a **semantic reference**, not a schema instruction. The two representations are equivalent:
  - `is_owner = 1` ⟺ `role = 'owner'`
  - `is_owner = 0` ⟺ `role = 'subscriber'`
- **How the backend team applies this:**
  - The Eloquent `User` model exposes a `getIsOwnerAttribute()` accessor returning `$this->role === 'owner'` so security-doc code snippets like `$user->is_owner` still work.
  - `$fillable` excludes both `role` and `subscription_status` — matches Aisha's mass-assignment protection.
  - Middleware checks written by Aisha (`$user->is_owner === true`) work via the accessor.
- **No rewrite of Aisha's docs required.** This mapping is enough.

### C3 — Design README (React/Supabase/Vercel citation)

- **Decision:** The design bundle README still references "React + Tailwind + Supabase per SSOT" (lines 13, 21, 330). This is stale. Stack is authoritatively **Laravel 12 + Livewire + MySQL + Hostinger** per **ADR-001**.
- **Action:** Design README gets a top-of-file "SUPERSEDED BY ADR-001" callout so no future agent / dev is misled. The rest of the design content (tokens, screen specs, interactions) remains valid — only the stack citation is being marked.
- **Status:** Pending execution in Wave 2 close-out.

---

## Amendment procedure

To change a decision here:
1. Get Daniel's explicit approval in the session (or a signed PR comment).
2. Update this file with a new dated entry at the top; do NOT delete the old entry — strike it through instead so the reasoning history stays intact.
3. Propagate the change to affected docs.
4. Note the propagation status in the new entry.
