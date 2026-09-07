# The Scouting Log — Business Requirements Document (BRD)

- Project: The Scouting Log (UI wordmark: ScoutEdge)
- Author: Priya (Business Analyst) · Owner: Head of Product
- Status: DRAFT — Gate 2 candidate · Version 0.1 · Date 2026-09-07
- Companion: `docs/ssot/SSOT.md`, `docs/glossary/GLOSSARY.md`

## 1. Problem statement

Bettors who develop pattern recognition from watching games have no systematic
way to record, validate, or improve that skill. Existing tools start from
statistics (ERA, exit velocity, sportsbook baselines) and cannot capture the
observational read. Without a written log:

1. Hindsight bias erases losses and inflates wins.
2. Conversion **lag** (a flag hitting one to three days later) is invisible.
3. No honest hit rate exists to distinguish real edge from variance, and so
   nothing a paying audience can trust.

## 2. Target user

**Primary (Phase 1):** the founder — a solo bettor with a self-claimed
observational edge, watching games daily, needing a discipline instrument that
captures the prediction before the outcome is known.

**Secondary (Phase 2+):** paying Whop subscribers wanting a small, curated
daily pick card from an operator with a public, documented hit rate. A
credibility-first audience: they buy the honesty of the number, not pick volume.

Out of persona: casual social bettors, fantasy players, arbitrage seekers,
live-odds users.

## 3. Business rationale

- **The founder's edge is unproven until logged.** First business value is
  internal: a truthful hit-rate figure that validates the method (enabling
  monetization) or falsifies it (preventing wasted channel spend).
- **A logged hit rate is a sellable artifact.** In a picks market dominated by
  unverifiable claims, a live decided-flag counter is a cheap differentiator.
- **Infrastructure is deliberately cheap.** The chosen operational model keeps
  monthly infra cost below the price of one Whop subscriber; break-even is one
  paying user. Stack specifics live in ADR-001 (chief-architect's decision) —
  the BRD does not mandate technology.

## 4. Market context

The paid-picks market on Whop is crowded and low-trust: many sellers claim
edge, few publish falsifiable data. Competitors are either stats-derived
(contradicting the founder's method) or claim-based (no evidence). The wedge is
a public, real-time hit-rate figure produced by the owner's own tool. Because
subscribers see a small daily pick card rather than a firehose, the product
also side-steps "pick spam" fatigue that erodes retention elsewhere.

## 5. Solution outline

Three-screen mobile-first web app (Phase 1) plus a subscriber pick-card view
(Phase 2+). See SSOT §3 (phases) and §5 (entities). Where BRD and SSOT appear
to differ, SSOT wins.

## 6. Monetization model

Subscription only, entirely through Whop (Stripe underneath). The app never
touches money (SSOT BR-015).

- **Free tier (Phase 2):** public rolling hit rate + one-line daily recap.
  Proof for conversion, not a product.
- **Paid — VIP, $29/mo at launch.** Today's pick card, full scouting note per
  pick, hit-rate breakdown by sport and confidence.
- **Price ladder:** raise to $49/mo once >= 20 subscribers and >= 60 days of
  decided flags. A $79 combined tier is reserved for the future; out of scope.

### Revenue targets

- **Month 1** (Oct 22 – Nov 21, 2026): 25 × $29 = **$725 MRR**.
- **Month 2:** 40 × $29 = **$1,160 MRR**.
- **Month 3:** 30 × $49 = **$1,470 MRR** (post price raise; churn accepted).
- **Break-even:** ~8 subscribers cover Hostinger + Whop fees.

Sportsbook / Kalshi affiliate links live outside the app and are not tracked
as product metrics.

## 7. Requirements (business-level)

Detailed acceptance criteria live in per-feature specs (FEAT-*) and reference
the numbered rules in SSOT §4. The BRD asserts the following business
requirements; each maps to one or more `BR-nnn`.

- **REQ-01 — Sub-30-second logging.** The owner must be able to file a complete
  flag in under 30 seconds on mobile (SSOT §6 Phase-1 success).
- **REQ-02 — Truthful hit rate.** The Stats page reports numbers derived only
  from decided flags in the current range, computed live (SSOT BR-002).
- **REQ-03 — Complete verdict coverage.** Every filed flag reaches a terminal
  state (hit / miss / expired). No silent orphans (SSOT BR-005, BR-006).
- **REQ-04 — Fixed tier and window vocabulary.** Confidence and window values
  never expand outside the fixed enums (SSOT BR-003, BR-004).
- **REQ-05 — Owner-only in v1.** No self-service sign-up path exists until
  Phase 2 (SSOT BR-010).
- **REQ-06 — Read-only subscriber surface.** Subscribers see the pick card and
  public hit rate; nothing else (SSOT BR-011, BR-012).
- **REQ-07 — No payment data in-app.** Card details, bank details, and
  Stripe/Whop secrets are never in application data paths (SSOT BR-015).

## 8. Risks (grouped per founder's SSoT)

### High

- **The data may show no edge.** If 60 days of complete logging returns a hit
  rate at or below the sportsbook's baseline for the same market, the method
  has no mathematical edge. The product's honesty forces this outcome visible.
  Mitigation: proceed regardless — producing this truth cheaply is the point.
- **Parlay math is brutal.** Sportsbook hold on parlays averages ~19.7%; the
  app changes no house edge. Mitigation: the app makes no bet-sizing claim.

### Medium

- **Crowded picks market.** The Whop picks category is saturated. Mitigation:
  the observation method and the public hit rate are the differentiators;
  reaching Month-1 targets requires organic content work outside the app.
- **Logging discipline breaks down.** Selective logging (only wins) destroys
  the product. Mitigation: sub-30-second UX (REQ-01) and auto-expiry (BR-006).

### Low

- **App-store gambling policy.** Framing as a personal scouting tracker is
  accurate; no native app store submission in v1 (mobile web only).
- **Vendor risk (Whop / Hostinger).** Both replaceable; app owns no payment
  data and the schema is small.

## 9. Out of scope

Stack details, DB schema, deployment, UI copy — owned by other agents. This
BRD authorizes no work outside the phases in SSOT §3.
