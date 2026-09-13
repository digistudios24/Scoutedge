<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * NflMatchupContext — compact opponent-context projection used by the NFL
 * flag form's matchup panel.
 *
 * Presentation DTO: numbers are stored as raw floats/ints and formatted by
 * the Blade component. All fields except `opponent_team_abbr` may be null —
 * ESPN's free feeds are inconsistent per position / week / player, and the
 * form MUST still render usefully with only a subset of the fields.
 *
 * Fields:
 *   - opponent_team_abbr           : opponent (uppercase, e.g. "PHI")
 *   - opponent_def_rank_at_pos     : 1-32 rank against the player's position
 *                                    group (32 = worst defense = good for
 *                                    the offense). Nullable when ESPN's
 *                                    ranking endpoint doesn't cover the
 *                                    stat we're looking for.
 *   - opponent_yards_allowed_at_pos: opponent's season-avg yards allowed to
 *                                    that position, per game.
 *   - snap_share_l3                : last-3-game snap-share percents.
 *                                    ESPN's free feed does not expose snap
 *                                    counts directly; this stays null until
 *                                    a snap-count source lands (kept as a
 *                                    field so the Blade can render a stub
 *                                    row without a schema change later).
 *   - share_trend_l3               : last-3-game opportunity counts —
 *                                    targets for WR/TE, carries for RB,
 *                                    passing attempts for QB.
 *   - share_metric                 : label for `share_trend_l3` ('targets',
 *                                    'carries', 'attempts') so the view
 *                                    can render the correct unit chip.
 *   - game_script_risk             : 'low' | 'medium' | 'high' | null —
 *                                    derived from the closing spread when
 *                                    ESPN carries odds for the event.
 *   - league_avg_yards_at_pos      : reference baseline so the view can
 *                                    show "vs 225 lg avg" next to the
 *                                    opponent yards-allowed stat.
 */
final class NflMatchupContext implements Wireable
{
    /**
     * @param  array<int, int>|null  $snap_share_l3   3 percents, oldest first
     * @param  array<int, int>|null  $share_trend_l3  3 counts, oldest first
     */
    public function __construct(
        public readonly string $opponent_team_abbr,
        public readonly ?int $opponent_def_rank_at_pos,
        public readonly ?float $opponent_yards_allowed_at_pos,
        public readonly ?array $snap_share_l3,
        public readonly ?array $share_trend_l3,
        public readonly ?string $share_metric,
        public readonly ?string $game_script_risk,
        public readonly ?float $league_avg_yards_at_pos,
    ) {
    }

    /**
     * Directional arrow for the last-3-game share trend, comparing the mean
     * of the earlier two games to the most-recent game. Returns '↑' / '↓' /
     * '→' — or an empty string when the trend array is null / short.
     */
    public function shareTrendArrow(): string
    {
        return $this->arrowFor($this->share_trend_l3);
    }

    /**
     * Same shape as shareTrendArrow() for the snap-share row.
     */
    public function snapTrendArrow(): string
    {
        return $this->arrowFor($this->snap_share_l3);
    }

    /**
     * Semantic color token for the defensive rank pill. Mirrors the
     * component contract: 25+ = green (worst defense, best offense
     * matchup), 12-24 = amber (average), 1-11 = watch (elite defense).
     * Null rank → 'text-dim' so the pill renders as a neutral "—".
     */
    public function rankColor(): string
    {
        $r = $this->opponent_def_rank_at_pos;
        if ($r === null) {
            return 'text-dim';
        }
        if ($r >= 25) {
            return 'green';
        }
        if ($r >= 12) {
            return 'amber';
        }
        return 'watch';
    }

    /**
     * Convert the DTO into a plain array Livewire can JSON-encode on the
     * outgoing snapshot.
     *
     * @return array<string, mixed>
     */
    public function toLivewire(): array
    {
        return [
            'opponent_team_abbr'            => $this->opponent_team_abbr,
            'opponent_def_rank_at_pos'      => $this->opponent_def_rank_at_pos,
            'opponent_yards_allowed_at_pos' => $this->opponent_yards_allowed_at_pos,
            'snap_share_l3'                 => $this->snap_share_l3,
            'share_trend_l3'                => $this->share_trend_l3,
            'share_metric'                  => $this->share_metric,
            'game_script_risk'              => $this->game_script_risk,
            'league_avg_yards_at_pos'       => $this->league_avg_yards_at_pos,
        ];
    }

    /**
     * Rebuild the DTO from Livewire's stored snapshot. Missing keys fall
     * back to safe defaults so a truncated payload still reconstructs a
     * valid object rather than throwing.
     *
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        return new self(
            opponent_team_abbr:            (string) ($v['opponent_team_abbr'] ?? ''),
            opponent_def_rank_at_pos:      isset($v['opponent_def_rank_at_pos']) && is_numeric($v['opponent_def_rank_at_pos'])
                ? (int) $v['opponent_def_rank_at_pos'] : null,
            opponent_yards_allowed_at_pos: isset($v['opponent_yards_allowed_at_pos']) && is_numeric($v['opponent_yards_allowed_at_pos'])
                ? (float) $v['opponent_yards_allowed_at_pos'] : null,
            snap_share_l3:                 is_array($v['snap_share_l3'] ?? null) ? array_values(array_map('intval', $v['snap_share_l3'])) : null,
            share_trend_l3:                is_array($v['share_trend_l3'] ?? null) ? array_values(array_map('intval', $v['share_trend_l3'])) : null,
            share_metric:                  isset($v['share_metric']) ? (string) $v['share_metric'] : null,
            game_script_risk:              isset($v['game_script_risk']) ? (string) $v['game_script_risk'] : null,
            league_avg_yards_at_pos:       isset($v['league_avg_yards_at_pos']) && is_numeric($v['league_avg_yards_at_pos'])
                ? (float) $v['league_avg_yards_at_pos'] : null,
        );
    }

    /**
     * Shared arrow-derivation for a 3-point series. Compares the average of
     * the first two points to the most-recent point.
     *
     * @param  array<int, int>|null  $series
     */
    private function arrowFor(?array $series): string
    {
        if (! is_array($series) || count($series) < 3) {
            return '';
        }

        $prior  = ($series[0] + $series[1]) / 2;
        $latest = $series[2];

        if ($latest > $prior * 1.10) {
            return '↑';
        }
        if ($latest < $prior * 0.90) {
            return '↓';
        }
        return '→';
    }
}
