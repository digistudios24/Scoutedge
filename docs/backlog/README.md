# Backlog — The Scouting Log

**Owner:** Olivia (program-manager).

## What lives here

One file per phase, e.g. `PHASE-1-TASKS.md`, `PHASE-2-TASKS.md`. Each task carries
a stable `TASK-nnn` id, owner agent, dependencies, acceptance criteria (mapped to
SSOT `BR-nnn` where applicable), size (S/M/L), and the mockup it maps to.

The **next phase's backlog is not written until the prior phase closes.** This
prevents speculative tasks anchored to specs that may still shift.

## Workflow

1. **Creation.** Tasks are created by product-manager (Marcus) from feature specs
   OR by program-manager (Olivia) from an approved epic. A task without a citable
   contract (SSOT rule, ADR, or feature spec) is bounced upstream — it is not
   created.
2. **Ready-check (Gate 11).** engineering-manager (Rafael) reviews each task
   before a builder can pick it up: dependencies satisfied, ACs testable,
   contracts cited, size realistic, owner agent appropriate. Tasks failing
   ready-check stay in the backlog with a `NOT READY — <reason>` note.
3. **Dispatch.** Once ready, the dispatcher (the founder-facing session) delegates
   by owner agent name using the citations already in the task file.
4. **Completion.** When a task ships, its heading gets a ` — DONE (YYYY-MM-DD, <pr/commit>)`
   suffix and the completion is folded into `STATUS.md` the same session. Do not
   delete finished tasks — they are the audit trail.

## Files

- `PHASE-1-TASKS.md` — auth + flag logging system.
- Later: `PHASE-2-TASKS.md`, `PHASE-3-TASKS.md`.
