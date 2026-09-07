# The Scouting Log — Glossary

- Author: Priya · Version 0.1 · Date 2026-09-07
- Rule: one term, one meaning, everywhere. If documents disagree, this
  glossary wins.

## Roles

- **Owner.** Sole Phase-1 user (Daniel). Only role that can file flags, set
  verdicts, or see Personal Stats. Provisioned by artisan command (SSOT BR-010).
- **Subscriber.** Phase-2+ role. Whop-entitled read-only viewer of Today's
  Pick Card and public hit-rate figures. Cannot file flags, cannot see Active
  Flags, cannot see other subscribers (SSOT BR-011).

## Core domain terms

- **Flag.** A single observation the owner has committed to before the outcome
  is known; the authoritative record of one prediction (SSOT BR-001). Also a
  verb ("to flag a player").
- **Filed / logged.** Interchangeable: "the flag was created and saved." Prefer
  "filed" in UI copy.
- **Observation (note).** The free-text field on a flag describing what the
  owner saw. Capped at 200 characters (SSOT BR-007).
- **Confidence tier.** The owner's stated conviction on a flag. Exactly three
  values (SSOT BR-003):
  - **High** — green. Strongest read; eligible for the Pick Card (SSOT BR-012).
  - **Medium** — amber. Solid read, not carded.
  - **Watch** — slate. Tracked for pattern-learning; not a bet call.
- **Conversion window** (or just **window**). The number of days the owner
  gives the read to convert. Exactly `1`, `2`, or `3` (SSOT BR-004).
- **In window.** State of a flag whose `filed_date + window` has not yet passed
  and whose verdict is still null. Displayed as "Xd LEFT" in the UI.
- **Verdict.** The terminal state field on a flag. Exactly one of `hit`,
  `miss`, `expired`, or `null` while active (SSOT BR-005).
  - **Hit.** The observed outcome occurred within the conversion window.
  - **Miss.** The window closed with the outcome not occurring, and the owner
    marked it a miss explicitly.
  - **Expired.** The window closed without the owner recording a verdict.
    System-set, not owner-set (SSOT BR-006).
- **Active flag.** A flag whose verdict is `null` and whose window has not yet
  closed. Synonym: **pending flag** (accepted in prose; "active" preferred in
  UI).
- **Decided flag.** A flag whose verdict is `hit` or `miss`. Only decided flags
  count toward the hit rate. `Expired` is not decided.
- **Expired flag.** A flag whose window closed without a verdict; verdict is
  `expired`. Counted in "logged" but excluded from "hit rate."

## Metric terms

- **Hit rate.** `hits / (hits + misses)` over the selected date range,
  expressed as a percentage. `Expired` flags are excluded (they never entered
  the numerator or the denominator). Computed live (SSOT BR-002).
- **Lag** (or **day lag**). Days between `filed_date` and the day the flag was
  verdicted `hit`. Reported as an average on the Stats page.
- **Streak.** The current unbroken run of same-verdict decided flags in
  chronological order (e.g. "4 hits in a row"). Broken by the opposite verdict;
  `expired` is ignored for streak purposes.
- **Logged.** Count of flags filed in the range, regardless of verdict.
- **Decided.** Count of flags in the range with verdict `hit` or `miss`.
- **Pending.** Count of flags in the range with verdict `null` (i.e. still
  active — not the same as expired).

## Screens and views

- **Daily Flag Log.** Phase-1 mobile form for filing a flag.
- **Active Flags** (a.k.a. **Active Board**). Phase-1 dashboard of every
  active flag plus recently-expired flags awaiting cleanup.
- **Personal Stats.** Phase-1 analytics; owner-only. The number here is the
  product.
- **Today's Attention.** Active Flags section for flags whose window closes
  today (0 days left); amber accent.
- **Today's Card** / **Pick Card.** Phase-2+ read-only subscriber view. At
  most three of the owner's `high`-confidence flags filed today (SSOT BR-012).

## Boundary / non-terms

Terms from the sports-betting world that are **not** used in this product; do
not introduce them into code or copy:

- "Pick" — reserved for the Pick Card only; a row is a **flag**, not a "pick".
- "Bet", "wager", "stake", "unit" — the app is not a bet tracker.
- "Line", "odds", "spread", "implied probability" — no odds data in v1.
- "Model", "algorithm", "prediction engine" — the owner's brain is the model.
- "Prediction" — OK in marketing prose; in app/code the word is **flag**.
- Synonyms for flag ("entry", "note", "call", "read") — "read" is acceptable
  in UI copy only; in code and specs the noun is **flag**.
