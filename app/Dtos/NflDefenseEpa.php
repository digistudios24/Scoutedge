<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * NflDefenseEpa — modern defense-quality signal for the pick-analysis drawer.
 *
 * EPA/play (expected points added per play) is the public-stat default for
 * grading NFL defenses: raw rank treats a top-5 unit the same as the 6th
 * team, where EPA quantifies HOW much tougher the matchup actually is.
 * Negative EPA/play allowed = good defense (they SUBTRACT expected points
 * from the offense). Positive = the defense is leaking EP.
 *
 * =============================================================================
 * DATA-SOURCE HONESTY NOTE
 * =============================================================================
 * ESPN's free public feeds do NOT ship true per-position EPA/play. The
 * site.web.api.espn.com byteam endpoint carries yards and TD-allowed splits,
 * not play-level EPA. We therefore DEGRADE (same pattern as
 * NflUsageTrendService) to a position-weighted efficiency proxy derived
 * from opponent yards-allowed per game, scaled from yards/game → yards/play
 * → an approximate EPA/play number:
 *
 *   proxy_epa = (team_opponent_ypg - league_avg_opponent_ypg) / plays_per_game * 0.07
 *
 * where plays_per_game ≈ 35 for the passing phase and ≈ 25 for the rushing
 * phase, and 0.07 is the published yards-per-play → EPA-per-play conversion
 * constant used by most public modellers. The result lands in roughly the
 * same -0.15..+0.15 range real EPA/play allowed hits, and preserves the
 * sign convention (negative = good defense).
 *
 * The proxy is directionally honest — a defense allowing 190 passing ypg
 * ranks TOUGHER than one allowing 260, which is the only thing the drawer
 * tag needs to communicate. $sourceLabel is set to a "proxy · …" string
 * whenever we fall back, so the UI can suffix the section eyebrow with
 * " · proxy" and the user knows the compromise.
 * =============================================================================
 *
 * Fields:
 *   · epaPerPlayVsPosition — defense's EPA/play allowed vs the player's
 *                             position phase (passing for WR/TE/QB, rushing
 *                             for RB). Signed: negative = good defense.
 *   · epaPerPlayLeagueAvg  — league-wide average EPA/play allowed for the
 *                             same phase. The drawer renders it next to the
 *                             team number so the reader can see the context.
 *   · leagueRank           — 1 = BEST defense (lowest / most negative EPA
 *                             allowed), 32 = WORST. Opposite convention to
 *                             NflDefenseProfile::positionRank, which is
 *                             "1 = most permissive." Keep that in mind
 *                             when wiring into the TdScore pipeline.
 *   · difficultyTag        — 'EASY' | 'NEUTRAL' | 'TOUGH' | 'BRUTAL',
 *                             derived relative to league avg (see service
 *                             docblock for the exact bands).
 *   · position             — echoed back so the drawer can label the pill
 *                             without re-reading the player row.
 *   · sourceLabel          — "ESPN EPA" when a real EPA field was found
 *                             upstream; a string starting with "proxy · "
 *                             when we fell back. Null is treated as
 *                             "unknown provenance" by the UI (hides pill).
 */
final class NflDefenseEpa implements Wireable
{
    public function __construct(
        public readonly float $epaPerPlayVsPosition,
        public readonly float $epaPerPlayLeagueAvg,
        public readonly int $leagueRank,
        public readonly string $difficultyTag,
        public readonly string $position,
        public readonly ?string $sourceLabel = null,
    ) {}

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'epaPerPlayVsPosition' => $this->epaPerPlayVsPosition,
            'epaPerPlayLeagueAvg'  => $this->epaPerPlayLeagueAvg,
            'leagueRank'           => $this->leagueRank,
            'difficultyTag'        => $this->difficultyTag,
            'position'             => $this->position,
            'sourceLabel'          => $this->sourceLabel,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        return new self(
            epaPerPlayVsPosition: (float) ($v['epaPerPlayVsPosition'] ?? 0.0),
            epaPerPlayLeagueAvg:  (float) ($v['epaPerPlayLeagueAvg']  ?? 0.0),
            leagueRank:           (int)   ($v['leagueRank']           ?? 0),
            difficultyTag:        (string)($v['difficultyTag']        ?? 'NEUTRAL'),
            position:             (string)($v['position']             ?? ''),
            sourceLabel:          isset($v['sourceLabel']) && $v['sourceLabel'] !== null
                                      ? (string) $v['sourceLabel'] : null,
        );
    }
}
