<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Cache-key schema version for every service that stores DTO instances in
 * Cache::remember. When any DTO shape changes (property added / renamed /
 * removed), bump VERSION here — every DTO cache key auto-invalidates and
 * we never hit the "incomplete class object" unserialize crash again.
 *
 * Callers use CacheSchema::key('mlb.batter.profile', $mlbId, $year) instead
 * of interpolating raw strings. The version prefix is baked in.
 */
final class CacheSchema
{
    /**
     * Bump this whenever ANY of the following DTO shapes change:
     *   BatterProfile, HrScore, TdScore, PlayerStats, WeatherReading,
     *   BatterSplits, RecentForm, NflRecentForm, NflDefenseProfile,
     *   NflRedZoneProfile, PitcherArsenal, ProbabilityResult,
     *   BaselineResult, MlbMatchupContext, NbaMatchupContext,
     *   NflMatchupContext.
     *
     * History:
     *   v32 — 2026-12-24 · NflRedZoneProfile gains play-by-play fields
     *                      (red-zone xTD, team share, inside-10); NFL
     *                      redzone payload and NBA rows (lineup) change.
     *   v24 — 2026-10-04 · NHL early-season career blend in
     *                      NhlTodaySlateService::assembleSkaterProfile.
     *                      When a skater's current-season sample is
     *                      < 10 GP, the per-game shots / goals / PP TOI
     *                      rates linearly blend career totals in, so
     *                      opening-week stars (Eichel, Marner, Stone)
     *                      don't rank below rookies whose null stats
     *                      fall through to the position baseline. The
     *                      SkaterProfile DTO shape is unchanged, but
     *                      the cached values on v23 keys hold the raw
     *                      micro-sample rates that drove the bug — the
     *                      bump re-reads /landing once per skater so
     *                      the blended rates land in cache.
     *   v23 — 2026-10-04 · Historical Hit-Rate badge lands. Every pick
     *                      card now carries an optional
     *                      `historical_rate` block ({rate, hits,
     *                      samples}) stamped by
     *                      PickHistoricalRateService during slate
     *                      assembly for the top-8 ranked picks per
     *                      sport. A stale v22 slate would hydrate
     *                      without the key and the pick card's @if
     *                      guard would silently skip the badge — safe
     *                      but no coverage during the rollout; the bump
     *                      forces a one-pass refresh so the first
     *                      /today load after rollout surfaces the
     *                      number everywhere it's eligible.
     *   v22 — 2026-10-03 · Daily Reads lands. Slate payloads now carry an
     *                      optional `read` block on the top-5 picks per
     *                      sport (`volume_line` + `context_line`). A new
     *                      CareerBaselineService writes 7-day cached
     *                      CareerBaseline DTOs under read.career.{sport}.*
     *                      which the ReadGeneratorService consumes during
     *                      slate assembly. Stale v21 slates would miss
     *                      the key on the pick-card's read-strip guard
     *                      and the rehydrated CareerBaseline would carry
     *                      no shape; the bump invalidates in one pass so
     *                      first owner visit after rollout renders the
     *                      new strip and warms the career caches.
     *   v21 — 2026-10-03 · The Odds API free-tier integration lands. Edge
     *                      Board rows now carry a resolved book name +
     *                      American odds via OddsApiClient's event/odds
     *                      caches (odds.events.* and odds.odds.*). A stale
     *                      cache from v20 would hold the pre-integration
     *                      "no line" rows while the warm scheduler fills
     *                      the odds caches; the bump invalidates in one
     *                      pass so the Edge Board shows live prices on
     *                      the first owner visit after rollout.
     *   v20 — 2026-10-03 · NBA slate lands behind `features.nba_slate`.
     *                      NbaPlayerProfile + NbaScore DTOs ship through
     *                      Wireable; the slate payload gains an `nbaScore`
     *                      block per player (first-basket probability,
     *                      20+ points probability, starting-lineup flag,
     *                      breakdown rows). Cached pre-v20 slates would
     *                      lack the NBA keys entirely — any stale /today
     *                      load that happened to pick NBA would hit a
     *                      cache miss on the overall slate and rebuild
     *                      cleanly, but the version bump also prevents
     *                      an unrelated DTO drift from mixing with the
     *                      new fetches during the rollout.
     *   v19 — 2026-10-03 · NhlPowerPlayUnits DTO lands; NHL slate payload
     *                      gains a `pp_units` block per game ({home, away}
     *                      each either an NhlPowerPlayUnits DTO or null)
     *                      with PP1 / PP2 rosters, proxy xG/60, and a
     *                      HOT / NEUTRAL / COLD tag per unit. Cached pre-
     *                      v19 slates would lack the key on the view's
     *                      pp-units-strip guard, and the slate service
     *                      pre-warm would hydrate a legacy per-team cache
     *                      shape that doesn't match the DTO — so a stale
     *                      cache would crash on the strip's unit render.
     *   v18 — 2026-10-02 · UmpireProfile DTO lands behind the
     *                      `features.mlb_umpire_panel` flag. MLB slate
     *                      games gain an `umpire` block (name, K%/BB%/
     *                      BABIP, tendency tag, verdict) and HrScore's
     *                      breakdown may carry a ±2 "Umpire tendency"
     *                      row. Cached pre-v18 slates would miss the key
     *                      on the drawer's umpire-section guard and the
     *                      rehydrated HrScore would reconcile to the
     *                      wrong total.
     *   v17 — 2026-10-02 · NhlLineChemistry lands; slate payload gains a
     *                      `line_chemistry` block per NHL player (linemates
     *                      label, shared proxy xG/60, chemistry tag).
     *                      GoalScore breakdown gains an "Line chemistry"
     *                      row with +4/+2/-3 nudges. Cached pre-v17 slates
     *                      would lack the key on the drawer and the
     *                      hydrated GoalScore wouldn't carry the breakdown
     *                      row, so a stale cache would crash on the
     *                      drawer's chemistry-section guard.
     *   v16 — 2026-10-02 · NflDefenseEpa lands; slate payload gains a
     *                      `defense_epa` block per NFL player (per-position
     *                      opponent EPA/play allowed, difficulty tag,
     *                      league rank). TdScore breakdown gains a signed
     *                      "Opponent EPA" row. Cached pre-v16 slates would
     *                      lack the key on the drawer and the tag nudge
     *                      wouldn't rehydrate on the TdScore breakdown.
     *   v15 — 2026-10-02 · NHL xG context + goalie B2B fatigue flag.
     *                      SkaterProfile gains xgPerGame / xgPerShot /
     *                      xgSampleGames; GoalieContext gains
     *                      isBackToBack. Cached DTOs without those
     *                      properties would crash on hydrate.
     *   v14 — 2026-10-02 · NflUsageTrend lands; slate payload gains a
     *                      `usage_trend` block per NFL player (snap +
     *                      target share, L3 vs season).
     *   v10 — 2026-09-23 · Vegas implied run/point totals (slate payload
     *                      gains vegas_total / spread / home_implied /
     *                      away_implied at game level and team_implied +
     *                      team_implied_tier per player).
     *   v9  — 2026-09-22 · schema-safety bump after DatabaseStore
     *                      serializable_classes fix.
     *   v8 — 2026-09-20 · MLB confirmed lineup filter (slate payload adds
     *                     `lineup_confirmed` at game level + `lineup_spot`
     *                     per hitter; new MlbLineup DTO).
     *   v7 — 2026-09-20 · NflRedZoneProfile lands; slate payload gains a
     *                     `redzone` block per player and TdScore's
     *                     breakdown now includes a red-zone-role row.
     *   v6 — 2026-09-20 · NFL depth-chart filter (drops backups; only
     *                     WR1-3 / RB1-2 / TE1 / QB1 per team survive).
     *   v5 — 2026-09-20 · defensive bump after recurring cache poisoning
     *                     (belt + suspenders — Today.php fail-soft catches
     *                     any that still slip through).
     *   v4 — 2026-09-20 · NFL roster active-status filter (drops IR / PS).
     *   v3 — 2026-09-20 · unified schema versioning across all DTO caches.
     *   v2 — 2026-09-19 · HrScore + TdScore + slate v2 payload shape.
     *   v1 — original.
     */
    public const VERSION = 'v32';

    /**
     * Build a versioned cache key. Parts are joined with a dot after the
     * prefix. Nulls in parts are skipped.
     *
     * Example: `key('mlb.batter.profile', 592450, 2026)`
     *       → "v3:mlb.batter.profile.592450.2026"
     */
    public static function key(string $prefix, int|string|null ...$parts): string
    {
        $parts = array_values(array_filter($parts, static fn ($p) => $p !== null));
        return self::VERSION.':'.$prefix.($parts === [] ? '' : '.'.implode('.', $parts));
    }
}
