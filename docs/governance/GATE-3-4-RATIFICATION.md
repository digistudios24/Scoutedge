# Gate 3 & Gate 4 Ratification — The Scouting Log (ScoutEdge)

**Verifier:** Victor (CTO) | **Date:** 2026-09-07
**Scope:** SSOT ratification (Gate 3) and Architecture + DB Design ratification (Gate 4)
**Docs read:** SSOT.md, ARCHITECTURE.md, ADR-001/002/003, DB-DESIGN.md, QUERY-PATTERNS.md,
migrations-draft/*.php, THREAT-MODEL.md, PERMISSION-MATRIX.md (skim), COMPONENT-ARCHITECTURE.md (skim).

---

## Verdicts

- **Gate 3 (SSOT): CONDITIONAL** — one binding change, listed below.
- **Gate 4 (Architecture + DB): CONDITIONAL** — two binding changes, listed below.

The docs are strong: business rules are testable, non-goals block scope creep, ADR-003
is correctly enforced at the storage layer (no stats table, no verdict history in
`flags`), and QUERY-PATTERNS.md proves every dashboard query maps to a stated index.

## Required changes (numbered, file:line)

1. **SSOT.md:112 — BR-013 timezone rule.** Change from
   "owner's configured timezone (default: America/New_York; owner-editable in settings)"
   to: "Phase 1: fixed `APP_TIMEZONE='America/New_York'`. Per-user timezone column is
   a Phase 2+ additive migration (see DB-DESIGN §2)."
   Owner: Priya. Blocks Gate 3.

2. **ARCHITECTURE.md:113 — "Time zone" bullet in §5.** Change from
   "read from `users.timezone` (default `America/New_York`, editable in settings)"
   to align with DB-DESIGN §2: single `APP_TIMEZONE` in Phase 1; `users.timezone` is
   a Phase 2+ additive column, not present in the initial migration.
   Owner: Sophia. Blocks Gate 4.

3. **THREAT-MODEL.md:67 — §2 Repudiation row.** Remove the `flag_verdicts` immutable
   append-only log. This is a verdict-history table and directly violates ADR-003
   (flags are authoritative; verdicts field-update the flag row). Replace the
   mitigation with: "Owner may edit a flag's verdict; audit demand deferred to Phase
   2+ per ADR-003 revisit trigger." `auth_events` and `webhook_events` audit tables
   remain permitted (they are not stats or verdict history).
   Owner: Aisha. Blocks Gate 4.

No other blockers. Draft migrations (`2026_09_07_000001`, `_000002`) match DB-DESIGN
§5 and §8 and pass on inspection.

## Locked technical decisions (Wave 1 sync — recorded here for the record)

1. **Timezone (Phase 1):** `APP_TIMEZONE='America/New_York'`. Single owner, US-Eastern
   anchor. Per-user `users.timezone` column deferred to Phase 2+ as an additive,
   non-breaking migration. Authoritative treatment in DB-DESIGN §2.
2. **Role storage:** `role ENUM('owner','subscriber')` on `users` (per DB-DESIGN §4)
   is authoritative. Aisha's threat model text uses `is_owner` boolean as a semantic
   shorthand; backend-lead will find-and-replace during implementation. **Aisha is
   NOT required to rewrite THREAT-MODEL.md for this alone** — the semantics match.
3. **No staging environment (Phase 1).** Solo developer; deploy = prod. Rollback
   story owned by Jonas in HOSTINGER-DEPLOY.md (Git revert + `migrate:rollback`).
4. **ADR-003 (SSoT derivation) is non-negotiable.** Flags authoritative. Verdicts
   are field updates. Stats computed live. No `stats_cache`, no materialized view,
   no `verdict_history` / `flag_events` log, no `Cache::remember` on stats. Any PR
   that adds one is refused at review on ADR-003 alone.

## Risks I (Victor) accept for Phase 1

- **No staging.** Every deploy is prod. Mitigated by tiny scope, `migrate --force`
  discipline, and Jonas's rollback runbook. Reassess at Phase 2 launch.
- **Cron granularity 60 s.** Expiries lag up to a minute; UI derives "closes tonight"
  from `expires_at`, not `verdict='expired'`. Acceptable (ADR-002 R2).
- **Database queue on shared MySQL.** Worker restarts every minute; jobs must be
  idempotent. Enforced by Ingrid's unique-key rule on job-produced rows.
- **Bus factor 1.** Solo builder. Mitigated by documentation-first culture and each
  module owning a written public interface (ARCHITECTURE §3).
- **Live stats query cost.** 4–6 aggregates per Stats render. Budgeted at 300 ms p95
  via composite indexes in DB-DESIGN §5; Grace's performance test at Gate 15 is the
  tripwire that re-opens ADR-003.
- **No WebSocket / push.** Livewire `wire:poll.30s` is the ceiling of "reactive" for
  Phase 1–2. Reassess only if the product demands live game feeds.

## Re-ratification path

Owners apply the three numbered changes above and reply "ready." I re-verify only
those changed sections and stamp full RATIFIED status in a follow-up entry to
`GATE-LOG.md`. No further doc review needed on unchanged sections.

---

Signed,
**Victor — CTO**
