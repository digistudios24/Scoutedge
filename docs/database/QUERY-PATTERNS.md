# The Scouting Log — Canonical Query Patterns

**Author:** Ingrid (Data Architect)
**Companion to:** `DB-DESIGN.md`
**Purpose:** the ~10 queries the app actually runs against `flags`. Each names its
purpose, sketches SQL, and identifies the index it hits. If a query here needs an index
the schema doesn't have, that's a schema bug — file it against `DB-DESIGN.md` first.

All queries are shown scoped by a single owner (`:uid`). All date literals are in
`APP_TIMEZONE` (`America/New_York`); `CURDATE()` is assumed to be evaluated by MySQL in
that zone (server session TZ set at connection time by Laravel, per DB-DESIGN.md §2).

Convention: `verdict IS NULL` means "flag is still active/pending" — no verdict has been
recorded. `verdict IN ('hit','miss')` means "resolved by the owner" (excludes `expired`
so it doesn't drag hit-rate math).

---

## 1. Today's Attention list

**Purpose:** "Windows closing today or already overdue and still unresolved."
Top-of-dashboard urgency card.

```sql
SELECT id, player_name, sport, team, position, confidence_tier,
       flagged_date, window_closes_at, conversion_window_days
FROM flags
WHERE user_id = :uid
  AND verdict IS NULL
  AND window_closes_at <= CURDATE()
ORDER BY window_closes_at ASC, confidence_tier ASC;
```

**Index:** `flags_user_verdict_close_idx (user_id, verdict, window_closes_at)`.
Leftmost prefix match; range on `window_closes_at`; sort avoided.

---

## 2. In-Window list (active flags still inside their window)

**Purpose:** the main "Active Flags" screen — everything unresolved with time still on
the clock.

```sql
SELECT id, player_name, sport, team, position, confidence_tier,
       flagged_date, window_closes_at,
       DATEDIFF(window_closes_at, CURDATE()) AS days_left
FROM flags
WHERE user_id = :uid
  AND verdict IS NULL
  AND window_closes_at >= CURDATE()
ORDER BY window_closes_at ASC;
```

**Index:** `flags_user_verdict_close_idx`. Same shape as query 1, opposite range.

---

## 3. Filter active flags by sport

**Purpose:** dashboard filter chip (MLB / NBA / NFL) applied to the active list.

```sql
SELECT id, player_name, team, position, confidence_tier, window_closes_at
FROM flags
WHERE user_id = :uid
  AND verdict IS NULL
  AND sport = :sport
ORDER BY window_closes_at ASC;
```

**Index:** `flags_user_verdict_sport_idx (user_id, verdict, sport)` for the WHERE.
Sort by `window_closes_at` is a small filesort on the filtered slice (single owner,
single sport, active only — worst case ~dozens of rows). Acceptable Phase 1; revisit
only if row count on any active/sport slice exceeds ~1000.

---

## 4. Filter active flags by confidence tier

**Purpose:** dashboard filter chip (High / Medium / Watch). Also powers "Today's Top
Plays" when scoped further to `confidence_tier = 'high'` and limited to 3.

```sql
SELECT id, player_name, sport, team, position, window_closes_at
FROM flags
WHERE user_id = :uid
  AND verdict IS NULL
  AND confidence_tier = :tier
ORDER BY window_closes_at ASC
LIMIT :n;
```

**Index:** `flags_user_verdict_confidence_idx (user_id, verdict, confidence_tier)`.
Same filesort caveat as query 3 — bounded by LIMIT for the Top Plays use.

---

## 5. Overall hit rate

**Purpose:** the headline stat — hits / (hits + misses). `expired` excluded from the
denominator by design (an expired flag was never ruled, so it doesn't count for or
against edge).

```sql
SELECT
  SUM(verdict = 'hit')  AS hits,
  SUM(verdict = 'miss') AS misses,
  ROUND(100 * SUM(verdict = 'hit') / NULLIF(SUM(verdict IN ('hit','miss')), 0), 1) AS hit_rate_pct
FROM flags
WHERE user_id = :uid
  AND verdict IN ('hit', 'miss');
```

**Index:** `flags_user_verdict_close_idx` (or any of the `(user_id, verdict, …)`
composites) — the WHERE hits the two-column prefix `(user_id, verdict)` and the SUMs
are aggregate scans of that index range. No table access needed for the aggregate.

---

## 6. Hit rate by sport

**Purpose:** stats dashboard breakdown.

```sql
SELECT sport,
       SUM(verdict = 'hit')  AS hits,
       SUM(verdict = 'miss') AS misses,
       ROUND(100 * SUM(verdict = 'hit') / NULLIF(COUNT(*), 0), 1) AS hit_rate_pct
FROM flags
WHERE user_id = :uid
  AND verdict IN ('hit', 'miss')
GROUP BY sport
ORDER BY sport;
```

**Index:** `flags_user_verdict_sport_idx (user_id, verdict, sport)`. Covering index for
the GROUP BY — no filesort, no temp table.

---

## 7. Hit rate by confidence tier

**Purpose:** stats dashboard — validates that "high" confidence flags actually convert
at a higher rate than "watch" (or reveals the tiers are noise).

```sql
SELECT confidence_tier,
       SUM(verdict = 'hit')  AS hits,
       SUM(verdict = 'miss') AS misses,
       ROUND(100 * SUM(verdict = 'hit') / NULLIF(COUNT(*), 0), 1) AS hit_rate_pct
FROM flags
WHERE user_id = :uid
  AND verdict IN ('hit', 'miss')
GROUP BY confidence_tier
ORDER BY FIELD(confidence_tier, 'high', 'medium', 'watch');
```

**Index:** `flags_user_verdict_confidence_idx (user_id, verdict, confidence_tier)`.
Covering.

---

## 8. Hit rate by conversion window

**Purpose:** stats dashboard — do 1-day windows hit at a different rate than 3-day
windows? (Answers: "am I calling timing correctly?")

```sql
SELECT conversion_window_days,
       SUM(verdict = 'hit')  AS hits,
       SUM(verdict = 'miss') AS misses,
       ROUND(100 * SUM(verdict = 'hit') / NULLIF(COUNT(*), 0), 1) AS hit_rate_pct
FROM flags
WHERE user_id = :uid
  AND verdict IN ('hit', 'miss')
GROUP BY conversion_window_days
ORDER BY conversion_window_days;
```

**Index:** `flags_user_verdict_window_idx (user_id, verdict, conversion_window_days)`.
This is the index the founder's baseline was missing — added in DB-DESIGN.md §5.

---

## 9. Current streak (consecutive hits or misses, most recent first)

**Purpose:** the "3W" / "L2" pill on the dashboard header.

```sql
-- Fetch resolved flags in reverse chronological order; app-layer walks them to find the
-- run at the head (first row's verdict, count forward while it matches). Small result
-- window (LIMIT 50 covers realistic streaks); no need for window-function SQL.
SELECT id, verdict, verdict_date
FROM flags
WHERE user_id = :uid
  AND verdict IN ('hit', 'miss')
ORDER BY verdict_date DESC, id DESC
LIMIT 50;
```

**Index:** `flags_user_verdict_date_idx (user_id, verdict_date)`. Range on `verdict_date`
via the index; `id DESC` tiebreak is a bounded filesort on ≤50 rows — trivial.

> **Alternative:** a pure-SQL streak with window functions
> (`ROW_NUMBER() OVER (PARTITION BY verdict ORDER BY verdict_date DESC)`) works but adds
> query complexity for no measurable perf win at this scale. Prefer the app-layer walk.

---

## 10. 60/90-day trend for sparkline (rolling 7-day hit rate)

**Purpose:** the sparkline on the stats screen. Each x-tick is a day; y is the rolling
7-day hit rate ending on that day.

```sql
-- One row per day in the trailing window; app-layer computes the 7-day rolling ratio
-- from the per-day hit/miss counts.
SELECT verdict_date,
       SUM(verdict = 'hit')  AS hits,
       SUM(verdict = 'miss') AS misses
FROM flags
WHERE user_id = :uid
  AND verdict IN ('hit', 'miss')
  AND verdict_date >= DATE_SUB(CURDATE(), INTERVAL :window_days DAY)  -- 60 or 90
GROUP BY verdict_date
ORDER BY verdict_date;
```

**Index:** `flags_user_verdict_date_idx (user_id, verdict_date)`. Range scan; covering
for the aggregate (verdict is 3rd column of an alternative index; here the index range
gives us date + row locations, aggregate reads verdict via the row — still cheap at
~dozens to hundreds of rows in the window).

> **If Phase 3 needs it fully covering:** promote the index to
> `(user_id, verdict_date, verdict)` — additive, non-breaking.

---

## 11. Nightly expiry sweep

**Purpose:** cron-driven job that flips `verdict = 'expired'` on flags whose window has
closed with no owner ruling. Runs once daily at 00:05 America/New_York.

```sql
-- Selection: find candidates for expiry.
SELECT id
FROM flags
WHERE verdict IS NULL
  AND window_closes_at < CURDATE();
-- Update (in the same job, batched for safety):
UPDATE flags
SET verdict = 'expired',
    verdict_date = CURDATE(),
    updated_at = NOW()
WHERE verdict IS NULL
  AND window_closes_at < CURDATE();
```

**Index:** `flags_verdict_close_sweep_idx (verdict, window_closes_at)` — global,
not user-scoped. Phase 1 has a single owner so the scoped index would work too, but the
global index makes the sweep correct and cheap when Phase 2 opens flag authorship to
additional users.

> The SSoT principle holds here: the sweep is a **field update on the existing row**.
> It creates zero new rows and no verdict history — just flips `verdict` and stamps
> `verdict_date`.

---

## Index-coverage summary

| Query | Index used | Notes |
|---|---|---|
| 1. Today's Attention | `flags_user_verdict_close_idx` | Range on close date. |
| 2. In-Window list | `flags_user_verdict_close_idx` | Same shape, opposite range. |
| 3. Filter by sport | `flags_user_verdict_sport_idx` | Small filesort on order-by. |
| 4. Filter by confidence | `flags_user_verdict_confidence_idx` | LIMIT-bounded for Top Plays. |
| 5. Overall hit rate | any `(user_id, verdict, *)` composite | Aggregate over index range. |
| 6. Hit rate by sport | `flags_user_verdict_sport_idx` | Covering, no temp table. |
| 7. Hit rate by confidence | `flags_user_verdict_confidence_idx` | Covering. |
| 8. Hit rate by window | `flags_user_verdict_window_idx` | Covering. |
| 9. Current streak | `flags_user_verdict_date_idx` | LIMIT 50 bounded filesort. |
| 10. Trend sparkline | `flags_user_verdict_date_idx` | Range on `verdict_date`. |
| 11. Nightly expiry sweep | `flags_verdict_close_sweep_idx` | Global, Phase-2-ready. |

If a new query pattern is added that would filesort more than ~1000 rows, amend
`DB-DESIGN.md` §5 with the required covering index **before** the code that runs the
query lands.
