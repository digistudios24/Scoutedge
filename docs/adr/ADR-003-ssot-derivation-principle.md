# ADR-003 — SSOT derivation: flags authoritative, stats always live-derived

Owner: chief-architect (Sophia) | Status: accepted
Date: 2026-09-07 | Deciders: founder (Daniel), chief-architect (Sophia), data-architect (Ingrid)

## Context

ScoutEdge's product promise is a single number that a subscriber can trust: the
hit rate on the Personal Stats page (Phase 2 makes this the front door of the
paid pick card). That number is the product. If it is ever wrong — even for a
few minutes — the trust that justifies a subscription is gone. There is no
customer-support message that fixes a stat that quietly drifted from the raw
data behind it.

Two anti-patterns are already visible in early planning discussions:

1. A `stats_cache` table refreshed by a nightly job, so the front page renders fast.
2. A `verdict_history` table that records each Hit/Miss tap as its own row, in addition to updating the flag.

Both are common, both are defensible in isolation, and both are wrong for this
system.

## Options considered

| Option | Pros | Cons | Cost/risk |
|---|---|---|---|
| **A (chosen) — Flags are the single source of truth. Verdicts mutate the flag row in place. Stats are computed live from raw flags on every request, with no cache** | One authoritative row per flag; hit rate can never disagree with the underlying data; subscribers see numbers that reconcile against a live SQL query anyone can inspect; simplest possible model | Every stats page render runs 4–6 aggregate queries against `flags`; needs proper indexes; must be monitored | Low at Phase 1 volumes; revisit trigger below |
| B — Introduce a `stats_cache` table refreshed by a scheduled job (nightly or every N minutes) | Fastest render; cheap on the DB | Cache and truth drift silently if a job fails; a subscriber may see yesterday's number as "today's edge"; introduces a bug class (invalidation) that has no visible symptom | Fatal to the trust that IS the product |
| C — Introduce a `verdict_history` table (append-only log of each Hit/Miss tap) alongside the mutating flag row | Full audit of who tapped what and when; supports undo | Doubles write paths; opens a class of bugs where the flag says Hit but the log says Miss; needs its own consistency guarantees; solves a problem we do not have (no multi-user editing in Phase 1) | Complexity without a matched requirement |
| D — Materialized view on `flags` refreshed on write | Fast reads; refresh is transactional in some engines | MySQL 8 has no materialized views; would require simulating them with triggers + a table — that is option B with extra machinery | Not viable on MySQL |

## Decision

The `flags` table is the sole source of truth for everything the product displays.
Verdicts (Hit / Miss) update the same flag row (`status`, `decided_at`, optionally
`verdict_notes`). Every stat on the Personal Stats page and the Phase 2 pick card
is computed live, at request time, by a query against `flags` scoped to the
requester's window (30/60/90 days). No `stats_cache` table. No materialised
view. No `verdict_history` table for Phase 1.

## Consequences

- **Positive — subscriber trust.** The number a subscriber sees can always be reconciled against a `SELECT ... FROM flags` that any auditor can run. There is no "the cache was stale" defense because there is no cache. This is the property that makes the paid product defensible.
- **Positive — auditability.** One row per flag. Verdicts, timestamps, and observations are on that row. A dispute is resolvable by reading a single row.
- **Positive — no drift bug class.** The category of bug "the stored aggregate doesn't match the raw data" cannot exist, because there is no stored aggregate.
- **Positive — simpler code.** `StatsService` is pure read; no invalidation, no warm-up, no race conditions with the write path.
- **Negative / accepted trade-offs — every stats render costs 4–6 aggregate queries.** Mitigated by (a) composite index `(user_id, decided_at)` and `(user_id, sport, decided_at)` from the initial migration, and (b) the fact that Phase 1 has one user and Phase 2 subscribers see a curated pick-card projection with the same properties, not the raw personal stats page.
- **Negative / accepted trade-offs — no undo of a mis-tapped verdict beyond re-editing the flag.** Acceptable in Phase 1; if subscribers ever get write access (they do not, in Phase 2 as currently scoped), revisit.
- **Explicitly ruled out for Phase 1:**
  - A `stats_cache` / `hit_rate_snapshots` / `daily_stats` table.
  - A materialised view or trigger-maintained aggregate table on `flags`.
  - A `verdict_history` / `flag_events` append-only log.
  - Application-level caching of stats via `Cache::remember(...)` on stats queries.
- **Follow-up tasks created:** data-architect designs `flags` indexes to make the live queries fit inside p95 budget; performance-engineer adds a Pest performance test that fails if any stats query exceeds 300 ms at 10k rows.

## Revisit trigger

Re-open this ADR when **any one** of the following measurable conditions is true:

- p95 of `StatsService::forRange(90)` exceeds **300 ms** on production data (evidence: performance-engineer's synthetic 10k-row test or a real APM percentile).
- The `flags` table exceeds **~1 million rows** for a single user (would require Phase 2 to open logging to subscribers, which is not currently scoped).
- Product introduces a stat that genuinely cannot be derived from `flags` (e.g. an external market-consensus number). At that point the new source becomes authoritative for its own field; the flags-authoritative rule still holds for the ScoutEdge-owned numbers.
- We introduce multi-user write access to the same flag (currently impossible; would require a real history table).

Until one of those triggers fires, any PR that adds an aggregate table, a stats
cache, or a verdict-history table is refused at review on this ADR alone.
