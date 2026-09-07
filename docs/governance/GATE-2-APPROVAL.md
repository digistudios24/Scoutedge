# Gate 2 — BRD Approval Memo

- Project: The Scouting Log (UI wordmark: ScoutEdge)
- Gate: 2 (BRD approval), with spot-check of Gate 1 (Discovery)
- Reviewer: Elena — Head of Product
- Date: 2026-09-07
- Docs reviewed: `docs/brd/BRD.md`, `docs/ssot/SSOT.md`, `docs/glossary/GLOSSARY.md`

## Verdict: APPROVED WITH CONDITIONS

The BRD captures the WHY cleanly (problem, target user, monetization
rationale). The SSOT's business rules are numbered and testable, and the
glossary covers the domain. Approval is conditional on the fixes below —
Priya to apply before Gate 3 (SSOT ratification by CTO).

## Required changes

1. **SSOT §3, lines 57-60 (Phase 3)** and **SSOT §6, lines 145-147
   (Phase 3 success)** — Phase 3 (public credibility surface) must be
   collapsed into Phase 2 per founder decision. The subscriber gate and
   the public rolling hit-rate page ship as one product surface. Remove
   the standalone Phase 3 section; move the "public hit-rate page renders
   same numbers as owner Stats" criterion into Phase 2 success.
2. **SSOT §4 BR-012, lines 106-110 (Pick Card composition)** — make the
   overflow rule explicit: "when more than three high-confidence flags
   are filed on the same day, the three with the earliest filing
   timestamps are carded; ties broken by insertion order." Currently
   implicit via "ordered by filing time ascending."
3. **SSOT §4 BR-005, lines 84-87 (Verdict states)** — add: "Verdict
   corrections are audited at the database level via `updated_at` only in
   v1; no in-app audit log is exposed to the owner or subscribers."
4. **SSOT §4 BR-010, lines 100-102 (Owner provisioning)** — add: "Any
   `/register` or public sign-up route present in the framework is
   feature-flagged OFF at Phase 1 launch and enabled only when Phase 2
   ships. Absence of a sign-up UI is not sufficient — the route must not
   respond."
5. **BRD §3, lines 40-42 (Business rationale)** — remove the stack
   specifics (Laravel 12 + Livewire + MySQL 8 + Hostinger). BRD states
   business rules; stack selection belongs to the architect via ADR
   (per this SSOT's own change discipline). Restate as a cost target:
   "infrastructure cost below the price of one paying subscriber;
   break-even at one paying user."

## Founder decisions recorded (Wave 1 sync, 2026-09-07)

1. Phase 3 (public hit-rate page) is collapsed into Phase 2 — one
   product surface, one gate.
2. Pick-card tiebreak when >3 high-confidence flags on a single day:
   **earliest filed wins**.
3. Verdict-correction audit visibility for v1: **database `updated_at`
   only**, no user-facing audit log.
4. Public `/register` at Phase 1 launch: **feature-flagged OFF** until
   Phase 2. Phase 1 is founder-only via artisan command.

On satisfaction of the five required changes above, BRD is approved and
SSOT is Gate-3-ready for CTO ratification.

Signed,
**Elena — Head of Product**
