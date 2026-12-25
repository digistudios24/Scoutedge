# The Scouting Log — Single Source of Truth (SSOT)

- Project: The Scouting Log (UI wordmark: **ScoutEdge**)
- Owner: Daniel (founder, sole owner-user in Phase 1)
- Author: Priya (Business Analyst)
- Status: RATIFIED — Gate 2 approved (Elena, 5 conditions applied), Gate 3 ratified (Victor, 1 condition applied) on 2026-09-07
- Version: 0.1 · Date: 2026-09-07

This document is law. Change the SSOT first (through Head of Product), then
the code.

---

## 1. What the product is

The Scouting Log is a personal sports scouting instrument. The owner watches games
daily, files a **flag** on any player he judges to be "due" based on direct
observation (not stats), sets a **conversion window** of 1, 2, or 3 days, and later
records a **verdict** of `hit` or `miss`. Flags left undecided past their window
become `expired`. A live **stats** page computes an honest hit rate from decided
flags — that number is the product.

Phase 2 opens a read-only **pick card** to paying **subscribers** on Whop, built
from the owner's high-confidence flags for the current day.

## 2. What the product is not (non-goals)

- **Not a fantasy / DFS app.** No line-ups, salaries, contests, optimizer.
- **Not a live-odds or sportsbook tool.** No odds ingest, no bet placement, no
  bankroll tracking in v1.
- **Not a real-money handler.** Payments live outside the app (Whop / Stripe);
  the app never touches card data or moves funds.
- **Not a social network.** No follows, likes, comments, DMs, or feeds.
- **Not multi-tenant SaaS.** One owner (Daniel); subscribers are read-only
  viewers, not tenants.
- **Not a stats-import tool.** No auto-ingest of box scores in v1; verdicts are
  entered by the owner.
- **Not a light-mode product in v1.** Dark theme is the only theme.

## 3. Phases

The build ships in gated phases. A later phase never starts until the previous
phase's success criteria (Section 6) are met and ratified.

### Phase 1 — Owner-only tracking (v1)
Single-user app used by Daniel. Screens: **Daily Flag Log**, **Active Flags**,
**Personal Stats**. Owner account is created manually via an artisan command; no
public sign-up exists. Verdicts are entered by hand.

### Phase 2 — Subscriber pick-card gate + public credibility surface (v2)
Adds the **subscriber** role and a read-only **Today's Card** view of the owner's
high-confidence flags for the current day. Subscribers see the card and the
owner's aggregate hit rate; they cannot file flags, see other subscribers, or
edit anything. Access is gated by Whop entitlement; auth handoff details are
architecture's decision. Ships alongside a **public, read-only hit-rate page**
showing rolling hit rate for the last 30/60/90 days (proof for Whop sign-ups;
no PII, no flag detail). These share the same product surface and the same
gate.

### Phase 3 — Payment automation (Whop + Stripe)
Automates subscriber provisioning/de-provisioning via Whop webhooks. The app
still never processes payments — it only receives entitlement events.

(Previous 4-phase plan collapsed to 3 phases per founder decision 2026-09-07.
The former standalone "Phase 3 — Public credibility surface" is now bundled
into Phase 2. See `docs/decisions/FOUNDER-DECISIONS-LOG.md` #P3.)

## 4. Business rules

Rules are numbered `BR-nnn` and are testable (input → condition → outcome).

- **BR-001 — Flags are authoritative (the SSoT rule).** A flag row is the single
  authoritative record of an observation. The verdict is a **field update on the
  same row**, never a new row and never a child record. There is no separate
  "verdict" table. Deleting a flag deletes its verdict.
- **BR-002 — Stats are computed, never stored.** Hit rate, streaks, breakdowns,
  and trend series are computed live from the flags table on every read. No
  materialized stats table, no cached aggregates, no denormalized counters in
  v1. Slow queries are fixed with indexes or views, not stored aggregates.
- **BR-003 — Confidence tiers are fixed** (amended 2026-09-11). Exactly three:
  `high`, `medium`, `watch`. Colors are green / amber / slate respectively and are
  identical across every screen. Introducing a fourth tier is a SSOT change, not
  a config change. **Tier is derived mechanically from `factors_aligned` /
  `factors_total`** (BR-018), NOT set by gut feel: `watch` = ≤ 2 factors align;
  `medium` = 3 to (total − 1) align; `high` = ALL factors align (== total).
- **BR-004 — Conversion window is fixed** (amended 2026-09-11). Exactly **two**
  integer values: `1`, `2` (days). The 3-day option was dropped because a 3-day
  window lets the reader forget the flag before the outcome arrives; 24-48h keeps
  data honest. Existing 3-day flags were migrated down to 2-day.
- **BR-005 — Verdict states.** A flag's `verdict` is `null` while active, and
  becomes exactly one of `hit`, `miss`, or `expired`. Once set, it can be
  changed by the owner (correction), but a flag with a non-null verdict never
  returns to active. Verdict-correction audit is **DB-level only** in Phase 1
  — the flag row's `updated_at` timestamp is the audit anchor. No visible audit
  log UI, and no separate `flag_verdicts` / `verdict_history` table (that would
  violate BR-001 and ADR-003). See FOUNDER-DECISIONS-LOG.md #P2.
- **BR-006 — Expiry is deterministic.** A flag expires at end-of-day
  (owner-local timezone) on `filed_date + window` days when the verdict is still
  null. Expiry is applied on read (computed) and materialized by a nightly job;
  the two must always agree.
- **BR-007 — Observation note limit.** The observation text is capped at 200
  characters. The UI shows a live counter (amber at 90%, red at 100%). The
  server rejects longer submissions.
- **BR-008 — Required fields to file a flag** (amended 2026-09-11). `sport`,
  `player_name`, `team`, `window`, `observation_note`, `odds_at_flag`. The
  observation is now required — without a written "why" the flag has no
  post-hoc educational value. Sport-specific factor toggles (BR-017) are
  captured but not individually required; the total `factors_aligned` drives
  the tier per BR-003 amended. `odds_at_close` is optional at flag time (captured
  later, at game start).
- **BR-016 — Odds tracking** (added 2026-09-11). Every flag captures
  `odds_at_flag` (American odds integer at the moment of filing, required).
  `odds_at_close` captures the American odds at game start (optional, filled in
  later). The CLV delta (odds_at_flag − odds_at_close) is the strongest single
  proof the read was ahead of the market, and averages across decided flags
  become a headline stat on the PersonalStats page.
- **BR-017 — Sport-specific factor snapshot** (added 2026-09-11). Every flag
  carries a `sport_data` JSON payload capturing the boolean factor state for
  its sport at flag time: MLB → 8 factors (platoon_advantage,
  pitcher_fb_rate_favorable, pitcher_hr9_favorable, bullpen_favorable,
  park_hr_factor_favorable, wind_out, temperature_favorable,
  matchup_notes_favorable); NBA → 5 factors; NFL → 4 factors. The exact key set
  is in `app/Livewire/FlagLog.php::factorKeys()`. Changing the set is a SSOT
  amendment.
- **BR-018 — Mechanical confidence tier from factor count** (added 2026-09-11).
  The `factors_aligned` and `factors_total` columns are populated automatically
  from `sport_data` at write time. `confidence_tier` is derived from that ratio
  per BR-003 amended. The owner cannot manually override the tier — this
  removes emotion from the pipeline and lets the stats page tell the truth about
  whether Tier 3 actually outperforms Tier 2.
- **BR-009 — Sports enum.** Exactly three: `MLB`, `NBA`, `NFL`. All three are
  selectable from day 1 (see Section 7). Adding a sport is a SSOT change.
- **BR-010 — Owner provisioning.** In Phase 1 the sole owner account is created
  by artisan command. The `/register` route exists in the codebase but is
  **feature-flagged OFF** via env var `INVITE_CODE_REQUIRED=true`; hitting it
  returns 404 in Phase 1 (self-service sign-up does not exist). In Phase 2, the
  `subscriber` role is provisioned only via a Whop entitlement event; the flag
  is either flipped OFF or a distinct signed-invite path is opened. See
  FOUNDER-DECISIONS-LOG.md #S1.
- **BR-011 — Role scope.** `owner` can create, edit, verdict, and delete flags,
  and see all stats. `subscriber` can read the current day's Pick Card, the
  model picks below it (BR-012a), and the public hit-rate figures only. No
  other role exists in v1 or v2.
- **BR-012a — Model picks for subscribers (founder decision 2026-12-24).**
  Below the Pick Card, subscribers see the model's NHL anytime-goal and NFL
  anytime-TD output for today's slate: the calibrated chance, confidence,
  risk and reason chips per player, the one-leg-per-game 3/4-leg parlays,
  the whole-slate pool, their own starred slip, and the 90-day model record.
  Owner tooling (flag filing, the analysis drawer, raw score breakdowns,
  owner flags beyond BR-012) stays owner-only. Reads are cache-only.
- **BR-012b — Public verified track record (founder decision 2026-12-25).**
  `/record` is public. For NHL and NFL, each game date's top 8 picks by
  model chance and the 3-leg one-per-game parlay lock 45 minutes before that
  date's first game (games already started are excluded) and are never
  rewritten. At lock only the time and a SHA-256 fingerprint of the
  canonical pick list are public; picks and results are revealed after
  grading from the box score (hit = scored at least once, void = did not
  play, parlay misses on any missed leg). The canonical list for a graded
  day is served at `/record/{sport}/{date}.json`. No ROI is shown.
- **BR-012 — Pick Card composition (Phase 2).** Today's Pick Card lists at most
  three flags, chosen from the owner's flags whose `filed_date` is today and
  whose `confidence = high`, ordered by filing time ascending — **earliest
  filed wins** (deterministic; matches the founder's principle that the first
  read stays freshest). If fewer than three exist, the card shows what exists
  (including empty state). If more than three exist, only the three
  earliest-filed appear on the card; later same-day high-confidence flags stay
  on the owner's Active Flags board but are not surfaced publicly. See
  FOUNDER-DECISIONS-LOG.md #P4.
- **BR-013 — Timezone.** Phase 1 uses a **fixed application timezone**
  `APP_TIMEZONE='America/New_York'`, set in `.env` and used by all "today" and
  expiry calculations. There is no `users.timezone` column in Phase 1 (single
  owner, East Coast). Subscribers see the same day boundaries as the owner. If
  Phase 2+ introduces a non-EST owner or per-subscriber date computation, add
  `users.timezone VARCHAR(64) NULL` (schema addition documented in
  `docs/database/DB-DESIGN.md` §2). See FOUNDER-DECISIONS-LOG.md #P1 / #C1.
- **BR-014 — Delete is soft.** Owner-initiated flag deletion is a soft delete
  (row hidden from all queries, retained for audit). Hard delete is not exposed
  in the UI.
- **BR-015 — No payment data in-app.** The app never stores or processes card
  numbers, bank details, or Stripe/Whop secrets in application code paths — only
  entitlement identifiers received via webhook.
- **BR-019 — Rule-based probability engine** (added 2026-09-13). The app
  computes a "probability the flag hits" score using an explicit, rule-based
  formula — never an ML model, never an external API. The formula is:
  `score = min(cap, base_rate + Σ modifier_i)` where every `modifier_i` is an
  additive percentage-point lift tied to a single `sport_data` boolean toggle
  (BR-017). Each of the three sports carries its own base rate and cap:
  MLB `base=0.12, cap=0.70` (HR-prop calibration for Phase 1); NBA
  `base=0.35, cap=0.85`; NFL `base=0.30, cap=0.85`. The specific lift for
  each factor, and the rationale for it, lives in
  `app/Services/Probability/{Mlb,Nba,Nfl}Formula.php` — every number is a
  knob the founder can tune without touching orchestration code. Modifiers
  are additive (not multiplicative) so a human can reason about the total
  ("wind out is worth 3 points"); any interaction effect must be added as
  an *explicit* new boolean, never as a hidden coupling. The returned DTO
  (`App\Dtos\ProbabilityResult`) carries `score`, `base_rate`, the applied
  `modifiers`, and a one-line `breakdown` string suitable for tooltips and
  audit — implements `Livewire\Wireable` so components can hold it as a
  public prop. Unsupported sports return `score = null` (distinguishable
  from "engine ran and returned 0%"). Modifier magnitudes are ORIGINAL to
  this app; no values are copied from third-party tools.

## 5. Entities and lifecycles

Business-layer entities only; table shapes are the Data Architect's call.

- **Flag** — one observation. Lifecycle:
  `active → hit` | `active → miss` | `active → expired`.
  `hit`/`miss` is owner-decided; `expired` is time-decided (BR-006). Verdict
  corrections are allowed (BR-005) and audited.
- **Owner** — the sole Phase-1 user (Daniel). Set via artisan command.
- **Subscriber** (Phase 2+) — Whop-entitled read-only viewer.
- **Pick Card** (Phase 2+) — computed view, not a stored entity (BR-012).

No separate `verdict`, `stat`, or `session` domain entity.

## 6. Success criteria per phase

- **Phase 1 (owner-only) success:** Daniel files at least one flag per game-day
  for 21 consecutive MLB days with no spreadsheet fallback, every filed flag
  reaches a terminal verdict, and the Stats page matches a manual audit of the
  raw flag list. Time-to-file target: under 30 seconds per flag on mobile.
- **Phase 2 (subscriber gate + public proof) success:** A Whop-entitled
  subscriber can log in and see today's Pick Card within 5 seconds of page
  load, without seeing any owner-only surface (Active Flags, Log form, per-flag
  notes not designated for the card). The public hit-rate page renders the
  same numbers the owner sees on the Stats page for the matching date range,
  with no drift.
- **Phase 3 (payment automation) success:** A Whop webhook signalling churn
  removes subscriber access within 60 seconds without manual intervention, with
  zero payment data stored in the app database.

## 7. Sports coverage timeline

All three sports (`MLB`, `NBA`, `NFL`) are enum-valid and selectable from day 1
(BR-009). Rollout priority reflects seasonality, not code gating:

- **MLB — active now.** Primary sport for the Phase-1 testing runway.
- **NBA — real launch, 2026-10-22.** Phase 1 stability must be proven by then;
  Phase 2 (subscriber pick card) targets this date for public launch.
- **NFL — later in the 2026 season.** No dedicated features; equal at data level.

Sports with zero flags in range show "—" on the Stats page, never a fake 0%.

## 8. Traceability

BRD requirements map to numbered rules in §4; feature specs (FEAT-*) reference
those rules in their ACs. Downstream ambiguity is resolved by adding a new
BR-nnn here — never by chat.
