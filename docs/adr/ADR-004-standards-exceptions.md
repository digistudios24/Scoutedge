# ADR-004 — Phase 1 Standards Exceptions

- **Status:** Accepted
- **Date:** 2026-09-07
- **Deciders:** Victor (CTO), Aisha (Security Lead), Daniel (Founder)
- **Consulted:** Amara (Governance & Compliance Officer)

## Context

The 2026-09-07 standards-compliance sweep (`docs/governance/STANDARDS-SWEEP.md`)
flagged several deviations from Digistudios24's binding standards
(`ENGINEERING-STANDARDS`, `SECURITY-STANDARDS`, `DOCUMENTATION-STANDARDS`,
`DEPLOYMENT-STANDARDS`). The blocking issues were fixed inline during Wave 2
close-out. This ADR records the remaining deviations that are being
**consciously deferred** based on Phase 1 scope (single owner, no subscribers,
no revenue) so nothing accidentally becomes permanent.

## Decision

The following standards exceptions are accepted for Phase 1 (owner-only,
pre-launch). Each has an explicit promotion trigger that turns it back into a
required backlog item.

### E1 — MFA on owner login

- **Deviation:** `SECURITY-STANDARDS` baseline #2 requires TOTP/WebAuthn MFA on
  any account with write access to production data. The owner account will
  ship with password-only auth in Phase 1.
- **Justification:** Phase 1 has exactly one account (Daniel's). Attack surface
  is credential stuffing against a single email known only to Daniel. Password
  rules (min 12 chars; HIBP check added in Phase 2) plus rate limiting on
  `/login` are sufficient for the single-account case.
- **Promotion trigger:** Enable TOTP the day Whop is wired in (Phase 3 —
  payment automation). At that point subscriber accounts exist and MFA is a
  real product signal, not overhead.
- **Owner:** security-lead + backend-lead.

### E2 — Documentation header retrofit deferred for 17 Wave 1 docs

- **Deviation:** `DOCUMENTATION-STANDARDS.md` requires every governed doc to
  carry a header with `Owner | Status | Version | Last updated | Approved by`.
  `ARCHITECTURE.md` and the three original ADRs are conformant; the other 17
  Wave 1 docs are not.
- **Justification:** Retrofitting 17 files during Phase 0 close-out would
  consume time better spent on Phase 1 code. Docs are single-author,
  cross-referenced by file path, and read-in-full by every relevant agent, so
  the missing header causes no immediate friction. This is a paperwork
  deviation, not a substance deviation.
- **Promotion trigger:** `technical-writer` (Clara) runs a batch header
  application pass before Gate 11 for the first Phase 1 task group.
- **Owner:** technical-writer.

### E3 — No staging environment in Phase 1

- **Deviation:** `DEPLOYMENT-STANDARDS.md` recommends a pre-production
  environment mirroring production. ScoutEdge Phase 1 deploys directly to
  Hostinger production.
- **Justification:** Solo developer; low deploy frequency (< 1/day expected);
  Hostinger shared hosting doesn't provision ephemeral environments cheaply. A
  rock-solid rollback story (`HOSTINGER-DEPLOY.md` §8) plus `php artisan down`
  compensates.
- **Promotion trigger:** ANY of — sustained > 5 deploys/week; a subscriber-
  visible regression ships to production; move from shared hosting to a VPS.
  At that point, adopt the DigitalOcean droplet + Terraform pattern matching
  `digistudios24-website` ADR-004.
- **Owner:** devops-lead + sre.

### E4 — `TEST-STRATEGY.md` not yet written

- **Deviation:** `DOCUMENTATION-STANDARDS.md` requires a per-project test
  strategy doc.
- **Justification:** Test strategy is meaningful once code exists. Phase 0 has
  zero application code; writing the strategy would be speculative and would
  need to be rewritten as soon as `FlagService` lands.
- **Promotion trigger:** `qa-lead` (Hannah) writes `docs/testing/TEST-STRATEGY.md`
  as the first Phase 1 task in Wave 3, BEFORE any Pest test is written.
- **Owner:** qa-lead.

## Consequences

- These exceptions are **time-boxed** — each has a written promotion trigger.
  If a trigger fires and the corresponding fix does not follow, `governance-officer`
  (Amara) may block subsequent gates.
- **No new exception may be added without a new ADR** (or an amendment to this
  one). Quiet drift from standards is not permitted.
- This ADR is revisited at every gate review through Gate 14 to check whether
  any trigger has fired.

## Alternatives considered

- **Fix everything now.** Would delay Phase 1 code by ~1 day and produce docs
  that will be rewritten as code lands (test strategy) or that solve problems
  Phase 1 does not have (MFA on a single-user account). Rejected as
  over-engineering.
- **Amend the standards to remove these rules.** Rejected. The standards are
  correct for the median project; exceptions belong in ADRs, not in the
  baseline.
- **Ship without recording the exceptions.** Rejected. Undocumented deviation
  is how standards die.
