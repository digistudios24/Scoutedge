<?php

declare(strict_types=1);

namespace App\Services\Reads;

use App\Dtos\CareerBaseline;

/**
 * ReadGeneratorService — turns the already-assembled slate row for a top-5
 * pick into a two-line "The Read" strip the pick card renders beneath the
 * fair-odds row.
 *
 * Pure. No HTTP, no DB, no scoring math. Every input it needs is already
 * on the slate payload: the sport-specific score tier, current/career
 * volume (handed in via CareerBaseline), the team's Vegas-implied total +
 * heat tier, and the top-20%/bottom-30% slate thresholds the caller
 * computed. Pure means a straightforward unit test — no HTTP mocks,
 * no cache plumbing — and no risk of a slow read tanking the hot slate
 * render path.
 *
 * Why: Daniel's hand-written "the read" paragraphs on top NHL picks are
 * ~60% template-fillable from existing data (career-vs-current compare,
 * Vegas-driven fade flag, hot/cold spot). This service fills that 60%
 * so he sees the read on every top-5 pick without needing a text each
 * morning. The remaining 40% (deep narrative judgment) stays out —
 * no LLM, no paid APIs. If a template can't fill it concisely, we
 * return null and the strip silently omits.
 *
 * Shape of the return value:
 *   [
 *     'volume_line'  => "8.0 shots/g, career 4.5 — outlier volume, early-season regression candidate but slate-leading",
 *     'context_line' => "Elite shot-driven read with COL context stacking",
 *   ]
 * Null when there isn't enough data to say anything useful.
 *
 * Both lines are kept under ~90 characters so they wrap cleanly on
 * phone-width pick cards.
 */
final class ReadGeneratorService
{
    /** Line length budget per read line (soft target, enforced by tests). */
    private const MAX_LINE_LEN = 90;

    /** Minimum games sample before the career comparison is trusted. */
    private const MIN_CAREER_SAMPLE = 20;

    /**
     * Build a two-line read for one player. Returns null when neither
     * line can be filled with useful signal — the caller must render
     * the card without the read strip.
     *
     * @param  array<string, mixed>  $player     the slate player row
     * @param  array<string, mixed>  $game       the enclosing slate game row
     * @param  string                $sport      'nhl'|'nfl'|'mlb'|'nba'
     * @param  ?CareerBaseline       $career     career baseline for this player; null → no volume line
     * @param  ?string               $spotTier   'hot'|'cool'|null — pre-computed from slate percentiles (see slateSpotTier)
     * @return array{volume_line:string, context_line:string}|null
     */
    public function generateFor(
        array $player,
        array $game,
        string $sport,
        ?CareerBaseline $career,
        ?string $spotTier = null,
    ): ?array {
        $volumeLine  = $this->buildVolumeLine($career, $sport);
        $contextLine = $this->buildContextLine($player, $game, $sport, $career, $spotTier);

        if ($volumeLine === null && $contextLine === null) {
            return null;
        }

        // When one line is missing we still return the strip — the single
        // line carries real signal (e.g. the Vegas-driven fade when career
        // data is a rookie-null). Replace the missing side with a neutral
        // one-liner so the strip still looks structured on the card.
        return [
            'volume_line'  => $volumeLine  ?? $this->fallbackVolumeLine($player, $sport),
            'context_line' => $contextLine ?? $this->fallbackContextLine($player, $sport),
        ];
    }

    /**
     * Classify a team's implied total vs the whole slate.
     *   · top 20%    → 'hot'
     *   · bottom 30% → 'cool'
     *   · neither    → null
     * The caller passes the resulting tier to generateFor().
     *
     * @param  array<int, float>  $allImplied  every team-implied total on the slate
     */
    public function slateSpotTier(?float $teamImplied, array $allImplied): ?string
    {
        if ($teamImplied === null || $allImplied === []) {
            return null;
        }
        $sorted = $allImplied;
        sort($sorted);
        $n = count($sorted);
        // top 20% boundary (index at 0.8 quantile from the bottom)
        $topBoundary = $sorted[(int) floor($n * 0.8)] ?? end($sorted);
        // bottom 30% boundary (index at 0.3 quantile from the bottom)
        $bottomBoundary = $sorted[(int) floor($n * 0.3)] ?? reset($sorted);

        if ($teamImplied >= $topBoundary) {
            return 'hot';
        }
        if ($teamImplied <= $bottomBoundary) {
            return 'cool';
        }
        return null;
    }

    // -------------------------------------------------------------------
    // Line 1 — the volume read: current rate vs career baseline + tag.
    // -------------------------------------------------------------------

    private function buildVolumeLine(?CareerBaseline $career, string $sport): ?string
    {
        if ($career === null
            || $career->volumeCurrent === null
            || $career->volumeCareer === null
            || $career->volumeCareer <= 0.0
            || $career->volumeLabel === null) {
            return null;
        }
        if ($career->gamesSample !== null && $career->gamesSample < self::MIN_CAREER_SAMPLE) {
            // Sample too small — one hot season would read as "below career" nonsense.
            return null;
        }

        $cur    = $career->volumeCurrent;
        $base   = $career->volumeCareer;
        $label  = $career->volumeLabel;

        // MLB uses a different line shape — "N HR last 10 games, N season"
        // rather than per-game rates. $cur = recent HRs, $base = season HRs.
        // Compare `recent` to the player's own season pace over 10 games:
        //   expected = season_hr * 10 / season_games
        // ratio = recent / expected drives the hot/baseline/cold tag.
        if ($sport === 'mlb') {
            $recent  = (int) round($cur);
            $season  = (int) round($base);
            $expected = $career->gamesSample !== null && $career->gamesSample > 0
                ? ($base * 10.0 / max(1, $career->gamesSample))
                : null;
            $ratio = $expected !== null && $expected > 0 ? $recent / $expected : null;
            $tag = $this->outlierTag($ratio);
            return self::trim("{$recent} HR last 10 games, {$season} season — {$tag}");
        }

        $ratio = $base > 0 ? $cur / $base : null;
        $tag   = $this->outlierTag($ratio);

        $curStr  = $this->formatRate($cur);
        $baseStr = $this->formatRate($base);
        return self::trim("{$curStr} {$label}/g, career {$baseStr} — {$tag}");
    }

    /**
     * The regression / outlier label for a current-vs-career ratio.
     *   · ≥ 1.4x     → "outlier volume, early-season regression candidate but slate-leading"
     *   · 1.1-1.4x   → "running hot right now"
     *   · 0.85-1.1x  → "right at career baseline"
     *   · < 0.85x    → "below career rate — fade candidate"
     */
    private function outlierTag(?float $ratio): string
    {
        if ($ratio === null) {
            return 'right at career baseline';
        }
        if ($ratio >= 1.4) {
            return 'outlier volume, regression candidate but slate-leading';
        }
        if ($ratio >= 1.1) {
            return 'running hot right now';
        }
        if ($ratio >= 0.85) {
            return 'right at career baseline';
        }
        return 'below career rate — fade candidate';
    }

    // -------------------------------------------------------------------
    // Line 2 — the context read: Vegas spot + skill vs context balance.
    // -------------------------------------------------------------------

    private function buildContextLine(
        array $player,
        array $game,
        string $sport,
        ?CareerBaseline $career,
        ?string $spotTier,
    ): ?string {
        $tier = (string) ($this->scoreBlock($player, $sport)['tier'] ?? '');
        $teamImplied = $player['team_implied'] ?? null;
        $team = (string) ($player['team'] ?? '');
        $curVol = $career?->volumeCurrent;

        [$lowThreshold, $highThreshold] = $this->volumeThresholdsFor($sport);

        // 1. Vegas-driven fade flag — Elite tier but low individual volume.
        if ($tier === 'elite'
            && is_numeric($curVol)
            && $lowThreshold !== null
            && (float) $curVol < $lowThreshold
            && is_numeric($teamImplied)) {
            $impliedStr = $this->formatImplied((float) $teamImplied, $sport);
            return self::trim("Score leaning on {$team} implied total {$impliedStr}, not individual volume");
        }

        // 2. Shot-driven / volume-driven strength signal — Elite + high volume.
        if ($tier === 'elite'
            && is_numeric($curVol)
            && $highThreshold !== null
            && (float) $curVol >= $highThreshold) {
            return self::trim("Elite volume read with {$team} context stacking");
        }

        // 3. Hot-spot context — team in top 20% of slate implied totals.
        if ($spotTier === 'hot' && is_numeric($teamImplied)) {
            $impliedStr = $this->formatImplied((float) $teamImplied, $sport);
            return self::trim("Top-20% scoring spot of the slate ({$team} {$impliedStr})");
        }

        // 4. Cold-spot warning — team in bottom 30% + Elite tag = skill only.
        if ($spotTier === 'cool' && $tier === 'elite') {
            return self::trim("Cool spot — Elite tag is individual skill only");
        }

        // 5. Lower-tier bottom-of-slate caution.
        if ($spotTier === 'cool' && is_numeric($teamImplied)) {
            $impliedStr = $this->formatImplied((float) $teamImplied, $sport);
            return self::trim("Cool spot — {$team} implied {$impliedStr}, limited game-script lift");
        }

        return null;
    }

    /**
     * Low / high per-game volume thresholds that decide if an Elite tier
     * is Vegas-driven vs skill-driven. Returns [lowThreshold, highThreshold]
     * — anything below `low` with an Elite tag reads as Vegas-driven, above
     * `high` reads as skill-stacked. Null when the sport doesn't define
     * a threshold (MLB where volume shape differs).
     *
     * @return array{0:?float, 1:?float}
     */
    private function volumeThresholdsFor(string $sport): array
    {
        return match ($sport) {
            'nhl' => [4.0, 5.0],   // shots/g
            'nfl' => [7.0, 9.0],   // targets/carries per game
            'nba' => [15.0, 20.0], // FGA/g
            'mlb' => [null, null], // not a per-game-rate sport for HR props
            default => [null, null],
        };
    }

    private function scoreBlock(array $player, string $sport): array
    {
        $key = match ($sport) {
            'nhl' => 'goalScore',
            'nfl' => 'tdScore',
            'mlb' => 'hrScore',
            'nba' => 'nbaScore',
            default => null,
        };
        if ($key === null) {
            return [];
        }
        $block = $player[$key] ?? null;
        return is_array($block) ? $block : [];
    }

    private function formatImplied(float $v, string $sport): string
    {
        if ($sport === 'nfl' || $sport === 'nba') {
            return number_format($v, 1); // points
        }
        return number_format($v, 1).'g';
    }

    private function formatRate(float $v): string
    {
        // One decimal; strip trailing .0 so "8.0 shots/g" prints as "8.0" (kept
        // for consistency across the slate; the dot is deliberate).
        return number_format($v, 1);
    }

    private function fallbackVolumeLine(array $player, string $sport): string
    {
        $tier = (string) ($this->scoreBlock($player, $sport)['tier'] ?? 'target');
        return self::trim('Career volume unavailable — reading context only');
    }

    private function fallbackContextLine(array $player, string $sport): string
    {
        $team = (string) ($player['team'] ?? '');
        return self::trim("Model score on {$team} with no context signal to add");
    }

    /** Soft-trim lines to the max length target so cards never wrap awkwardly. */
    private static function trim(string $line): string
    {
        if (mb_strlen($line) <= self::MAX_LINE_LEN) {
            return $line;
        }
        return mb_substr($line, 0, self::MAX_LINE_LEN - 1).'…';
    }
}
